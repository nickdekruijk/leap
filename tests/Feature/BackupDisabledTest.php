<?php

namespace NickDeKruijk\Leap\Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Queue\Events\JobPopping;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use NickDeKruijk\Leap\Controllers\ModuleController;
use NickDeKruijk\Leap\Livewire\Backup;
use NickDeKruijk\Leap\Models\Role;
use NickDeKruijk\Leap\Tests\Fixtures\User;
use NickDeKruijk\Leap\Tests\TestCase;

/**
 * The module ships off, and a site that leaves it off must not notice it at all.
 */
class BackupDisabledTest extends TestCase
{
    public function test_there_is_no_module(): void
    {
        $this->assertFalse(ModuleController::getAllModules()->contains(fn ($module) => $module instanceof Backup));
    }

    public function test_there_is_no_route(): void
    {
        $this->assertFalse(Route::has('leap.module.backup'));
        $this->assertFalse(Route::has('leap.module.backup.download'));

        $user = User::create(['name' => 'Admin', 'email' => 'a@example.com', 'password' => 'x']);
        $user->roles()->attach(Role::find(1));
        $this->actingAs($user)->get('/'.config('leap.route_prefix').'/backup')->assertNotFound();
    }

    public function test_there_is_no_scheduled_task_and_no_worker_listener(): void
    {
        $events = collect($this->app->make(Schedule::class)->events())
            ->filter(fn ($event) => $event->description === 'leap:backups-prune');

        $this->assertCount(0, $events);
        $this->assertFalse(Event::hasListeners(Looping::class));
        $this->assertFalse(Event::hasListeners(JobPopping::class));
    }

    public function test_putting_it_in_default_modules_does_not_switch_it_on(): void
    {
        config(['leap.default_modules' => [...config('leap.default_modules'), Backup::class]]);

        $this->assertFalse(ModuleController::getAllModules()->contains(fn ($module) => $module instanceof Backup));
    }
}
