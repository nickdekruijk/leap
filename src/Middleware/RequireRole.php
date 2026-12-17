<?php

namespace NickDeKruijk\Leap\Middleware;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use NickDeKruijk\Leap\Controllers\ModuleController;
use NickDeKruijk\Leap\Leap;
use NickDeKruijk\Leap\Models\Role;
use NickDeKruijk\Leap\Module;
use Symfony\Component\HttpFoundation\Response;

class RequireRole
{
    /**
     * Handle an incoming request and determine if the user has a required role for the app and abort if not authorized.
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Find all roles for this user
        $roles = Role::whereHas('users', function (Builder $query) {
            $query->where('user_id', Auth::id())->where('accepted', true);
        })->get();

        // Set the role as context so we can use it during the request. The first
        // role names the user; every accepted role counts for permissions below.
        Leap::context()->setRoleName($roles->first()?->name);

        // If no role was found, return 403
        abort_if($roles->isEmpty(), 403, 'No role found for this user');

        // Determine permissions for each module: a permission is granted when any
        // of the user's roles grants it, so a second role can only add access.
        $modules = ModuleController::getAllModules();
        $permissions = [];
        foreach ($roles as $role) {
            $permissions_collection = collect($role->permissions);
            $allModules = $permissions_collection->where('_name', 'all_modules')->first() ?? [];
            // Read as a boolean, not compared with true: a role stored by hand or by an older
            // seeder may hold 1 or "1", and such a superuser must not lose Users and Roles.
            $fullAccess = filter_var($allModules['all_permissions'] ?? false, FILTER_VALIDATE_BOOLEAN);
            foreach ($modules as $module) {
                // Full access or nothing: a permission a role holds for this module
                // itself, or its defaults, do not open it.
                if (method_exists($module, 'requiresFullAccess') && $module->requiresFullAccess()) {
                    $permissions[$module::class]['all_permissions'] = ($permissions[$module::class]['all_permissions'] ?? false) || $fullAccess;

                    continue;
                }
                // Always open with its defaults, whatever the role says: the dashboard,
                // the profile and logging out are what every user needs.
                if ($module instanceof Module && $module->isForEveryRole()) {
                    $granted = $fullAccess ? ['all_permissions' => true, ...$module->getDefaultPermissions()] : $module->getDefaultPermissions();
                } else {
                    // Closed unless the role opens it: its own section for the module,
                    // else what it grants on all modules. A role that mentions neither
                    // does not open it.
                    $granted = $permissions_collection->where('_name', $module::class)->first()
                        ?? [...$allModules, 'all_permissions' => $fullAccess];
                }
                foreach ($granted as $ability => $allowed) {
                    // Not a permission: the module it is about (_name), and what Roles keeps
                    // about the section itself, its order (_sort) and whether it is folded
                    // up (_closed).
                    if (str_starts_with((string) $ability, '_')) {
                        continue;
                    }
                    $permissions[$module::class][$ability] = ($permissions[$module::class][$ability] ?? false) || (bool) $allowed;
                }
            }
        }

        // Set the permissions as context so we can use it during the request
        Leap::context()->setPermissions($permissions);

        return $next($request);
    }
}
