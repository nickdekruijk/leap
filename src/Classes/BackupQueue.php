<?php

namespace NickDeKruijk\Leap\Classes;

use Illuminate\Queue\Events\JobPopping;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Whether the queue can make a backup: a real driver, and a worker that listens.
 *
 * A worker says so itself. A queue:work worker fires Looping on each pass of its loop
 * and JobPopping each time it looks for a job. queue:listen, which composer dev runs,
 * starts a queue:work --once for every round: that one never loops and only fires
 * JobPopping. Leap listens to both while the backup module is on and notes in the
 * cache which connection and queues it saw a worker on, at most once a minute per
 * process. No note younger than a few minutes means nobody would pick the job up, and
 * the module says so instead of leaving a backup on "busy" forever.
 */
class BackupQueue
{
    /**
     * How long a note counts, in seconds. A worker writes one every minute.
     */
    public const HEARTBEAT_SECONDS = 180;

    /**
     * When this process last wrote a note. Static, because a worker is one long
     * running process and the listener is called many times a second when idle.
     */
    protected static ?int $lastBeat = null;

    public static function connection(): string
    {
        return config('leap.backup.queue.connection') ?: config('queue.default', 'sync');
    }

    public static function queue(): string
    {
        return config('leap.backup.queue.queue')
            ?: config('queue.connections.'.static::connection().'.queue', 'default')
            ?: 'default';
    }

    protected static function key(string $connection, string $queue): string
    {
        return 'leap.backup.worker.'.$connection.'.'.$queue;
    }

    /**
     * The note for a worker whose queues are not known: JobPopping carries no queue
     * on older Laravel 12 releases. It counts for every queue of the connection.
     */
    protected const ANY_QUEUE = '*';

    /**
     * The Looping and JobPopping listener.
     */
    public static function heartbeat(Looping|JobPopping $event): void
    {
        $now = now()->getTimestamp();

        if (static::$lastBeat !== null && $now - static::$lastBeat < 60) {
            return;
        }

        static::$lastBeat = $now;

        try {
            $queues = $event->queue === null || $event->queue === '' ? [static::ANY_QUEUE] : explode(',', (string) $event->queue);

            foreach ($queues as $queue) {
                Cache::put(static::key((string) $event->connectionName, trim($queue)), $now, static::HEARTBEAT_SECONDS * 2);
            }
        } catch (Throwable) {
            // The cache being down is not the worker's problem; the module will say
            // no worker was seen, which is the honest answer then.
        }
    }

    /**
     * Forget this process's last note, for tests.
     */
    public static function resetHeartbeat(): void
    {
        static::$lastBeat = null;
    }

    /**
     * Why a backup can not be queued now, or null when it can.
     */
    public static function refusal(): ?string
    {
        $connection = static::connection();
        $driver = config('queue.connections.'.$connection.'.driver');

        if ($driver === null) {
            return __('leap::backup.queue_unknown', ['connection' => $connection]);
        }

        if ($driver === 'sync' || $driver === 'null') {
            return __('leap::backup.queue_sync');
        }

        if (! config('leap.backup.queue.check_worker', true)) {
            return null;
        }

        // With an array store each process has a cache of its own, so the worker's
        // note can never be seen here. Not knowing is no reason to refuse.
        if (in_array(config('cache.stores.'.config('cache.default').'.driver'), ['array', 'null'], true)) {
            return null;
        }

        // A number, but not always an int: the redis store keeps a number as it is
        // rather than serialized, and hands it back as a string.
        $since = now()->getTimestamp() - static::HEARTBEAT_SECONDS;
        $seen = array_filter(
            [Cache::get(static::key($connection, static::queue())), Cache::get(static::key($connection, static::ANY_QUEUE))],
            fn ($value): bool => is_numeric($value) && (int) $value >= $since,
        );

        if (! $seen) {
            return __('leap::backup.queue_no_worker', ['connection' => $connection, 'queue' => static::queue()]);
        }

        return null;
    }
}
