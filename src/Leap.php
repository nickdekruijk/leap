<?php

namespace NickDeKruijk\Leap;

use Collator;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use LogicException;
use NickDeKruijk\Leap\Classes\Attribute;
use NickDeKruijk\Leap\Classes\ImageUrl;
use NickDeKruijk\Leap\Classes\Section;
use NickDeKruijk\Leap\Controllers\ModuleController;
use NickDeKruijk\Leap\Livewire\FileManager;
use NickDeKruijk\Leap\Traits\CanLog;

class Leap
{
    use CanLog;

    /**
     * Return the request-scoped Leap context (active module, permissions, role).
     */
    public static function context(): LeapContext
    {
        return app(LeapContext::class);
    }

    /**
     * Whether this request renders a record for the editor's preview button.
     *
     * For the frontend to say so on the page -- a preview bar, a noindex tag. It
     * changes no query: a preview reaches its record by id, so nothing had to be
     * unscoped for it, and a record that is invisible on its own URL stays that
     * way while its preview is open.
     */
    public static function isPreview(): bool
    {
        return self::context()->isPreview();
    }

    /**
     * The record being previewed, or null on any ordinary request.
     */
    public static function preview(): ?Model
    {
        return self::context()->preview();
    }

    /**
     * Whether the previewed record shows unsaved editor values.
     *
     * True while the editor still has changes in it: the text fields come from the
     * form, but images and linked records come from what is saved, because those
     * only exist once they are written. Worth saying on the page, otherwise an old
     * image next to new text reads as a bug.
     */
    public static function previewIsUnsaved(): bool
    {
        return self::context()->previewIsUnsaved();
    }

    /**
     * Return all modules the current user has access to
     */
    public static function modules(): Collection
    {
        return ModuleController::getModules();
    }

    /**
     * Sort an array with locale-sensitive collator
     *
     * @param  array  $array  The array to sort
     * @return bool true on success or false on failure
     */
    public static function sort(array &$array): bool
    {
        $coll = collator_create(app()->getLocale());

        return collator_sort($coll, $array);
    }

    /**
     * Sort an array by key with locale-sensitive collator
     *
     * @param  array  $array  The array to sort
     * @param  string  $key  The key to sort by
     * @param  bool  $desc  Sort in descending order
     * @return bool true on success or false on failure
     */
    public static function sortBy(array &$array, $key, $desc = false): bool
    {
        $coll = collator_create(app()->getLocale());

        return usort($array, function ($a, $b) use ($coll, $key, $desc) {
            return $desc ? collator_compare($coll, $b[$key], $a[$key]) : collator_compare($coll, $a[$key], $b[$key]);
        });
    }

    /**
     * Sort an array by basename with locale-sensitive collator
     *
     * @param  array  $array  The array to sort
     * @return bool true on success or false on failure
     */
    public static function basenamesort(array &$array): bool
    {
        $coll = collator_create(app()->getLocale());
        $coll->setAttribute(Collator::NUMERIC_COLLATION, Collator::ON);

        return usort($array, function ($a, $b) use ($coll) {
            return collator_compare($coll, basename($a), basename($b));
        });
    }

    /**
     * Sort an array by key with locale-sensitive collator
     *
     * @param  array  $array  The array to sort
     * @return bool true on success or false on failure
     */
    public static function ksort(array &$array): bool
    {
        $coll = collator_create(app()->getLocale());

        return uksort($array, function ($a, $b) use ($coll) {
            return collator_compare($coll, $a, $b);
        });
    }

    /**
     * The URL of a resized copy of an image on the filemanager disk, addressed
     * by path — for images that have no Media row, such as a video poster
     * fetched from YouTube. With a row in hand, use $media->url($preset).
     *
     * Falls back to the URL of the file itself whenever there is nothing to
     * resize, so this is always safe to print.
     */
    public static function image(?string $file, string|int|null $preset = null): ?string
    {
        return ImageUrl::for($file, $preset);
    }

    /**
     * A srcset value for an image addressed by path.
     *
     * @param  array<int>|null  $widths  Defaults to leap.images.component_widths
     */
    public static function imageSrcset(?string $file, ?array $widths = null): string
    {
        return ImageUrl::srcset($file, $widths);
    }

    /**
     * The languages the frontend serves, keyed as leap.locales is.
     *
     * leap.locales_published narrows it; null means all of them, so a site that never
     * heard of this behaves exactly as before. Never narrows to nothing: an empty list
     * would leave the router with no language at all, so an unusable setting falls back
     * to the first configured locale rather than taking the site down.
     *
     * @return array<string, string>
     */
    public static function localesPublished(): array
    {
        $locales = config('leap.locales');

        if (! $locales) {
            return [];
        }

        $published = config('leap.locales_published');

        if ($published === null) {
            return $locales;
        }

        return array_intersect_key($locales, array_flip((array) $published))
            ?: array_slice($locales, 0, 1, true);
    }

    /**
     * The default (first) published locale, or null when the site is monolingual
     * (leap.locales is null/empty). This is the locale served without a URL prefix.
     *
     * Published rather than merely configured: on a site whose first language is being
     * written but not yet served, the unprefixed URLs have to answer in a language a
     * visitor can actually read.
     */
    public static function localeDefault(): ?string
    {
        $locales = self::localesPublished();

        return $locales ? array_key_first($locales) : null;
    }

    /**
     * Resolve a value that may be a per-locale array (['nl' => '…', 'en' => '…'])
     * to the entry for the given locale (default: the current one), falling back
     * to the first entry. Anything that is not an array passes through untouched.
     */
    public static function localize(mixed $value, ?string $locale = null): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        return $value[$locale ?? app()->getLocale()] ?? (reset($value) ?: null);
    }

    /**
     * The URL prefix for the given locale (defaults to the active locale): an empty
     * string for the default/only locale, "/xx" otherwise. Shared by the frontend
     * template's routing, language switcher, sitemap and the leapLocalized() macro
     * so every locale-aware URL is built from one rule.
     */
    public static function localePrefix(?string $locale = null): string
    {
        if (! config('leap.locales')) {
            return '';
        }

        $locale ??= app()->getLocale();

        return $locale === self::localeDefault() ? '' : '/'.$locale;
    }

    /**
     * Detect a leading locale segment and apply it with app()->setLocale().
     *
     * No-op unless leap.locales defines locales. The default locale stays
     * unprefixed, so only a non-default, known locale segment is consumed
     * (shifted off $segments by reference). This is the segment-based counterpart
     * to the SetLeapLocale middleware (which works on a route prefix parameter);
     * both read the same leap.locales source so their locale rules never diverge.
     *
     * With no locale segment the default locale is applied explicitly rather than
     * left at whatever APP_LOCALE happens to be. Which locale is unprefixed is
     * declared by leap.locales, in config/leap.php and so in version control;
     * APP_LOCALE lives in .env, which is not, and differs per environment. Left
     * implicit, APP_LOCALE=en on a site whose first locale is nl rendered / in
     * English while every URL rule still treated / as the Dutch page -- English on
     * both / and /en, Dutch on nothing, and a language switcher pointing at neither.
     * The routing decision belongs to the file that is deployed with the code.
     *
     * @param  array<int, string>  $segments  URL path segments; a matched locale is removed
     */
    public static function detectLocale(array &$segments): void
    {
        $locales = self::localesPublished();
        if (! $locales) {
            return;
        }

        $default = self::localeDefault();
        // Published, not merely configured. An unpublished prefix is left in the segments,
        // where it is looked up as a page slug and answers 404 like any unknown path, which
        // is what it is: that language has no addresses yet.
        if (isset($segments[0]) && $segments[0] !== '' && $segments[0] !== $default && array_key_exists($segments[0], $locales)) {
            app()->setLocale(array_shift($segments));

            return;
        }

        app()->setLocale($default);
    }

    /**
     * Check if the user has permission for the ability, if not raise HtmlException and Log
     *
     * @param  string  $ability  The permission to check
     * @param  int  $code  Http response code to throw on gate failure (default 403: Unauthorized)
     * @return void
     */
    public static function validatePermission(string $ability, int $code = 403)
    {
        if (Gate::denies('leap::'.$ability)) {
            self::deny($code, ['ability' => $ability]);
        }
    }

    /**
     * Check if the user may open the filemanager, if not log it and abort, as
     * validatePermission() does for the active module.
     */
    public static function validateFileBrowsing(int $code = 403): void
    {
        if (! self::canBrowseFiles()) {
            self::deny($code, ['ability' => 'read', 'on' => FileManager::class]);
        }
    }

    /**
     * Log a refused request and end it.
     *
     * @param  array<string, string>  $context
     */
    private static function deny(int $code, array $context): never
    {
        self::log('unauthorized', [...$context, 'code' => $code, 'requestUri' => request()->getRequestUri()]);
        abort($code);
    }

    /**
     * Whether the current user may open the filemanager, which is also what a media or
     * file field and the editor open to choose a file.
     */
    public static function canBrowseFiles(): bool
    {
        return Gate::allows('leap::read', new FileManager);
    }

    /**
     * Get the user model instance from leap config
     *
     * Leap expects an Eloquent user with a users table that has name, email and
     * password columns, the Laravel default.
     *
     * @return Model&Authenticatable&object{name: string, email: string, password: string|null}
     */
    public static function userModel(): Authenticatable
    {
        $provider = Auth::getProvider();

        // Only the Eloquent provider knows a model class; the database provider would
        // otherwise fail on the undefined getModel() with a less helpful message.
        if (! $provider instanceof EloquentUserProvider) {
            throw new LogicException('Leap needs an Eloquent user provider (auth.providers.users.driver = eloquent).');
        }

        $model = $provider->getModel();

        return new $model;
    }

    /**
     * Determine which two factor method, if any, is active for the given
     * user. Returns 'totp', 'email', 'passkey' or null.
     */
    public static function twoFactorMethod(?Authenticatable $user = null): ?string
    {
        $user ??= Auth::guard(config('leap.guard'))->user();

        if (! $user) {
            return null;
        }

        if (method_exists($user, 'hasEnabledTwoFactorAuthentication') && $user->hasEnabledTwoFactorAuthentication()) {
            return 'totp';
        }

        if (! empty($user->two_factor_email_confirmed_at)) {
            return 'email';
        }

        if (
            config('leap.auth_passkeys.satisfies_2fa_requirement')
            && method_exists($user, 'passkeys')
            && $user->passkeys()->exists()
        ) {
            return 'passkey';
        }

        return null;
    }

    /**
     * Determine whether the authenticated user still needs to pass the two
     * factor authentication challenge before accessing the panel.
     */
    public static function mustValidateTwoFactor(): bool
    {
        $user = Auth::guard(config('leap.guard'))->user();

        return config('leap.auth_2fa.enabled')
            && $user
            && self::twoFactorMethod($user) !== null
            && ! session('leap.auth_2fa.validated');
    }

    /**
     * Determine whether the authenticated user must enroll a two factor
     * method before accessing anything besides their own profile.
     */
    public static function mustEnrollTwoFactor(): bool
    {
        $user = Auth::guard(config('leap.guard'))->user();

        if (! config('leap.auth_2fa.required') || ! $user) {
            return false;
        }

        return self::twoFactorMethod($user) === null;
    }

    /**
     * Generate the permissions section for the role management
     */
    public static function generatePermissionsSection(): Attribute
    {
        // First add the all modules section with full access switch
        $sections[] = Section::make('all_modules')->withoutView()->label(__('leap::auth.all_modules'))->attributes(
            Attribute::make('all_permissions')->switch()->label(__('leap::auth.full_access')),
        );

        // Then add the sections for each module with their permissions as switches
        foreach (ModuleController::getAllModules() as $module) {
            // Not a choice to give: only full access opens such a module, and one that
            // is for every role is always open.
            if ($module instanceof Module && ($module->requiresFullAccess() || $module->isForEveryRole())) {
                continue;
            }
            $attributes = [];
            foreach ($module->getDefaultPermissions() as $permission => $default) {
                $attributes[] = Attribute::make($permission)->switch()->default($default)->label(__('leap::auth.'.$permission));
            }
            $sections[] = Section::make($module::class)->withoutView()->label($module->getTitle())->attributes(...$attributes);
        }

        // Return the sections as an Attribute
        return Attribute::make('permissions')->label(__('leap::auth.permissions'))->hint(__('leap::auth.permissions_hint'))->sections(...$sections);
    }

    /**
     * An IP address with its last part taken off: 192.168.1.42 becomes 192.168.1.xxx,
     * and 2001:db8::1234:5678 becomes 2001:db8::xxxx:xxxx.
     *
     * Enough to tell one network from another, which is what a log is ever asked, and not
     * enough to tell one person from another, which is what it should not be able to
     * answer. Null in, null out — a request without an address is not an address to hide.
     */
    public static function anonymizeIp(?string $ip): ?string
    {
        if ($ip === null) {
            return null;
        }

        return preg_replace(['/\.\d*$/', '/[\da-f]*:[\da-f]*$/'], ['.xxx', 'xxxx:xxxx'], $ip);
    }

    public static function htmlTitle(): string
    {
        $title = config('leap.title');

        if ($module = static::context()->module()) {
            $moduleTitle = (new $module)->getTitle();
            $title = str_replace('{module}', $moduleTitle, $title);
        } else {
            $title = str_replace('{module} - ', '', $title);
        }

        return $title;
    }
}
