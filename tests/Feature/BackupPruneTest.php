<?php

namespace NickDeKruijk\Leap\Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use NickDeKruijk\Leap\Classes\BackupArchive;
use NickDeKruijk\Leap\Models\Backup;
use NickDeKruijk\Leap\Tests\BackupTestCase;

class BackupPruneTest extends BackupTestCase
{
    public function test_after_25_hours_the_file_and_the_row_are_gone(): void
    {
        $user = $this->superuser();
        $backup = $this->makeBackup('database');
        $path = $backup->path;

        $this->travel(25)->hours();

        // Refused before the cleanup has run.
        $this->actingAs($user)->get(route('leap.module.backup.download', ['backup' => $backup->id]))->assertNotFound();

        BackupArchive::make()->prune();

        BackupArchive::disk()->assertMissing($path);
        $this->assertNull(Backup::find($backup->id));
        $this->actingAs($user)->get(route('leap.module.backup.download', ['backup' => $backup->id]))->assertNotFound();
    }

    public function test_an_archive_of_23_hours_stays(): void
    {
        $user = $this->superuser();
        $backup = $this->makeBackup('database');

        $this->travel(23)->hours();
        BackupArchive::make()->prune();

        BackupArchive::disk()->assertExists($backup->path);
        $this->assertNotNull(Backup::find($backup->id));
        $this->actingAs($user)->get(route('leap.module.backup.download', ['backup' => $backup->id]))->assertOk();
    }

    public function test_the_retention_is_configurable(): void
    {
        config(['leap.backup.retention_hours' => 2]);
        $backup = $this->makeBackup('database');

        $this->travel(3)->hours();
        BackupArchive::make()->prune();

        $this->assertNull(Backup::find($backup->id));
    }

    public function test_a_loose_file_without_a_row_is_removed_once_past_its_time(): void
    {
        $disk = BackupArchive::disk();
        $disk->put('backups/old-orphan.zip', 'zip');
        $disk->put('backups/new-orphan.zip', 'zip');
        touch($disk->path('backups/old-orphan.zip'), now()->subHours(25)->getTimestamp());
        mkdir($disk->path('backups/.work-12345'));

        BackupArchive::make()->prune();

        $disk->assertMissing('backups/old-orphan.zip');
        $disk->assertExists('backups/new-orphan.zip');
        $this->assertDirectoryDoesNotExist($disk->path('backups/.work-12345'));
    }

    public function test_a_backup_whose_worker_went_away_is_marked_failed(): void
    {
        $stale = Backup::create(['kind' => 'database', 'status' => Backup::RUNNING, 'started_at' => now()->subHours(2)]);
        $running = Backup::create(['kind' => 'database', 'status' => Backup::RUNNING, 'started_at' => now()->subMinutes(5)]);

        BackupArchive::make()->prune();

        $this->assertSame(Backup::FAILED, $stale->fresh()->status);
        $this->assertSame(__('leap::backup.interrupted'), $stale->fresh()->error);
        $this->assertSame(Backup::RUNNING, $running->fresh()->status);
    }

    public function test_the_cleanup_is_due_while_the_site_is_down_for_maintenance(): void
    {
        $event = collect($this->app->make(Schedule::class)->events())
            ->first(fn ($event) => $event->description === 'leap:backups-prune');

        $this->travelTo(now()->startOfHour());
        $this->app->maintenanceMode()->activate(['secret' => 'preview1234']);

        try {
            $this->assertTrue($this->app->isDownForMaintenance());
            $this->assertTrue($event->isDue($this->app));
        } finally {
            $this->app->maintenanceMode()->deactivate();
        }

        $this->assertFalse($this->app->isDownForMaintenance());
    }

    public function test_the_scheduler_prunes_every_hour(): void
    {
        $event = collect($this->app->make(Schedule::class)->events())
            ->first(fn ($event) => $event->description === 'leap:backups-prune');

        $this->assertNotNull($event);
        $this->assertSame('0 * * * *', $event->expression);
        $this->assertTrue($event->runsInMaintenanceMode());

        $backup = $this->makeBackup('database');
        $this->travel(25)->hours();
        $event->run($this->app);

        $this->assertNull(Backup::find($backup->id));
    }
}
