# Upgrading

Release by release, newest first. See [CHANGELOG.md](../CHANGELOG.md) for the full list;
these are the practical notes.

## 1.31, longer translations

Nothing to do after `composer update`.

- **`AiTask::translate()` throws when a reply is cut off or leaves a field out.** Before, the
  source text came back for it. The editor handles this; only code of your own that calls
  `translate()` has to expect a `RuntimeException`.
- **A long page takes several requests at once** on a chat provider. A new API account can
  have a low rate limit; raise `leap.ai.translate.batch_size` for fewer requests.

## 1.30, a role opens only what it names

Nothing changes for a role with full access, such as the usual superuser.

- **Make sure there is a role with full access before you update**, and that you have it
  yourself. Without one nobody can open Users and Roles after the update, and the panel
  offers no way back. In Roles, switch on full access under All modules.
- **A module a role does not name is closed.** Before, a role without a section for a
  module got the module's `$default_permissions`, so a module with `'read' => true` in
  its defaults (the filemanager, Not found, and many app modules that only read and
  delete) was open to every role that left it out. Check each role other than full
  access after `composer update`, and add a section for every module it should keep.
- **Users and Roles are for full access only.** A role that could edit users or roles
  could give itself any right. A role without full access loses them, and they are no
  longer in the permission list of Roles. This also goes for a module of your own whose
  model is the user model or Leap's `Role`. To keep such a module open to other roles,
  override `requiresFullAccess()` on it.
- **The dashboard, the profile and logging out are open to every role**, and no longer
  in the permission list of Roles. A section a role still has for them does nothing and
  can be removed. Set `protected $for_every_role = true;` on a module of your own that
  every user needs, whatever their role.
- **Logging out has only `read`.** Its `update` was never checked.
- **A role that chooses files needs the filemanager.** Choosing a file in a media or
  file field and browsing for an image in the editor open the filemanager, so give such
  a role a section for it with `read`, and `create` to upload. Without `read` the
  buttons to choose a file are gone. Previews and thumbnails keep working: the download
  route no longer asks for `read` on a public disk. On a filemanager disk that is not
  public previews do need `read`.
- **The backup module refuses a folder inside the filemanager.** Only for a site with the
  backup module on, whose `leap.backup` disk and path are inside the filemanager disk.
  The default is not. Choose another disk or path, and delete an archive that is still
  there before you update: until it is cleaned up, after 24 hours at most, the
  filemanager shows it.

## 1.29, a backup needs a strong password

Nothing changes on a site with the backup module off.

- **On a site with the module on, an archive now needs a password**, of at least 12
  characters with an upper and a lower case letter, a number and a symbol. Before, the
  password was optional and could be anything. To go back to that, set
  `LEAP_BACKUP_REQUIRE_PASSWORD=false` and lower the rules in `leap.backup.password`
  (`min`, `letters`, `mixed_case`, `numbers`, `symbols`). A password that is entered
  has to meet the rules even when it is optional.
- **A server without AES in its zip extension makes no backups** while a password is
  required, rather than archives without one.

## 1.28, a backup module to switch on

Nothing to do after `composer update`. The migrations add an empty `leap_backups`
table; nothing else changes until the module is switched on.

- **The backup module is off by default.** Set `LEAP_BACKUP=true` to let a role with full
  access make and download an archive of the database and the files. It needs a running
  queue worker, and `mysqldump` on a MySQL or MariaDB site. See [backup.md](backup.md).
- **Modules can be for full access only.** `protected $full_access_only = true;` on a
  module leaves it out of the permission list of Roles and opens it only for a role with
  `all_permissions`. Nothing changes for an existing module.

## 1.25, the panel checks what the browser sends

Nothing to do after `composer update` for most sites. A pentest found places where the
panel used a value from the browser without checking it. Some of the fixes change what a
role or a host notices.

- **Dragging rows in the index needs the update permission.** A role with only read
  access could reorder a module and move its pages under another parent. It now gets a
  403. A page can no longer be moved under itself or one of its own children.
- **Importing needs the create and update permissions**, the ones that already decided
  whether the import button shows. Only the columns `$allowImport` names are written.
- **The parent of a treeview row is no longer saved from the editor form.** The form has
  no field for it: a page moves by dragging it. A host that shows its own field for a
  `tree()` attribute in the editor will find that it no longer saves; move the page in the
  index instead. Save as copy still puts the copy next to the original.
- **A select, radio, foreign, pivot or media field only saves a value it offers.** The
  value a record already holds keeps saving, also when `values()` no longer lists it.
- **A section's `_view` comes from its definition.** A section with `withoutView()`, or one
  whose kind was removed from `app/Leap`, keeps the `_view` that was stored. A section that
  has a field of its own named `_view` is left alone.
- **A locked Livewire property that the browser sets anyway answers 403.** Livewire throws
  `CannotUpdateLockedPropertyException`, which reached the error tracker as a 500. Leap maps
  it to a 403, which Laravel does not report. This applies to every Livewire component of
  the site, not only to the panel's.

## 1.24, a page with many sections opens as a list

Nothing to do after `composer update`, but the editor looks different on a record with
sections.

- **A record with more than two sections opens with them closed.** Each closed section
  shows a line of what it holds. A section somebody opened or closed before keeps that
  state, because it was already stored with the record. To keep the old behaviour, set
  `'sections' => ['collapsed' => false]` in `config/leap.php`; a published config does
  not have the key and gets the new default. On by default on purpose, against the rule
  that new behaviour is opt-in: it changes how the editor looks, not what a site shows,
  and it stores nothing but the open/closed state.
- **Opening or closing a section is no longer a change.** It used to raise the unsaved
  changes question and, when saved, updated the record: `updated_at`, the log, model
  events. The state is still stored, without any of that.
- **`Section::divider()` is new**, for a section that structures the ones below it, such
  as a tab. See [sections.md](sections.md#dividers).

## 1.23, TinyMCE 8, and `tinymce.cdn` is `null`

The panel loads TinyMCE 8 instead of 7. The open source build of 7 no longer gets security
fixes, and its last release runs script from stored content through the media plugin
(CVE-2026-116675).

`leap.tinymce.cdn` is `null` now, which means "the TinyMCE leap was tested with": the
latest 8.x, and a next major once leap has moved to it. For most sites there is nothing to
do after `composer update`.

- **A published `config/leap.php` that still holds the old default follows along.** The
  line `'cdn' => 'https://cdn.jsdelivr.net/npm/tinymce@7/tinymce.min.js'` is read as
  `null`, because nobody chose it: it was published along with the rest. Composer prints a
  line about it after every install and update, until the value is `null` or the line is
  gone. Nothing is wrong in the meantime, the file just says 7 while the panel loads 8.
- **A URL of your own stays.** A self-hosted copy, or an exact version: to stay on 7 for
  now, set `tinymce@7.9.3`. A URL that names another major than leap was tested with is
  yours to keep up.
- **`language_url` stays on `langs7`.** It works under TinyMCE 8. The Dutch `langs8` has
  empty translations, which show as empty labels, so do not move it without looking.
- **TinyMCE 8 drops an HTML comment that holds HTML** (`<!-- <b>x</b> -->`) when it loads
  the content. A site that keeps such comments in rich text sets
  `'allow_html_in_comments' => true` in `leap.tinymce.options`.
- **Rich text can be filtered on the server now, and that is off.** Nothing changes
  until `leap.tinymce.sanitize` is set. Run `php artisan leap:sanitize` first; see
  [attributes.md](attributes.md#filtering-rich-text).
- **The click-to-edit preview goes through DOMPurify**, loaded from jsDelivr. A site that
  hosts TinyMCE itself, or that has a Content-Security-Policy, points
  `leap.tinymce.dompurify_cdn` at its own copy as well. Without the script the preview
  shows the text without its markup. An embedded iframe is no longer shown in the preview,
  only in the editor.

## 1.20, uploads in `static` write over a file of the same name

`leap.filemanager.upload_replace` takes a list of folders now, and its default is
`['static']`. In `static` and the folders below it, uploading a file whose name is already
there replaces that file, for someone with update permission, instead of storing
`name-1.jpg` beside it. That is the folder for the fixed files a site points at by name,
its logos for instance, so an editor can replace one from the file manager. Every other
folder keeps the numbered copy.

- **A published `config/leap.php` that sets the option keeps its own answer.** Only a site
  whose config does not mention `upload_replace` (published before the option existed) or that
  has no published config picks up the new default.
- **To keep the numbered copy in `static` too:** `'upload_replace' => false`.
- **A list in the config needs 1.20.** Before it, a non-empty list simply reads as on, and
  every upload on the site would write over a file of the same name.

## 1.18, robots.txt is a file that optimize writes

Leap served `/robots.txt` from a route. Behind the nginx config Forge, Herd and Valet
ship, that route went out with a 404, which a crawler reads as "everything allowed":
`disallow_all` outside production, the `disallow` paths and the `Sitemap:` line counted
for nothing. The route is gone. `php artisan optimize` now writes `public/robots.txt`,
which the web server serves with a 200 whatever its config.

Per project, **in the same commit as the upgrade**:

```bash
echo "/public/robots.txt" >> .gitignore
git rm --cached public/robots.txt    # only if the skeleton's file is still in git
```

The same commit, because on a server without zero-downtime deploys leap overwrites a
tracked file in place, and a later commit that removes it then stops `git pull` on the
local change.

A deploy script that runs `optimize` needs nothing else. One that does not gets
`php artisan leap:robots-write`. Until either has run, `/robots.txt` is a 404; on a
default Forge site it already was.

A site without a file goes from a 404 to leap's text, and a site with Laravel's skeleton
file goes from "allow everything, no sitemap" to leap's text. That is the point, but
check it once after the deploy:

```bash
curl -i https://example.com/robots.txt
```

It should be a 200, `Disallow:` with nothing after it on production, and a `Sitemap:`
line on the site's own address. The file is written from the console, so that address
comes from `APP_URL`, and a production `APP_ENV` that is not `production` now closes the
site to crawlers for real. A hand-written `public/robots.txt` is left alone, and
`php artisan leap:robots --check` fails on it.

Nothing referred to the route `leap.robots` or `RobotsController` outside leap; if a
project did, render `view('leap::robots')` instead.

## 1.17 — a slug is checked for shape

Lowercase letters, digits and single hyphens between them; an accent is allowed, an
uppercase letter is not. `/` is still the homepage's and empty is still fine.

**Nothing breaks on upgrade.** An existing slug that does not fit keeps working, and
keeps its URL; the rule only speaks up when someone saves that record, and then it says
what it wants. Worth a look before handing the panel back to an editor:

```php
Page::get()->reject(fn ($page) => $page->slug === '/' || $page->slug === Str::slug($page->slug));
```

Anything that turns up there is a record whose slug an editor cannot save again without
changing it. Renaming a slug changes the page's address, so it wants a redirect — which
[redirects.md](redirects.md) is for.

## 1.16 — the 404 worklist moved to a table of its own

1.15 wrote a captured missing address into the redirects table as a rule with no
destination. It is `leap_not_founds` now, with a screen of its own, and the migration
moves what is there: every redirect without a destination, captured or typed, becomes a
row on the worklist. Nothing is lost and nothing is asked of you beyond
`php artisan migrate`.

**A project that published `config/leap.php` has to add the new module itself**, for the
same reason as below: `default_modules` is a list, and lists are replaced rather than
merged.

```php
use NickDeKruijk\Leap\Livewire\NotFounds;

'default_modules' => [
    // ...
    NotFounds::class,   // add this
    Redirects::class,
    // ...
],
```

`Redirects::capture()` and `Redirects::captureEnabled()` still work and now forward to
`NotFounds::record()` and `NotFounds::enabled()`. They go in 2.0.

## 1.15 — redirects, and a published config will not see the screen

The new [redirects](redirects.md) feature ships a table and a panel screen. The table
arrives on the next `php artisan migrate`, and nothing else is required: with no rules
in it the feature does nothing, and it is only consulted once a request has already
404'd.

**A project that published `config/leap.php` has to add the module itself.** The config
merge is recursive, so the new `redirects` block reaches every site whether it published
or not — but `default_modules` is a list, and lists are replaced rather than merged. A
published config still holds the list as it was, without the new screen:

```php
use NickDeKruijk\Leap\Livewire\Redirects;

'default_modules' => [
    Dashboard::class,
    FileManager::class,
    Profile::class,
    Logout::class,
    Redirects::class,   // add this
    Roles::class,
    User::class,
],
```

`php artisan config:show leap.default_modules` says what a site is actually running.
Without it the redirects still work, there is just no screen to edit them from.

**The 404 capture is off.** Switch on `leap.redirects.capture.enabled` and a missing
address writes itself into the same table as an unfinished rule, which is what makes the
list after a migration build itself. It is off by default because on a site with nothing
to fix it collects other people's wordlists.

## 1.11 — resized images live in storage

The copies leap generates moved from `public/img` to `storage/app/leap-images`, reached
through a symlink. They are a cache and were being thrown away on every deploy: a
release-based deploy (Forge, Envoyer) builds a new `public/` each time, so every size of
every image on the site was regenerated one visitor at a time after each release.

**On every existing site, once:**

```bash
rm -rf public/img          # the old cache, and it has to go before the link can be made
php artisan storage:link
```

`storage:link` refuses to touch a real directory, so the old one has to go first. Nothing
is lost that cannot be made again; the originals are on the filemanager disk and untouched.

**And add `storage:link` to the deploy script**, above `php artisan migrate`:

```bash
php artisan storage:link
```

A release builds a new `public/`, so the link has to be made in it every time. Without it
nothing breaks: every request then misses on disk and is answered by PHP out of storage,
which is what already happens for the first request of any URL. It is only slower. Plain
`php artisan leap:images` reports on the link, so a site that skipped one of these steps
says so the next time anyone looks.

If the project points `leap.images.disk` at a disk of its own, that disk keeps deciding
where the copies go. Leap now registers the `public/<route>` link for it too, unless the
project already lists that path itself or the disk is one there is nothing to link to (s3,
or a root already inside `public/`).

**Media URLs are encoded now**, which needs nothing done to a site: the paths on disk are
unchanged and only what is written into the page is different. Files whose names hold a
space or a comma were producing a `srcset` the browser drops entirely, so on a site with
such files the resized ladder starts working where it silently was not. `og:image`,
`twitter:image` and the JSON-LD image the template builds from `ogImageUrl()` are covered
too, and that one is now built from the disk the file lives on rather than a hardcoded
`storage/`: a project that points `leap.filemanager.disk` somewhere else gets the right
address where it used to get a guess. Views that build their own URLs with
`asset('storage/'.$media->file_name)` still bypass all of it; `$media->url()`,
`$model->mediaAsset()` and `<x-leap::responsive-image>` do not.

**`leap.filemanager.slug_uploads` is new and on.** New files are stored under a slugged
name, extension kept: `Zomer 2024, strand.jpg` becomes `zomer-2024-strand.jpg`. Nothing on
the disk is renamed, and a project that wants the names people upload can set it to
`false`.

## 1.9 — media links follow the model

`composer update` handles it, and nothing has to change in your own code. Deleting a model
now deletes the rows in `leap_mediables` pointing at it, but only when the record really
goes: a soft deleted record keeps its media and comes back with it, and only a
`forceDelete()` takes the links along. See
[Media links follow the model](images.md#media-links-follow-the-model).

**Run `leap:media` once on every existing site.** Nothing cleaned up before this release, so
a site that has ever hard-deleted content or reimported its database is carrying links to
records that are gone. Those keep files "in use" in the file manager forever, and after a
`migrate:fresh` they hand the previous record's pictures to whatever new record takes its
id.

```bash
php artisan leap:media                    # what is there, and what is orphaned
php artisan leap:media --prune --dry-run  # report what would be deleted
php artisan leap:media --prune            # delete them
```

Links whose `mediable_type` names a class the application does not have are reported and
kept, because a renamed or moved model reads exactly like a deleted one. Check that list
before reaching for `--unknown`.

If something in your project relied on links surviving a hard delete — an import that
deletes a record and writes it back under the same id — it has to attach the media again,
or delete with `$model->delete()` on a soft deleting model instead.

## 1.8 — the cookie table says what the browser says

`composer update` handles it, and nobody is asked for consent again: the fingerprint that
expires a stored choice folds the session cookie in under a fixed token, so renotating it
hashes the same.

**The privacy page shows `acme-session` instead of `*-session`.** A published
`config/leap.php` needs no edit — the old `*-session` resolves the same way — but the
shipped default now reads `:session`, which is what to write in a config you maintain by
hand. Sites with their own copy of `cookie-table.blade.php`
(`resources/views/vendor/leap/`) miss the footnote explaining the asterisks that remain;
`leap::consent.wildcard_note` is the string, rendered when a declared name contains a `*`.

## 1.6 — Intervention Image 4

`composer update` handles it. `intervention/image-laravel` is removed and
`intervention/image` moves from 3.x to 4.x; nothing in your own code has to change unless one
of the two notes below applies.

### If you use the `Image::` facade or `config/image.php`

Those come from `intervention/image-laravel`, which this package no longer pulls in. Either
require it yourself:

```
composer require intervention/image-laravel
```

or, on Laravel 13, move to the framework's own `Image` facade — which you could not install
alongside Leap until now, because the two want different major versions of
`intervention/image`.

### If you set the image driver

`config('image.driver')` keeps working and keeps winning, so nothing changes for a site that
has one. What is new is that a site *without* one now follows Laravel's own key:

```ini
IMAGE_DRIVER=imagick
```

That is `config('images.default')`, which Laravel's `Image` facade reads too. Worth setting on
any site that runs avif and had been relying on the GD default.

The older key wins on purpose. `images.default` answers `gd` on an app that never chose one,
because that is the framework's default, so preferring it would have moved every site with a
published `config/image.php` from Imagick to GD — and with it the avif tier and the webp
`effort` setting — without a word. To hand the decision to `.env`, delete `config/image.php`.

## 1.3 — resized images

Nothing changes on `composer update` alone: `leap.images.enabled` ships as `false`, so no
route is registered, no disk is defined, and no migration runs. Everything below is what
it takes to actually start using it, and to drop `nickdekruijk/imageresize`.

Two fixes do land everywhere, flag or no flag, because both were wrong:
`Media::dimensions()` now applies the EXIF orientation of a photo off a phone or camera
(only for rows that have not cached a size yet, so in practice new uploads), and cropping
over an original now refreshes those cached dimensions instead of leaving the shape of the
picture as it was.

### Turning it on

Add to your published `config/leap.php` — only what differs, the rest arrives from the
package:

```php
'images' => [
    'enabled' => true,
    'widths' => [600, 900, 1200, 1600, 1920, 2560],
],
```

Take `widths` from the site's `config/imageresize.php`: a width that is not configured is
skipped without a word, so a `srcset` asking for one silently loses that candidate. Leave
`route` at `img` while imageresize is still installed — that package claims
`resized/{template}/{image}` with a catch-all segment, and which of the two answers a
given URL would come down to provider order.

Then `/public/img` in `.gitignore`.

### Migrating the views

**This is the part that has to happen before `composer remove`,** because every
`asset_resized()` left in a view is a fatal error the moment the package is gone.

1. Replace the body of `resources/views/components/responsive-image.blade.php` with a
   pass-through to `<x-leap::responsive-image>`, or point the call sites at the leap
   component directly and delete the local one. Either way every
   `<x-responsive-image>` on the site is converted in one edit.
2. Convert what calls the helper directly: `asset_resized($width, $media->file_name)`
   becomes `$media->url($width)`, and `asset_resized($width, $path)` for an image with no
   Media row (a video poster) becomes `Leap::image($path, $width)`.
3. `grep -rn "asset_resized\|imageresize" app resources config` has to come back empty.

### Removing imageresize

```bash
composer remove nickdekruijk/imageresize
rm config/imageresize.php
rm -rf public/resized
```

And swap the `.gitignore` line from `/public/resized` to `/public/img`.

### Two things to set up while you are there

- **`leap:images --prune` in the scheduler**, monthly. Nothing is ever overwritten — a
  copy is addressed by the hash of what it was made from — so replaced originals leave
  their old copies behind. Leap takes those along itself when an image is deleted, renamed
  or replaced through the panel; this is for whatever happened out of its sight.
- **A long cache header on `^/img/`** in the web server config. The URL changes whenever
  the file does, so `max-age=31536000, immutable` is safe by construction. See
  [images.md](images.md#deploying).

If the site deploys to a fresh release directory, run `php artisan storage:link` in the
deploy script. The copies live in `storage/app/leap-images`, so with shared storage they
outlive every deploy, and `leap:images --warm` is not needed after deploying.

### Worth knowing

- **Imagick is worth switching to** on a site with photographs off a camera. GD decodes
  into PHP's own memory at roughly `width × height × 4` bytes, so a single 48 megapixel
  frame peaks past a 256 MB limit and is refused by the pixel guard — served full size
  instead of resized. Add `config/image.php` with
  `'driver' => Intervention\Image\Drivers\Imagick\Driver::class`. It also unlocks
  `leap.images.defaults.effort`, worth about a tenth of the file size for nothing.
- **`leap.filemanager.upload_replace`** is new and off. The numbering that turns a
  re-uploaded `header.jpg` into `header-1.jpg` exists because a resized copy used to be
  addressed by file name alone, which made replacing a file something that could not be
  seen. The hash in the URL removes that reason; turn this on if "upload a new version"
  should mean what it says. It changes every page using that image at once, which is why
  it is still off by default.
- **`leap:images --sync`** after anything writes to the media disk from outside leap — an
  rsync, a deploy script, a database import. Nothing else re-reads the row every URL is
  built from.
- **Existing sites do not have to re-publish their config.** Leap merges what it ships
  into yours at every level, so the whole `images` block arrives at its documented
  defaults whether or not your file mentions it. `config:cache` is fine: that command
  clears and re-boots before dumping, so the merge is in the cached file.

## Upgrading to 1.0

The 1.0 release is designed to minimise breakage.


### What semver covers from 1.0

The module DSL you write against: the fluent builders on `Attribute` and `Section`, and
the `Module`/`Resource` classes you extend (their properties and overridable methods).
Alongside those, three things a project depends on without calling any PHP:

- **The consent banner's markup, class names and `window.consent`** — projects style the
  banner from their own stylesheet and gate their own scripts on that object.
- **`resources/js/consent.js`** as a path. The frontend template bundles it out of the
  package by `base_path('vendor/nickdekruijk/leap/resources/js/consent.js')`, so moving
  the file breaks every generated site with nothing to catch it. It registers the banner's
  Alpine components, and copes with being bundled either side of Alpine — before it is
  still the better order, but after no longer costs the banner.
- **Published view names** under `leap::`, which a project can override with
  `vendor:publish --tag=leap-views`.

Methods marked `@internal` are Leap's own rendering and plumbing that happen to be
`public` (PHP has no package-private). They are not part of the supported API and may
change in a minor release — don't call them from application code.

### Non-breaking by design

- **Runtimes:** PHP 8.3–8.5, Laravel 12/13, Livewire 3/4.
- **Multilingual is opt-in:** with `leap.locales` at its default `null`, editor and
  storage behaviour is byte-for-byte identical to before.
- **New `Attribute` methods are additive.** `slugFrom()` adds a slug-field way to
  declare the slug relationship; `slugify()` (on the source field) keeps working as the
  equivalent from the other end.
- **Multilingual routing/SEO building blocks are additive and opt-in.** The
  `Route::leapLocalized()` macro, `HasLocaleRouting`, `Sitemapable` +
  `leap.sitemap.models`, `Section::translatableExcept()`/`translatableOnly()`,
  `HasDocumentMeta` and the package `HasSlug` (behind the existing `App\Traits\HasSlug`
  wrapper) are all new; nothing changes until you use them. See
  [multilingual.md](multilingual.md#routing--urls) and [template.md](template.md).
- **Template/stub changes only apply when you re-run `php artisan leap:template`.** Your
  live site is untouched by `composer update` alone. Run `leap:template --diff` first to
  see what changed.

### Things to be aware of

- **`Context` keys.** The request-scoped state moved from Laravel `Context`
  (`leap.module`, `leap.permissions`, `leap.role.name`) to the `LeapContext` service.
  Those keys are still mirrored throughout 1.x for backward compatibility and will be
  removed in 2.0. If you read them, switch to `Leap::context()`.
- **Mandatory 2FA enrollment** has an explicit default in config — review
  `leap.auth_2fa` if you rely on a specific setting.
- **Your published config no longer has to be complete.** Leap merges the config it
  ships into yours at every level, so a key a release adds below the top level now
  arrives at its documented default rather than as `null`. Mostly this is the fix for a
  silent problem — but it does mean a section you *shortened* to switch something off is
  now filled back in. If you disabled a feature by deleting its key rather than setting
  it, set it explicitly. Lists are never merged, so `default_modules` and friends still
  mean exactly what they say. See
  [configuration.md](configuration.md#what-a-published-config-has-to-contain).
- **Image generation moved to `leap.ai.image.presets`.** A preset names the model (and
  optionally its quality and stored size), and the model name says which provider runs
  it, so `leap.ai.image.provider`, `model` and `quality` are gone from a freshly
  published config. An existing config keeps working unchanged — those three keys still
  behave as a single unnamed preset — but they are **deprecated and will be removed in
  2.0**, so move them into `presets` when convenient. Two presets or more turn the
  generate dialog's model choice into a picker; see
  [ai.md](ai.md#image-presets).
- **Generated images are no longer cropped or scaled down.** The dialog asks for a shape
  (landscape, portrait, square) instead of an exact aspect ratio, and the stored JPEG
  keeps the proportions *and* the resolution the model produced — so a template that
  assumed every generated image was exactly `16:9` should set the ratio in CSS, and a
  site that serves the stored file straight into a page may want to set
  `leap.ai.image.max_width` (freshly published configs now have `null`; an existing
  config keeps whatever number it has, and one that never mentioned the key follows the
  `null` too). `leap.ai.image.aspect_ratios` is no longer read and can be deleted from
  your config.
- **Panel CSS is now plain CSS, not SCSS, and consolidated from 12 files to 3**
  (`leap.css`, `filemanager.css`, `editor.css`). If you overrode one of the old
  per-feature files under `resources/css/leap/` (e.g. `nav.scss`, `forms.scss`,
  `login.scss`), migrate that override to the new files — see
  [Theming](configuration.md#theming). Prefer overriding the new `--leap-*` CSS
  custom properties instead of a whole file where you can; no recompile needed.
  `nickdekruijk/minify` is no longer a leap-core dependency.
- **`leap.filemanager.image_crop_enabled`/`image_focus_enabled` now default to
  `true`** (every bitmap format) instead of `false`. Only affects a freshly
  published `config/leap.php` — existing configs with an explicit `false` or array
  are untouched. `true` is now valid syntax alongside the existing array form.
- **TinyMCE `content_css` now needs a `.tinymce` scope.** The default tinymce
  options set `'body_class' => 'tinymce'`, and the click-to-edit preview
  (`lazy_sections`) renders the content inline in the admin page with the same
  `content_css` applied. Element-level rules that used to be safely isolated inside
  the old editor iframe — e.g. `h3 { color: red }` in a project's
  `public/css/tinymce.css` — now leak onto the admin panel's own headings. Scope every
  rule under `.tinymce` (`.tinymce h3 { … }`) and add `'body_class' => 'tinymce'` to
  `leap.tinymce.options` if your config predates it, so the same stylesheet styles both
  the editor body and the preview without bleeding out.
- **`leap.login_image` now defaults to `null`** instead of a random
  `picsum.photos` photo, so a login page no longer calls a third party out of the
  box. Existing configs keep whatever they already have; only a freshly published
  `config/leap.php` gets `null`. The picsum URL stays in the config comment — put
  it back (or point at your own image) to get the photo again.

### Pre-`getPages()` projects

Very old projects scaffolded before the current template (without
`PageController::getPages()`) are not covered by the stub drift mechanism and need to be
re-scaffolded with `php artisan leap:template` (then reconcile with `--diff`).

### Template scaffolding moved to `nickdekruijk/leap-template`

**`leap:template` and `leap:content` now ship in a separate dev-only package.** After
upgrading, those commands are gone from a plain `nickdekruijk/leap` install; add the
package to get them back:

```bash
composer require --dev nickdekruijk/leap-template
```

`leap:module` and `leap:user` stay in the core package. On production
(`composer install --no-dev`) `leap-template` is absent, so the scaffolding leaves no
footprint. Both `leap:content` and `leap:module` now also refuse to run on
`APP_ENV=production` without `--force`. See
[nickdekruijk/leap-template](https://github.com/nickdekruijk/leap-template).

### Template: content types (news/events/…)

The frontend template gained model-backed [content types](content-types.md) and dropped
a few things. Re-run `php artisan leap:template` (use `--diff` first) and reconcile:

- **`highlights` section removed.** It was demo-only. Its card row is replaced by the
  registered content types. A project still using a `highlights` section on a page should
  move that content into a real content type, or keep its own `sections/highlights.blade.php`.
- **Page-tree cache removed.** `config('leap.cache')`, `PageController::flushPageCache()`
  and the `Page` model's cache-flush events are gone — `getPages()` is memoized per
  request with `once()`. Remove `LEAP_CACHE` from your `.env` (it is a no-op now).
- **`leap.content` is the new registry.** `sitemap.xml` and live search read it; you no
  longer list content models in `leap.sitemap.models` (kept only for models outside the
  registry). `leap:content` maintains it.
- **New shared files:** `app/Traits/HasTags.php` and `app/Leap/Concerns/ContentSections.php`
  (the Page resource now uses the concern instead of inlining its section blocks).
