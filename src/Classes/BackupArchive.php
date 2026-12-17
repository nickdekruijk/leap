<?php

namespace NickDeKruijk\Leap\Classes;

use Composer\InstalledVersions;
use FilesystemIterator;
use Generator;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use NickDeKruijk\Leap\Models\Backup;
use NickDeKruijk\Leap\ServiceProvider;
use PDO;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Symfony\Component\Process\Process;
use Throwable;
use ZipArchive;

/**
 * Makes the archive of the backup module: a zip with the database, the files of the
 * filemanager disk, or both, and a README that says what is in it.
 *
 * Kept apart from the job and the screen, so it can be tested on its own and a
 * scheduled backup can use it later without a user or a request behind it.
 * Resolved from the container (make()), so a test can swap a method out.
 */
class BackupArchive
{
    /**
     * Formats that are compressed already. Deflating them again costs time and gains
     * next to nothing, on an archive that is mostly photos.
     */
    public const STORED_EXTENSIONS = [
        '7z', 'avif', 'docx', 'gif', 'gz', 'heic', 'jpeg', 'jpg', 'm4a', 'm4v', 'mov',
        'mp3', 'mp4', 'numbers', 'ogg', 'pages', 'png', 'pptx', 'webm', 'webp', 'xlsx', 'zip',
    ];

    /**
     * The result of the mysqldump --version check, once per instance: the screen asks
     * for it on every render.
     */
    protected ?bool $mysqldumpFound = null;

    /**
     * The row being built, so the dump and the zip can report how far they are.
     */
    protected ?Backup $building = null;

    /**
     * When progress was last written, to write it every few seconds at most: the
     * screen polls every three, and a write per percent of a large archive is a
     * hundred queries for nothing.
     */
    protected float $lastProgressAt = 0;

    /**
     * Bytes of SQL the dump has produced so far, uncompressed.
     */
    protected int $dumped = 0;

    /**
     * Seconds between two progress writes.
     */
    public const PROGRESS_INTERVAL = 2;

    public static function make(): static
    {
        return app(static::class);
    }

    /**
     * The disk the archives are written to.
     */
    public static function disk(): FilesystemAdapter
    {
        /** @var FilesystemAdapter */
        return Storage::disk(config('leap.backup.disk') ?: 'local');
    }

    /**
     * The folder on that disk, without slashes at either end.
     */
    public static function directory(): string
    {
        return trim((string) config('leap.backup.path', 'backups'), '/') ?: 'backups';
    }

    /**
     * The disk whose files go in.
     */
    public static function filesDisk(): string
    {
        return config('leap.backup.files.disk') ?: config('leap.filemanager.disk', 'public');
    }

    /**
     * The database connection that is dumped.
     */
    public static function connection(): string
    {
        return config('leap.backup.database.connection') ?: config('database.default');
    }

    /**
     * Whether a zip can carry a password here: libzip has to be built with encryption.
     */
    public function supportsPassword(): bool
    {
        return class_exists(ZipArchive::class) && defined(ZipArchive::class.'::EM_AES_256');
    }

    /**
     * Why the module can make no archive at all, or null when it can.
     */
    public function unavailable(): ?string
    {
        if (! class_exists(ZipArchive::class)) {
            return __('leap::backup.unavailable_zip');
        }

        if (config('filesystems.disks.'.(config('leap.backup.disk') ?: 'local').'.driver') !== 'local') {
            return __('leap::backup.unavailable_disk');
        }

        if ($this->insideFilemanager()) {
            return __('leap::backup.unavailable_in_filemanager');
        }

        // Never an archive without a password where one is required, so no archive
        // at all on a server that can not encrypt one.
        if ($this->passwordRequired() && ! $this->supportsPassword()) {
            return __('leap::backup.unavailable_password_required');
        }

        return null;
    }

    /**
     * Whether the folder of the archives is one the filemanager shows. An archive holds
     * the whole database and is for full access only, while the filemanager lets other
     * roles download, rename and move what is in it. Compared by path, not by the name of
     * the disk: two disks can share a folder.
     */
    protected function insideFilemanager(): bool
    {
        $disk = config('leap.filemanager.disk', 'public');

        if (config('filesystems.disks.'.$disk.'.driver') !== 'local') {
            return false;
        }

        return str_starts_with(
            $this->comparablePath(static::disk()->path(static::directory())),
            $this->comparablePath(Storage::disk($disk)->path('')),
        );
    }

    /**
     * A folder as one string to compare: symlinks followed, as far as it exists, and
     * without case, because on some file systems Backups and backups are the same.
     */
    private function comparablePath(string $path): string
    {
        $path = rtrim($path, '/');
        $missing = '';

        while ($path !== '' && $path !== '/' && $path !== '.' && realpath($path) === false) {
            $missing = '/'.basename($path).$missing;
            $path = dirname($path);
        }

        return strtolower(rtrim((realpath($path) ?: $path).$missing, '/')).'/';
    }

    /**
     * Whether an archive must have a password.
     */
    public function passwordRequired(): bool
    {
        return (bool) config('leap.backup.password.required', true);
    }

    /**
     * The rule a password has to meet, built from leap.backup.password.
     */
    public function passwordRule(): Password
    {
        $policy = (array) config('leap.backup.password', []);
        $rule = Password::min(max(1, (int) ($policy['min'] ?? 12)));

        if ($policy['letters'] ?? true) {
            $rule->letters();
        }
        if ($policy['mixed_case'] ?? true) {
            $rule->mixedCase();
        }
        if ($policy['numbers'] ?? true) {
            $rule->numbers();
        }
        if ($policy['symbols'] ?? true) {
            $rule->symbols();
        }

        return $rule;
    }

    /**
     * The policy as one sentence, for under the field: "At least 12 characters, with
     * an upper case letter, a lower case letter, a number and a symbol."
     */
    public function passwordRequirements(): string
    {
        $policy = (array) config('leap.backup.password', []);
        $parts = [];

        if ($policy['mixed_case'] ?? true) {
            $parts[] = __('leap::backup.password_needs_upper');
            $parts[] = __('leap::backup.password_needs_lower');
        } elseif ($policy['letters'] ?? true) {
            $parts[] = __('leap::backup.password_needs_letter');
        }
        if ($policy['numbers'] ?? true) {
            $parts[] = __('leap::backup.password_needs_number');
        }
        if ($policy['symbols'] ?? true) {
            $parts[] = __('leap::backup.password_needs_symbol');
        }

        $min = max(1, (int) ($policy['min'] ?? 12));

        return $parts
            ? __('leap::backup.password_requirements_with', ['min' => $min, 'parts' => Arr::join($parts, ', ', __('leap::backup.password_and'))])
            : __('leap::backup.password_requirements', ['min' => $min]);
    }

    /**
     * Per kind, why it can not be made, or null when it can.
     *
     * @return array<string, string|null>
     */
    public function kinds(): array
    {
        $database = $this->databaseUnavailable();
        $files = $this->filesUnavailable();

        return [
            'database' => $database,
            'files' => $files,
            'both' => $database ?? $files,
        ];
    }

    /**
     * The driver family the database is dumped as, or null when it is not supported.
     */
    public function databaseDriver(): ?string
    {
        $driver = config('database.connections.'.static::connection().'.driver');

        return match ($driver) {
            'mysql', 'mariadb' => 'mysql',
            'sqlite' => 'sqlite',
            default => null,
        };
    }

    public function databaseUnavailable(): ?string
    {
        return match ($this->databaseDriver()) {
            'mysql' => $this->mysqldumpFound() ? null : __('leap::backup.unavailable_mysqldump', ['binary' => $this->mysqldump()]),
            'sqlite' => null,
            default => __('leap::backup.unavailable_driver', [
                'driver' => (string) config('database.connections.'.static::connection().'.driver'),
            ]),
        };
    }

    public function filesUnavailable(): ?string
    {
        $disk = static::filesDisk();

        if (config('filesystems.disks.'.$disk.'.driver') !== 'local') {
            return __('leap::backup.unavailable_files_disk', ['disk' => $disk]);
        }

        return null;
    }

    protected function mysqldump(): string
    {
        return (string) (config('leap.backup.database.mysqldump') ?: 'mysqldump');
    }

    protected function mysqldumpFound(): bool
    {
        if ($this->mysqldumpFound === null) {
            try {
                $process = new Process([$this->mysqldump(), '--version']);
                $process->setTimeout(10);
                $process->run();
                $this->mysqldumpFound = $process->isSuccessful();
            } catch (Throwable) {
                $this->mysqldumpFound = false;
            }
        }

        return $this->mysqldumpFound;
    }

    /**
     * A rough size of the archive in bytes: the files as they are, the database as it
     * is stored. A dump is usually smaller than that, so this errs on the safe side.
     */
    public function estimate(string $kind): int
    {
        $size = 0;

        if ($kind !== 'files') {
            $size += $this->databaseSize();
        }

        if ($kind !== 'database') {
            foreach ($this->files() as $absolute) {
                $size += (int) @filesize($absolute);
            }
        }

        return $size;
    }

    /**
     * Free bytes where the archives go, or null when the system does not say.
     */
    public function freeSpace(): ?float
    {
        $path = static::disk()->path('');
        $free = is_dir($path) ? @disk_free_space($path) : false;

        return $free === false ? null : (float) $free;
    }

    /**
     * Whether the archive fits with a tenth to spare and still leaves
     * leap.backup.min_free_mb free. $reclaim is what deleting the archive it replaces
     * gives back. Unknown free space lets it through: refusing then would refuse on
     * every server that hides it.
     */
    public function hasRoom(string $kind, int $reclaim = 0): bool
    {
        $free = $this->freeSpace();
        $minimum = max(0, (int) config('leap.backup.min_free_mb', 1024)) * 1024 * 1024;

        return $free === null || $free + $reclaim >= $this->estimate($kind) * 1.1 + $minimum;
    }

    protected function databaseSize(): int
    {
        try {
            $connection = DB::connection(static::connection());

            if ($this->databaseDriver() === 'mysql') {
                return (int) $connection->selectOne(
                    'select sum(data_length + index_length) as size from information_schema.tables where table_schema = ?',
                    [$connection->getDatabaseName()],
                )?->size;
            }

            if ($this->databaseDriver() === 'sqlite') {
                $pages = (int) ($connection->selectOne('pragma page_count')->page_count ?? 0);
                $pageSize = (int) ($connection->selectOne('pragma page_size')->page_size ?? 0);

                return $pages * $pageSize;
            }
        } catch (Throwable) {
            // A size is an estimate; not knowing it is no reason to refuse.
        }

        return 0;
    }

    /**
     * Write the archive for the given row and fill in its path and size.
     *
     * The work folder holds the database dump until the zip is closed: ZipArchive reads
     * the files it was given only then. It is removed whatever happens.
     */
    public function build(Backup $backup, ?string $password = null, ?string $locale = null): void
    {
        if ($reason = $this->unavailable()) {
            throw new RuntimeException($reason);
        }

        $kinds = $this->kinds();
        if (! array_key_exists($backup->kind, $kinds)) {
            throw new RuntimeException('Unknown backup kind '.$backup->kind);
        }
        if ($kinds[$backup->kind] !== null) {
            throw new RuntimeException($kinds[$backup->kind]);
        }

        $password = $password === '' ? null : $password;
        if ($password !== null && ! $this->supportsPassword()) {
            throw new RuntimeException(__('leap::backup.unavailable_password'));
        }

        $relative = static::directory().'/'.(Str::slug((string) config('app.name')) ?: 'site')
            .'-backup-'.now()->format('Ymd-His').'-'.$backup->id.'-'.$backup->kind.'.zip';

        $backup->update(['path' => $relative, 'progress' => null, 'size' => null]);
        $this->building = $backup;
        $this->lastProgressAt = 0;
        $this->dumped = 0;

        $absolute = static::disk()->path($relative);
        // For the owner only, like a .env: on a server shared by several sites the
        // home folders are readable by all of them, and this is the whole database.
        File::ensureDirectoryExists(dirname($absolute), 0700);
        @chmod(dirname($absolute), 0700);
        $work = $this->workDirectory($backup);
        File::ensureDirectoryExists($work, 0700);

        try {
            $zip = new ZipArchive;
            if ($zip->open($absolute, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Could not create '.$relative);
            }

            $entries = [];

            if ($backup->kind !== 'files') {
                $entry = $this->dumpDatabase($work);
                $zip->addFile($work.'/'.$entry, $entry);
                $entries[] = $entry;
            }

            if ($backup->kind !== 'database') {
                foreach ($this->files() as $name => $file) {
                    $zip->addFile($file, 'files/'.$name);
                    $entries[] = 'files/'.$name;
                }
            }

            $zip->addFromString('README.txt', $this->readme($backup, $password !== null, $locale));
            $entries[] = 'README.txt';

            foreach ($entries as $entry) {
                if (in_array(strtolower(pathinfo($entry, PATHINFO_EXTENSION)), static::STORED_EXTENSIONS, true)) {
                    $zip->setCompressionName($entry, ZipArchive::CM_STORE);
                }

                if ($password !== null) {
                    $zip->setEncryptionName($entry, ZipArchive::EM_AES_256, $password);
                }
            }

            // Nearly all the time goes into close(): only then are the files read,
            // compressed and encrypted. libzip reports how far it is on the way.
            $this->reportProgress(['progress' => 0, 'size' => null], true);
            $zip->registerProgressCallback(0.01, function (float $rate): void {
                $this->reportProgress(['progress' => (int) floor($rate * 100)], $rate >= 1.0);
            });

            if (! $zip->close()) {
                throw new RuntimeException('Could not write '.$relative.': '.$zip->getStatusString());
            }
        } finally {
            File::deleteDirectory($work);
            $this->building = null;
        }

        @chmod($absolute, 0600);
        clearstatcache(true, $absolute);

        $backup->update(['size' => (int) filesize($absolute), 'progress' => 100]);
    }

    /**
     * Write how far the build is, every few seconds at most unless forced. Straight to
     * the table: the model in hand is the job's, and saving it would also write
     * whatever else changed on it.
     *
     * @param  array<string, int|null>  $values
     */
    protected function reportProgress(array $values, bool $force = false): void
    {
        if (! $this->building || (! $force && microtime(true) - $this->lastProgressAt < static::PROGRESS_INTERVAL)) {
            return;
        }

        $this->lastProgressAt = microtime(true);
        Backup::whereKey($this->building->id)->update($values);
    }

    /**
     * Where the dump waits for the zip, hidden in the backup folder so it is on the
     * same disk and never public.
     */
    public function workDirectory(Backup $backup): string
    {
        return static::disk()->path(static::directory().'/.work-'.$backup->id);
    }

    /**
     * Remove what a failed or interrupted build left behind: the zip, the temporary
     * copy libzip writes next to it, and the work folder.
     */
    public function cleanUp(Backup $backup): void
    {
        $backup->deleteFile();

        if ($backup->path) {
            foreach (glob(static::disk()->path($backup->path).'.*') ?: [] as $temporary) {
                @unlink($temporary);
            }
        }

        File::deleteDirectory($this->workDirectory($backup));
    }

    /**
     * Dump the database into the work folder and return the file name.
     */
    protected function dumpDatabase(string $work): string
    {
        if ($this->databaseDriver() === 'sqlite') {
            $this->copySqlite($work.'/database.sqlite');

            return 'database.sqlite';
        }

        $this->dumpMysql($work.'/database.sql.gz', $work);

        return 'database.sql.gz';
    }

    /**
     * The structure-only tables that exist, with the connection's prefix.
     *
     * @return array<int, string>
     */
    protected function structureOnlyTables(): array
    {
        $prefix = (string) config('database.connections.'.static::connection().'.prefix', '');
        $tables = [];

        foreach ((array) config('leap.backup.database.structure_only', []) as $table) {
            if (is_string($table) && $table !== '' && $this->tableExists($table)) {
                $tables[] = $prefix.$table;
            }
        }

        return $tables;
    }

    /**
     * Whether a table exists, without the prefix: Schema adds it.
     */
    protected function tableExists(string $table): bool
    {
        return Schema::connection(static::connection())->hasTable($table);
    }

    /**
     * A copy of the SQLite database through VACUUM INTO, which reads one consistent
     * state without locking writers out, with the structure-only tables emptied.
     */
    protected function copySqlite(string $target): void
    {
        $pdo = DB::connection(static::connection())->getPdo();
        $pdo->exec('VACUUM INTO '.$pdo->quote($target));

        $tables = $this->structureOnlyTables();

        if ($tables) {
            $copy = new PDO('sqlite:'.$target);
            $copy->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            foreach ($tables as $table) {
                $copy->exec('DELETE FROM "'.str_replace('"', '""', $table).'"');
            }
            $copy->exec('VACUUM');
            $copy = null;
        }
    }

    /**
     * A gzipped dump through mysqldump, streamed: the output is compressed as it
     * arrives and never held in memory as a whole.
     *
     * The credentials go in a temporary option file rather than on the command line,
     * where every user on the server could read them in ps. The file is readable by
     * its owner only and removed as soon as the dump ends, however it ends.
     */
    protected function dumpMysql(string $target, string $work): void
    {
        $config = DB::connection(static::connection())->getConfig();
        $database = (string) ($config['database'] ?? '');
        $defaults = $work.'/my-'.Str::random(16).'.cnf';
        $gz = null;

        try {
            touch($defaults);
            chmod($defaults, 0600);
            file_put_contents($defaults, $this->optionFile($config));

            $gz = gzopen($target, 'wb6');
            if ($gz === false) {
                throw new RuntimeException('Could not write '.basename($target));
            }

            $structureOnly = $this->structureOnlyTables();
            $base = [
                $this->mysqldump(),
                '--defaults-extra-file='.$defaults,
                '--single-transaction',
                '--quick',
                '--no-tablespaces',
            ];

            $ignore = array_map(fn (string $table): string => '--ignore-table='.$database.'.'.$table, $structureOnly);
            $this->runDump([...$base, ...$ignore, $database], $gz);

            if ($structureOnly) {
                $this->runDump([...$base, '--no-data', $database, ...$structureOnly], $gz);
            }
        } finally {
            if ($gz) {
                gzclose($gz);
            }
            @unlink($defaults);
        }
    }

    /**
     * The [client] section mysqldump reads its connection from.
     *
     * @param  array<string, mixed>  $config
     */
    protected function optionFile(array $config): string
    {
        $lines = ['[client]'];

        foreach ([
            'user' => $config['username'] ?? null,
            'password' => $config['password'] ?? null,
            'host' => empty($config['unix_socket']) ? ($config['host'] ?? null) : null,
            'port' => empty($config['unix_socket']) ? ($config['port'] ?? null) : null,
            'socket' => $config['unix_socket'] ?? null,
        ] as $option => $value) {
            if (is_array($value)) {
                $value = reset($value);
            }

            if ($value === null || $value === '') {
                continue;
            }

            $lines[] = $option.'='.$this->optionValue((string) $value);
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * A value quoted for an option file. Backslashes are escape characters there, and
     * a # starts a comment unless the value is quoted.
     */
    protected function optionValue(string $value): string
    {
        $quote = str_contains($value, '"') ? "'" : '"';

        return $quote.str_replace('\\', '\\\\', $value).$quote;
    }

    /**
     * @param  array<int, string>  $command
     * @param  resource  $gz
     */
    protected function runDump(array $command, $gz): void
    {
        $stderr = '';
        $process = new Process($command);
        $process->setTimeout(null);
        $process->run(function (string $type, string $buffer) use ($gz, &$stderr): void {
            if ($type === Process::OUT) {
                gzwrite($gz, $buffer);
                $this->dumped += strlen($buffer);
                $this->reportProgress(['size' => $this->dumped]);
            } else {
                $stderr = substr($stderr.$buffer, -2000);
            }
        });

        if (! $process->isSuccessful()) {
            throw new RuntimeException('mysqldump: '.(trim($stderr) ?: 'exit code '.$process->getExitCode()));
        }
    }

    /**
     * The files that go in, as name in the archive => path on disk.
     *
     * Never a hidden file or folder (.env, .git, .gitignore), never a symlink, which
     * could point anywhere, and never the resized images or the backups themselves
     * when those happen to live on the same disk.
     *
     * @return Generator<string, string>
     */
    public function files(): Generator
    {
        $root = rtrim(Storage::disk(static::filesDisk())->path(''), '/');

        if (! is_dir($root)) {
            return;
        }

        $excluded = array_values(array_filter(array_map(
            fn (?string $path) => $path ? realpath($path) : false,
            [
                ServiceProvider::imagesRoot(),
                config('filesystems.disks.'.config('leap.images.disk').'.root'),
                static::disk()->path(static::directory()),
            ],
        )));

        $folders = config('leap.backup.files.folders');
        $starts = $folders === null ? [''] : array_map(fn ($folder) => trim((string) $folder, '/'), (array) $folders);
        $seen = [];

        foreach ($starts as $start) {
            if ($start !== '' && preg_match('#(^|/)\.#', $start)) {
                continue;
            }

            $path = $start === '' ? $root : $root.'/'.$start;
            if (! is_dir($path) || is_link($path) || in_array(realpath($path), $excluded, true)) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
                function (SplFileInfo $file) use ($excluded): bool {
                    if (str_starts_with($file->getFilename(), '.') || $file->isLink()) {
                        return false;
                    }

                    return ! ($file->isDir() && in_array($file->getRealPath(), $excluded, true));
                },
            ));

            foreach ($iterator as $file) {
                /** @var SplFileInfo $file */
                $name = substr($file->getPathname(), strlen($root) + 1);
                if ($file->isFile() && ! isset($seen[$name])) {
                    $seen[$name] = true;
                    yield $name => $file->getPathname();
                }
            }
        }
    }

    /**
     * The README in the archive: what is in it, where it came from, and how to put it
     * back, in the language of whoever made it.
     */
    protected function readme(Backup $backup, bool $encrypted, ?string $locale): string
    {
        $t = fn (string $key, array $replace = []): string => (string) __('leap::backup.'.$key, $replace, $locale);
        $driver = $this->databaseDriver();

        $lines = [
            $t('readme_title', ['site' => (string) config('app.name')]),
            '',
            $t('readme_site', ['url' => (string) config('app.url')]),
            $t('readme_created', ['date' => now()->toDateTimeString().' ('.config('app.timezone').')']),
            $t('readme_leap', ['version' => $this->leapVersion()]),
            '',
            $t('readme_contents'),
        ];

        if ($backup->kind !== 'files') {
            $lines[] = '- '.$t($driver === 'sqlite' ? 'readme_database_sqlite' : 'readme_database_mysql');
        }
        if ($backup->kind !== 'database') {
            $lines[] = '- '.$t('readme_files', ['disk' => static::filesDisk()]);
        }
        $lines[] = '- '.$t('readme_readme');
        $lines[] = '';
        $lines[] = $t('readme_not_included');
        $lines[] = '';
        $lines[] = $t('readme_restore');

        if ($backup->kind !== 'files') {
            $lines[] = '- '.$t($driver === 'sqlite' ? 'readme_restore_sqlite' : 'readme_restore_mysql');
        }
        if ($backup->kind !== 'database') {
            $lines[] = '- '.$t('readme_restore_files', ['path' => $this->filesRootForReadme()]);
        }
        $lines[] = '- '.$t('readme_restore_env');

        if ($encrypted) {
            $lines[] = '';
            $lines[] = $t('readme_encrypted');
        }

        return implode("\n", $lines)."\n";
    }

    protected function filesRootForReadme(): string
    {
        $root = (string) config('filesystems.disks.'.static::filesDisk().'.root', '');

        return str_starts_with($root, base_path().'/') ? substr($root, strlen(base_path()) + 1) : $root;
    }

    protected function leapVersion(): string
    {
        try {
            return (string) (InstalledVersions::getPrettyVersion('nickdekruijk/leap') ?? 'unknown');
        } catch (Throwable) {
            return 'unknown';
        }
    }

    /**
     * Clean up: archives past their time with their rows, rows whose worker went away,
     * and anything in the backup folder that no row owns and is past its time.
     *
     * Called every hour by the scheduler and whenever the module opens.
     */
    public function prune(): void
    {
        (new Backup)->pruneAll();

        Backup::whereIn('status', [Backup::PENDING, Backup::RUNNING])->get()
            ->filter(fn (Backup $backup) => $backup->isStale())
            ->each(function (Backup $backup): void {
                $this->cleanUp($backup);
                $backup->update([
                    'status' => Backup::FAILED,
                    'error' => __('leap::backup.interrupted'),
                    'finished_at' => now(),
                ]);
            });

        $disk = static::disk();
        $directory = static::directory();

        if (! $disk->exists($directory)) {
            return;
        }

        $before = Backup::expiresBefore()->getTimestamp();
        $owned = Backup::whereNotNull('path')->pluck('path')->all();

        foreach ($disk->files($directory) as $file) {
            if (! in_array($file, $owned, true) && $disk->lastModified($file) < $before) {
                $disk->delete($file);
            }
        }

        $busy = Backup::whereIn('status', [Backup::PENDING, Backup::RUNNING])->pluck('id')->all();

        foreach ($disk->directories($directory) as $folder) {
            if (preg_match('#/\.work-(\d+)$#', $folder, $match) && ! in_array((int) $match[1], $busy, true)) {
                $disk->deleteDirectory($folder);
            }
        }
    }
}
