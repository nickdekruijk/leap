<?php

namespace NickDeKruijk\Leap\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use NickDeKruijk\Leap\Classes\BackupArchive;
use NickDeKruijk\Leap\Models\Backup;
use RuntimeException;
use Throwable;

/**
 * Makes one archive of the backup module.
 *
 * The payload holds the id and a locale, nothing else. The password waits encrypted
 * in the cache and is taken out at the start, so it is never in the jobs table, the
 * queue or failed_jobs.
 *
 * Safe to be picked up twice. On redis and database queues retry_after is 90 seconds
 * by default, and a larger archive takes longer: the queue then hands the same job to
 * the next worker while the first is still busy. The row is claimed first, from
 * pending to running in one update, and a second pick up that finds it claimed ends
 * without doing anything. $tries is 0 for the same reason: every pick up counts as an
 * attempt, and a limit would fail the job while it is still running.
 */
class CreateBackup implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /**
     * Unlimited, see above. A failure inside the job is caught and recorded, so it
     * is never retried.
     */
    public $tries = 0;

    /**
     * The seconds this job may run, which counts instead of the worker's --timeout.
     */
    public $timeout;

    public $failOnTimeout = true;

    public function __construct(public int $backupId, public ?string $locale = null)
    {
        $this->timeout = (int) config('leap.backup.timeout', 3600);
        $this->onConnection(config('leap.backup.queue.connection') ?: null);
        $this->onQueue(config('leap.backup.queue.queue') ?: null);
    }

    /**
     * Where the encrypted password waits for the job.
     */
    public static function passwordKey(int $backupId): string
    {
        return 'leap.backup.password.'.$backupId;
    }

    /**
     * Put the password where the job will find it, encrypted with the APP_KEY. It
     * stays for as long as the job may wait and run, and the job takes it out first.
     */
    public static function rememberPassword(int $backupId, string $password): void
    {
        Cache::put(static::passwordKey($backupId), Crypt::encryptString($password), (int) config('leap.backup.timeout', 3600));
    }

    public function handle(): void
    {
        $claimed = Backup::whereKey($this->backupId)
            ->where('status', Backup::PENDING)
            ->update(['status' => Backup::RUNNING, 'started_at' => now()]);

        if (! $claimed) {
            return;
        }

        $backup = Backup::findOrFail($this->backupId);

        $encrypted = Cache::pull(static::passwordKey($this->backupId));

        try {
            $password = is_string($encrypted) ? Crypt::decryptString($encrypted) : null;

            if ($backup->encrypted && $password === null) {
                throw new RuntimeException(__('leap::backup.password_lost', [], $this->locale));
            }

            BackupArchive::make()->build($backup, $password, $this->locale);

            $backup->update(['status' => Backup::DONE, 'finished_at' => now()]);
        } catch (Throwable $e) {
            static::markFailed($backup, $e->getMessage());
            report($e);
        }
    }

    /**
     * Called when the job ran out of time. The archive is half written; it goes.
     */
    public function failed(?Throwable $e = null): void
    {
        Cache::forget(static::passwordKey($this->backupId));

        $backup = Backup::find($this->backupId);

        if ($backup && in_array($backup->status, [Backup::PENDING, Backup::RUNNING], true)) {
            static::markFailed($backup, $e?->getMessage() ?: __('leap::backup.interrupted', [], $this->locale));
        }
    }

    protected static function markFailed(Backup $backup, string $message): void
    {
        BackupArchive::make()->cleanUp($backup);

        $backup->update([
            'status' => Backup::FAILED,
            'error' => Str::limit($message, 2000),
            'size' => null,
            'finished_at' => now(),
        ]);
    }
}
