# Configuration

Publish the config with:

```bash
php artisan vendor:publish --provider="NickDeKruijk\Leap\ServiceProvider" --tag=config
```

All keys live in `config/leap.php`. The most-used ones:

| Key | Default | Purpose |
| --- | --- | --- |
| `route_prefix` | `admin` | URL prefix the panel is served under. |
| `guard` | `web` | Auth guard used by the panel. |
| `title` | `{module} - Admin @ …` | Browser title template; `{module}` is replaced with the active module. |
| `app_modules` | `Leap` | Directory under `app/` scanned for modules (`app/Leap`). |
| `default_modules` | *(array)* | Extra module classes to register (packages append here). |
| `migrations` | `true` | Run the package migrations automatically. |
| `table_prefix` | `leap_` | Prefix for the package's own tables. |
| `locales` | `null` | `null` = monolingual; an assoc array enables per-locale editing. See [multilingual.md](multilingual.md). |
| `sitemap` | `['models' => []]` | Extra models that contribute to `sitemap.xml` (each `Sitemapable`). The template also adds every `content` type automatically. |
| `robots` | *(array)* | `public/robots.txt`, written by `php artisan optimize`. On by default, and closed to crawlers outside production. See [robots.txt](template.md#robotstxt). |
| `content` | `[]` | The template's listed content types, `slug => Model::class`. Managed by `leap:content`. See [content-types.md](content-types.md). |
| `images` | *(array)* | Resized copies of images on the filemanager disk. Off by default. See [images.md](images.md). |
| `auth_2fa` | *(array)* | Two factor authentication settings. See [permissions-and-auth.md](permissions-and-auth.md). |
| `auth_passkeys` | *(array)* | Passkey settings. |
| `password_reset` | `false` | Enable the forgot/reset password flow. Needs a working mailer. |
| `credentials` | `['email', 'password']` | Login fields. |
| `allowed_ips` | `[]` | IPs/CIDR ranges that may reach the panel (from `LEAP_ALLOWED_IPS`, comma separated). Empty = everyone. See [permissions-and-auth.md](permissions-and-auth.md#address-allowlist). |
| `css` | *(array)* | CSS files concatenated and served for the panel UI. See [Theming](#theming) below. |
| `login_image` | `null` | Image on the login screen. `null` shows none; any URL or local path works (the config comment has a `picsum.photos` example). |
| `logging` | *(array)* | Audit logging of admin actions (enable, skip actions/modules, IP anonymisation). |
| `redirects` | *(array)* | Old addresses and where they go now, resolved from the 404 handler so a working page never queries for them. `capture` (off by default) writes an address that matched nothing into the same table as an unfinished rule. See [redirects.md](redirects.md). |
| `filemanager` | *(array)* | Allowed extensions, upload limits, `slug_uploads` (default `true`: a new file is stored under a slugged name, extension kept, so a space or a comma never gets into a URL), and `image_crop_enabled`/`image_focus_enabled` (`true` = every bitmap format, an array for finer control, `false` to disable — both default to `true`). |
| `backup` | *(array)* | A module where a role with full access makes and downloads an archive of the database and the files, optionally with a password. Off by default (`LEAP_BACKUP`). Needs a queue worker. See [backup.md](backup.md). |
| `sections` | *(array)* | How the editor shows the list of an `Attribute::sections()` field. `collapsed` (default `true`): a record with more than two sections opens with them closed, each showing a line of its content; a section somebody opened or closed keeps that state. `false` opens every section nobody closed, as before 1.24. `modal` (default `false`): edit a section in a modal instead of opening it in the list; per attribute with `->inModal()`. See [sections.md](sections.md#the-list-in-the-editor). |
| `ace` / `tinymce` | *(array)* | Options for the code and rich-text editors. Both load from a jsDelivr CDN by default; `ace.cdn` / `tinymce.cdn` take any URL, so point them at a self-hosted copy if you would rather not call out. `tinymce.cdn` is `null` by default, which loads the TinyMCE leap was tested with (the latest 8.x) and moves to a next major along with leap; the default of before 1.23 (`tinymce@7`) is read as `null` too, and composer says so while it is still in `config/leap.php`. `tinymce.dompurify_cdn` works the same way for DOMPurify, which cleans the click-to-edit preview. `tinymce.sanitize` (off by default) filters rich text on the server when it is saved, with `sanitize_iframe_hosts` and `sanitize_allow` to fit it to the site; see [attributes.md](attributes.md#filtering-rich-text). `tinymce.lazy` / `tinymce.lazy_sections` toggle click-to-edit rich-text — see [attributes.md](attributes.md#lazy-rich-text). |
| `ai` | *(array)* | AI providers + per-task config for alt-text generation and translation (disabled by default). See [ai.md](ai.md). |

Read any value with `config('leap.<key>')`, or inspect it with
`php artisan config:show leap.<key>`.

## What a published config has to contain

Nothing in particular. Your `config/leap.php` only has to hold what you want to
differ; leap fills in the rest from the config it ships, nested keys included. So a
config published two releases ago keeps working, and a key a later release adds
arrives at its documented default instead of as `null`.

This is deeper than Laravel's own `mergeConfigFrom`, which merges top-level keys only
and would let a published `ai` section hide every key added below it since. **Lists are
the exception, deliberately:** an array with numeric keys replaces its counterpart
whole, so trimming `default_modules` to two entries leaves two, and
`'presets' => []` means none. Only arrays keyed by name are combined.

You are free to delete anything you have not changed:

```php
return [
    'route_prefix' => 'app',
    'ai' => [
        'image' => ['presets' => ['standard' => 'gpt-image-1-mini']],
    ],
];
```

`php artisan config:show leap` prints the merged result, which is what the application
reads — worth checking after an upgrade if a default surprises you.

## Logging a missing page

`leap.not_found_log` writes a line when a page is asked for that is not there. **Off by
default**: a missing page is not a fault of the application, and most 404s are a scanner
working through a wordlist rather than anything to fix. Switch it on while you are chasing
broken links — after a migration, or when a redirect map is being written.

It writes to a logging channel, not to a table. For a list of missing addresses you can
work down inside the panel, see [redirects.md](redirects.md): the redirect capture writes
them as unfinished rules instead. The two are complementary — the log keeps the referer,
the anonymized IP and the user agent, which is what separates a visitor from a crawler and
is deliberately not put in a table everyone with panel access can read.

```php
'not_found_log' => [
    'enabled' => env('LEAP_NOT_FOUND_LOG', false),
    'channel' => env('LEAP_NOT_FOUND_LOG_CHANNEL'),
    'level' => 'info',
    'throttle_minutes' => 60,
    'referer' => true,
    'referer_query_string' => true,
    'ip_address' => true,
    'ip_address_anonymized' => true,
    'user_agent' => true,
],
```

A line answers two questions — which link is broken and where does it live, and was this a
visitor or a machine:

```
[2026-08-07 11:04:12] production.INFO: 404 /oude-pagina {"referer":"https://elders.example/artikel","ip":"198.51.100.xxx","user_agent":"Mozilla/5.0 (compatible; SomeBot/2.1)"}
```

The second question is why the address and the user agent are on: a bare path cannot tell
a visitor who followed a dead link from a bot working through a wordlist, and that answer
decides whether there is anything to fix at all.

**The address is anonymized** — `198.51.100.xxx`, and for IPv6 the last two groups. Enough
to tell one network from another, which is what a log is ever asked; not enough to tell
one person from another. Switching `ip_address_anonymized` off gives you the whole thing,
and is worth doing on purpose rather than by leaving a default alone. `ip_address` and
`user_agent` are separate switches, so a site can keep the networks and drop the browser
strings. The same key names as the `logging` block above, with the same meaning.

The referer is kept whole. The query string is usually part of the answer rather than
noise — `?page=3` says which page of a listing carried the dead link, `?utm_source=…` says
the newsletter did — and it is nearly always one of your own URLs: browsers have defaulted
to `strict-origin-when-cross-origin` for years, so a referer from somewhere else arrives
as a bare origin with no path and no query at all.

Set `referer_query_string => false` to keep only the path, for a site whose own URLs carry
something it would rather not have in a log, or `referer => false` to leave the referer
out entirely — though that takes most of the value with it.

`throttle_minutes` is how long the same path stays quiet after it has been written once.
Set it to `0` to write every request; leave it alone and a scanner cannot fill the disk at
a rate it chooses.

`channel` names a channel from `config/logging.php`, so these lines can go somewhere of
their own rather than into the middle of everything else:

```php
// config/logging.php
'notfound' => ['driver' => 'daily', 'path' => storage_path('logs/404.log'), 'days' => 14],
```

Leave it null and they go to the default channel.

Note that this hangs off the exception handler's `render()`, not `report()`. Symfony's
`HttpException` is on Laravel's internal do-not-report list, so a `report()` callback is
never handed a 404 at all — and taking it off that list to reach one hands every 403 and
every `abort()` to whatever else reports, Sentry included. Worth knowing before writing
your own.

## Theming

The panel's CSS (`leap.css`, `filemanager.css`, `editor.css`) is plain CSS — no build
step, no SCSS. Colors, spacing and other repeated values are CSS custom properties
declared once in `:root` (`--leap-blue`, `--leap-header-background`,
`--leap-button-bg`, `--spacing`, …). To re-theme, override the variables you need in
your own stylesheet loaded after `AssetController::cssLink()`:

```css
:root {
    --leap-header-background: #1a1a2e;
    --leap-button-bg: #444;
}
```

No recompile needed — this is plain CSS cascade. For structural overrides you can
still replace an entire file: drop a same-named file in `resources/css/leap/` (e.g.
`resources/css/leap/leap.css`) and it takes priority over the package's own copy, per
the `css` array above.

The files are written with native CSS nesting. When the panel serves them, the nesting
is flattened into plain rules, so the panel also works in browsers that do not know
nesting (Safari before 17.2). The rules keep the meaning nesting gives them: where a
nested rule sits under a list of selectors, the list is written out as `:is(...)`, so
specificity and matching stay the same. `:is()` needs Safari 14 or later.

A file you put in `resources/css/leap/` goes through the same step, so you can nest
there too. Keep `@keyframes` and `@scope` at the top level of the file: inside a rule
they get no parent selector. A stylesheet you load yourself next to the panel is not
flattened, so keep that one flat if the panel has to work in an older Safari.
