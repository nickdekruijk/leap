<?php

namespace NickDeKruijk\Leap\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use NickDeKruijk\Leap\Jobs\CreateBackup;
use NickDeKruijk\Leap\Livewire\Backup;
use NickDeKruijk\Leap\Models\Backup as BackupModel;
use NickDeKruijk\Leap\Tests\BackupTestCase;
use ZipArchive;

class BackupPasswordTest extends BackupTestCase
{
    private const PASSWORD = 'Zeil-boot-2026!';

    public function test_every_entry_is_encrypted_with_aes_256(): void
    {
        $this->seedFiles();

        $zip = $this->openZip($this->makeBackup('both', self::PASSWORD));

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $this->assertSame(ZipArchive::EM_AES_256, $zip->statIndex($i)['encryption_method'], $zip->getNameIndex($i));
        }
    }

    public function test_it_does_not_open_without_the_password_and_does_with_it(): void
    {
        $this->seedFiles();
        $backup = $this->makeBackup('files', self::PASSWORD);

        $zip = $this->openZip($backup);
        $this->assertFalse($zip->getFromName('files/photos/boat.jpg'));
        $zip->close();

        $zip = $this->openZip($backup);
        $zip->setPassword('wrong');
        $this->assertFalse($zip->getFromName('files/photos/boat.jpg'));
        $zip->close();

        $zip = $this->openZip($backup);
        $zip->setPassword(self::PASSWORD);
        $this->assertSame(str_repeat('jpeg', 1000), $zip->getFromName('files/photos/boat.jpg'));
    }

    public function test_without_a_password_nothing_is_encrypted(): void
    {
        $zip = $this->openZip($this->makeBackup('database'));

        $this->assertSame(ZipArchive::EM_NONE, $zip->statName('README.txt')['encryption_method']);
    }

    public function test_the_password_is_not_in_the_job_the_database_or_the_log(): void
    {
        Queue::fake();
        $this->actAsSuperuser();

        Livewire::test(Backup::class)
            ->set('kind', 'database')
            ->set('password', self::PASSWORD)
            ->call('create')
            ->assertSet('password', '');

        $backup = BackupModel::sole();
        $this->assertTrue($backup->encrypted);

        Queue::assertPushed(CreateBackup::class, function (CreateBackup $job) use ($backup): bool {
            $this->assertStringNotContainsString(self::PASSWORD, serialize($job));

            return $job->backupId === $backup->id;
        });

        $this->assertStringNotContainsString(self::PASSWORD, json_encode(DB::table('leap_backups')->get()));
        $this->assertStringNotContainsString(self::PASSWORD, json_encode(DB::table('leap_logs')->get()));
        $this->assertSame(1, DB::table('leap_logs')->where('action', 'create')->count());

        // Waiting in the cache, encrypted.
        $cached = Cache::get(CreateBackup::passwordKey($backup->id));
        $this->assertIsString($cached);
        $this->assertStringNotContainsString(self::PASSWORD, $cached);

        // The job takes it out and uses it.
        (new CreateBackup($backup->id))->handle();

        $this->assertNull(Cache::get(CreateBackup::passwordKey($backup->id)));
        $backup->refresh();
        $this->assertSame(BackupModel::DONE, $backup->status);

        $zip = $this->openZip($backup);
        $this->assertFalse($zip->getFromName('README.txt'));
        $zip->setPassword(self::PASSWORD);
        $this->assertStringContainsString('AES-256', $zip->getFromName('README.txt'));
    }

    public function test_the_password_is_not_in_the_jobs_table_of_a_database_queue(): void
    {
        Schema::create('jobs', function (Blueprint $table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        $this->actAsSuperuser();

        Livewire::test(Backup::class)
            ->set('kind', 'database')
            ->set('password', self::PASSWORD)
            ->call('create');

        $this->assertSame(1, DB::table('jobs')->count());
        $this->assertStringNotContainsString(self::PASSWORD, DB::table('jobs')->value('payload'));
    }

    public function test_a_password_that_expired_before_the_job_started_fails_the_backup(): void
    {
        $backup = BackupModel::create(['kind' => 'database', 'status' => BackupModel::PENDING, 'encrypted' => true]);

        (new CreateBackup($backup->id))->handle();

        $backup->refresh();
        $this->assertSame(BackupModel::FAILED, $backup->status);
        $this->assertSame(__('leap::backup.password_lost'), $backup->error);
        $this->assertNull($backup->path);
    }
}
