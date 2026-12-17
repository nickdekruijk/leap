# Permissions and authentication

## Roles and permissions

Leap authorises every module/resource through **roles** assigned to users, so your
authenticatable model **requires** the `HasRoles` trait — without it the panel throws a
`Call to undefined method` error when checking permissions:

```php
use NickDeKruijk\Leap\Traits\HasRoles;

class User extends Authenticatable
{
    use HasRoles;
}
```

The `leap_roles` and `leap_role_user` tables are added by the package migrations (when
`leap.migrations` is enabled). Roles are managed from the **Roles** module in the
panel. Each role grants per-module `read` / `create` / `update` / `delete`, or
`all_permissions` / `all_modules` wildcards. A user with several roles gets the union: an
ability is granted when any accepted role grants it. A user without `read` on a module
does not see it and receives a 404 (so the module's existence stays hidden).

A role opens only what it names. A module without a section in the role stays closed,
unless the role has full access (`all_permissions` on `all_modules`) or grants single
abilities on `all_modules`, which a role made in code can do. The
`$default_permissions` of a module are the switches it offers and where they start when
the module is added to a role, not a grant.

A module can be for every role (`protected $for_every_role = true;`): it is always open
with its default permissions, whatever a role says, and it is not in the permission list
of Roles. The dashboard, the profile and logging out are such modules.

Previews and thumbnails of media and file fields are served to every role, also one
without rights on the filemanager, through the filemanager's download route. Choosing a
file in a media or file field and browsing for an image in the editor open the
filemanager itself, so they need `read` on it, and uploading needs `create` as well;
without `read` the buttons for it are not shown.

When the filemanager disk is not public (its `visibility` in `config/filesystems.php` is
not `public`), a role without `read` on the filemanager only gets files that are
registered as media. The link behind a plain file field answers with a 404 for such a
role. The folder of the [backup module](backup.md) is never served by this route.

A module can be for full access only (`protected $full_access_only = true;`). Only a
role with `all_permissions` on `all_modules` opens it, it is not in the permission list
of Roles, and a permission a role holds for it anyway does not count. Users, Roles and
the [backup module](backup.md) are such modules: a role that could edit users or roles
could give itself any right. For the same reason a resource of your own whose model is
the user model or Leap's `Role` is one too, whatever it extends. Override
`requiresFullAccess()` on it to open it to other roles on purpose.

The resolved permission map and role name for the current request are available via
`Leap::context()->permissionsFor($module)` and `Leap::context()->roleName()`.

## Two factor authentication

Per-user TOTP with recovery codes, powered by
[Laravel Fortify](https://laravel.com/docs/fortify). Enabled by default
(`leap.auth_2fa.enabled`), so the model **requires** `TwoFactorAuthenticatable`:

```php
use Laravel\Fortify\TwoFactorAuthenticatable;

class User extends Authenticatable
{
    use TwoFactorAuthenticatable;
}
```

The `two_factor_secret`, `two_factor_recovery_codes` and `two_factor_confirmed_at`
columns are added by the package migrations. Users enable, confirm and disable 2FA from
the **Profile** screen. Mandatory enrollment can be toggled in config; when pending,
only the Profile screen is reachable.

## Passkeys

Passwordless login with passkeys (WebAuthn), powered by
[Laravel's passkeys package](https://github.com/laravel/passkeys-server). Enabled by
default (`leap.auth_passkeys.enabled`), so the model **requires** the
`PasskeyAuthenticatable` trait and the `PasskeyUser` contract:

```php
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\PasskeyAuthenticatable;

class User extends Authenticatable implements PasskeyUser
{
    use PasskeyAuthenticatable;
}
```

Use the `Laravel\Passkeys` namespace directly, **not** the `Laravel\Fortify` wrapper of
the same trait/contract: Leap talks to `laravel/passkeys` itself, and Fortify's own
passkeys feature stays off.

The `passkeys` table is added by the package migrations. Users register passkeys from
the **Profile** screen and then sign in with just their device biometrics/PIN — no
password or 2FA challenge involved. A registered passkey satisfies the 2FA requirement.

Adding or removing a passkey first asks for the current password (Laravel's
`password.confirm` middleware, satisfied by the confirm step on the Profile screen for
`auth.password_timeout`, three hours by default). The passkey routes are throttled
(`passkeys.throttle`, `throttle:6,1` unless Fortify configures a limiter).

## Changing the password

A user changes their password on the **Profile** screen, with the current one. An
account that has no password, because the host signs it in another way, sets its first
one there without it.

## Password reset

The forgot/reset password flow is off by default; switch it on with
`leap.password_reset`. It uses Laravel's password broker, so a `password_reset_tokens`
table (part of the default Laravel schema) and a configured mailer are required. Only
switch it on when mail really goes out, otherwise the reset links never arrive.

The mail is Laravel's own reset mail, with its text and translations, sent as
`NickDeKruijk\Leap\Notifications\ResetPassword`, which links to the reset page of the
panel (`leap.password.reset`). It keeps its own `createUrlUsing()` and `toMailUsing()`
callbacks, so a site with a password reset of its own on the frontend can customise
Laravel's `ResetPassword` without changing the mail of the panel, and the other way
round.

## Address allowlist

`leap.allowed_ips` limits who can reach the panel at all. Set `LEAP_ALLOWED_IPS` to a
comma separated list of IPs and CIDR ranges (`203.0.113.4,198.51.100.0/24`); any other
address gets a 404 on every panel route, the login screen and the panel's Livewire
updates included, so the panel does not reveal itself. The passkey routes
(`/passkeys/...` and `/user/passkeys`) live at the site root but are the panel's login,
so they answer the same 404. On those routes the address is checked before anything
else, the session and the login check included: an address outside the list gets no
redirect to the login screen and no session cookie. Livewire's update endpoint is
shared with the site, so it keeps its own session and CSRF check; within it, the
address is still checked before the login. Leave it empty for no
restriction. Behind a proxy or load balancer configure Laravel's trusted proxies first,
otherwise the address checked is the proxy's.
