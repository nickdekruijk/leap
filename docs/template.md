# Frontend template

> **`leap:template` and `leap:content` live in a separate dev-only package.** Install it
> alongside leap: `composer require --dev nickdekruijk/leap-template` (leap itself stays a
> normal, non-dev requirement). On production (`--no-dev`) the scaffolding is absent — see
> [nickdekruijk/leap-template](https://github.com/nickdekruijk/leap-template).

`php artisan leap:template` scaffolds a complete, semantic-HTML public website into
your project. It is opt-in: nothing is copied until you run the command, and it uses a
sha1 comparison to ask before overwriting files you have changed.

```bash
php artisan leap:template          # install / update the template (interactive)
php artisan leap:template --diff    # preview how your files differ from the stubs
php artisan leap:template --fresh   # complete, unattended install (implies --force)
```

On install it asks which **content types** to scaffold (default `News,Event`) and which
**languages** to enable (default Dutch only). Steer both non-interactively:

```bash
php artisan leap:template --fresh --models=News,Project,Product --locales=nl,en
php artisan leap:template --fresh --no-events --no-tags   # skip events and the tag filter
```

- `--models=` — comma list, `Name`, `Name:archetype` or `Name:archetype:plural`; empty =
  no content types. Each is generated with [`leap:content`](content-types.md).
- `--locales=` — comma list of locale codes; one = monolingual. Omitted under `--fresh` =
  Dutch only.
- `--tags` / `--no-tags` — the shared tag filter on content types (default on).

See [content-types.md](content-types.md) for News/Event/generic archetypes, the
`leap.content` registry, overviews, tags and events.

## What it installs

- `app/Http/Controllers/PageController.php` — frontend routing and navigation.
- `app/Models/Page.php` + `app/Leap/Page.php` — the page model and its admin module.
- `app/Traits/HasTags.php` — the shared Tag relation (omitted with `--no-tags`).
- The pages migration and `PageSeeder` (bilingual sample content).
- `resources/css`, `resources/views`, `resources/js` — SCSS, Blade and JS.
- `config/imageresize.php` — width presets for responsive images (see below).
- `public/css/tinymce.css` — rich-text editor styles that match the frontend.
- Starter feature tests under `tests/Feature`.
- Two routes appended to `routes/web.php`: `sitemap.xml` and the catch-all page route.
- `app/Contracts/Content.php`, the interface the page and every content type implement
  (see [Static analysis](#static-analysis)).
- `phpstan.neon` and a `composer types:check` script, with `larastan/larastan` as a dev
  dependency.

It also offers to install the frontend packages the template uses
(`nickdekruijk/settings`, `nickdekruijk/imageresize`, `nickdekruijk/vanilla-slider`,
`nickdekruijk/horizontal-scroller`). These are kept out of leap's own `require` so
existing projects are never forced to pull them.

## Routing

`PageController::getPages()` builds the page tree; `getMenu()` returns the navigation.
Key conventions:

- The **homepage** is the page whose slug is `/` (order-independent); it is not also
  reachable at `/home`.
- Pages with an empty slug in the active locale are not routable.
- When `leap.locales` is set, the default locale is unprefixed and secondary locales
  are prefixed (`/en/...`).

## HasSlug

`HasSlug` generates and persists slugs on save:

- empty slug → `Str::slug(title)` for that locale, falling back to the default-locale
  title so a page is never unreachable;
- unique within `(parent, locale)`, appending `-2`, `-3`, … on collision;
- the slug `/` (homepage) is never slugified.

Declare the editor relationship on the slug field with
`Attribute::make('slug')->slugFrom('title')`.

The trait lives in this package (`NickDeKruijk\Leap\Traits\HasSlug`), and the scaffolded
models use it straight from there, so fixes arrive via `composer update`. Use it on any
translatable model with a `slug` field, not just `Page`. To change its behaviour for one
model, define the method on that model; to change it everywhere, wrap it in a trait of
your own and use that instead.

## HasDocumentMeta

`NickDeKruijk\Leap\Traits\HasDocumentMeta` supplies the `<head>` values the layout
renders, so they are consistent (and fixable) across every routable model:

- `documentTitle()` — a custom `html_title` verbatim, otherwise the page title with the
  app name appended. It reads `html_title` **without** translation fallback, so an empty
  value in the active locale falls through to the page title rather than borrowing
  another locale's.
- `metaDescription()` — the model's `description`, falling back to the `intro` that a
  listed content item already carries as its card text, else `''` (the layout can then
  skip the tag). Read without translation fallback, like `documentTitle()`. A page has
  no intro and simply gets its description.
- `ogImageUrl()` — the model's own image, then its first section image/background, else
  `null` (the layout can fall back to a site-wide `og_image` setting). Absolute, since a
  scraper reads the tag away from the page, built from the disk the file lives on and
  encoded like every other URL leap writes.

It degrades gracefully: it works on any model, uses `HasTranslations` when present, and
only inspects media/sections when the model uses `HasMedia` / `HasSections`. An
attribute a translatable model does not list in `$translatable` is read as a plain
attribute rather than throwing — which is what lets `metaDescription()` reach for an
`intro` on models that have none.

The trait supplies the values; what turns them into tags is
[`laravel/head`](https://laravel.com/docs/head). `leap:template` scaffolds an
`App\Providers\HeadServiceProvider` that declares the site-wide defaults, the error-page
`robots`, and a view composer that sets the per-page title, description, hreflang
alternates, Open Graph image and JSON-LD. The layout renders one `@head` directive and
nothing else between `<head>` and `</head>`.

## HasReadingTime

`NickDeKruijk\Leap\Traits\HasReadingTime` answers "how long does this take to read",
counted rather than stored:

- `readingTime(?string $locale = null, string $attribute = 'sections')` returns whole
  minutes, or `null` when there is nothing to read in that locale, so a view leaves the
  line out instead of promising "0 min". Never rounded down to nothing: a page with one
  paragraph on it still takes a moment.
- `wordCount(?string $locale = null, string $attribute = 'sections')` returns the words
  behind that number: the model's own text fields plus every field of every **active** section
  (a block switched off in the editor is not on the page and so is not read). Markup and
  entities are stripped first, so `&nbsp;` is not a word and `caf&eacute;` is one.
- a `reading_time` column, when the model has one, wins over the count. leap ships no
  migration for it: the count is a useful default, not a fact about someone else's
  reading speed, and an override nobody fills in is an empty column. On a model without
  the column the trait simply counts.

Counting instead of storing is the point. One integer per row is wrong the moment an
article exists in two languages that are not the same length, and it ages silently as
soon as someone adds a paragraph. The count follows the same locale rules the frontend
renders with (`Leap::localize()` for section fields, Spatie's own resolution for
translatable attributes), so the reading time describes the text the visitor is actually
looking at, including the fallback one, and works the same monolingual or multilingual.

Two things to override per model. `readingTimeFields()` lists the fields that hold text
(`intro`, `head`, `body`, `text` by default, leap's own section conventions);
`wordsPerMinute()` returns 225. That number is a convention rather than a measurement:
Brysbaert (2019) puts silent reading of non-fiction around 238, screen reading sits
lower, and 200 to 250 is the range usually quoted.

## Sections

The template ships self-contained section types — `slide` (carousel), `default`
(text + image; the image is positionable left/right/wide or omitted for text-only, with
an optional dark background — white text plus a background photo or a gradient fallback),
`cta`, `quote` and `video`. Each registered [content type](content-types.md) also adds a
card-row section (a teaser or a full overview). See [sections.md](sections.md).

## Images & responsive assets

Section images and background photos are served through `nickdekruijk/imageresize`. The
width presets in `config/imageresize.php` (600–2560) resize originals on request, and the
`<x-responsive-image>` component (see below) emits `srcset`/`sizes` so the browser picks
the right size for the viewport and device pixel ratio. Backgrounds are lazy `<img>`
elements (`object-fit: cover`); the first slider image is eager for a fast LCP.

Two setup notes:

- **Run `php artisan storage:link`.** The resize originals are read from `/storage`
  (Leap stores uploads on the `public` disk). Without the symlink, images 404.
- The shipped `config/imageresize.php` sets `originals => 'storage'` and the width
  templates the views use; it overrides the package default, which doesn't define them.

Leap caches each image's intrinsic dimensions in `media.meta` (via `Media::dimensions()`),
so the section `<img>` carries `width`/`height` — the browser reserves the correct box
(no layout shift) while the image keeps its natural ratio (no cropping).

### `<x-responsive-image>`

A shared component (`resources/views/components/responsive-image.blade.php`)
consolidates the `srcset`/`sizes`/`alt`/dimensions/focus-point boilerplate every
section view needs, instead of each one hand-rolling it:

```blade
<x-responsive-image :media="$image" sizes="(max-width: 550px) 100vw, 50vw" :widths="[600, 900, 1200, 1600]" fallback="900" />
```

- `media` — a `Media` instance (e.g. `$section->image->first()`).
- `sizes` — **required**, the CSS `sizes` value for how the image is actually laid
  out. There is no sensible universal default: `"100vw"` for a full-bleed background,
  `"(max-width: 550px) 100vw, 50vw"` for a half-width content image, a fixed px value
  for a small thumbnail.
- `widths` — the `asset_resized()` breakpoints to generate (default `[600, 900, 1200,
  1600]`); the `w` descriptor is the real pixel width of each generated file.
- `fallback` — the width used for the plain `src` (browsers without `srcset` support);
  defaults to the middle of `widths`.
- `eager` — `fetchpriority="high"` instead of `loading="lazy"`, for an LCP-critical
  image (e.g. the first slide).
- `decorative` — forces `alt=""` for a background/decorative image instead of
  `$media->alt()`.

`width`/`height` come from `Media::dimensions()` automatically when available. When the
media has a **crop focus point** set in the file manager (`Media::focusPosition()`), the
component emits `object-position: {x}% {y}%` inline so it stays visible under
`object-fit: cover` — sections that don't set a focus point keep the CSS default
(`object-position: center`).

WebP/AVIF are not generated yet (a possible future addition).

## Assets: no npm / Vite

SCSS is compiled on request by `nickdekruijk/minify` (ScssPhp) and JS is served the
same way. **There is no build step.** Edit the files under `resources/css` and
`resources/js` and reload. Two SCSS files are meant to be edited:

- `template.scss` — the framework (layout, nav, sections, a11y). Rarely touched.
- `project.scss` — your design tokens (`--accent`, fonts, spacing) and overrides. The
  only file most projects change.

The compiled result lands in `public/css/builds` and `public/js/builds`. That is build
output, not source: `leap:template` adds both to `.gitignore`, and they regenerate on the
first request, directories and all. Committing them means every branch carries a rebuilt
artifact that conflicts on merge, and a stale copy can mask a broken source.

## Static analysis

The template sets the project up for [Larastan](https://github.com/larastan/larastan) at
level 5 over `app/`, and its own code passes that without a baseline, so whatever
`composer types:check` reports on a fresh install is about code the project wrote:

```bash
composer types:check    # phpstan analyse --memory-limit=2G
```

`leap:template` copies `phpstan.neon`, adds the script to `composer.json` (one line, the
rest of the file untouched) and runs `composer require --dev larastan/larastan`; with
`--no-install` it prints that command instead. A `phpstan.neon` that is already there is
never replaced, since that is where a project keeps its baseline and its own paths.

PageController and the search handle the page and every content type without knowing the
class. `App\Contracts\Content` describes what they read (`title`, `slug`, `sections`, the
`active()` scope, `getTranslation()` and the rest), and the models implement it. It holds
no code and nothing checks it at runtime, so a model generated before it existed keeps
working. `leap:template --diff` names the models that do not implement it yet, and says
when Larastan or the script is missing.

## Navigation

The bar is sticky. Alpine adds `.scrolling` to it as soon as the page leaves the top,
which draws a shadow and **shrinks the bar** — a tall header is welcome on arrival but
wastes vertical space while reading. On mobile the bar starts out compact instead,
since there is no room for the tall state. Menu items stay vertically centred
throughout, and in-page anchors offset by the compact height (a jump to an anchor
always happens with the bar already shrunk).

All of it is driven by tokens in `project.scss`:

| Token | Purpose |
|---|---|
| `--nav-height` | Height at the top of the page |
| `--nav-height-compact` | Height once scrolled, and the height on mobile |
| `--logo-font-size` / `--logo-font-size-compact` | Sizes a **text** logo |
| `--logo-height` / `--logo-height-compact` | Sizes an `<img>` logo |
| `--nav-shrink-duration` | Animation duration (default `0.25s`) |

Leave the `*-compact` tokens unset for a bar of fixed height. The animation is
suppressed under `prefers-reduced-motion`.

## Search

The magnifier in the navigation opens the search popup (`App\Livewire\Search`): results
while you type, over the pages and every content type in `leap.content`. What a term finds
is decided in `App\Support\SiteSearch`, which the popup and the results page share: the
title in the active locale outranks the intro and the description, which outrank the
sections, and a match in another language does not count.

The popup shows up to 30 results. For a site with more to find there is a results page,
off by default:

```php
// config/leap.php
'search' => [
    'page' => true,                                 // at /search
    // 'page' => 'zoeken',                          // one slug for every language
    // 'page' => ['nl' => 'zoeken', 'en' => 'search'],  // a slug per locale
],
```

With it on:

- the popup shows the best 8, and under them "Show all 23 results" when there are more;
- Enter in the popup goes to the page, whatever the number;
- the page lists every match, 20 at a time, with pagination at the bottom. It is a plain
  GET form and a plain list, so it works without JavaScript and every page of results
  has an address of its own (`/zoeken?term=lantaarn&page=2`);
- on a multilingual site each language has its own slug and prefix, and the language
  switcher keeps the term;
- it carries `noindex, follow`, and is not in the sitemap or robots.txt: a crawler may
  follow it to what it lists, but should not list it.

The term is in `?term=` rather than `?q=`, because Matomo reads `q` as a site search on
every page view and would count page 2 as the same search again (see
[Matomo](#matomo)).

The page answers before the page tree, so a page whose slug is the same is hidden behind
it. A locale left out of the array has no results page, and its popup works as with the
page off.

## SEO

Per-page `<title>`, meta description, canonical, Open Graph, Twitter Card and
`hreflang` alternates are rendered in the layout (`<title>` and OG image via
[`HasDocumentMeta`](#hasdocumentmeta), hreflang via the per-locale URL map — see
[multilingual.md](multilingual.md#routing--urls)), plus a generated `sitemap.xml`.
When multilingual, the sitemap lists one `<url>` per record per locale it has a
routable slug translation for, each with `<xhtml:link>` hreflang alternates to
its sibling locale URLs — mirroring the language-switcher links in the layout.

### Pluggable sitemap

The template's `sitemap.xml` covers the page tree **and every registered
[content type](content-types.md)** automatically (each item under its overview page,
one URL per locale). Nothing to configure — `config('leap.content')` is the source.

For models outside that registry, `config('leap.sitemap.models')` still merges any
`NickDeKruijk\Leap\Contracts\Sitemapable` model via the `Sitemap` helper:

```php
// config/leap.php
'sitemap' => ['models' => [
    App\Models\Page::class,
    App\Models\Service::class,
]],
```

`Page` implements `Sitemapable` out of the box. A model that uses
[`HasLocaleRouting`](multilingual.md#haslocalerouting) gets a default implementation for
free — just add `implements Sitemapable`. A model that builds its own entries can use
`Sitemap::entry($loc, $lastmod, $alternates)`, which returns the exact array shape, so
static analysis accepts the collection as well. Missing or non-`Sitemapable` classes in the
config are skipped. When the config is empty the sitemap route falls back to a
page-tree-only sitemap, so existing sites are unaffected.

### robots.txt

`php artisan optimize` writes `public/robots.txt` from `config('leap.robots')` and
`resources/views/robots.blade.php` in the package. Not a file in git, because the line
it is really there for is the absolute URL of the sitemap, and that address differs per
environment. A file, because a web server serves a file with a 200 whatever its config
does with PHP.

So a deploy script that runs `optimize` needs nothing more, and the file belongs in
`.gitignore`:

```gitignore
/public/robots.txt
```

A deploy that does not run `optimize` runs `php artisan leap:robots-write` instead.

That `.gitignore` line is also what tells leap the file is its own, because a
`robots.txt` written by hand is in git and leap's never is. With it, leap replaces
whatever is there. Without it, only a missing file, the `User-agent: *` / `Disallow:`
file Laravel's skeleton ships, or one that already says what leap would write; a
`robots.txt` written by hand is left alone.

The file holds directives and nothing else. Anyone can read it, so it names no software
and says nothing about the site beyond what crawlers need: a staging copy gets
`Disallow: /`, not a comment explaining why. So is a project with a route of its own on
`/robots.txt`: a file would be served before PHP is reached and that route would never
run, so leap writes none.

It says what the config says:

| Key | Default | What it does |
| --- | --- | --- |
| `enabled` | `true` | `false`: `optimize` writes nothing and removes a file it wrote earlier. `/robots.txt` is then whatever `public/` holds, or a 404. |
| `disallow_all` | `APP_ENV !== 'production'` | `Disallow: /` and no `Sitemap:` line. Override with `LEAP_ROBOTS_DISALLOW_ALL`. |
| `disallow` | `[]` | Paths kept out of the crawl. Repeated in every group. |
| `sitemap` | `'sitemap'` | A route name, a literal URL, or `false`. A name nothing answers to leaves the line out rather than pointing at a 404. |
| `ai_crawlers` | `'allow'` | The crawlers behind the answer engines (GPTBot, ClaudeBot and the like). `'allow'` gives them no group of their own: `*` already lets them in. `'disallow'` names them in a group with `Disallow: /`, which keeps them out while search engines stay. `'omit'` is the same as `'allow'`. |

A few things about this go wrong without a word, which is what `php artisan leap:robots`
is for. It prints what a crawler gets and reports these:

- **A hand-written `public/robots.txt`.** Leap leaves it alone, so nothing it renders is
  served. Delete it and run `optimize`.
- **No file of leap's yet.** Said, not failed on, because `--check` may run in a deploy
  before `optimize` has. If it stays that way, the deploy does not run `optimize`.
- **A route of your own on `/robots.txt`.** Leap then writes no file and your route
  answers. Set `enabled` to `false` to say that is what you meant.
- **`disallow_all` is on outside production.** A staging copy is the same site to a
  crawler and gets picked as the canonical one often enough to matter, so it defaults to
  closed. The other side of that: an `APP_ENV` that is not quite `production` takes the
  live site out of the index, silently.

`leap:robots --check` fails on a hand-written file and on a production site that
disallows everything, and is meant for a deploy.

Note what `Disallow` does and does not do: it forbids crawling, not indexing. A URL that
is linked to somewhere can still be listed without a snippet, and a crawler that may not
fetch the page never sees an `X-Robots-Tag: noindex` either. To get a staging URL back
out of an index, allow crawling and send that header. To keep people out, use HTTP auth
in the web server.

Publish the view to change what leap writes:

```bash
php artisan vendor:publish --provider="NickDeKruijk\Leap\ServiceProvider" --tag=leap-views
```

## Preview

The `Page` module and every generated content module implement
[`Previewable`](modules-and-resources.md#previewing-a-record-on-the-frontend), so the
editor's preview button renders their records through the same views their live routes use:
`page` for a page, `item` for a content item (via `PageController::previewItem()`, which
recovers the type from the class and hands the item its overview page as `$parent`).

`HeadServiceProvider` adds `noindex, nofollow` to a preview on top of the
`X-Robots-Tag` on the response.

A preview relaxes no scope: the record is fetched by id, so a switched-off page still
answers 404 on its own URL, stays out of the menu and stays out of the sitemap while its
preview is open. `tests/Feature/PreviewTest.php` asserts that.

## Cookie consent

Configured under `leap.consent`. The banner, the cookie table, the CSS and the JS all
ship **with the package**, not as template stubs — a fix to something that has to hold up
legally should reach every site through `composer update`, not leave each one on its own
frozen copy.

### The registry is a manifest, not decoration

`leap.consent.categories` declares, per category, which services the site uses and which
cookies each one sets — with **purpose, retention and provider**. That has to be written
by hand: a scanner can see that a cookie exists, but never what it is *for* or how long
it is kept, and those are precisely the things a privacy statement must state.

Two things then keep it honest:

- `@include('leap::cookie-table')` renders the registry on the privacy page, so the page
  cannot drift away from the code.
- Tests measure the real site against it. **A cookie that turns up without being declared
  fails the build** — an integration cannot quietly start setting cookies and turn the
  privacy page into a lie. The two halves are set where each is visible: the package's
  `ConsentCookieDeclarationTest` reads the `Set-Cookie` headers of a request through the
  `web` middleware, which is everything the server sets; a cookie written by JavaScript
  appears in no header at all, so a site that loads such a script (Matomo, GA4) checks
  that half in its own browser suite.

### Names a visitor can recognise

The table is read by people who do not write code, so the name in it has to be the name
their browser shows.

- **`:session`** is filled in with `config('session.cookie')` when the registry is read.
  The session cookie's name is per project, and config files cannot read each other — they
  load alphabetically, so `leap.php` is parsed before `session.php` exists — so it is a
  placeholder here and a real name (`acme-session`) in the table.
- **An asterisk** stays where a name genuinely varies: Matomo's `_pk_id*` ends in a part
  that differs per site. The table then renders one sentence
  (`leap::consent.wildcard_note`) explaining what the asterisk stands for, and renders
  nothing when no declared name contains one.

Add a service and the registry's fingerprint changes, which **expires the consent already
given**: it covered what was on the table at the time, and no longer does.

### Nothing loads before it is allowed

The rendered HTML is the same for every visitor and can never contain a tracker or an
`<iframe>`: nothing about it depends on what someone has consented to. Anything that
needs permission is parked in a
`<template data-consent="analytics">`, which the browser parses but does not run — no
script executes, no request goes out, not even for an external `src`. `consent.js` clones
it into the page once that category is granted, recreating the `<script>` elements so
they actually run.

That is why the template needs to know nothing about GA4, Meta or Hotjar: an editor pastes
the vendor's own snippet into the `scripts_<category>` setting and it works unchanged.
`html_head` renders before `</head>` and is for code that needs **no** consent — a tracker
in there runs outside the consent system entirely.

> ⚠️ `html_head` and `scripts_*` are executed unescaped. That is an XSS hole for anyone
> who can reach the settings module; restrict it to the superuser role.

### Matomo

Supported directly (`leap.consent.matomo`) because its cookieless mode is genuinely worth
having: with `requireCookieConsent` it measures **every** visitor without setting a cookie,
so the cookie law is never triggered and the people who refuse still show up in the
figures. Consent only switches its cookies on, for better numbers. Nothing else can do
this — GA4 and the rest belong behind consent in a `scripts_*` slot, or in a tag manager
with [Google Consent Mode](#google-consent-mode).

This is not a free pass: cookieless Matomo also needs IP anonymisation on, no sharing with
third parties, and a processing agreement. Those are settings in Matomo and paperwork, not
code.

Two things load no page, so the snippet in the layout hears of them through a browser
event instead:

- **`page:view`**: an address that changes with `pushState`. The tag filter sends one for
  each filter picked, cleared or stepped back to. Anything a project adds that changes the
  address the same way (a panel, a modal) sends it too:
  ```js
  document.dispatchEvent(new CustomEvent('page:view', {
      detail: { url: location.href, title: document.title, referrer: previousUrl },
  }));
  ```
  GA4 counts these history changes by itself (enhanced measurement, "page changes based
  on browser history events"), so nothing is sent to it, or it would count each one twice.
- **`site-search`**: the live search sends the term and the number of results on every
  change. Matomo gets the term someone stops at as a site search (`trackSiteSearch`), once
  the field has been still for 1.5 seconds or when the visitor leaves for a result, not
  every prefix typed on the way. Site Search has to be switched on for the website in
  Matomo, or the searches do not reach its report. The terms are free text a visitor
  typed, which the privacy statement can mention under statistics.

The results page (see [Search](#search)) counts its first page as the site search
instead of a page view, and the pages after it as page views. The popup drops the term
it was still waiting to report when Enter or "Show all" takes the visitor there, so a
search is counted once.

### Google Consent Mode

For a site whose trackers run in Google Tag Manager or gtag.js, and which a marketing
agency manages there. The tag manager then loads for every visitor, and each tag in it
decides by the consent state what it may do: Google's own tags measure without cookies
until consent is given, and a tag such as Clarity is set in the tag manager to require
`analytics_storage`. Map each optional category to the consent types it grants:

```php
'consent' => [
    'google' => [
        'analytics' => ['analytics_storage'],
        'marketing' => ['ad_storage', 'ad_user_data', 'ad_personalization'],
    ],
],
```

and include the view in the `<head>`, **before** the tag manager's snippet:

```blade
@include('leap::consent-google')
{!! setting('html_head') !!}
```

It sets every mapped type to `denied` (or `granted` with `default` at `granted`), then
sends a visitor's earlier choice straight away, read from the consent cookie, so no tag on
any page starts on the default by mistake. A new choice reaches the tags through the
`consent:change` event. With consent switched off, or without `google`, it renders
nothing and the tag manager runs as before.

The categories still declare the cookies the tags set, for the cookie table and the
fingerprint. Those are set by scripts, so they are checked in a browser, not by
`ConsentCookieDeclarationTest`.

### Leaving out an example category

The package's config ships example categories: `analytics` with Matomo, and `embeds` for
YouTube and Vimeo. A published `config/leap.php` is merged into the package's config key
by key, so a category left out of it is still there. Set it to `false` to drop it:

```php
'categories' => [
    'embeds' => false,
    'analytics' => [
        'services' => [/* replaces Matomo: a list replaces the package's list whole */],
    ],
],
```

### Shortening the accept label

The shipped labels say "Alles accepteren" and "Accept all". Shorten that to "Toestaan" or
"Allow" and the closed banner reads better, but the preferences panel stops making sense:
"Toestaan" and "Keuze opslaan" side by side say nothing about which of the two ignores the
switches you just set.

So the open panel may use a label of its own. Add `accept_all` to the project's override in
`lang/vendor/leap/{locale}/consent.php` and the button reads it once the panel is open:

```php
'accept' => 'Toestaan',      // closed: the only way to say yes
'accept_all' => 'Alles toestaan', // open: next to "Opslaan", so it has to say "alles"
```

Leave the key out and both states read `accept`, which is right for a label that already
says "all".

### The banner is a bar, never a wall

No backdrop, no focus trap, no scroll lock: a visitor who ignores it can read and use the
entire site, and nothing optional loads until they say so. Refusing is one click, exactly
like accepting, and nothing is pre-ticked.

This is not politeness. A banner that holds the content hostage until someone chooses is a
cookie wall, and consent given to be rid of a barrier is not freely given — which makes it
worthless, and the site no better off than with no banner at all.

### Switches

| Key | |
|---|---|
| `enabled` | `false` = no banner at all. Every category falls back to `default`. |
| `default` | What a category is worth when nobody was asked: `denied`, or `granted` to knowingly skip the question (not GDPR-proof — a deliberate choice). |
| `granular` | `true` = a preferences screen per category. `false` = accept all / refuse. All-or-nothing is fine with **one** optional category — a screen with a single switch is theatre — but with several distinct purposes a visitor is entitled to refuse the marketing and keep the analytics. |

`window.consent.has('embeds')` answers in every configuration, banner or no banner, so
gated code stays on a single path and never has to ask whether consent exists at all.

### Switched off

With `enabled` false, for a site without trackers or one whose banner comes from
somewhere else (a tag manager, say), `leap::consent-banner` renders no markup and prints
one line:

```html
<script>window.leapConsent = {"enabled":false,"default":true,"categories":[]};</script>
```

That is how `consent.js` learns the configured default. `has()` answers with it for every
category, so with `default` set to `granted` the `scripts_*` slots and Matomo's cookies
load for everyone, and with `denied` nothing gated ever loads.

`grant()` and `revoke()` do nothing while consent is off: no cookie is written, no
`consent:change` is sent. There is no choice to store, because `has()` would not look at
it.

Two things to know:

- A project that published its own `consent-banner.blade.php` before 1.19.5 does not print
  that line, and `has()` answers `false` there whatever the default is. Add the `@elseif`
  branch from the package's view, or publish it again.
- The line is an inline script. Under a Content-Security-Policy without `'unsafe-inline'`
  it needs the same allowance as the one the banner prints when consent is on.

### Video

The template's `video` section never contacts YouTube or Vimeo before a visitor asks to
watch. The poster is fetched from the provider once, on the server, and stored on the
public disk; the player is an `<iframe>` built in the click handler. YouTube loads from
`youtube-nocookie.com`, Vimeo with `dnt=1`.

`video_id` takes the id or the whole link, whichever the editor has at hand:
`youtube.com/watch?v=…`, `youtu.be/…`, `/embed/`, `/shorts/` and `/live/` on YouTube,
`vimeo.com/…` and `player.vimeo.com/video/…` on Vimeo. `NickDeKruijk\Leap\Classes\Video`
reads the id out of it when the video is used, so a link that is already stored works as
well. An unlisted Vimeo video (`vimeo.com/123/abc456`) keeps its hash, which its player
and its poster need.

What a click on the poster does depends on `enabled`:

| `enabled` | |
|---|---|
| `true` | With `embeds` granted the video plays. Without it a notice names the provider and offers "Load video" (this one video) and "Always allow" (grants `embeds`). |
| `false` | The video plays, on that one click. The notice is not rendered: "Always allow" would have nothing to remember. A line under the video names the provider (`Video from YouTube`), so it is clear where the video comes from before the click on the play button, which is the informed act. |

The `false` row and the line under the video come with leap-template 2.5. The template
also offers its `cookies` section (the cookie table) only while `enabled` is true: the
registry describes this consent system, and on a site that arranges consent elsewhere the
table would describe something the visitor never sees. A page that already has the
section keeps rendering it.

### Public API

The banner's markup and class names, and `window.consent` (`has`, `grant`, `revoke`,
`open`, plus the `consent:change` event), are public. Projects style the banner from their
own stylesheet — the package CSS is structural and reads the template's design tokens
(`--accent`, `--font-body`, …) for the rest — so **renaming a class breaks their
overrides**. Treat it as breaking and say so in the changelog. To replace the markup
outright: `php artisan vendor:publish --tag=leap-views`.

### Alpine

The banner's behaviour is `Alpine.data('leapConsent')`, registered by `consent.js`; the
cookie table's "change your choice" button is `Alpine.data('leapConsentReopen')`.

**Bundle `consent.js` before Alpine** — the template's layout already does. It is not a
hard requirement: `alpine:init` fires once and a listener added afterwards never hears it,
so `consent.js` checks whether Alpine is already there and, if it is, registers straight
away and puts the banner through `initTree` again. Getting the order wrong costs a second
walk of two elements rather than a consent banner nobody ever sees.

It is written this way so the banner runs under [Alpine's CSP
build](https://alpinejs.dev/advanced/csp), which a site needs if it wants to keep
`'unsafe-eval'` out of its Content-Security-Policy. That build parses the expressions in
the markup itself, and its grammar has no method shorthand in an object literal and no
access to anything on `globalThis` — so an `x-data` that calls `window.consent` cannot
work there. Both components are ordinary registrations and behave identically under the
standard build, so nothing is required of a site that is not using the CSP one.

A project that has published its own copy of `consent-banner.blade.php` keeps its copy,
and keeps working — but that copy will not survive a move to the CSP build until it takes
the same change.

## Content-Security-Policy

A generated site is **not** CSP-strict out of the box, and moving it there is a project of
its own. What the template does guarantee is that it is not itself in the way: none of its
own Alpine expressions names a global, which is the one thing the CSP build refuses
outright. A test in `leap-template` fails the build if one creeps back in.

What a site still has to do, in the order the work actually falls:

1. **`script-src` needs `'unsafe-eval'`, or Alpine's CSP build.** The standard build
   evaluates every directive expression with the `Function` constructor. The
   [CSP build](https://alpinejs.dev/advanced/csp) parses them itself — its grammar covers
   object literals, comparisons, ternaries, assignment and calls with arguments, and stops
   at arrow functions, template literals and anything on `globalThis`.
2. **Alpine comes from Livewire here.** The template renders `<livewire:search />`, so
   `@livewireScripts` supplies Alpine and it is the standard build. `livewire.csp_safe`
   swaps it for the CSP one, at roughly 120KB — and applies the same grammar to every
   Livewire component the project writes afterwards. A site that drops the search
   component can load Alpine on its own instead and pay nothing.
3. **`'unsafe-inline'` is the harder half**, and it is separate from all of the above. The
   layout has inline `<script>` blocks of its own, and `setting('html_head')` and
   `setting('scripts_<category>')` exist precisely so an editor can paste a vendor's
   snippet — which a nonce cannot cover without rewriting what they pasted.

Worth doing in report-only first: `Content-Security-Policy-Report-Only` with a collector
behind it measures what a policy would break before it breaks it. Note that a report-only
policy is inert in Chrome and Safari without a `report-uri` or `report-to`, and that
`frame-ancestors` is ignored in report-only entirely — so the directives that are ready
belong in an enforcing header alongside it, not in the one being measured.

## Caching

The page tree is memoized per request (`once()`); there is no persistent cache to
invalidate. See [caching.md](caching.md).
