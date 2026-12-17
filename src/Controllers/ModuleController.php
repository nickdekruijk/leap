<?php

namespace NickDeKruijk\Leap\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Collection;
use NickDeKruijk\Leap\Leap;
use NickDeKruijk\Leap\Livewire\Backup;
use NickDeKruijk\Leap\Module;
use NickDeKruijk\Leap\Navigation\Logout;

class ModuleController extends Controller
{
    /**
     * Return all available leap modules
     */
    public static function getAllModules(): Collection
    {
        // Keyed by slug: the slug is what identifies a module in its route name
        // (leap.module.{slug}), so two modules sharing one cannot both exist. The
        // app/Leap scan runs last on purpose — a project's own module then replaces
        // one a package self-registered, which is what putting the file there means.
        // Slugless navigation items (Logout, $slug = false) get a key of their own;
        // they register no route and several of them are perfectly valid.
        $modules = [];
        $slugless = 0;

        // Get default modules from config
        foreach (config('leap.default_modules') as $module) {
            $module = is_string($module) ? new $module : $module;
            $modules[$module->getSlug() ?: '#'.$slugless++] = $module;
        }

        // The backup module follows its own switch rather than default_modules: a
        // published config replaces that list whole, so a module added to it later
        // would never reach a site that has one. Switched off it is gone, also when a
        // project put it in default_modules itself.
        $modules = array_filter($modules, fn ($module): bool => ! $module instanceof Backup);
        if (config('leap.backup.enabled')) {
            $backup = new Backup;
            $modules[$backup->getSlug()] = $backup;
        }

        // Find all modules in app/Leap directory
        foreach (glob(app_path(config('leap.app_modules')).'/*.php') as $counter => $file) {
            $module = 'App\\'.config('leap.app_modules').'\\'.basename($file, '.php');
            $module = new $module;
            $module->priority = $module->priority ?? $counter + 1;
            $modules[$module->getSlug() ?: '#'.$slugless++] = $module;
        }

        $modules = array_values($modules);

        // Sort the models by priority
        usort($modules, function ($a, $b): int {
            return ($a->getPriority() > $b->getPriority()) ? 1 : -1;
        });

        // Return the modules
        return collect($modules);
    }

    /**
     * Return the module with the given slug, or null if there is none.
     *
     * Says nothing about whether the current user may open it: that is the
     * caller's permission check, exactly as it is for a module's own route.
     */
    public static function getModule(string $slug): ?Module
    {
        return static::getAllModules()->first(fn ($module): bool => $module->getSlug() === $slug);
    }

    /**
     * Return all modules the current user has access to
     */
    public static function getModules(): Collection
    {
        $modules = static::getAllModules();

        foreach ($modules as $n => $module) {
            $permissions = Leap::context()->permissionsFor($module::class);
            if (empty($permissions['read']) && empty($permissions['all_permissions'])) {
                unset($modules[$n]);

                continue;
            }

            // While mandatory 2FA enrollment is pending, only show the profile (to enroll) and logout
            if (Leap::mustEnrollTwoFactor() && $module->getSlug() !== 'profile' && ! $module instanceof Logout) {
                unset($modules[$n]);
            }
        }

        return $modules;
    }

    /**
     * Redirect to the first module the user has access to
     */
    public static function home(): RedirectResponse
    {
        // A module without a slug, such as logging out, has no page to go to.
        $module = static::getModules()->where('priority', '>=', -100)->first(fn ($module): bool => (bool) $module->getSlug());

        abort_if($module === null, 403, 'No module found for this user');

        return redirect()->route('leap.module.'.$module->getSlug());
    }
}
