<?php

namespace NickDeKruijk\Leap\Tests\Feature;

use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use NickDeKruijk\Leap\Classes\BackupArchive;
use NickDeKruijk\Leap\Classes\BackupQueue;
use NickDeKruijk\Leap\Jobs\CreateBackup;
use NickDeKruijk\Leap\Livewire\Backup;
use NickDeKruijk\Leap\Models\Backup as BackupModel;
use NickDeKruijk\Leap\Tests\BackupTestCase;
use NickDeKruijk\Leap\Tests\Fixtures\FakeBackupArchive;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

class BackupRefusalTest extends BackupTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        // These are about the queue and the disk, not the password policy, which
        // BackupPasswordPolicyTest covers.
        config(['leap.backup.password.required' => false]);
        FakeBackupArchive::reset();
        $this->app->bind(BackupArchive::class, FakeBackupArchive::class);
        $this->actAsSuperuser();
    }

    protected function tearDown(): void
    {
        FakeBackupArchive::reset();

        parent::tearDown();
    }

    private function create(string $kind = 'database')
    {
        return Livewire::test(Backup::class)->set('kind', $kind)->call('create');
    }

    public function test_a_sync_queue_is_refused(): void
    {
        config(['queue.default' => 'sync']);

        $this->create()->assertDispatched('toast-error', __('leap::backup.queue_sync'));

        $this->assertSame(0, BackupModel::count());
        Queue::assertNothingPushed();
    }

    public function test_no_worker_is_refused_and_a_worker_that_was_seen_is_not(): void
    {
        config(['cache.default' => 'file', 'leap.backup.queue.check_worker' => true]);
        cache()->flush();

        $this->create()->assertDispatched('toast-error', __('leap::backup.queue_no_worker', ['connection' => 'database', 'queue' => 'default']));
        $this->assertSame(0, BackupModel::count());

        BackupQueue::heartbeat(new Looping('database', 'high,default'));

        $this->create()->assertNotDispatched('toast-error');
        $this->assertSame(1, BackupModel::count());
        Queue::assertPushed(CreateBackup::class);

        cache()->flush();
    }

    public function test_a_worker_seen_too_long_ago_does_not_count(): void
    {
        config(['cache.default' => 'file', 'leap.backup.queue.check_worker' => true]);
        cache()->flush();

        BackupQueue::heartbeat(new Looping('database', 'default'));
        $this->travel(5)->minutes();

        $this->create()->assertDispatched('toast-error');
        $this->assertSame(0, BackupModel::count());

        cache()->flush();
    }

    public function test_a_heartbeat_the_cache_hands_back_as_a_string_counts(): void
    {
        config(['cache.default' => 'file', 'leap.backup.queue.check_worker' => true]);
        cache()->flush();

        // How the redis store returns it: a number kept as it is, read back as text.
        cache()->put('leap.backup.worker.database.default', (string) now()->getTimestamp(), 600);

        $this->assertNull(BackupQueue::refusal());

        cache()->flush();
    }

    public function test_a_heartbeat_that_is_not_a_number_or_too_old_does_not_count(): void
    {
        config(['cache.default' => 'file', 'leap.backup.queue.check_worker' => true]);
        cache()->flush();

        cache()->put('leap.backup.worker.database.default', 'abc', 600);
        $this->assertNotNull(BackupQueue::refusal());

        cache()->put('leap.backup.worker.database.default', (string) now()->subMinutes(5)->getTimestamp(), 600);
        $this->assertNotNull(BackupQueue::refusal());

        cache()->flush();
    }

    public function test_the_password_field_has_a_fixed_id(): void
    {
        Livewire::test(Backup::class)->assertSeeHtml('id="leap-backup-password"');
    }

    public function test_the_mysqldump_binary_defaults_to_the_one_in_the_path(): void
    {
        $this->assertSame('mysqldump', config('leap.backup.database.mysqldump'));
    }

    public function test_a_worker_on_another_queue_does_not_count(): void
    {
        config(['cache.default' => 'file', 'leap.backup.queue.check_worker' => true]);
        cache()->flush();

        BackupQueue::heartbeat(new Looping('database', 'mail'));

        $this->create()->assertDispatched('toast-error');

        cache()->flush();
    }

    public function test_not_enough_disk_space_is_refused(): void
    {
        FakeBackupArchive::$free = 1024.0;

        $this->create()->assertDispatched('toast-error', __('leap::backup.no_room', ['free' => '1 GB']));

        $this->assertSame(0, BackupModel::count());
    }

    public function test_the_free_space_to_leave_is_configurable(): void
    {
        FakeBackupArchive::$free = 10 * 1024 * 1024;

        $this->create()->assertDispatched('toast-error');
        $this->assertSame(0, BackupModel::count());

        config(['leap.backup.min_free_mb' => 0]);

        $this->create()->assertNotDispatched('toast-error');
        $this->assertSame(1, BackupModel::count());
    }

    public function test_the_archive_it_replaces_counts_as_free_space(): void
    {
        FakeBackupArchive::$free = 900 * 1024 * 1024;
        $archive = BackupArchive::make();

        $this->assertFalse($archive->hasRoom('database'));
        $this->assertTrue($archive->hasRoom('database', 200 * 1024 * 1024));
    }

    public function test_a_new_backup_replaces_the_previous_archive(): void
    {
        $previous = $this->makeBackup('database');
        $failed = BackupModel::create(['kind' => 'files', 'status' => BackupModel::FAILED, 'error' => 'x']);

        $this->create()->assertNotDispatched('toast-error');

        $this->assertNull($previous->fresh());
        $this->assertNull($failed->fresh());
        BackupArchive::disk()->assertMissing($previous->path);
        $this->assertSame(BackupModel::PENDING, BackupModel::sole()->status);
        $this->assertSame(2, DB::table('leap_logs')->where('action', 'delete')->count());
    }

    public function test_replacing_asks_first_and_only_when_there_is_an_archive(): void
    {
        Livewire::test(Backup::class)->assertDontSeeHtml('wire:confirm="'.__('leap::backup.replace_confirm').'"');

        $this->makeBackup('database');

        Livewire::test(Backup::class)->assertSeeHtml('wire:confirm="'.__('leap::backup.replace_confirm').'"');
    }

    public function test_one_at_a_time(): void
    {
        BackupModel::create(['kind' => 'files', 'status' => BackupModel::RUNNING, 'started_at' => now()]);

        $this->create()->assertDispatched('toast-error', __('leap::backup.busy_refused'));

        $this->assertSame(1, BackupModel::count());
    }

    public function test_a_stale_backup_does_not_block_a_new_one_and_is_replaced(): void
    {
        $stale = BackupModel::create(['kind' => 'files', 'status' => BackupModel::RUNNING, 'started_at' => now()->subHours(3)]);

        $this->create()->assertNotDispatched('toast-error');

        $this->assertNull($stale->fresh());
        $this->assertSame(1, BackupModel::count());
    }

    public function test_an_unavailable_kind_is_refused(): void
    {
        config(['leap.backup.database.connection' => 'pg', 'database.connections.pg' => ['driver' => 'pgsql']]);

        $this->create('both')->assertDispatched('toast-error');

        $this->assertSame(0, BackupModel::count());
    }

    public function test_the_job_creates_the_archive(): void
    {
        $user = auth()->user();

        $this->create();
        $backup = BackupModel::sole();
        $this->assertSame(BackupModel::PENDING, $backup->status);
        $this->assertSame('manual', $backup->trigger);
        $this->assertSame($user->id, $backup->user_id);

        (new CreateBackup($backup->id))->handle();

        $backup->refresh();
        $this->assertSame(BackupModel::DONE, $backup->status);
        $this->assertNotNull($backup->started_at);
        $this->assertNotNull($backup->finished_at);
        $this->assertGreaterThan(0, $backup->size);
        $this->assertTrue($backup->isDownloadable());
    }

    public function test_a_second_pick_up_of_the_same_job_does_nothing(): void
    {
        $backup = BackupModel::create(['kind' => 'database', 'status' => BackupModel::RUNNING, 'started_at' => now()]);

        (new CreateBackup($backup->id))->handle();

        $backup->refresh();
        $this->assertSame(BackupModel::RUNNING, $backup->status);
        $this->assertNull($backup->path);
    }

    public function test_a_failure_halfway_removes_the_file_and_records_the_error(): void
    {
        FakeBackupArchive::$failHalfway = true;
        $backup = BackupModel::create(['kind' => 'database', 'status' => BackupModel::PENDING]);

        (new CreateBackup($backup->id))->handle();

        $backup->refresh();
        $this->assertSame(BackupModel::FAILED, $backup->status);
        $this->assertSame('Disk full halfway', $backup->error);
        BackupArchive::disk()->assertMissing('backups/half.zip');
    }

    public function test_a_timeout_removes_the_file_and_marks_it_failed(): void
    {
        $backup = BackupModel::create(['kind' => 'database', 'status' => BackupModel::RUNNING, 'started_at' => now(), 'path' => 'backups/slow.zip']);
        BackupArchive::disk()->put('backups/slow.zip', 'half');
        BackupArchive::disk()->put('backups/slow.zip.a1b2c3', 'libzip temporary');

        (new CreateBackup($backup->id))->failed(new RuntimeException('timed out'));

        $this->assertSame(BackupModel::FAILED, $backup->fresh()->status);
        BackupArchive::disk()->assertMissing('backups/slow.zip');
        BackupArchive::disk()->assertMissing('backups/slow.zip.a1b2c3');
    }

    public function test_a_running_backup_can_not_be_deleted_and_a_finished_one_can(): void
    {
        $running = BackupModel::create(['kind' => 'database', 'status' => BackupModel::RUNNING, 'started_at' => now()]);

        Livewire::test(Backup::class)->call('delete', $running->id)->assertDispatched('toast-error', __('leap::backup.busy_delete'));
        $this->assertNotNull($running->fresh());

        $running->update(['status' => BackupModel::FAILED]);
        $done = $this->makeBackup('database');

        Livewire::test(Backup::class)->call('delete', $done->id)->assertNotDispatched('toast-error');

        $this->assertNull($done->fresh());
        BackupArchive::disk()->assertMissing($done->path);
        $this->assertSame(1, DB::table('leap_logs')->where('action', 'delete')->count());
    }

    public function test_a_finished_build_reports_100_percent(): void
    {
        $this->seedFiles();

        $this->assertSame(100, $this->makeBackup('both')->progress);
    }

    public function test_the_zip_reports_its_progress_while_it_is_written(): void
    {
        $this->seedFiles();
        $written = [];
        DB::listen(function ($query) use (&$written): void {
            if (str_starts_with($query->sql, 'update "leap_backups"') && str_contains($query->sql, '"progress"')) {
                $written[] = $query->bindings[0];
            }
        });

        $this->makeBackup('both');

        $this->assertContains(0, $written);
        $this->assertContains(100, $written);
    }

    public function test_the_list_shows_the_progress_of_a_busy_backup(): void
    {
        BackupModel::create(['kind' => 'both', 'status' => BackupModel::RUNNING, 'started_at' => now(), 'progress' => 45]);

        Livewire::test(Backup::class)
            ->assertSee(__('leap::backup.busy_progress', ['percent' => 45]))
            ->assertSeeHtml('<progress class="leap-backup-progress" max="100" value="45">');
    }

    public function test_the_list_shows_the_database_export_before_the_zip_starts(): void
    {
        BackupModel::create(['kind' => 'database', 'status' => BackupModel::RUNNING, 'started_at' => now(), 'size' => 5 * 1024 * 1024]);

        Livewire::test(Backup::class)
            ->assertSee(__('leap::backup.busy_database'))
            ->assertSee('5.0 MB');
    }

    public function test_the_page_polls_only_while_one_is_busy(): void
    {
        Livewire::test(Backup::class)->assertDontSeeHtml('wire:poll');

        BackupModel::create(['kind' => 'database', 'status' => BackupModel::PENDING]);

        Livewire::test(Backup::class)->assertSeeHtml('wire:poll.3s')->assertSee(__('leap::backup.busy'));
    }

    /**
     * Storage folders relative to the storage of the test: the filemanager's, that of the
     * archives' disk, and the folder on it.
     *
     * @return array<string, array{string, string, string, bool}>
     */
    public static function archiveFolders(): array
    {
        return [
            'the same disk' => ['private', 'private', 'backups', true],
            'a disk above it' => ['app', 'app/private', 'backups', true],
            'the folder itself' => ['app/backups', 'app', 'backups', true],
            'another case' => ['app/Backups', 'app', 'backups', true],
            'next to it' => ['app/public', 'app/private', 'backups', false],
            'a name that starts the same' => ['app/back', 'app', 'backups', false],
            'above the filemanager' => ['app/public', 'app', 'backups', false],
        ];
    }

    /**
     * An archive is for full access only, and the filemanager lets other roles download
     * and move what is in it.
     */
    #[DataProvider('archiveFolders')]
    public function test_archives_inside_the_filemanager_are_refused(string $filemanager, string $archives, string $path, bool $refused): void
    {
        $root = sys_get_temp_dir().'/leap-backup-'.uniqid().'/';
        config([
            'filesystems.disks.files' => ['driver' => 'local', 'root' => $root.$filemanager],
            'filesystems.disks.archives' => ['driver' => 'local', 'root' => $root.$archives],
            'leap.filemanager.disk' => 'files',
            'leap.backup.disk' => 'archives',
            'leap.backup.path' => $path,
        ]);

        $reason = app(BackupArchive::class)->unavailable();
        // The disks create their folder when they are first used.
        File::deleteDirectory($root);

        $this->assertSame($refused ? __('leap::backup.unavailable_in_filemanager') : null, $reason);
    }

    public function test_the_default_folder_is_outside_the_filemanager(): void
    {
        $this->create()->assertNotDispatched('toast-error');

        $this->assertSame(1, BackupModel::count());
    }

    public function test_archives_on_the_disk_of_the_filemanager_are_refused(): void
    {
        config(['leap.backup.disk' => 'public']);

        $this->create()->assertDispatched('toast-error', __('leap::backup.unavailable_in_filemanager'));

        $this->assertSame(0, BackupModel::count());
        Queue::assertNothingPushed();
    }
}
