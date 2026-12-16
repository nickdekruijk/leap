<?php

namespace NickDeKruijk\Leap;

use Illuminate\Support\Facades\Auth;
use Livewire\Component;
use NickDeKruijk\Leap\Traits\CanLog;
use NickDeKruijk\Leap\Traits\NavigationItem;

/**
 * @property string $icon The navigation icon. Each module declares it itself, some with a
 *                        native type, so it can not be declared here without breaking them.
 */
class Module extends Component
{
    use CanLog;
    use NavigationItem;

    /**
     * The available permissions for this module and their default values.
     * A role with permissions to this module will overrule these.
     *
     * @var array
     */
    protected $default_permissions = [
        'create' => false,
        'read' => false,
        'update' => false,
        'delete' => false,
    ];

    /**
     * Only for roles with full access (all modules, all permissions). Such a module is
     * left out of the permission list of Roles, and a permission a role has for it
     * anyway does not count: only full access opens it.
     *
     * @var bool
     */
    protected $full_access_only = false;

    /**
     * Whether only roles with full access may use this module.
     */
    public function requiresFullAccess(): bool
    {
        return (bool) $this->full_access_only;
    }

    /**
     * Return the default_permissions for this module.
     */
    public function getDefaultPermissions(): array
    {
        return $this->default_permissions;
    }

    public function __construct($options = [])
    {
        Auth::shouldUse(config('leap.guard'));
        // Overide default options
        foreach ($options as $option => $value) {
            $this->$option = $value;
        }
    }

    public function boot()
    {
        // Add this module to the context so we can use it during the request
        Leap::context()->setModule($this::class);

        // If mandatory 2FA enrollment is pending, only the profile module (where enrollment happens) is reachable
        if (Leap::mustEnrollTwoFactor() && $this->getSlug() !== 'profile') {
            $this->redirect(route('leap.module.profile'));

            return;
        }

        // If the user has no read permission to this module raise a 404 error because we want to hide the fact that this module exists
        Leap::validatePermission('read', 404);
    }
}
