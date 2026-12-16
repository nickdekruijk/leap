<?php

namespace NickDeKruijk\Leap\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use NickDeKruijk\Leap\Classes\BackupArchive;
use NickDeKruijk\Leap\Leap;

/**
 * An archive of the site that a user made in the backup module, and the file that
 * belongs to it.
 *
 * The row and the file go together: pruning deletes the file first, so a row that is
 * gone never leaves a copy of the database behind on the server.
 *
 * @property int $id
 * @property string $kind database, files or both
 * @property string $status pending, running, done or failed
 * @property string $trigger manual
 * @property int|null $progress How far the zip is, 0 to 100, while it is written
 * @property string|null $path Relative to the backup disk
 * @property int|null $size In bytes; while the database is exported, the bytes exported so far
 * @property bool $encrypted
 * @property int|null $user_id
 * @property string|null $error
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Backup extends Model
{
    use Prunable;

    public const KINDS = ['database', 'files', 'both'];

    public const PENDING = 'pending';

    public const RUNNING = 'running';

    public const DONE = 'done';

    public const FAILED = 'failed';

    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);

        $this->setTable(config('leap.table_prefix').'backups');
    }

    protected $fillable = [
        'kind',
        'status',
        'trigger',
        'progress',
        'path',
        'size',
        'encrypted',
        'user_id',
        'error',
        'started_at',
        'finished_at',
    ];

    protected $casts = [
        'progress' => 'integer',
        'size' => 'integer',
        'encrypted' => 'boolean',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(Leap::userModel()::class);
    }

    /**
     * Everything older than the retention time, whatever its status.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return $this->newQuery()->where('created_at', '<', static::expiresBefore());
    }

    /**
     * The file goes first, so a row is never gone while its file stays.
     */
    protected function pruning(): void
    {
        $this->deleteFile();
    }

    /**
     * The moment before which an archive is expired.
     */
    public static function expiresBefore(): Carbon
    {
        return now()->subHours((int) config('leap.backup.retention_hours', 24));
    }

    /**
     * Past its retention time, whether or not the cleanup has run yet.
     */
    public function isExpired(): bool
    {
        return $this->created_at === null || $this->created_at->lt(static::expiresBefore());
    }

    /**
     * Pending or running for longer than the job may run: the worker went away (a
     * restart, a server reboot) and nothing is going to finish it.
     */
    public function isStale(): bool
    {
        if (! in_array($this->status, [self::PENDING, self::RUNNING], true)) {
            return false;
        }

        $since = $this->started_at ?? $this->created_at;

        return $since === null || $since->lt(now()->subSeconds((int) config('leap.backup.timeout', 3600) + 300));
    }

    public function isBusy(): bool
    {
        return in_array($this->status, [self::PENDING, self::RUNNING], true) && ! $this->isStale();
    }

    public function isDownloadable(): bool
    {
        return $this->status === self::DONE && $this->path && ! $this->isExpired()
            && BackupArchive::disk()->exists($this->path);
    }

    /**
     * The name the browser saves the file under.
     */
    public function fileName(): string
    {
        return basename((string) $this->path);
    }

    public function deleteFile(): void
    {
        if ($this->path && BackupArchive::disk()->exists($this->path)) {
            BackupArchive::disk()->delete($this->path);
        }
    }
}
