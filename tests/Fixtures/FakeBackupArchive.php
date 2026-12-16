<?php

namespace NickDeKruijk\Leap\Tests\Fixtures;

use NickDeKruijk\Leap\Classes\BackupArchive;
use NickDeKruijk\Leap\Models\Backup;
use RuntimeException;

/**
 * A BackupArchive whose answers about the server a test can set: which tables
 * exist, how much room there is, and whether a build fails halfway.
 */
class FakeBackupArchive extends BackupArchive
{
    /** @var array<int, string>|null */
    public static ?array $tables = null;

    public static ?float $free = null;

    public static bool $failHalfway = false;

    public static ?bool $supportsPassword = null;

    public static function reset(): void
    {
        static::$tables = null;
        static::$free = null;
        static::$failHalfway = false;
        static::$supportsPassword = null;
    }

    public function supportsPassword(): bool
    {
        return static::$supportsPassword ?? parent::supportsPassword();
    }

    protected function tableExists(string $table): bool
    {
        return static::$tables === null ? parent::tableExists($table) : in_array($table, static::$tables, true);
    }

    public function freeSpace(): ?float
    {
        return static::$free ?? parent::freeSpace();
    }

    public function build(Backup $backup, ?string $password = null, ?string $locale = null): void
    {
        if (static::$failHalfway) {
            $backup->update(['path' => static::directory().'/half.zip']);
            static::disk()->put(static::directory().'/half.zip', 'half an archive');

            throw new RuntimeException('Disk full halfway');
        }

        parent::build($backup, $password, $locale);
    }
}
