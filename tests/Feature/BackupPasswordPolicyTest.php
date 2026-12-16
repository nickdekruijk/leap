<?php

namespace NickDeKruijk\Leap\Tests\Feature;

use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use NickDeKruijk\Leap\Classes\BackupArchive;
use NickDeKruijk\Leap\Jobs\CreateBackup;
use NickDeKruijk\Leap\Livewire\Backup;
use NickDeKruijk\Leap\Models\Backup as BackupModel;
use NickDeKruijk\Leap\Tests\BackupTestCase;
use NickDeKruijk\Leap\Tests\Fixtures\FakeBackupArchive;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Safe by default: a password is required, and a strong one.
 */
class BackupPasswordPolicyTest extends BackupTestCase
{
    private const STRONG = 'Zeil-boot-2026!';

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        FakeBackupArchive::reset();
        $this->app->bind(BackupArchive::class, FakeBackupArchive::class);
        $this->actAsSuperuser();
    }

    protected function tearDown(): void
    {
        FakeBackupArchive::reset();

        parent::tearDown();
    }

    private function create(string $password)
    {
        return Livewire::test(Backup::class)->set('kind', 'database')->set('password', $password)->call('create');
    }

    public function test_by_default_a_password_is_required(): void
    {
        $this->create('')
            ->assertDispatched('toast-error', __('leap::backup.password_missing'))
            ->assertHasErrors('password');

        $this->assertSame(0, BackupModel::count());
        Queue::assertNothingPushed();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function weakPasswords(): array
    {
        return [
            'too short' => ['Zb-2026!', 'password_too_short'],
            'no upper case' => ['zeil-boot-2026!', 'password_no_mixed_case'],
            'no lower case' => ['ZEIL-BOOT-2026!', 'password_no_mixed_case'],
            'no number' => ['Zeil-boot-zomer!', 'password_no_number'],
            'no symbol' => ['Zeilboot2026zomer', 'password_no_symbol'],
            'no letter' => ['2026-12-16-1234!', 'password_no_letter'],
        ];
    }

    #[DataProvider('weakPasswords')]
    public function test_a_weak_password_is_refused(string $password, string $message): void
    {
        $expected = __('leap::backup.'.$message, ['min' => 12]);

        // Every message on the field; the toast shows the first of them.
        $this->create($password)
            ->assertDispatched('toast-error')
            ->assertHasErrors(['password' => $expected]);

        $this->assertSame(0, BackupModel::count());
    }

    public function test_a_strong_password_makes_an_encrypted_archive(): void
    {
        $this->create(self::STRONG)->assertNotDispatched('toast-error')->assertHasNoErrors();

        $this->assertTrue(BackupModel::sole()->encrypted);
        Queue::assertPushed(CreateBackup::class);
    }

    public function test_with_a_password_optional_none_is_fine_but_a_weak_one_is_not(): void
    {
        config(['leap.backup.password.required' => false]);

        $this->create('zeilboot')->assertDispatched('toast-error');
        $this->assertSame(0, BackupModel::count());

        $this->create('')->assertNotDispatched('toast-error');
        $this->assertFalse(BackupModel::sole()->encrypted);
    }

    public function test_each_rule_can_be_switched_off(): void
    {
        config(['leap.backup.password' => [
            'required' => true, 'min' => 4, 'letters' => false, 'mixed_case' => false, 'numbers' => false, 'symbols' => false,
        ]]);

        $this->create('abcd')->assertNotDispatched('toast-error');

        $this->assertSame(1, BackupModel::count());
    }

    public function test_a_server_that_can_not_encrypt_offers_nothing_while_a_password_is_required(): void
    {
        FakeBackupArchive::$supportsPassword = false;

        $this->assertSame(__('leap::backup.unavailable_password_required'), BackupArchive::make()->unavailable());

        $this->create('')->assertDispatched('toast-error', __('leap::backup.unavailable_password_required'));
        $this->assertSame(0, BackupModel::count());

        config(['leap.backup.password.required' => false]);
        $this->assertNull(BackupArchive::make()->unavailable());
    }

    public function test_the_field_says_it_is_required_and_what_it_needs(): void
    {
        Livewire::test(Backup::class)
            ->assertSee(__('leap::backup.password_required_label'))
            ->assertDontSee(__('leap::backup.password'))
            ->assertSee('At least 12 characters, with an upper case letter, a lower case letter, a number and a symbol.')
            ->assertSee(__('leap::backup.password_warning_required'));
    }

    public function test_the_field_says_optional_when_it_is(): void
    {
        config(['leap.backup.password' => [
            'required' => false, 'min' => 10, 'letters' => true, 'mixed_case' => false, 'numbers' => true, 'symbols' => false,
        ]]);

        Livewire::test(Backup::class)
            ->assertSee(__('leap::backup.password'))
            ->assertSee('At least 10 characters, with a letter and a number.')
            ->assertSee(__('leap::backup.password_warning'));
    }

    public function test_the_requirements_read_well_in_dutch(): void
    {
        app()->setLocale('nl');

        $this->assertSame(
            'Minstens 12 tekens, met een hoofdletter, een kleine letter, een cijfer en een leesteken.',
            BackupArchive::make()->passwordRequirements(),
        );
    }
}
