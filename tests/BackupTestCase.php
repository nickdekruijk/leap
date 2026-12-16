<?php

namespace NickDeKruijk\Leap\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use NickDeKruijk\Leap\Classes\BackupArchive;
use NickDeKruijk\Leap\Classes\BackupQueue;
use NickDeKruijk\Leap\Leap;
use NickDeKruijk\Leap\Livewire\Backup;
use NickDeKruijk\Leap\Models\Backup as BackupModel;
use NickDeKruijk\Leap\Models\Role;
use NickDeKruijk\Leap\Tests\Fixtures\User;
use ZipArchive;

/**
 * Shared setup for the backup module tests: the module switched on (it ships off),
 * a queue that is not sync, both disks faked and a few tables with rows in them.
 */
abstract class BackupTestCase extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        // Before boot: the route, the listener and the schedule depend on it.
        $app['config']->set('leap.backup.enabled', true);
        $app['config']->set('queue.default', 'database');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('app.name', 'Test Site');
    }

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');
        BackupQueue::resetHeartbeat();

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->text('payload');
        });
        Schema::create('cache', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->text('value');
        });
    }

    protected function superuser(): User
    {
        $user = User::create(['name' => 'Admin', 'email' => 'admin'.uniqid().'@example.com', 'password' => 'x']);
        $user->roles()->attach(Role::find(1));

        return $user;
    }

    /**
     * Act as a superuser inside a Livewire::test, where the route middleware that
     * would fill in the permissions does not run.
     */
    protected function actAsSuperuser(): User
    {
        $user = $this->superuser();
        $this->actingAs($user);
        Leap::context()->setModule(Backup::class)->setPermissions([
            Backup::class => ['all_permissions' => true],
        ]);

        return $user;
    }

    /**
     * Some files on the public disk, hidden ones included, and the resized images
     * folder of leap.images living inside it.
     */
    protected function seedFiles(): void
    {
        $disk = Storage::disk('public');
        $disk->put('photos/boat.jpg', str_repeat('jpeg', 1000));
        $disk->put('docs/terms.pdf', str_repeat('pdf ', 1000));
        $disk->put('.env', 'APP_KEY=base64:secret');
        $disk->put('photos/.env', 'APP_KEY=base64:secret');
        $disk->put('.git/config', 'secret');
        $disk->put('img/w800/boat.jpg', 'resized');

        config([
            'leap.images.disk' => 'leap-images-test',
            'filesystems.disks.leap-images-test' => ['driver' => 'local', 'root' => $disk->path('img')],
        ]);
    }

    protected function seedDatabase(): void
    {
        $this->app['db']->table('sessions')->insert(['id' => 'abc', 'payload' => 'session data']);
        $this->app['db']->table('cache')->insert(['key' => 'k', 'value' => 'cached']);
    }

    /**
     * A finished archive, made the way the job makes it.
     */
    protected function makeBackup(string $kind = 'both', ?string $password = null, ?int $userId = null): BackupModel
    {
        $backup = BackupModel::create([
            'kind' => $kind,
            'status' => BackupModel::RUNNING,
            'encrypted' => $password !== null,
            'user_id' => $userId,
            'started_at' => now(),
        ]);

        BackupArchive::make()->build($backup, $password);
        $backup->update(['status' => BackupModel::DONE, 'finished_at' => now()]);

        return $backup->fresh();
    }

    protected function openZip(BackupModel $backup): ZipArchive
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open(BackupArchive::disk()->path($backup->path)));

        return $zip;
    }

    /**
     * @return array<int, string>
     */
    protected function entries(ZipArchive $zip): array
    {
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        sort($names);

        return $names;
    }
}
