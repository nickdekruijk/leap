<?php

namespace NickDeKruijk\Leap\Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use NickDeKruijk\Leap\Controllers\ModuleController;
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
use NickDeKruijk\Leap\Tests\Fixtures\OpenUserResource;
use NickDeKruijk\Leap\Tests\Fixtures\OwnUserResource;
use NickDeKruijk\Leap\Tests\Fixtures\StaticGetResource;
use NickDeKruijk\Leap\Tests\Fixtures\TeamResource;
use NickDeKruijk\Leap\Tests\Fixtures\User as UserModel;
use NickDeKruijk\Leap\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;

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

    /**
     * @param  int|string|bool  $stored
     */
    #[DataProvider('fullAccessValues')]
    public function test_full_access_counts_however_the_role_stores_it(mixed $stored): void
    {
        $this->permissionsFor([
            ['_name' => 'all_modules', 'all_permissions' => $stored],
        ]);

        $this->assertTrue($this->can(FileManager::class, 'read'));
        $this->assertTrue($this->can(Roles::class, 'update'));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function fullAccessValues(): array
    {
        return ['true' => [true], 'one' => [1], 'string one' => ['1']];
    }

    /**
     * The previews and thumbnails of media and file fields use this route, so a role
     * without rights on the filemanager still sees them, but can not browse.
     */
    public function test_a_role_without_the_filemanager_gets_its_previews_but_not_the_filemanager(): void
    {
        Storage::fake('public')->put('photo.jpg', 'image');
        $user = UserModel::create(['name' => 'Reader', 'email' => 'reader@example.com', 'password' => 'x']);
        $user->roles()->attach(Role::create(['name' => 'Reader', 'permissions' => [
            ['_name' => StaticGetResource::class, 'read' => true],
        ]]));

        $this->get(FileManager::downloadRoute('filemanager', 'photo.jpg'))->assertRedirect(route('leap.login'));
        $this->actingAs($user)->get(FileManager::downloadRoute('filemanager', 'photo.jpg'))->assertOk();
        $this->actingAs($user)->get(FileManager::downloadRoute('filemanager', 'missing.jpg'))->assertNotFound();
        $this->actingAs($user)->get(route('leap.module.filemanager'))->assertNotFound();
    }

    public function test_rights_on_all_modules_count_for_every_module_without_its_own_section(): void
    {
        $this->permissionsFor([
            ['_name' => 'all_modules', 'read' => true],
            ['_name' => NotFounds::class, 'read' => false],
        ]);

        $this->assertTrue($this->can(FileManager::class, 'read'));
        $this->assertTrue($this->can(StaticGetResource::class, 'read'));
        $this->assertFalse($this->can(StaticGetResource::class, 'update'));
        $this->assertFalse($this->can(NotFounds::class, 'read'));
        $this->assertFalse($this->can(Roles::class, 'read'));
    }

    /**
     * Whoever edits the users can give themselves any role, whichever class the module is.
     *
     * @param  class-string  $module
     */
    #[DataProvider('ownUserModules')]
    public function test_a_users_module_of_the_project_is_for_full_access_only_too(string $module): void
    {
        config()->set('leap.default_modules', [Dashboard::class, $module]);
        $names = array_map(fn ($section) => $section->name, Leap::generatePermissionsSection()->sections);
        $this->permissionsFor([['_name' => $module, 'read' => true, 'update' => true]]);

        $this->assertNotContains($module, $names);
        $this->assertFalse($this->can($module, 'read'));
    }

    /**
     * @return array<string, array{class-string}>
     */
    public static function ownUserModules(): array
    {
        return ['model in $model' => [OwnUserResource::class], 'model in getModel()' => [TeamResource::class]];
    }

    public function test_a_project_can_open_its_own_users_module_on_purpose(): void
    {
        config()->set('leap.default_modules', [Dashboard::class, OpenUserResource::class]);
        $names = array_map(fn ($section) => $section->name, Leap::generatePermissionsSection()->sections);
        $this->permissionsFor([['_name' => OpenUserResource::class, 'read' => true]]);

        $this->assertContains(OpenUserResource::class, $names);
        $this->assertTrue($this->can(OpenUserResource::class, 'read'));
    }

    /**
     * Logging out has no page, so a site without the dashboard and the profile has
     * nowhere to send a role that opens nothing.
     */
    public function test_a_role_without_any_module_to_go_to_gets_a_403_after_login(): void
    {
        config()->set('leap.default_modules', [Logout::class, FileManager::class]);
        $this->permissionsFor([]);

        try {
            ModuleController::home();
            $this->fail('Expected a 403');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    /**
     * Roles keeps the order of a section and whether it is folded up in the section itself.
     */
    public function test_what_roles_keeps_about_a_section_is_no_permission(): void
    {
        $this->permissionsFor([
            ['_name' => StaticGetResource::class, '_sort' => 1, '_closed' => true, 'read' => true],
            ['_name' => 'all_modules', '_closed' => true, 'all_permissions' => false],
        ]);

        $this->assertSame(['read' => true], Leap::context()->permissionsFor(StaticGetResource::class));
        $this->assertSame(['all_permissions' => false], Leap::context()->permissionsFor(NotFounds::class));
    }
}
