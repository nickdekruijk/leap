<?php

namespace NickDeKruijk\Leap\Livewire;

use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use DanHarrin\LivewireRateLimiting\WithRateLimiting;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Livewire\Attributes\Computed;
use NickDeKruijk\Leap\Actions\SendTwoFactorEmailCode;
use NickDeKruijk\Leap\Actions\VerifyTwoFactorEmailCode;
use NickDeKruijk\Leap\Leap;
use NickDeKruijk\Leap\Module;
use NickDeKruijk\Leap\Traits\ToastsValidationErrors;

/**
 * @property-read bool $hasPassword The #[Computed] hasPassword()
 * @property-read bool $twoFactorEmailEnabled The #[Computed] twoFactorEmailEnabled()
 */
class Profile extends Module
{
    use ToastsValidationErrors;
    use WithRateLimiting;

    public $component = 'leap.profile';

    public $icon = 'fas-user-circle';

    public $slug = 'profile';

    public $priority = 1000;

    public $data;

    public $user;

    public $confirmCode;

    public $showRecoveryCodes = false;

    public $confirmationPassword = '';

    protected $default_permissions = [
        'read' => true,
        'update' => true,
    ];

    /**
     * Every user has it, whatever their role.
     *
     * @var bool
     */
    protected $for_every_role = true;

    public function mount()
    {
        $this->log('read');
        $this->user = Auth::user();
        $this->title = (string) $this->user->{$this->nameColumn()};
        $this->data['name'] = $this->user->{$this->nameColumn()};
        $this->data['email'] = $this->user->email;
    }

    /**
     * Two factor authentication is fully enabled once confirmed.
     */
    #[Computed]
    public function twoFactorEnabled(): bool
    {
        return $this->user->two_factor_secret && $this->user->two_factor_confirmed_at;
    }

    /**
     * The user has generated a secret but not yet confirmed a code.
     */
    #[Computed]
    public function twoFactorEnrolling(): bool
    {
        return $this->user->two_factor_secret && ! $this->user->two_factor_confirmed_at;
    }

    #[Computed]
    public function qrCodeSvg(): string
    {
        return $this->user->twoFactorQrCodeSvg();
    }

    #[Computed]
    public function recoveryCodes(): array
    {
        return $this->user->recoveryCodes();
    }

    /**
     * Passkeys registered for the current user, newest first. Registration
     * and deletion happen via plain JS/fetch against the laravel/passkeys
     * endpoints (see resources/js/passkeys.js), so this list is only ever
     * read here, never mutated from PHP.
     */
    #[Computed]
    public function passkeys()
    {
        return $this->user->passkeys()->orderByDesc('created_at')->get();
    }

    /**
     * Email two factor authentication is fully enabled once confirmed.
     */
    #[Computed]
    public function twoFactorEmailEnabled(): bool
    {
        return (bool) $this->user->two_factor_email_confirmed_at;
    }

    /**
     * A code has been emailed but not yet confirmed.
     */
    #[Computed]
    public function twoFactorEmailEnrolling(): bool
    {
        return ! $this->twoFactorEmailEnabled && Cache::has(SendTwoFactorEmailCode::cacheKey($this->user));
    }

    public function enableTwoFactor(EnableTwoFactorAuthentication $enable)
    {
        Leap::validatePermission('update');

        // Only one two factor method can be active at a time
        $this->resetTwoFactorEmail();

        $enable($this->user);

        $this->log('two-factor-enable');
    }

    public function confirmTwoFactor(ConfirmTwoFactorAuthentication $confirm)
    {
        Leap::validatePermission('update');

        try {
            $confirm($this->user, $this->confirmCode);
        } catch (ValidationException $e) {
            $this->addError('confirmCode', __('leap::auth.two_factor_invalid'));

            return;
        }

        // Successfully confirming already proves possession of the second
        // factor, so don't immediately bounce the user to the login
        // challenge for the rest of this session.
        session(['leap.auth_2fa.validated' => true]);

        $this->confirmCode = null;
        $this->showRecoveryCodes = true;
        $this->log('two-factor-confirm');
        $this->dispatch('toast', __('leap::auth.two_factor_enabled'))->to(Toasts::class);
    }

    public function regenerateRecoveryCodes(GenerateNewRecoveryCodes $generate)
    {
        Leap::validatePermission('update');

        $generate($this->user);

        $this->showRecoveryCodes = true;
        $this->log('two-factor-recovery-codes');
        $this->dispatch('toast', __('leap::auth.two_factor_recovery_regenerated'))->to(Toasts::class);
    }

    public function disableTwoFactor(DisableTwoFactorAuthentication $disable)
    {
        Leap::validatePermission('update');

        $disable($this->user);

        $this->confirmCode = null;
        $this->showRecoveryCodes = false;
        $this->log('two-factor-disable');
        $this->dispatch('toast', __('leap::auth.two_factor_disabled'))->to(Toasts::class);
    }

    public function enableTwoFactorEmail(SendTwoFactorEmailCode $send)
    {
        Leap::validatePermission('update');
        abort_unless(config('leap.auth_2fa.email.enabled', true), 403);

        // Only one two factor method can be active at a time
        app(DisableTwoFactorAuthentication::class)($this->user);

        $send($this->user);

        $this->log('two-factor-email-enable');
    }

    public function confirmTwoFactorEmail(VerifyTwoFactorEmailCode $verify)
    {
        Leap::validatePermission('update');

        if (! $verify($this->user, $this->confirmCode)) {
            $this->addError('confirmCode', __('leap::auth.two_factor_invalid'));

            return;
        }

        $this->user->forceFill(['two_factor_email_confirmed_at' => now()])->save();

        // Successfully confirming already proves possession of the second
        // factor, so don't immediately bounce the user to the login
        // challenge for the rest of this session.
        session(['leap.auth_2fa.validated' => true]);

        $this->confirmCode = null;
        $this->log('two-factor-email-confirm');
        $this->dispatch('toast', __('leap::auth.two_factor_enabled'))->to(Toasts::class);
    }

    public function resendTwoFactorEmail(SendTwoFactorEmailCode $send)
    {
        Leap::validatePermission('update');

        try {
            $this->rateLimit(1, (int) config('leap.auth_2fa.email.resend_throttle', 60));
        } catch (TooManyRequestsException $exception) {
            $this->addError('confirmCode', trans('auth.throttle', ['seconds' => $exception->secondsUntilAvailable]));

            return;
        }

        $send($this->user);

        $this->log('two-factor-email-resend');
        $this->dispatch('toast', __('leap::auth.two_factor_email_resent'))->to(Toasts::class);
    }

    public function disableTwoFactorEmail()
    {
        // Livewire methods are client-callable with arbitrary arguments, so the
        // permission check must not be skippable via a parameter; the silent
        // variant below is protected and only reachable from server-side code.
        Leap::validatePermission('update');

        $this->resetTwoFactorEmail();

        $this->confirmCode = null;
        $this->log('two-factor-email-disable');
        $this->dispatch('toast', __('leap::auth.two_factor_disabled'))->to(Toasts::class);
    }

    /**
     * Clear the e-mail second factor without logging or toasting, for internal
     * use when another enrollment supersedes it.
     */
    protected function resetTwoFactorEmail(): void
    {
        Cache::forget(SendTwoFactorEmailCode::cacheKey($this->user));

        if ($this->user->two_factor_email_confirmed_at) {
            $this->user->forceFill(['two_factor_email_confirmed_at' => null])->save();
        }
    }

    /**
     * The user column that holds the name: config('leap.name_column'), 'name'
     * unless a host says otherwise.
     */
    /**
     * Whether the account has a password. One that signs in another way, such
     * as a login of the host itself, has none, and can not be asked for it.
     */
    #[Computed]
    public function hasPassword(): bool
    {
        return filled($this->user->getAuthPassword());
    }

    /**
     * Whether the user confirmed their password recently enough for the
     * passkey management routes (Laravel's password.confirm middleware).
     */
    #[Computed]
    public function passwordConfirmed(): bool
    {
        $confirmedAt = session('auth.password_confirmed_at');

        return $confirmedAt && (time() - $confirmedAt) < config('auth.password_timeout', 10800);
    }

    /**
     * Confirm the current password before passkeys can be added or removed.
     * Sets the same session key Laravel's password.confirm middleware reads.
     */
    public function confirmPassword()
    {
        try {
            $this->rateLimit(5);
        } catch (TooManyRequestsException $exception) {
            throw ValidationException::withMessages(['confirmationPassword' => trans('auth.throttle', ['seconds' => $exception->secondsUntilAvailable])]);
        }

        $this->validate(['confirmationPassword' => 'required|current_password:'.config('leap.guard')], [], ['confirmationPassword' => __('leap::auth.password')]);

        session(['auth.password_confirmed_at' => time()]);
        $this->confirmationPassword = '';
        unset($this->passwordConfirmed);
        $this->log('password-confirmed');
    }

    public function nameColumn(): string
    {
        return config('leap.name_column') ?: 'name';
    }

    public function getTitle(): string
    {
        // Null-safe: the console lists modules as well, and has nobody logged in.
        return (string) Auth::user()?->{$this->nameColumn()};
    }

    public function rules()
    {
        // A name column that doubles as the login name must stay unique; without
        // this the database index answers, which is a 500 and a username oracle.
        $name = ['required', 'min:3'];
        if (in_array($this->nameColumn(), config('leap.credentials'))) {
            $name[] = Rule::unique($this->user->getTable(), $this->nameColumn())->ignore($this->user->getKey());
        }

        return [
            'data.name' => $name,
            'data.email' => 'required|email:rfc,spoof,strict,filter', // ,dns
            // An account without a password sets its first one without a current one.
            'data.password_current' => $this->hasPassword ? 'nullable|current_password:'.config('leap.guard').'|required_with:data.password_new' : 'nullable',
            'data.password_new' => ['nullable', 'different:data.password_current', Password::min(8)->letters()->mixedCase()->numbers()->symbols()->uncompromised()],
            'data.password_new_confirmation' => 'nullable|same:data.password_new|required_with:data.password_new',
        ];
    }

    public function validationAttributes()
    {
        $attributes = [];
        foreach ($this->rules() as $field => $rule) {
            $key = explode('.', $field, 2)[1];
            $attributes[$field] = strtolower(__('leap::auth.'.($key === 'name' ? $this->nameColumn() : $key)));
        }

        return $attributes;
    }

    public function updated($field, $value)
    {
        $this->validateOnly($field);
    }

    public function submit()
    {
        Leap::validatePermission('update');

        // Run validation
        $validator = Validator::make(['data' => $this->data], $this->rules(), [], $this->validationAttributes());
        if ($validator->fails()) {
            $this->toastValidationErrors($validator);
            // Show validation errors
            $validator->validate();
        } else {
            // Check if name is changed
            $column = $this->nameColumn();
            if ($this->data['name'] != $this->user->$column) {
                $this->user->$column = $this->data['name'];
                $this->log('update', [$column => $this->user->$column]);
                $this->dispatch('toast', ucfirst($this->validationAttributes()['data.name']).' '.__('leap::resource.updated'))->to(Toasts::class);
                // Update title and navigation to reflect name change
                $this->title = (string) $this->user->$column;
                $this->dispatch('update-navigation')->to(Navigation::class);
            }

            // Check if password is changed
            if (isset($this->data['password_new'])) {
                $this->log('update', 'new password');
                $this->user->password = bcrypt($this->data['password_new']);
                // The fields are for one change: left filled, the next save would
                // check the old password against the new one.
                unset($this->data['password_current'], $this->data['password_new'], $this->data['password_new_confirmation'], $this->hasPassword);
                $this->dispatch('toast', __('leap::auth.password').' '.__('leap::resource.updated'))->to(Toasts::class);
            }

            // Check if anything changed
            if ($this->user->isDirty()) {
                $this->user->save();
            } else {
                $this->dispatch('toast-alert', __('leap::resource.no_changes'))->to(Toasts::class);
            }
        }
    }

    public function render()
    {
        /** @disregard P1013 Undefined method intelephense error */
        return view('leap::livewire.profile')->layout('leap::layouts.app');
    }
}
