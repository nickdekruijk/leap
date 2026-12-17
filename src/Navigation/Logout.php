<?php

namespace NickDeKruijk\Leap\Navigation;

use NickDeKruijk\Leap\Module;

class Logout extends Module
{
    public $icon = 'fas-sign-out-alt';

    public $priority = 1999;

    public $slug = false;

    protected $default_permissions = [
        'read' => true,
    ];

    /**
     * Every user has it, whatever their role.
     *
     * @var bool
     */
    protected $for_every_role = true;

    public function getTitle(): string
    {
        return __('leap::auth.logout');
    }

    public function getOutput(): string
    {
        return '<li class="leap-nav-item"><form method="post" action="'.route('leap.logout').'"><input type="hidden" name="_token" value="'.csrf_token().'" /><button>'.svg($this->getIcon(), 'leap-svg-icon')->toHtml().__('leap::auth.logout').'</button></form></li>';
    }
}
