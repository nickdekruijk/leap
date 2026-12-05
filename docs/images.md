# Images

Leap can serve resized copies of the images on the filemanager disk: a `srcset` that hands
a phone a 600px file and a desktop a 1920px one, in webp, without anything being generated
until it is asked for.

It is **off by default**. Turn it on in `config/leap.php`:

```php
'images' => [
    'enabled' => true,
],
```

Then link the directory the copies are served from:

```bash
php artisan storage:link
```

That is enough — leap defines its own `leap-images` disk (rooted at
`storage/app/leap-images`) and registers the link `storage:link` makes from `public/img`
to it, so nothing has to be added to `config/filesystems.php`.

The copies live in storage rather than in public because they are a cache that has to
outlive a deploy. A release-based deploy builds a new `public/` every time, which would
throw away every size of every image on the site and regenerate them one visitor at a
time. In a directory of their own rather than in `storage/app/public`, because that one is
already linked as `public/storage`, and every copy would then answer at
`/storage/img/…` as well as at `/img/…`: one picture, two addresses.

**A deploy therefore has to run `php artisan storage:link` as well**, since the new release
needs the link. Without it nothing breaks: the web server misses, and `ImageController`
answers out of storage, which is what happens for the first request of any URL anyway. It
is only slower, and slower in a way nothing reports, so plain `php artisan leap:images`
checks the link and says when it is missing or when something else is standing in its
place.

## Using it

```blade
<x-leap::responsive-image :media="$page->mediaFor('header')->first()" sizes="100vw" eager />

<x-leap::responsive-image
    :media="$photo"
    :widths="[600, 900, 1200]"
    :fallback="900"
    sizes="(max-width: 550px) 100vw, 50vw"
/>
```

The component prints the `srcset`, the `sizes` you give it, the intrinsic `width`/`height`
(so the layout does not jump when the picture arrives), the alt text, and
`object-position` when a focus point is set in the file manager. An SVG — or anything else
that is not a bitmap — is served as it is, without a srcset.

Or address it yourself:

```php
$media->url(1200);           // /img/1200/photos/office-a1b2c3d4.jpg.webp
$media->url();               // the original
$media->srcset([600, 1200]); // "…600w, …1200w"

$model->mediaImage('header', 1200);
$model->mediaSrcset('header', [600, 1200]);

Leap::image($path, 1200);    // by path, for images with no Media row
```

Everything falls back to the URL of the file itself when there is nothing to resize — the
feature turned off, an SVG, a preset that does not exist. Printing one of these is always
safe.

## Media links follow the model

What `mediaFor()` reads is a row in `leap_mediables` linking a model to a file. `HasMedia`
deletes those links when the model itself is deleted, so nothing is left pointing at a
record that is gone.

A soft deleted record keeps its links, because it can be restored and has to come back with
the gallery it was deleted with. They go on a `forceDelete()`, and on a plain `delete()` of
a model that does not soft delete at all.

```php
$page->delete();      // soft deleting model: links stay, restore() brings them back
$page->forceDelete(); // links go
$tag->delete();       // no soft deletes on this model: links go
```

The Media row itself stays either way. The file is still on disk, and a media row with no
links left is exactly what the file manager needs in order to let you delete it.

A mass delete fires no model events, so nothing can see it:

```php
Page::where('archived', true)->delete();               // links stay behind
Page::where('archived', true)->cursor()->each->delete(); // links go
$page->detachAllMedia();                                 // or by hand
```

The same goes for a truncate, a raw query, and an import that renumbers. `leap:media`
cleans up after all of them.

## How a URL works

```
/img/1200/photos/office-a1b2c3d4.jpg.webp
     │    │             │        │   └── the preset's output format, appended
     │    │             │        └── the original's own extension
     │    │             └── the first 8 characters of the file's sha256
     │    └── the path of the original on the filemanager disk
     └── the preset
```

The source tree is mirrored once per preset, with the hash on the file rather than around
it. A directory per hash would be a directory per file per preset, and an empty one left
behind every time a copy goes.

The first request for that URL finds no file, falls through to PHP, and leap generates the
copy, writes it to `public/img/…` and returns it. Every request after that is answered by
the web server straight off disk — PHP is not involved at all.

**The hash is the point.** Replace an image with a different one under the same name and
every URL pointing at it changes, so nothing anywhere is still holding the old picture:
not the file on disk the web server serves without asking, not the browser, not a CDN.
There is no cache to clear, no invalidation to remember, no `--force` to run after an
editor swaps a photo.

What that costs is copies of files that no longer exist, since nothing is ever overwritten
in place. Delete, rename or replace an image through leap and its copies are taken along
at once — the path and the hash they were made under are known exactly at that moment.
`php artisan leap:images --prune` sweeps up what happened out of leap's sight; monthly in
the scheduler is plenty.

A URL whose hash does not match the file gets a 302 to the one that does, which covers a
page rendered in the moment before a replacement.

### What a filename can contain

Every URL leap writes is encoded on the way out, so a file whose name holds a space, a
comma, a `#` or a `?` still produces markup that reads back the way it was meant. That
matters most in a `srcset`, which a browser splits on commas first and on whitespace
second: one comma in a filename turns two real candidates into three that do not exist,
the whole `<source>` is dropped, and the picture quietly falls back to the `<img>` with
nothing anywhere saying so.

The comma is encoded even though RFC 3986 allows it in a path, for exactly that reason.
Accented characters are left as they are, so what is asked for is byte for byte what is on
the disk. `NickDeKruijk\Leap\Classes\ImageUrl::encodePath()` does the work and is safe to
call on a path that is already encoded.

New files get a name that cannot cause it in the first place:
`leap.filemanager.slug_uploads` (on by default) runs the name of an upload, a rename and a
crop-as-new through `Str::slug`, keeping the extension, so `Zomer 2024, strand.jpg` is
stored as `zomer-2024-strand.jpg`. Turn it off to keep the names people upload; the
encoding above covers those either way, and nothing already on the disk is renamed.

Uploading a new version of an image is what `leap.filemanager.upload_replace` is for. An
upload with an existing name normally lands beside the old one as `name-1.jpg`, which is a
habit from when a resized copy was addressed by file name alone and replacing a file
therefore could not be seen. Set it to `true` and the upload writes over the old file,
keeping the same Media row, so every page already showing that image shows the new one.

It can also be a list of folders, relative to the disk, and the default is one:
`['static']`. In `static` and its subfolders an upload writes over a file of the same
name, everywhere else it makes the numbered copy. That is the folder for the fixed files a
site points at by name, such as its logos: an editor replaces `static/logo.svg` by
uploading a new `logo.svg` there, while a news photo that happens to share a name with an
older one still lands beside it. `false` makes the numbered copy everywhere. Writing over
always takes the update permission; without it the upload is the numbered copy.

**Files written from outside leap need `leap:images --sync`.** Upload or crop through the
file manager and leap keeps up on its own. Overwrite a file with an rsync, a deploy script
or a database import and nothing re-reads the Media row, so the pages go on printing the
old address — and the web server goes on answering it off disk without asking PHP anything
that would give it the chance to notice. `--sync` re-reads every image; run it after any
such write.

## Presets

Every width in `leap.images.widths` is a preset named after itself, which is why
`$media->url(1200)` works with no further configuration. It is also an allowlist: a URL
asking for a size that is not configured is a 404, so nobody can fill the disk one pixel
value at a time.

For anything the ladder does not cover, name it:

```php
'presets' => [
    'square' => ['width' => 600, 'height' => 600, 'fit' => 'cover'],
    'og' => ['width' => 1200, 'height' => 630, 'fit' => 'cover', 'format' => 'jpg'],
    'blurred' => ['width' => 1200, 'blur' => 40],
],
```

| Option | Default | Meaning |
| --- | --- | --- |
| `width` / `height` | — | The box. `height` may be omitted for a width-only constraint. |
| `fit` | `contain` | `contain` fits within the box keeping the ratio; `cover` crops to exactly it. |
| `quality` | `80` | 1–100. |
| `format` | `webp` | `null` keeps the source format. An array offers several: see [More than one format](#more-than-one-format). |
| `lossless_from` | `[]` | Source formats encoded losslessly. Costs five to eight times the bytes, so add `'png'` only where the images really are line art, UI or text on flat colour. |
| `upscale` | `false` | An original smaller than the preset is passed through, not blown up. |
| `blur` | `null` | 1–100. |
| `grayscale` | `false` | |

Two things are never resized: an **SVG**, which already scales, and an **animated GIF**,
which GD would flatten to a single frame. Both are served as they are. So is an original
above `max_source_pixels` (40 megapixels by default) — decoding it would want roughly
`width × height × 4` bytes and take the worker down with it.

## More than one format

`format` takes one encoding, or several. A string is what every copy becomes, as before. An
array is an ordered offer, best first:

```php
'defaults' => [
    'format' => ['avif' => ['quality' => 55], 'webp' => []],
],
```

`<x-leap::responsive-image>` then wraps its `<img>` in a `<picture>`, one `<source>` per entry:

```html
<picture>
  <source type="image/avif" srcset="/img/600.avif/pic-a1b2c3d4.jpg.avif 600w, …" sizes="100vw">
  <source type="image/webp" srcset="/img/600.webp/pic-a1b2c3d4.jpg.webp 600w, …" sizes="100vw">
  <img src="/img/1200.fallback/pic-a1b2c3d4.jpg" width="2000" height="1000" alt="…">
</picture>
```

Each format is the same preset asked for differently: `{preset}.{format}`, so `1200.avif`, and
lands in a directory of its own. It is a per-preset option, so a named preset can offer a different
set from the widths around it, and the allowlist is that preset's own list: `/img/1200.jpg/` on a
preset that offers only avif and webp is as much a 404 as `/img/9999/` is.

**Quality is per format, and wants to be.** AVIF reaches the same picture at a markedly lower number
than webp; carrying webp's 80 over would make the avif copy the *larger* of the two, which is the
whole point thrown away. Any key from `defaults` can be set per format.

**A lone URL takes the last entry.** `$media->url(1200)`, an og:image, a video poster: none of them
can negotiate. The list is best first, so the last is the most compatible, and that is what a single
address gets. Handing a scraper avif because it happened to be listed first is how a social preview
turns into a blank box.

**A second format costs nothing until something asks for it.** A browser downloads exactly one
`<source>`, and a copy is written on first request, so the ladder a visitor's browser cannot read is
never generated. Only `eager` warms everything up front.

**Give it a list, not a lone string, if you want a fallback.** `'format' => 'avif'` is one encoding
for everyone, so there is no `<picture>` and nothing underneath it: a browser without avif gets
nothing at all. `'format' => ['avif']` is the same single format *offered*, with the `<img>` beneath
it in the source's own format. The list is what buys the safety net.

Formats the driver cannot encode are skipped when a lone URL picks its format too, so a list of
nothing but avif on GD resolves to the source format rather than to `.avif` addresses no copy can be
written for. A lone `'format' => 'avif'` string is an explicit instruction and is left alone; the
route then serves the original unresized.

**A format the driver cannot encode is dropped from the markup**, not offered and served broken.
This matters more than it sounds: a `<picture>` commits to the first `type` it recognises and never
falls back to the `<img>`, so a `<source>` that 404s is a broken image with no second chance. What
the driver *can* do stays: on GD, `['avif', 'webp']` simply becomes a webp source and the fallback.
Which formats a driver has is a property of the machine, not of the driver's name: this package's
own CI turned out to run a GD that writes avif and an Imagick that does not, and
`Imagick::queryFormats()` lists avif on builds that then fail to encode it. So there is no rule to
quote here, only a thing to check on the machine that will serve the site:

**Ask the process that serves the site, not the one on the command line.** `php artisan tinker` runs
under the CLI binary, and CLI and PHP-FPM routinely load different extensions from different ini
files: a server whose CLI reports no avif can be serving avif all day. Trusting the terminal here
gets you a false negative and a format you switched off for no reason.

So ask over HTTP. Request a URL for the format and look at what comes back:

```bash
curl -sI 'https://example.com/img/900.avif/photos/office-a1b2c3d4.jpg.avif' | grep -i content-type
```

`image/avif` means the web process encoded it. Anything else, usually the original's own type, means
it could not, and the `<source>` is being left out of the markup exactly as intended. Checking the
rendered page works too: no `type="image/avif"` in the HTML is the same answer.

`ImageResizer::supports('avif')` is the predicate the package itself uses, so it is the right thing
to call from a route or a controller. From `tinker` it only tells you about the CLI.

Many GD builds have no avif encoder, and Imagick is the usual answer where that is the case.
Set it the way Laravel does, and this package follows:

```ini
# .env
IMAGE_DRIVER=imagick
```

That is `config('images.default')`, which Laravel's own `Image` facade reads too, so one
setting covers both.

`config('image.driver')` — intervention/image-laravel's key, holding a driver classname — is
still read, and **it wins where both are present**. Not the other way around: `images.default`
answers `gd` on an app that never chose one, since that is the framework's own default, so
reading it first would move every site with an older `config/image.php` from Imagick to GD
without anyone asking. The older file can only have been written on purpose. A project that
wants the `.env` to decide deletes `config/image.php`.

### The fallback

The `<img>` inside the `<picture>` is reached only by a browser that matched no `<source>`. It gets
the preset's `fallback`: an **override on top of the preset itself**, addressed as
`{preset}.fallback`:

```php
'defaults' => [
    'format' => ['avif' => ['quality' => 55], 'webp' => []],
    'fallback' => ['format' => null],
],
```

Built on the preset rather than beside it, so `width`, `height` and `fit` come along. That is the
whole reason it is an override: a square preset whose fallback was a loose 1200 would hand a legacy
browser a different *shape* than every `<source>` above it, and the layout would jump on exactly the
machines least able to cope.

```php
'presets' => [
    'square' => ['width' => 600, 'height' => 600, 'fit' => 'cover'],
    // square.fallback is 600x600 cover too, in the source's own format
],
```

Narrow it where the full size is wasted on the few who land there:

```php
'hero' => ['width' => 2560, 'fallback' => ['width' => 1200, 'format' => null]],
```

Leave `format` alone unless you are sure. Forcing `jpg` flattens every transparent png onto black;
avif and webp both carry alpha, so this last step is the only one that can lose it.

Worth knowing for image search: Google indexes what is in the `<img src>`, not what is only in a
`srcset` or `<source>`. With a `<picture>` that is this fallback, so do not make it tiny.

With `format` a plain string there is no `<picture>`, no fallback preset and no change to anything:
the component emits the same `<img>` with the same ladder it always did.

## Deploying

The generated copies live in `storage/app/leap-images`, served through the link
`public/img` that `php artisan storage:link` makes, so:

- Add `/public/img` to `.gitignore`.
- Run `php artisan storage:link` in the deploy script. With a release-based deploy that
  shares `storage` between releases (zero-downtime on Forge), the copies made before a
  deploy are still there after it: there is nothing to generate after deploying.
- `php artisan leap:images --warm` is not a deploy step. It makes every width of every
  image, also widths no view ever asks for. It is for empty storage only: a move to
  another server without `storage/app/leap-images`, or after `--clear`. Limit it with
  `--preset` to the widths the site uses.
- Serve them with a long cache. Apache:

  ```apache
  <IfModule mod_expires.c>
      <LocationMatch "^/img/">
          ExpiresActive On
          ExpiresDefault "access plus 1 year"
          Header set Cache-Control "public, max-age=31536000, immutable"
      </LocationMatch>
  </IfModule>
  ```

  Safe by construction: the URL changes whenever the file does.

## leap:images

```bash
php artisan leap:images --sync              # re-read files written outside leap
php artisan leap:images --warm              # generate everything that is missing
php artisan leap:images --warm --preset=600 # one preset only
php artisan leap:images --prune             # delete copies nothing points at
php artisan leap:images --clear             # delete every generated copy
php artisan leap:images --prune --dry-run   # report without touching anything
```

`--warm` also re-measures dimensions, which corrects rows stored before leap read the EXIF
orientation of photos off a phone.

### Run it with the PHP the site runs on

`--prune` and `--warm` refuse to start when the image driver cannot encode a single one of
the formats the presets offer, and say so:

```
The image driver cannot encode avif or webp, which leap.images asks every preset for.
```

That is not a configuration mistake, it is the command line running a different PHP than
the site: a server on 8.5 with Imagick, a default `php` still on 8.4 without it. The site
keeps serving AVIF while artisan cannot see that AVIF exists, and every copy on disk then
reads as a layout leap does not write. Left to itself `--prune` deletes all of them and
`--warm` rewrites them at addresses the markup never asks for.

Check with `php -m | grep -i imagick`, and if it is missing there but the site is fine,
name the version: `php8.5 artisan leap:images --prune`. On Forge, the site's PHP version
and the server's CLI version are set in two different places, and a scheduled job runs on
whichever `php` resolves to. `update-alternatives --display php` shows which one that is.

## leap:media

```bash
php artisan leap:media                    # what is there, and what is orphaned
php artisan leap:media --prune --dry-run  # report what would be deleted
php artisan leap:media --prune            # delete links whose model is gone
```

A link whose model no longer exists is worse than untidy. The file manager counts the links
on a file to decide whether it is still in use, so an orphan makes that file undeletable
forever, with nothing on the screen able to say whose it is. And ids restart at 1 after a
`migrate:fresh`, so the next record to be given number 12 inherits the pictures of the one
that had it before.

The question it asks is only ever "is that record still there", asked without a single
scope: a soft deleted record counts as in use, and so does one hidden behind a global scope
of your own. Media rows are never touched.

A `mediable_type` naming a class this application does not have is reported and left alone,
because a renamed or moved model reads exactly like a deleted one:

```
App\Models\OldNews    12 links, no such model in this application
```

Rename it in the table, or, once you are sure the model really is gone, add `--unknown`.

## Remote disks

Point `leap.images.disk` at an s3 disk you define yourself in `config/filesystems.php` and
set `leap.images.eager` to `true`. Generating on the first request only works when the web
server can fail to find a file and hand the request to PHP; nothing can do that for a
bucket. Eager mode instead makes every copy in a queued job as soon as a file is stored or
changed, so it needs a running queue worker.

On a local disk, eager is a preference rather than a requirement: it moves the cost of the
first view off the first visitor, at the price of making sizes that may never be asked
for.

## Coming from nickdekruijk/imageresize

Step by step in [upgrading.md](upgrading.md#13--resized-images). The short of it: turn
`leap.images.enabled` on, copy the widths over from `config/imageresize.php`, convert
every `asset_resized()` in the views — that has to happen *before* `composer remove`, or
each one is a fatal error — and then drop the package, its config and `public/resized`.

The reason to bother: imageresize builds its cache path from the file's name alone, so a
replaced image keeps serving the old one until someone deletes the whole directory by
hand. That is the one thing it cannot be taught.
