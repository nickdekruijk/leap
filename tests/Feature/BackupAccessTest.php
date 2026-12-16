<?php

namespace NickDeKruijk\Leap\Tests\Feature;

use Illuminate\Support\Facades\DB;
use NickDeKruijk\Leap\Leap;
use NickDeKruijk\Leap\Livewire\Backup;
use NickDeKruijk\Leap\Models\Role;
use NickDeKruijk\Leap\Tests\BackupTestCase;
use NickDeKruijk\Leap\Tests\Fixtures\User;

class BackupAccessTest extends BackupTestCase
{
    /**
     * A role that was given every permission on the backup module itself, but not
     * full access. That is not enough.
     */
    private function editor(): User
    {
        $role = Role::create([
            'name' => 'editor',
            'permissions' => [
                ['_name' => Backup::class, 'create' => true, 'read' => true, 'update' => true, 'delete' => true],
            ],
        ]);
        $user = User::create(['name' => 'Editor', 'email' => 'editor@example.com', 'password' => 'x']);
        $user->roles()->attach($role);

        return $user;
    }

    public function test_a_superuser_sees_the_module_and_downloads_an_archive(): void
    {
        $user = $this->superuser();
        $backup = $this->makeBackup('database', userId: $user->id);

        $this->actingAs($user)->get(route('leap.module.backup'))
            ->assertOk()
            ->assertSee(route('leap.module.backup'), false)
            ->assertSee(__('leap::backup.download'));

        $response = $this->actingAs($user)->get(route('leap.module.backup.download', ['backup' => $backup->id]));
        $response->assertOk();
        $response->assertDownload(basename($backup->path));

        $this->assertSame(1, DB::table('leap_logs')->where('action', 'download')->count());
    }

    public function test_another_role_gets_a_404_on_the_module_and_the_download(): void
    {
        $backup = $this->makeBackup('database');
        $editor = $this->editor();

        $this->actingAs($editor)->get(route('leap.module.backup'))->assertNotFound();
        $this->actingAs($editor)->get(route('leap.module.backup.download', ['backup' => $backup->id]))->assertNotFound();
    }

    public function test_another_role_does_not_see_it_in_the_navigation(): void
    {
        $this->actingAs($this->editor())->get(route('leap.module.profile'))
            ->assertOk()
            ->assertDontSee(route('leap.module.backup'), false);
    }

    public function test_the_module_is_not_in_the_permission_list_of_roles(): void
    {
        $names = array_map(fn ($section) => $section->name, Leap::generatePermissionsSection()->sections);

        $this->assertContains('all_modules', $names);
        $this->assertNotContains(Backup::class, $names);
    }

    public function test_a_guest_is_sent_to_the_login(): void
    {
        $backup = $this->makeBackup('database');

        $this->get(route('leap.module.backup'))->assertRedirect(route('leap.login'));
        $this->get(route('leap.module.backup.download', ['backup' => $backup->id]))->assertRedirect(route('leap.login'));
    }

    public function test_an_unknown_or_unfinished_archive_is_a_404(): void
    {
        $user = $this->superuser();
        $busy = \NickDeKruijk\Leap\Models\Backup::create(['kind' => 'database', 'status' => 'running', 'started_at' => now()]);

        $this->actingAs($user)->get(route('leap.module.backup.download', ['backup' => 999]))->assertNotFound();
        $this->actingAs($user)->get(route('leap.module.backup.download', ['backup' => $busy->id]))->assertNotFound();
    }
}
