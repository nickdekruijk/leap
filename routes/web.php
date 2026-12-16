<?php

use NickDeKruijk\Leap\Controllers\AssetController;
use NickDeKruijk\Leap\Controllers\LogoutController;
use NickDeKruijk\Leap\Controllers\ModuleController;
use NickDeKruijk\Leap\Controllers\PreviewController;
use NickDeKruijk\Leap\Livewire\Auth2FA as LivewireAuth2FA;
use NickDeKruijk\Leap\Livewire\Backup;
use NickDeKruijk\Leap\Livewire\FileManager;
use NickDeKruijk\Leap\Livewire\ForgotPassword;
use NickDeKruijk\Leap\Livewire\Login;
use NickDeKruijk\Leap\Livewire\ResetPassword;
use NickDeKruijk\Leap\Middleware\Auth2FA;
use NickDeKruijk\Leap\Middleware\LeapAuth;
use NickDeKruijk\Leap\Middleware\RequireRole;
use NickDeKruijk\Leap\Middleware\RequireTwoFactorEnrollment;
use NickDeKruijk\Leap\Middleware\RestrictIp;

Route::middleware(['web', RestrictIp::class])->prefix(config('leap.route_prefix'))->group(function () {
    // Assets, this way we don't need to publish them to public
    Route::get('leap.css', [AssetController::class, 'css'])->name('leap.css');
    if (config('leap.auth_passkeys.enabled')) {
        Route::get('leap.js', [AssetController::class, 'js'])->name('leap.js');
    }

    // Set login and logout routes if required
    if (config('leap.auth_routes')) {
        Route::get('login', Login::class)->name('leap.login');
        Route::get('login/verify', LivewireAuth2FA::class)->name('leap.auth_2fa')->middleware([LeapAuth::class]);
        Route::post('logout', LogoutController::class)->name('leap.logout');

        // Forgot/reset password routes
        if (config('leap.password_reset')) {
            Route::get('forgot-password', ForgotPassword::class)->name('leap.password.request');
            Route::get('reset-password/{token}', ResetPassword::class)->name('leap.password.reset');
        }
    }

    // All other routes require authentication and the Leap middleware
    Route::middleware([LeapAuth::class, RequireRole::class, Auth2FA::class, RequireTwoFactorEnrollment::class])->group(function () {
        // Home route to redirect to after login
        Route::get('/', [ModuleController::class, 'home'])->name('leap.home');

        // Preview a record on the frontend. Registered before the modules so no module
        // slug can shadow it, and inside this group so it answers to exactly the same
        // authentication as the panel it is opened from.
        Route::get('preview/{module}/{id}/{locale?}', PreviewController::class)
            ->whereNumber('id')
            ->where('module', '[A-Za-z0-9_-]+')
            ->where('locale', '[A-Za-z_-]+')
            ->name('leap.preview');

        // Register all modules routes
        foreach (ModuleController::getAllModules() as $module) {
            if ($module->getSlug()) {
                Route::get($module->getSlug(), $module::class)->name('leap.module.'.$module->getSlug());
                if ($module::class === FileManager::class) {
                    // Filemanager download/preview route
                    Route::get($module->getSlug().'/download/{name}', [FileManager::class, 'download'])->name('leap.module.'.$module->getSlug().'.download')->where('name', '(.*)');
                }
                if ($module::class === Backup::class) {
                    Route::get($module->getSlug().'/download/{backup}', [Backup::class, 'download'])->name('leap.module.'.$module->getSlug().'.download')->whereNumber('backup');
                }
            }
        }
    });
});
