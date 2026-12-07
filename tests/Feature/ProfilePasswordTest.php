<?php

namespace NickDeKruijk\Leap\Tests\Feature;

use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use NickDeKruijk\Leap\Leap;
use NickDeKruijk\Leap\Livewire\Profile;
use NickDeKruijk\Leap\Models\Role;
use NickDeKruijk\Leap\Tests\Fixtures\User;
use NickDeKruijk\Leap\Tests\TestCase;

class ProfilePasswordTest extends TestCase
{
    private const NEW_PASSWORD = 'Str0ng!Passphrase#42';

    protected function setUp(): void
    {
        parent::setUp();

        // The uncompromised rule asks haveibeenpwned.com: an empty answer is "not found".
        Http::fake();
    }

    private function actingAsUser(?string $password): User
    {
        $user = User::create([
            'name' => 'Test User',
            'email' => 'test'.uniqid().'@example.com',
            'password' => $password === null ? null : bcrypt($password),
        ]);
        $user->roles()->attach(Role::find(1));
        $this->actingAs($user);
        Leap::context()->setPermissions([
            Profile::class => ['read' => true, 'update' => true],
        ]);

        return $user;
    }

    public function test_an_account_without_a_password_sets_its_first_one_without_a_current_password(): void
    {
        // A host that signs its users in another way leaves the password empty.
        $user = $this->actingAsUser(null);

        Livewire::test(Profile::class)
            ->assertDontSee(__('leap::auth.password_current'))
            ->set('data.password_new', self::NEW_PASSWORD)
            ->set('data.password_new_confirmation', self::NEW_PASSWORD)
            ->call('submit')
            ->assertHasNoErrors()
            ->assertSee(__('leap::auth.password_current'))
            ->assertSet('data.password_new', null)
            ->assertSet('data.password_new_confirmation', null);

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->fresh()->password));
    }

    public function test_an_account_with_a_password_can_not_change_it_without_the_current_one(): void
    {
        $user = $this->actingAsUser('password');

        Livewire::test(Profile::class)
            ->assertSee(__('leap::auth.password_current'))
            ->set('data.password_new', self::NEW_PASSWORD)
            ->set('data.password_new_confirmation', self::NEW_PASSWORD)
            ->call('submit')
            ->assertHasErrors(['data.password_current' => 'required_with']);

        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    public function test_an_account_with_a_password_can_not_change_it_with_a_wrong_current_one(): void
    {
        $user = $this->actingAsUser('password');

        Livewire::test(Profile::class)
            ->set('data.password_current', 'not-the-password')
            ->set('data.password_new', self::NEW_PASSWORD)
            ->set('data.password_new_confirmation', self::NEW_PASSWORD)
            ->call('submit')
            ->assertHasErrors(['data.password_current' => 'current_password']);

        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    public function test_an_account_with_a_password_changes_it_with_the_current_one(): void
    {
        $user = $this->actingAsUser('password');

        Livewire::test(Profile::class)
            ->set('data.password_current', 'password')
            ->set('data.password_new', self::NEW_PASSWORD)
            ->set('data.password_new_confirmation', self::NEW_PASSWORD)
            ->call('submit')
            ->assertHasNoErrors()
            ->assertSet('data.password_current', null)
            ->assertSet('data.password_new', null);

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->fresh()->password));
    }
}
