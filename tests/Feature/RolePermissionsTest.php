<?php

namespace NickDeKruijk\Leap\Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use NickDeKruijk\Leap\Leap;
use NickDeKruijk\Leap\Livewire\Dashboard;
use NickDeKruijk\Leap\Livewire\FileManager;
use NickDeKruijk\Leap\Livewire\NotFounds;
use NickDeKruijk\Leap\Livewire\Profile;
use NickDeKruijk\Leap\Livewire\Roles;
use NickDeKruijk\Leap\Livewire\User;
use NickDeKruijk\Leap\Middleware\RequireRole;
use NickDeKruijk\Leap\Models\Role;
use NickDeKruijk\Leap\Navigation\Logout;
use NickDeKruijk\Leap\Tests\Fixtures\StaticGetResource;
use NickDeKruijk\Leap\Tests\Fixtures\User as UserModel;
use NickDeKruijk\Leap\Tests\TestCase;

/**
 * A role opens what it names and nothing else. The defaults of a module are where its
 * switches start in Roles, not a grant for every role that leaves it out. The dashboard,
 * the profile and logging out are always open, users and roles only for full access.
 */
class RolePermissionsTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('leap.default_modules', [
            Dashboard::class,
            Profile::class,
            Logout::class,
            FileManager::class,
            NotFounds::class,
            User::class,
            Roles::class,
            StaticGetResource::class,
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $permissions
     */
    private function permissionsFor(array $permissions): void
    {
        $user = UserModel::create(['name' => 'Reader', 'email' => 'reader'.uniqid().'@example.com', 'password' => 'x']);
        $user->roles()->attach(Role::create(['name' => 'Reader', 'permissions' => $permissions]));
        $this->actingAs($user);

        (new RequireRole)->handle(Request::create('/admin'), fn () => new Response);
    }

    private function can(string $module, string $ability): bool
    {
        $permissions = Leap::context()->permissionsFor($module);

        return ($permissions[$ability] ?? false) === true || ($permissions['all_permissions'] ?? false) === true;
    }

    public function test_a_role_opens_only_the_modules_it_names(): void
    {
        $this->permissionsFor([
            ['_name' => StaticGetResource::class, 'read' => true],
        ]);

        $this->assertTrue($this->can(StaticGetResource::class, 'read'));
        $this->assertFalse($this->can(StaticGetResource::class, 'update'));
        $this->assertFalse($this->can(FileManager::class, 'read'));
        $this->assertFalse($this->can(NotFounds::class, 'read'));
        $this->assertFalse($this->can(NotFounds::class, 'delete'));
    }

    public function test_the_dashboard_the_profile_and_logging_out_are_for_every_role(): void
    {
        $this->permissionsFor([
            ['_name' => 'all_modules', 'all_permissions' => false],
            ['_name' => StaticGetResource::class, 'read' => true],
        ]);

        $this->assertTrue($this->can(Dashboard::class, 'read'));
        $this->assertTrue($this->can(Profile::class, 'update'));
        $this->assertTrue($this->can(Logout::class, 'read'));
    }

    public function test_a_role_can_not_close_a_module_that_is_for_every_role(): void
    {
        $this->permissionsFor([
            ['_name' => Dashboard::class, 'read' => false],
            ['_name' => Profile::class, 'read' => false, 'update' => false],
        ]);

        $this->assertTrue($this->can(Dashboard::class, 'read'));
        $this->assertTrue($this->can(Profile::class, 'update'));
    }

    public function test_only_full_access_opens_users_and_roles(): void
    {
        $this->permissionsFor([
            ['_name' => User::class, 'read' => true, 'update' => true],
            ['_name' => Roles::class, 'read' => true, 'update' => true],
        ]);

        $this->assertFalse($this->can(User::class, 'read'));
        $this->assertFalse($this->can(Roles::class, 'update'));
    }

    public function test_the_permission_list_of_roles_leaves_out_what_a_role_can_not_change(): void
    {
        $permissions = Leap::generatePermissionsSection();
        $names = array_map(fn ($section) => $section->name, $permissions->sections);

        // The field says so, or the missing modules look like a role without them.
        $this->assertSame(__('leap::auth.permissions_hint'), $permissions->hint);
        $this->assertContains(StaticGetResource::class, $names);
        foreach ([Dashboard::class, Profile::class, Logout::class, User::class, Roles::class] as $module) {
            $this->assertNotContains($module, $names);
        }
    }

    public function test_full_access_opens_every_module(): void
    {
        $this->permissionsFor([
            ['_name' => 'all_modules', 'all_permissions' => true],
        ]);

        $this->assertTrue($this->can(FileManager::class, 'delete'));
        $this->assertTrue($this->can(StaticGetResource::class, 'update'));
        $this->assertTrue($this->can(Roles::class, 'update'));
    }
}
