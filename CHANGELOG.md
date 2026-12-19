# Changelog

All notable changes to `nickdekruijk/leap` are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.31.0] - 2026-12-19

### Added

- **Your own wording for translations.** `leap.ai.translate.instructions` goes into the
  prompt of the chat providers: `*` for every language, a locale for that one only. For a
  word list, brand names that stay as they are, or how to address the reader.
- **`leap.ai.<task>.effort`** for Claude models that think before they answer, such as
  `low`. Translating needs little of it, and it is slower and paid for.
- **A title that is missing in the language of the panel is shown in another one**, with
  that language next to it. A record written only in Dutch had an empty row in an English
  panel, and no name in the messages after adding or deleting it.

### Changed

- **A long page is translated in batches, at the same time.** Everything went in one
  request, which took a minute and a half for 22,000 characters, longer than most web
  servers wait. `leap.ai.translate.batch_size` (default `4000` characters) sets the size
  of a batch, `0` goes back to one request. DeepL is not affected.
- **A translation that fails is reported**, next to the message the editor already gets.

### Fixed

- **A translation that is cut off no longer fills in the source text.** When the reply
  was too long or left a field out, the original text went into the other language and
  looked translated. It is now refused: the editor says that translating failed and the
  fields stay as they were. `AiTask::translate()` throws a `RuntimeException`.
- **The Translate button works after switching the language tab.** It compared the source
  with the language the editor was opened in, so it stayed grey for the other one.
- **A slug is always translated.** A model sometimes left it in the source language,
  because the prompt asks to leave URLs alone.
- **Claude models that think before they answer work.** Only the first part of a reply
  was read, which for those models is not the answer, so it counted as empty.
- **What Roles keeps about a section is no permission.** Folding a section up stored
  `_closed` in it, and its order `_sort`, and both were read as if they were rights of
  the role. Nothing asked for them, so it changed nothing; the keys are now left out.

## [1.30.0] - 2026-12-17

### Changed

- **A role opens only what it names.** A role without a section for a module got the
  module's default permissions, so a module with `read` on by default, such as the
  filemanager or Not found, was open to every role that left it out. Such a module is
  now closed unless the role has full access. The defaults are only where the switches
  start in Roles. See `docs/upgrading.md`.
- **Users and Roles are for full access only.** A role that could edit users or roles
  could give itself any right. A resource of the project on the user model or on `Role`
  is too, unless it overrides `requiresFullAccess()`. Make sure there is a role with
  full access before updating, see `docs/upgrading.md`.
- **The dashboard, the profile and logging out are always open**, whatever a role says,
  and are left out of the permission list of Roles. Before, the profile section there
  carried the name of whoever was logged in.
- **Logging out has only the `read` permission.** Its `update` was never checked.
- **Previews and thumbnails work for every role.** The download route of the filemanager
  no longer asks for `read` on it, so media and file fields show their files to a role
  without rights on the filemanager. This is for a public disk; on any other disk it
  still asks for `read`. Choosing, browsing and uploading still need those rights, and
  the buttons for it are only shown with them.
- **The backup module refuses a folder inside the filemanager.** An archive is for full
  access only, and a role that could read the filemanager could download or move it
  there. The default folder is outside it. See `docs/upgrading.md`.

### Added

- **`protected $for_every_role = true;`** makes a module always open with its default
  permissions and leaves it out of the permission list of Roles.
- **A tooltip on the permissions of a role** says that a role opens only the modules
  added to it, that everyone has the dashboard, their profile and logging out, that users
  and roles are for full access only, and that choosing files needs the filemanager.

### Fixed

- **Full access stored as `1` or `"1"` counts everywhere.** A module for full access only
  compared it with `true`, so such a role, from an older seeder or added by hand, could
  not open the backup module.
- **The filemanager's download route refuses a path with a backslash.** The disk reads it
  as a slash, so a hidden file could be had under another name.
- **A role that opens no module gets a 403 after logging in**, not a server error, on a
  site without the dashboard and the profile in `leap.default_modules`.

## [1.29.0] - 2026-12-16

### Changed

- **A backup needs a strong password, by default.** The archive holds every user and
  form entry of the site, so a downloaded copy that gets lost should be unreadable. A
  password is now required, of at least 12 characters with an upper and a lower case
  letter, a number and a symbol, and the field says so. A password that is entered has
  to meet the rules even where it is optional. A server that can not encrypt a zip
  makes no backups while a password is required. See `docs/upgrading.md` to go back to
  an optional password.

### Added

- **`leap.backup.password`** sets the policy: `required` (`LEAP_BACKUP_REQUIRE_PASSWORD`),
  `min`, `letters`, `mixed_case`, `numbers` and `symbols`, all on by default. Plain
  options, so `config:cache` keeps working.

## [1.28.1] - 2026-12-16

### Fixed

- **The backup module sees a worker on a site with a redis cache.** The redis store
  hands a number back as a string, and the module only accepted an int, so every redis
  site was told that no queue worker was running while one was.
- **The backup module sees a worker started by `queue:listen`.** It runs a
  `queue:work --once` every round, which never loops, so it never left the note the
  module looks for. The note is now also written each time a worker looks for a job,
  which covers `composer dev` too.
- **Archives are cleaned up while the site is down for maintenance.** The hourly
  `leap:backups-prune` skipped a site in maintenance mode, a preview behind its secret
  link for one, so an archive with personal data stayed past its 24 hours until
  someone opened the module.

### Added

- **`LEAP_BACKUP_MYSQLDUMP`** sets the path to `mysqldump` per machine. On a Mac with
  Herd and DBngin PHP does not find it on its own; a full path in `.env` solves that
  without the path reaching the server.
- **The password field of the backup module has a fixed id**, `leap-backup-password`.

## [1.28.0] - 2026-12-16

### Added

- **A backup module, off by default.** With `LEAP_BACKUP=true` a role with full access
  makes an archive of the database, the files of the filemanager disk, or both, and
  downloads it. The archive is made by a queued job and shows its progress while it
  runs. It can have an AES-256 password, which is never stored. There is one archive at
  a time: a new one replaces the previous one after a confirmation. It stays 24 hours on
  the server at most and is then deleted by a cleanup Leap schedules itself. MySQL and MariaDB are
  dumped with `mysqldump` without the password on the command line, SQLite is copied,
  and tables like sessions and cache keep their structure only. Hidden files, `.env`
  included, and the resized images never go in. The module refuses when the queue runs
  on sync, when no worker was seen, when another archive is being made, or when less
  than `min_free_mb` (1 GB) would stay free on the disk. Making, downloading and deleting are logged. See `docs/backup.md`.
- **A module can be for full access only.** `protected $full_access_only = true;` leaves
  it out of the permission list of Roles and opens it only for a role with full access,
  whatever else a role was given. The backup module uses it.

### Fixed

- **Saving or copying a record syncs its media in three queries.** After 1.27.3
  `syncMedia()` still deleted and looked up per field, so a copy of a page with twenty
  image sections ran twenty deletes and twenty lookups. It now runs one lookup, one
  delete and one insert for all fields together, in a transaction, so a failure halfway
  no longer leaves a field without its media.
- **A long app name no longer pushes the login screen out of its box.** The logo kept
  `config('app.name')` on one line, so a name like "Associate Degree (AD) Electronic
  Music" made the header and the fields wider than the dialog. On the login, password
  and 2FA screens the name now wraps next to the logo. A name that fits looks as before.

## [1.27.3] - 2026-12-16

### Fixed

- **Saving a record attaches its media in one query per field.** `syncMedia()` inserted
  every attached file on its own, so saving a record with 19 photos ran 19 inserts into
  `leap_mediables`. The rows are now written in one insert per field, with the same
  order, sort and timestamps as before.

## [1.27.2] - 2026-12-11

### Fixed

- **A `json()` field shows its content in the editor again.** The editor took every array
  for a translatable value, looked up the active locale in it and found nothing, so a
  stored form opened as an empty field. Broken since 0.9.0. Nothing was lost: the content
  stayed in the database, in the CSV download and through a save of the record.

## [1.27.1] - 2026-12-09

### Fixed

- **A record saves with its own unique value again.** Since 1.27.0 a resource's
  attributes are shared for the request, and the editor's `rules()` filled in the
  `{id}` of a unique rule on the attribute itself. A first call without an id left the
  rule empty for good, so the record no longer counted as itself: saving a page failed
  with "The Slug has already been taken". The placeholders are now filled in on a copy.

## [1.27.0] - 2026-12-09

### Fixed

- **A user who logged in or uploaded a file can be deleted.** The `leap_logs` and
  `leap_media` tables pointed at the user with a foreign key that had no rule for a
  deleted user, so MySQL refused the delete with "Cannot delete or update a parent
  row". A new migration recreates both keys with `ON DELETE SET NULL`: the log entries
  and files stay and lose only who made them. The key is added without foreign key
  checks, so MySQL does not copy and lock a large log table to validate it.
- **The log of a delete names the record.** Next to the id, the context now holds the
  title the index shows, so a deleted record (or user) can still be identified.
- **A resource builds its attributes once per request.** `allAttributes()` called
  `attributes()` again every time, some fifty times for one render of the index, so a
  resource that fills a select from the database there (`Tag::all()` for a tag filter)
  ran that query fifty times on every click in the panel. The list is now kept for the
  rest of the request, and the editor reads its module's attributes the same way. A
  new request still starts from a fresh `attributes()`.
- **The passkey routes get the address check once.** `RestrictIp` was added to
  `passkeys.middleware` on every boot, so after `config:cache` it stood in the list
  twice. Harmless, as Laravel removes the duplicate, but the config no longer matched.

## [1.26.3] - 2026-12-08

### Security

- **The address allowlist answers before the login check.** With `leap.allowed_ips` set,
  a guest from another address got a redirect to the login screen on the panel's home
  and module pages instead of a 404, which showed where the panel and its login are.
  Laravel's middleware priority ran the session, the CSRF check and the login check
  before the address check; it now runs first, so such a request gets a 404 without a
  redirect or a session cookie, and a logout without a token a 404 instead of a 419.
  The panel's Livewire updates follow the same order.
- **The passkey routes are behind the allowlist too.** `/passkeys/...` and
  `/user/passkeys` live at the site root, outside the panel's routes, and answered
  every address. They now give a 404 outside the list, like the login screen.

## [1.26.2] - 2026-12-07

### Fixed

- **An account without a password can set one on the Profile screen.** The screen asked
  for the current password with every new one, so an account that signs in another way,
  such as a login of the host itself, could never set its first. Without a password the
  field for the current one is gone and a new password is enough. An account that has
  one still needs it.
- **The password fields are empty again after a change.** They stayed filled, so a second
  save checked the old password against the new one and failed.

## [1.26.1] - 2026-12-07

### Fixed

- **The consent banner's text** no longer has a dash in the middle of its sentence, in
  Dutch and in English.

## [1.26.0] - 2026-12-07

### Added

- **Google Consent Mode.** A site whose trackers run in Google Tag Manager maps its
  categories to consent types in `leap.consent.google` and includes
  `leap::consent-google` in the head, before the tag manager. The view sets the default
  to denied, sends a visitor's earlier choice straight from the consent cookie, and
  follows every new choice through the `consent:change` event. Without `google`, or with
  consent switched off, it renders nothing. See `docs/template.md`, "Google Consent Mode".
- **An example consent category can be left out.** The package's `analytics` (Matomo)
  and `embeds` categories stayed in a site's config however its published config read,
  because the two are merged key by key. `'embeds' => false` now drops a category from
  the banner, the cookie table and the fingerprint.

## [1.25.1] - 2026-12-05

### Fixed

- **`sections()` reads the media of a page once.** Every call ran the same `leap_mediables`
  query again, so a page that asks for its sections in more than one place (the body, a
  chapter list, a header) repeated it: five times on one article of a site, which Beacon
  reported as an N+1. The result is now kept per model instance, attribute and locale, and
  made again when the column changes. Every call gets its own copy of the sections, so a
  template that changes one does not change it for the next. Media attached to the model
  later in the same request show up on a fresh instance.

### Documentation

- **`leap:images --warm` is no longer a deploy step.** `docs/images.md` (Deploying) and
  `docs/upgrading.md` still said the copies live in `public/img` and start empty after a
  deploy. Since 1.11 they live in `storage/app/leap-images`, so with shared storage they
  outlive every deploy, and `--warm` only made every width of every image, also widths no
  view asks for. The docs now keep `--warm` for empty storage (a move to another server,
  or after `--clear`), limited with `--preset`. The help text of `leap:images --warm`
  says the same.

## [1.25.0] - 2026-12-03

### Security

- **Reordering and moving rows needs the update permission.** `sortableDone()` only
  checked read access, so a role that could only read a module could drag its rows
  into another order or under another parent. It now needs update, and refuses a move
  that puts a page under itself or one of its own children, which made the page
  unreachable.
- **Importing needs the create and update permissions, and only writes the columns
  `$allowImport` names.** The import button was hidden without them, but `import()`
  itself checked nothing, and the column mapping came from the browser: any column of
  the model could be written, without validation. The built-in Redirects module allows
  import, so a role with read access could add redirects. The rows of an import can no
  longer be set from the browser either; they come from the uploaded file.
- **The editor checks that a choice is one of the choices.** A select, radio, foreign,
  pivot or media field accepted any value the browser sent. Now a new value has to be
  one the field offers; a value the record already holds keeps saving. A tree field
  (the parent of a page) is no longer written from the form at all, since the form has
  no field for it: a page moves by dragging it in the index, and save as copy puts the
  copy next to the original. A page's slug is checked against the pages under the
  parent it really has. A section's `_view` is taken from its definition, or for a
  section without a view of its own from what was stored for that same section, also
  in a copy. Media in a section, and the related records an import attaches, are
  checked too: an id that does not exist, or that the field does not offer, is skipped.
- **A Livewire property the panel locks answers 403 when the browser sets it anyway.**
  Livewire throws `CannotUpdateLockedPropertyException`, which reached the error
  tracker as a 500. It is now mapped to a 403, which is not reported. This applies to
  every Livewire component of the site, not only to the panel.

### Fixed

- **The index of a model with a static `get()` no longer fails.** With no search, no
  ordering and no relations the index called `get()` on the model instead of on a
  query, and a model that defines its own static `get($key)`, like
  nickdekruijk/settings, received the list of columns as its key: "Array to string
  conversion" after clicking a column header a third time.
- **The filemanager no longer shows an error page on a path or name it did not offer.**
  The selected files and open folders can no longer be set from the browser; a file or
  folder that is not in the listing is ignored, a download path with a dot segment is a
  404, and renaming checks the file it renames, not only the new name. With nothing
  selected, renaming used to rename the open folder.
- **A selected file that is deleted elsewhere no longer breaks the filemanager.** Its
  size and date were read without checking it still existed.
- **Clicking a failed upload while it is still sending no longer breaks the
  filemanager.** A late progress update brought the row back without its name.
- **Renaming with an empty name shows a message instead of an error page.**
- **Renaming a file to `folder/name.jpg` opens that folder with the file selected.**
  The file was moved, but the folder stayed closed and the selection pointed at a file
  that was no longer there.
- **An upload that arrives without a file is marked as failed.** The row stayed at its
  last progress and the filemanager kept waiting for it.
- **Sorting or filtering on a column the index does not show is ignored.** Both took
  any name the browser sent, and a name the module does not have was an error page.
  The columns are the ones `indexAttributes()` returns, so a module that overrides it
  can still sort and filter on what it adds.
- **The media and file buttons of the editor ignore a field the form does not have**,
  and a file path the file browser did not list.
- **The import screen opens for a module that imports into a rich text or code field.**
  Those fields read a property only the editor has.

## [1.24.3] - 2026-12-03

### Fixed

- **Uploading many files at once no longer fails.** The filemanager started every file
  of a selection or drop at the same moment, and each file costs two method calls that
  Livewire sends in one request. From 26 files that request went past Livewire 4's
  `payload.max_calls` (50), and the upload failed with a `TooManyCallsException` (forty
  files was eighty calls). Files are now uploaded three at a time, the next one starting
  when one is done, so a request carries at most nine calls however many files there
  are. A file too large to upload waits for its error to come back before the next
  starts, so a pile of those cannot add up in one request either.

## [1.24.2] - 2026-12-03

### Fixed

- **Saving without changes no longer reports empty fields as updated.** The editor wrote
  every empty field as `null`, also when the column was already empty. On a translatable
  column that still held `NULL`, spatie/laravel-translatable stores that as `{"en":null}`,
  so a record that was seeded or imported said "HTML title updated" on a save that changed
  nothing, wrote the row and moved `updated_at`. An empty field that was already empty
  (`NULL` or `''`) is now left as it is. Emptying a filled field still clears it, and a
  new record still writes its empty fields as `null`.

## [1.24.1] - 2026-12-02

### Changed

- **The page title joins the title and the site name with a hyphen.** `documentTitle()`
  gave `About us — Acme`; it now gives `About us - Acme`, the separator most sites use and
  the one Google shows when it rewrites a title. A custom `html_title` is still used as is.

  A site made with leap-template before 2.7.5 has a `tests/Feature/SeoTest.php` that expects
  the em dash; change `'Over ons — Acme'` and `'Home — Acme'` there to a hyphen.

## [1.24.0] - 2026-11-27

### Added

- **A closed section says what it holds.** A record with many sections was a list of
  section names: "Text" six times over. A closed section now shows the fields marked
  `->sectionTitle()`, and otherwise the first text in it, without markup and cut to one
  line, with the first image of the section beside it. A closed section takes one line,
  so about twice as many fit on the screen. A section switched off with an `active`
  field is struck through, like a row in the index.
- **A section can be added anywhere in the list, and duplicated.** On hover a row shows
  Insert beside Duplicate and Delete. Insert adds a section right above the row, and a
  line shows where it will go. Sections could only be added at the end and dragged up
  from there. The wide select under the list made way for an "Add section" button.
  Duplicate puts a copy right below a section, with its media.
- **`Section::divider()`** marks a section that structures the ones below it, such as a
  tab or a chapter. In the editor it becomes a heading in the list, the sections up to
  the next divider are its group, the group can be folded away, and a folded divider
  takes its group along when it is dragged. Nothing changes in what is stored or
  rendered on the site. See [sections](docs/sections.md#dividers).
- **A section can be edited in a modal.** A closed section has an Edit button that opens
  its fields in a modal. `->inModal()` on a sections attribute, or `leap.sections.modal` for
  all of them, goes further and keeps the list a list: every section is one line, and a
  click on it opens the modal. Done keeps the changes in the form,
  Done and save saves the record, Cancel puts the section back as it was. The buttons
  stay at the top while the fields scroll, rich text in the modal opens straight away,
  and its toolbar and status bar stay in view while a long text scrolls. See
  [sections](docs/sections.md#editing-in-a-modal).
- **`leap.sections.collapsed`**, see Changed.

### Changed

- **A record with more than two sections opens with them closed.** A section somebody
  opened or closed keeps that state, and a section that was just added is open. Set
  `leap.sections.collapsed` to `false` to open every section nobody closed, as before.
  A published `config/leap.php` does not have the key and gets the new default. On by
  default on purpose: it changes the editor, not the site, and stores only view state.
- **The backdrop of a TinyMCE dialog is dark**, like the panel's own modals, where
  TinyMCE lays a white haze over the page.

### Fixed

- **Opening or closing a section is no longer a change to the record.** The state is
  stored with the record, so closing a section raised the unsaved changes question, and
  saving it showed "updated", moved `updated_at`, wrote a log entry and fired the
  model's events. It is still stored, so the list looks the next day the way it was
  left, but without any of that: a save in which nothing else changed says there were
  no changes.
- **A rich-text field cleans up after itself.** Dropping back to its preview after a save
  took the editor off the page and left it in TinyMCE's own list, and every time the file
  browser was opened from a rich-text field a listener stayed behind, so a file picked
  later, in that field or another, was also handed to every dialog that had asked before.
  There is one pick at a time now, a field taken off the page stops listening to the
  editor's events, and one taken off while TinyMCE is still loading is not started.
- **Looking at another language tab is no longer an unsaved change.** The label of a
  closed section is rebuilt in the language the editor shows and travels with the form,
  so switching tabs was enough to be asked about changes nobody made.

## [1.23.0] - 2026-11-27

### Added

- **Rich text can be filtered when it is saved.** TinyMCE cleans what is typed into it,
  but that happens in the browser, and a request sent straight to the panel skips it.
  The site prints rich text as it is stored, on the same origin as the panel, so a
  script saved by an editor runs for an administrator who looks at the page. With
  `leap.tinymce.sanitize` on, a rich-text value is filtered on the server before it is
  stored, in sections and per locale as well: scripts, event handlers and `javascript:`
  links go, and so does an iframe from a host that is not in
  `leap.tinymce.sanitize_iframe_hosts`. A CSV import is filtered the same way. What
  TinyMCE writes by default stays, and `leap.tinymce.sanitize_allow` adds what a site
  uses beyond that. What is stored is always the HTML the filter wrote, never what was
  sent, so the first save of a record rewrites its rich text in the filter's notation
  (`é` for `&eacute;`, `<br />` for `<br>`) without changing what it says. Both quotes
  are a code in that notation (`&#34;`, `&#039;`); a mail address, a `+` and a `=` are
  written as they are. Code that takes the text out of rich text decodes it with
  `html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5)`. An address is
  read the way a browser reads it, so a space around it or in a file name does not cost
  a link its `href`. Off by default, and it needs PHP 8.4 and
  `composer require symfony/html-sanitizer`, 7.4 or later. See
  [attributes](docs/attributes.md#filtering-rich-text).
- **`php artisan leap:sanitize` shows what the filter would remove.** It reads every
  rich-text field of every module, sections and translations included, and lists what
  would go, how often and in which records, what would stay but be written differently,
  and where a tag is left open at the end of a value; `--show=Page:12` prints one record
  before and after. It writes nothing. Run it before turning the filter on, and to see
  whether something is stored that should not be.

### Security

- **A role name can no longer run script on the dashboard.** The line "You are logged
  in as" was written with `@lang`, which does not escape its replacements, so a role
  named `"><img src=x onerror=alert(1)>` ran script for every user with that role.
  Whoever may edit roles could reach other administrators that way. The line is escaped
  now. Found in a penetration test by Reqon.
- **The click-to-edit preview of a rich-text field no longer runs what is stored.** The
  preview put the stored HTML into the page as it was, so an `<img onerror>` saved in a
  page ran for every editor who opened the record, without a click. TinyMCE cleans what
  it loads, the preview did not. It goes through DOMPurify now, loaded from
  `leap.tinymce.dompurify_cdn`. Until that script has loaded, or when it does not load,
  the preview shows the text without its markup. An embedded iframe is no longer shown
  in the preview, only in the editor.
- **TinyMCE 8 instead of 7.** The open source build of TinyMCE 7 no longer gets security
  fixes, and 7.9.3, the last one, runs script from stored content through the media
  plugin (CVE-2026-116675). The fix is in 8.9.3 and later. See Changed below.
- **The `aria-label` of an input is quoted.** It was written without quotes, so a label
  of two words became a label of one word and a stray attribute. Labels come from
  `app/Leap`, so nothing could be injected, but a label built from a record could have.
  A radio button is named after its own option again, not after the field.

### Changed

- **`leap.tinymce.cdn` defaults to `null`, which loads the TinyMCE that Leap was tested
  with: the latest 8.x.** A URL of your own still wins. A published config that holds
  the old default (`tinymce@7`) follows along as if it were `null`, so there is nothing
  to do after `composer update`; composer prints a line as long as that old value is
  in `config/leap.php`, and setting it to `null` makes the line go away. To stay on 7,
  set an exact version such as `tinymce@7.9.3`. The language pack stays on `langs7`:
  the Dutch `langs8` has empty labels. TinyMCE 8 drops HTML comments that hold HTML;
  set `allow_html_in_comments` in `leap.tinymce.options` to keep them. See
  [upgrading](docs/upgrading.md).
- **`alpine-autosize` is loaded as `@1`** instead of `@latest`, which would also follow
  a new major.
- **The cookie table escapes the service names it fills into "sets no cookies".** The
  line itself is still printed as it is, so a link in a translation of it keeps working.

## [1.22.2] - 2026-11-26

### Fixed

- **A reopened consent banner shows the choice that was made.** After "Accept all" the
  switches on "Change cookie preferences" were all off again, because the banner never
  read the stored choice. Saving without touching them then revoked everything without a
  word. The switches now follow the stored choice, on first load and on every reopen.

## [1.22.1] - 2026-11-25

### Changed

- **The mail with the two factor code takes the mail theme of the site.** It was a bare
  HTML fragment without a layout; it is a Markdown mail now, like the password reset mail,
  so it follows `mail.markdown` and has a plain text part. A site that overrides
  `views/vendor/leap/mail/two-factor-code.blade.php` should wrap its text in
  `<x-mail::message>`.

## [1.22.0] - 2026-11-25

### Changed

- **`laravel/passkeys` 0.3 and `laravel/fortify` 1.43 are the new floors.** Fortify 1.43
  and later ask for passkeys 0.3, so a host on `^0.2.1` stayed on Fortify 1.42. Both come
  along with `composer update nickdekruijk/leap -W`. A host that pins `laravel/passkeys`
  on 0.2 itself has to lift that pin. Nothing else to do: no migration, no config, and
  Laravel 12 and 13 as before.

### Fixed

- **A passkey made in Safari on iOS signs in again.** The user handle was a string of raw
  bytes, which iOS read as text and changed, so every later login failed with a 500. From
  passkeys 0.3 a new passkey gets a hex handle that survives. Passkeys registered before
  keep working with their old handle. One that a device already changed cannot be
  repaired: it now gets a message to remove it and register a new one, instead of a 500.

## [1.21.1] - 2026-11-24

### Fixed

- **A `date()` column in the index no longer shows a time.** With a `date` cast on the
  model it read "2027-03-03 00:00:00", as if the record were at midnight. It now reads
  "2027-03-03". A `datetime()` column is unchanged.

## [1.21.0] - 2026-11-23

### Added

- **`leap.search.page`, the switch for the template's search results page.** `false` by
  default, so nothing changes. `true` serves the page at `/search`, a string is its slug in
  every language, and an array gives one per locale (`['nl' => 'zoeken', 'en' =>
  'search']`). The page itself comes with nickdekruijk/leap-template 2.7; the template
  reads the key with `false` as its fallback, so it also works before this release.
- **A video takes the whole YouTube or Vimeo link as well as the id.**
  `NickDeKruijk\Leap\Classes\Video` reads the id out of `youtube.com/watch?v=…`,
  `youtu.be/…`, `/embed/`, `/shorts/`, `/live/`, `vimeo.com/…` and
  `player.vimeo.com/video/…`, so a pasted link plays instead of breaking the player
  without a word. It does so when the video is used, so links already stored work too.
  An unlisted Vimeo video (`vimeo.com/123/abc456`) keeps its hash in the new `$hash`
  property, and its player and poster get it. A bare id behaves exactly as before.

### Documentation

- **`docs/template.md` describes the search** (the popup, the results page, its slugs and
  its pagination) and how Matomo hears of what loads no page: the `page:view` event for an
  address changed with `pushState`, and the `site-search` event of the live search.

## [1.20.0] - 2026-11-23

### Added

- **`leap.filemanager.upload_replace` can be a list of folders.** Besides `true` and
  `false` it now takes folders relative to the disk, such as `['static']`: an upload with
  an existing name writes over the file in those folders and their subfolders, and is
  stored beside it as `name-1.jpg` everywhere else. That makes a folder of fixed files a
  site points at by name, like its logos, replaceable from the file manager without
  letting every other upload change what pages already show. The update permission is
  still needed to write over a file. `true` and `false` behave as before.

### Changed

- **The default of `upload_replace` is `['static']` instead of `false`.** On a site that
  does not set the option in its published `config/leap.php` (one published before the
  option existed, or none at all), uploading a file with an existing name into `static` or a
  folder below it now writes over that file instead of storing `name-1.jpg` beside it.
  Every other folder keeps the numbered copy. To keep the numbered copy in `static` as
  well, set `'upload_replace' => false`. A published `false` already wins and changes
  nothing.

## [1.19.10] - 2026-11-20

### Fixed

- **The panel is styled again in Safari before 17.2.** Since the panel CSS became plain
  CSS (0.9.5), its files use native CSS nesting. Safari 16 does not know nesting, and
  Safari before 17.2 only knows it with a leading `&`, so it dropped every nested rule
  and the panel showed up unstyled after logging in: huge icons, blue links, no layout.
  `AssetController` now flattens the nesting into plain rules when it combines the
  files, so every browser gets the same CSS. The rules keep the meaning nesting gives
  them: a nested rule under a list of selectors is written with `:is()`, which Safari
  knows from 14, so specificity and matching do not change for browsers that already
  showed the panel correctly. The source files stay nested, and a file of your own in
  `resources/css/leap/` goes through the same step. The query string of `cssLink()` now
  also follows the class that does the flattening, so browsers and the cache pick up
  the new CSS at once.

## [1.19.9] - 2026-11-17

### Fixed

- **The text of a new section is saved again on a multilingual site.** A translatable
  rich text field in a section binds to `data.sections.N.body.en`, but the editor filled
  a missing value with an empty string. A key cannot be written into a string, neither by
  Livewire ("No synthesizer found for key") nor in the browser, so what was typed in a new
  FAQ or call to action never reached the server, while the heading, a plain input that
  starts out missing, was saved. After saving only the heading remained. A missing
  translatable rich text field now starts as one empty value per locale, and an empty or
  whitespace string already stored that way is turned into the same when the record is
  opened.

## [1.19.8] - 2026-11-11

### Fixed

- **A forgotten password can be reset again.** The forgot password screen sent Laravel's
  own reset mail, which builds its link with `route('password.reset')`. Leap names that
  route `leap.password.reset`, so with `leap.password_reset` switched on every request
  ended in "Route [password.reset] not defined" and no mail went out. The tests faked the
  notification and never built the link. The mail is now
  `NickDeKruijk\Leap\Notifications\ResetPassword`: Laravel's mail with the same text and
  translations, linking to the reset page of the panel. It has its own `createUrlUsing()`
  and `toMailUsing()` callbacks, so a password reset of the host's own frontend and the
  one of the panel no longer share them. A host that worked around this with
  `ResetPassword::createUrlUsing()` can remove that.

### Changed

- **The docs say `password_reset` is off by default**, as `config/leap.php` has it. They
  said it was on.

## [1.19.7] - 2026-11-11

### Fixed

- **A preview that returns a plain Symfony response works.** `Previewable::previewResponse()`
  may return any Symfony `Response`, but the preview controller added its `noindex` and
  `no-store` headers with Laravel's `header()` helper, which only Laravel's own responses
  have, so a `StreamedResponse` or a bare `Response` ended in "Call to undefined method".
  The headers now go through `$response->headers`, which every response has.
- **`Leap::userModel()` says so when the auth provider is not Eloquent.** With the
  `database` driver it failed on an undefined `getModel()`; it now throws a
  `LogicException` that names the setting. Leap has always needed the Eloquent provider.
- **The editor uses the model's own key and timestamp column.** Saving, cloning,
  deleting and the media sync read `$model->id`, and the slug follow read `created_at`
  by name. They now use `getKey()` and `getCreatedAtColumn()`, which is the same for the
  usual `id` and `created_at`, and right for a model that names them differently.

### Changed

- **Docblocks that host projects see in their own static analysis.** A project that runs
  Larastan on `app/` got reports caused by Leap. `$title` on a module is now documented as
  `string|array<string, string>|null`, the per locale array every module may set (one
  `property.defaultValue` report per module), and `Media`, `Mediable`, `Role`, `Redirect`,
  `NotFound` and `Log` have `@property` for their columns (`$media->file_name`,
  `$media->meta` and the like were "undefined property"). `HasMedia::media()` and
  `mediaFor()` say they hold `Media`. Nothing changes at runtime. On one site with 14
  modules this removed 21 of its 64 reports.
- **`Sitemap::entry($loc, $lastmod, $alternates)`** builds one sitemap entry in the exact
  shape `Sitemapable::sitemapEntries()` returns. Larastan reads the values of a Collection
  invariantly, so a literal `['lastmod' => null, 'alternates' => []]` is reported against
  the `?string` and `array<string, string>` of the contract; an entry from this helper is
  not. `HasLocaleRouting` uses it.
- **Larastan runs on Leap itself.** `composer types:check` analyses `src/` and the test
  fixtures at level 5 without a baseline, and CI runs it in its own job (PHP 8.5,
  Laravel 13). The few reports that are wrong for a reason Larastan can not see are listed
  in `phpstan.neon` with that reason. Fixing what it found also cleaned up unparseable
  `@param [type]` docblocks, `$validator->messages()` on the validator contract (now
  `errors()`), a dead branch in the index sort, and a few more of that kind.

## [1.19.6] - 2026-11-10

### Fixed

- **A link in a rich-text preview no longer opens instead of the editor.** The
  click-to-edit preview (`leap.tinymce.lazy_sections`, and `lazy` for top level fields)
  renders the stored HTML as it is, so a link in it was a real link. A click on an image
  with a link around it followed the link, and once the image filled the preview the
  field could not be edited at all, also not through the pencil. The click now always
  opens the editor, and links in the preview take no pointer events, so a middle click
  or cmd click opens nothing in a new tab either. Nothing to do after upgrading.

## [1.19.5] - 2026-11-10

### Fixed

- **With consent switched off, `has()` answers with the configured default.**
  `window.leapConsent` was only printed together with the banner, so with
  `leap.consent.enabled` false `consent.js` fell back to a default of false and
  `has()` answered false for every category, also with `'default' => 'granted'`.
  `leap::consent-banner` now prints a minimal config when consent is off (`enabled`
  false and the default), and still no banner markup. A site with consent off and the
  default on `granted` therefore starts loading its `scripts_*` slots and Matomo's
  cookies after this update, which is what the docs said it did. A project that
  published its own `consent-banner.blade.php` keeps its copy and does not get the fix
  until it takes the new `@elseif` branch. With consent on, the output of the view is
  unchanged.
- **With consent switched off, `grant()` and `revoke()` store nothing.** They wrote the
  `consent` cookie regardless, a cookie `has()` never looked at while consent was off.
  Both now return at once: no cookie, no `consent:change` event.

### Changed

- **A Vimeo embed asks not to be tracked.** `Video::embedUrl()` adds `dnt=1` for Vimeo,
  so its player sets no cookies and collects no session analytics. YouTube already
  loaded from `youtube-nocookie.com` and is unchanged.

## [1.19.4] - 2026-11-09

### Security

- **A file name can no longer run script in the file manager's crop dialog.** The
  default name of a crop comes from the file name and went into the mouseup handler
  as a quoted JavaScript string. Blade writes a quote as `&#039;`, and the browser
  turns that back into a quote before the handler runs, so a file with a name such as
  `x');alert(1);x.png` ran script for whoever cropped it. Uploads through the panel
  are slugged by default, but a file put in storage another way, or uploaded with
  `slug_uploads` off, was not. The name now goes in through `Js::from()`, and so does
  the file name the alt text generator is called with.
- **The editor only accepts a configured locale as its active locale.** It is a
  public property, so the browser could set it to anything, and it ends up in the
  data paths of translatable fields (`data.{name}.{locale}`) and in the JavaScript of
  the translate dialog, `showIf()`, ace and tinymce. A quote in it ran script in the
  visitor's own session. Anything that is not a key of `leap.locales` now falls back
  to the default locale.
- **The upload methods of the file manager check the id the browser sends.** The id
  went into `uploadClear()` without quotes, and an id or name that was an array, or
  an id that did not exist, made `uploadStart()`, `uploadDone()`, `uploadFailed()` and
  `uploadClear()` throw. The id now goes in through `Js::from()` and is checked first.

### Fixed

- **A number as toast message or focus works again.** 1.19.3 only took a string, so
  `$this->dispatch('toast', $count)` or a numeric field key as focus silently showed
  nothing. Any int or float is cast to a string again, and focus `0` gets its click
  as well; an array, an object or a bool is still skipped, and an empty focus gets
  no click. A `Stringable` works when
  a listener is called directly from PHP. Through `dispatch()` it travels as JSON, so
  cast it to a string there.
- **Translations with an apostrophe no longer break inline scripts.** The passkey
  buttons in the profile, the new folder button in the file manager and the page
  expired dialog put a translation in a quoted JavaScript string. In an attribute the
  decoded quote ended the string, so a text such as "Supprimer l'accès ?" left the
  button doing nothing, and in a `<script>` the `&#039;` showed literally. They now go
  in through `Js::from()`. A test now fails on any value echoed into an inline script
  or a JavaScript attribute that does not go through `Js::from()` and is not on its
  short list of developer defined names and numbers.
- **The dashboard greeting no longer goes through `innerHTML`.** It only showed
  right because `innerHTML` decoded Blade's entities again. The texts and the user's
  name now go in through `Js::from()` and the greeting is set as `textContent`.
- **The state of the toasts is capped.** Every toast event can be triggered from the
  browser, and expired toasts were only cleared when the editor opened or closed. A
  new toast now clears the ones that expired more than 2 seconds ago first (expiry is
  counted in whole seconds, so one that is still fading stays), a message is cut at
  2000 characters (an ellipsis included), and at most 50 toasts are kept. An import
  can send more than that, one per error per row; the import table still marks every
  invalid cell.
- **A new toast always shows.** Once the expired toasts were cleared, the next toast
  got id 0 again and with it the `wire:key` of an expired toast whose element was
  still in the page, so Livewire reused that element with its animation already
  finished. Ids now only go up.

## [1.19.3] - 2026-11-09

### Security

Hardening of the toasts in the panel. A visitor could only change their own toast
state, so this was self-XSS and 500s from bots, nothing that reached other users.

- **`Toasts::add()` is protected.** It was public, so a Livewire call could add a toast
  with its own type, icon and click, and an icon that does not exist gave a 500. The
  `toast`, `toast-error` and `toast-alert` events still add one. Host code that called
  `add()` directly dispatches the event instead.
- **A toast only takes a string as message and focus.** Events reach the component
  through the browser, also the ones dispatched from the server, so both are outside
  input. An array as message made the view throw in `htmlspecialchars()`; such a toast
  is now skipped. A focus that is not a string is ignored, and so is a `close()` with
  an id that cannot be an array key, which threw as well. An event without a message
  adds no toast, and a named parameter the listener does not know is ignored. Neither
  throws any more.
- **The focus of a toast goes into its `onclick` through `Js::from()`.** It sat in a
  quoted JavaScript string, and the browser turns Blade's `&#039;` back into a quote
  before the script runs, so a focus sent with `toast-error` could break out of the
  string.

### Fixed

- **robots.txt names the sitemap on the `APP_URL` that was just cached.** `optimize`
  runs `leap:robots-write` in the process that booted from the previous config cache,
  and 1.18.1 only read `leap.robots` from the new one. The console request every URL
  is made from still held the old `APP_URL`, so a change from http to https left the
  `Sitemap:` line on http until the next `optimize`. Zero-downtime deploys were not
  affected: a new release has no cache to boot from. Seen on nickdekruijk.nl.

## [1.19.2] - 2026-10-29

### Fixed

- **A column cast to an enum no longer breaks the index.** A `select()` on a column
  the model casts to an enum, with `filterable()`, threw "Cannot access offset of type
  ... on array" as soon as the index had a row: the filter used the enum object as an
  array key, and the index cell looked its label up the same way. Leap now reads such a
  value as its backing value (or its name, for an enum without one) in the filter, the
  index cell and the editor, and saving goes through the cast as before.
- **A select or radio filter offers its labels.** The options were the raw values in
  the column, now they are the labels from `values()` in that order, still only the
  ones in use. A value in the column that `values()` does not know is offered as itself.
- **A readonly field is no longer validated or saved.** `readonly()` and `disabled()`
  only kept the browser from editing the field, the value still went back to the model
  on save, so one changed by hand got through. And it was validated, so an empty
  `datetime()->readonly()` blocked the save with "must be a valid date", in a field
  nobody could fill in.
- **An empty `date()` or `datetime()` that is not required saves as null.** Both add
  the `date` rule, which fails on null, so the field needed an explicit `nullable()`.
  `required()` still refuses an empty one. Nothing to do after upgrading; a
  `nullable()` added for this can stay.

## [1.19.1] - 2026-10-27

### Security

- **`enshrined/svg-sanitize` raised to `^1.1.1`.** 0.22.0 and older have a stored XSS
  through a DTD entity colliding with an HTML5 named character reference
  (CVE-2026-107380), and it is what cleans every SVG uploaded through the file manager.
  Composer now refuses to install 0.22.0, which also stopped leap's own test run.
  1.x keeps the `Sanitizer` API leap uses, so nothing to do after upgrading.

## [1.19.0] - 2026-10-27

### Added

- **At most two resized copies are encoded at once, across all URLs.** The lock in the
  image route was per URL, so a page with twenty new photographs started twenty encodes
  at the first visit. An AVIF of a camera photo takes several hundred MB in Imagick,
  outside `memory_limit`, and on a 4 GB server that was enough for the oom-killer to take
  out PHP-FPM workers and MySQL. A request that finds every slot taken now waits up to
  three seconds for one, then gets the original with `Cache-Control: no-store`, so the
  copy is made on a later request and the picture is never cached at the wrong size.
  Tune with `leap.images.max_concurrent` (null turns it off), `concurrency_wait` and
  `slot_seconds`. A published `config/leap.php` without the keys gets the limit as well.

## [1.18.6] - 2026-10-08

### Fixed

- **Media with a space in its path previews again in the editor.** 1.17.9 stopped the
  file manager from encoding its download URLs twice, but the media field builds the
  same URL in `Media::getDownloadUrlAttribute()` and still passed an encoded path to
  `route()`. Laravel 12.69.2 and 13.x escape the `%` in a route parameter, so a space
  arrived as `%2520`, the download route answered 404 and the image showed as broken.
  Both now go through `FileManager::downloadRoute()`. Nothing to do after upgrading.

## [1.18.5] - 2026-10-05

### Fixed

- **A doubly encoded 404 no longer becomes a 500 on the not-found worklist.** A scanner
  asking for `/awsconfig.csv` and then for `/awsConfig%252ecsv` hit a unique index:
  capture looked up `awsconfig%2ecsv`, found nothing, and the saving hook normalized the
  path a second time into `awsconfig.csv`, a row that was already there.
  `Redirect::normalizePath()` now repeats until nothing changes, so a normalized path
  stays the same when it is normalized again. The same mismatch kept a rule for
  `oud.html` from matching `/oud%252ehtml`; it matches now.

  The control character guard looks through every layer of encoding as well, so
  `/oud%2500pad` is skipped like `/oud%00pad`. And two simultaneous requests for one new
  path, possible with `capture.throttle_minutes` at 0, now lose a hit instead of
  answering 500. Nothing to do after upgrading.

## [1.18.4] - 2026-09-29

### Fixed

- **A second 404 no longer becomes a 500 on Laravel 13.** The wildcard redirects were
  cached as models, and Laravel 13 ships `'serializable_classes' => false` in
  `config/cache.php`. Every store that serializes (redis, file, database) then hands a
  cached model back as `__PHP_Incomplete_Class`, so the first 404 filled the cache and
  every 404 after it failed on `Attempt to read property "path" on string`, until the
  entry expired a day later. Tests never saw it: the array store does not serialize.

  The cache now holds the paths keyed by id, and a rule is fetched from the database
  only once its path matches. It also moved to a new key,
  `leap:redirects:wildcard-paths`, so a set left behind by an earlier leap is never read,
  only left to expire. Nothing to do after upgrading.

## [1.18.3] - 2026-09-26

### Changed

- **No answer engine group in robots.txt unless it keeps them out.** With
  `leap.robots.ai_crawlers` on `'allow'`, the default, the file named sixteen crawlers in
  a group of their own that said exactly what `*` says. For a crawler that changes
  nothing, and to a reader it was noise, as well as a list every leap site had in common.
  They now fall under `*`. `'disallow'` still names them, with `Disallow: /`; `'omit'`
  is now the same as `'allow'`.

## [1.18.2] - 2026-09-26

### Changed

- **robots.txt no longer gives the site away.** 1.18.0 and 1.18.1 started the file with
  a line naming `php artisan leap:robots-write`, which told anyone who looked that the
  site runs Laravel and leap. The view also rendered its explanations as `#` comments,
  one of them saying outright that a site was not the production one. The file now
  holds directives and nothing else; the explanations moved into the view's PHP.
- **Leap knows its own robots.txt by the `.gitignore` line, not by a marker.** A
  `robots.txt` written by hand is in git and leap's never is, so with
  `/public/robots.txt` in `.gitignore` (or `/robots.txt` in `public/.gitignore`) leap
  replaces whatever is there. Without that line it replaces only a missing file,
  Laravel's skeleton, a file from 1.18.0 or 1.18.1, or one that already says what it
  would write, and otherwise asks for the line. Files from 1.18.0 and 1.18.1 are
  replaced on the next `optimize`.

## [1.18.1] - 2026-09-26

### Fixed

- **The first deploy after upgrading from 1.17 writes robots.txt.** `optimize` runs
  `leap:robots-write` in the process that booted from the previous deploy's caches.
  `route:cache` had just written a new route cache, but the router in memory was the
  old one, which still held leap 1.17's own route on `/robots.txt`. The command took
  that for a route of the project's, wrote no file, and `optimize` showed `DONE`
  because it runs its tasks silently. `/robots.txt` stayed a 404 until the next
  deploy. A `sitemap` route added in the same deploy was missing from the `Sitemap:`
  line the same way, and so was a change to `leap.robots`. The command now reads the
  route and config caches again when they exist. A site already deployed with 1.18.0
  gets its file from `php artisan leap:robots-write` or the next deploy. Seen on
  phaff.com.

## [1.18.0] - 2026-09-25

### Fixed

- **`/robots.txt` answers with a 200 on Forge, Herd and Valet.** Their nginx config has an
  exact `location = /robots.txt` that only looks for a file, and `error_page 404 /index.php`
  without `=`. Without a file in `public/`, nginx handed the request to PHP, let Laravel
  render leap's text and sent it out with the 404 it had already decided on. A crawler
  reads a 404 on robots.txt as "everything allowed", so `disallow_all` outside production,
  the `disallow` paths and the `Sitemap:` line silently counted for nothing. PHP cannot
  change that status, so leap now writes a file instead. Seen on vrijheidscolleges.nl.

### Changed

- **robots.txt is a file that `php artisan optimize` writes.** The new `leap:robots-write`
  renders the same view and config into `public/robots.txt` and is registered with
  Laravel's `optimizes()`, so a deploy script that runs `optimize` needs no change. The
  first line marks the file as leap's. Only that file, a missing one or the one Laravel's
  skeleton ships is overwritten; a hand-written `robots.txt` is left alone, and a project
  with a route of its own on `/robots.txt` gets no file, so that route keeps answering. Put
  `/public/robots.txt` in `.gitignore`; see [upgrading.md](docs/upgrading.md).
- **`leap:robots` checks the file instead of the route.** A hand-written file fails
  `--check`; a missing or skeleton file is a notice to run `optimize`, and so is a route
  of the project's own on `/robots.txt`, which leap now leaves to answer.

### Removed

- **The `leap.robots` route and `RobotsController`.** On the default Forge setup the route
  never got through with a 200, and with the file in place it would never run.

## [1.17.9] - 2026-09-25

### Fixed

- **The file manager shows files in a folder with a space in its name again.** It
  previews every image through its download route with a path it percent-encodes
  itself, and since Laravel 12.69.2 and 13.x `route()` escapes the `%` in a parameter
  too (laravel/framework#61475). The path was encoded twice, a space arrived as `%2520`,
  and every such file was a 404: the thumbnails, the preview and the download. Laravel
  13 added `EncodedParameter` to opt out, 12 did not get it, so the route is now built
  around a placeholder no version encodes and the encoded path goes in afterwards.

## [1.17.8] - 2026-09-25

### Fixed

- **An image stored without an extension is served as it is, not as a 404.** A copy's
  address carries the original's extension and `ImageController` reads the original back
  from it, so `photo` became `photo-a1b2c3d4.webp`, which reads back as `photo.webp`: a
  file that is not there. Whether a Media row was resizable was decided by its mime type
  alone, so leap wrote those addresses anyway. `ImageUrl::isResizable()` now also asks
  for a bitmap extension on the file name, the same test the controller makes, and such
  an image gets the URL of the original. `leap:images --warm` and eager generation skip
  it for the same reason, instead of making copies nothing can ask for. Renaming the file
  in the file manager to give it an extension brings the resized copies back.

## [1.17.7] - 2026-09-25

### Fixed

- **A treeview index is one query again, not one per row.** The index renders every
  level by asking `indexRows()` for the children of each row it shows, and each of those
  asks ran a query of its own, so a site with forty pages opened its page index with
  forty-one. `indexRows()` now fetches the whole tree once, groups it by parent and hands
  it out from there for the rest of the request. Order, search and filters come out the
  same. Seen as PHAFF-3D.
- **The CSV export of a treeview resource includes its subpages.** `downloadCSVfile()`
  called `rows()` without a parent, which in a treeview means the root rows only, so
  every page below the top level was missing from the file. The same went for the
  values a filter offers, which now come from every level too. `rows()` takes a new
  `wholeTree` argument for this, off by default.

## [1.17.6] - 2026-09-21

### Fixed

- **A tag between two words no longer welds them together in the reading time.**
  `strip_tags()` takes the tag out and puts nothing in its place, so an address written
  as `Vrijheidscolleges<br>Vlampijpstraat 84` counted as one word. Tags now become a
  space, script and style blocks are dropped contents and all (`strip_tags()` keeps what
  is inside them, and nobody reads a line of JavaScript), and the no-break space
  `&nbsp;` decodes to is turned into an ordinary one before the words are counted.
- **A quote section now counts towards the reading time.** The fields behind
  `wordCount()` were `intro`, `head`, `body` and `text` for the model and its sections
  alike, so a page built out of quotes read as empty. Section text is taken from the new
  `readingTimeSectionFields()`, which adds `quote`, `name` and `description`; the model's
  own columns keep the narrow list, because a `name` column on the model is a title the
  layout prints once rather than part of the article.

  Both fixes make reading times a little higher on pages that were undercounted.

## [1.17.5] - 2026-09-21

### Fixed

- **Picking the empty option above the section list no longer takes the editor down.**
  The select opens on a placeholder with an empty value, and `wire:model.live` sends
  that value like any other, so `addSection()` looked up a section named `''`, found
  nothing and read `->attributes` on null. It now resets the field and leaves the data
  alone, which also covers a section name the module no longer declares, as a stale
  browser tab still offers. Seen as VRIJHEIDSCOLLEGES-1A.
- **A `json()` field inside a section no longer throws "Undefined variable $value".**
  `sections.blade.php` passed the attribute alone while `editor.blade.php` passes the
  stored value too, and a Blade prop declared without a default is undefined rather
  than null when it is not passed, so the json component broke on the first section
  that had one. Sections now pass the value the same way, with a translatable field
  resolved to the locale being edited and a data array such as a json field's handed
  over whole.

## [1.17.4] - 2026-09-10

### Fixed

- **An upload in the filemanager no longer crashes when Livewire hands the file back
  as a string.** `uploadDone` expects `uploads[$id]['file']` to be a
  `TemporaryUploadedFile`, but when the client resends `uploads[$id]` as a whole (the
  Livewire JS diff does that as soon as the key order differs, which progress updates
  racing the upload can cause) the synth meta is lost and the file arrives as the bare
  `livewire-file:<name>` string, and `getSize()` on it threw a 500. The reference is
  now turned back into the temporary upload it names, but only when it is a plain
  filename that exists in the temporary upload directory, and only after Livewire's
  HMAC check on the signed form Livewire 4.4 sends; anything else is reported as a
  failed upload instead of crashing. Seen as SEDATE-39.

## [1.17.3] — 2026-09-10

### Fixed

- **The code editor no longer escapes the slashes in what it stores.** A field in JSON
  mode is pretty-printed on save, and without `JSON_UNESCAPED_SLASHES` every address in
  it came back as `https:\/\/example.com`: valid JSON, and not what the person who typed
  the address wrote. Unicode was already left alone for the same reason. The stored value
  parses to exactly what it did before, so nothing that reads it changes; a record has to
  be saved once for its own copy to be rewritten.

## [1.17.2] — 2026-09-09

### Fixed

- **The slug input actually shapes what is typed into it.** The handler called its own
  helper as `this.clean()`, and in an Alpine `x-on` expression `this` is not the
  component: the expression is evaluated against the data stack, so the call threw
  "this.clean is not a function" on every keystroke and the field accepted a space like
  any other. It worked in `x-data`, where `this` does bind, which is why it read as
  correct. A test now walks every Alpine expression in the views and refuses `this.`
  inside one.

## [1.17.1] — 2026-09-09

### Fixed

- **A record that takes itself away on save no longer comes back with the address.**
  The index keeps the open row in `?id=`, and saving wrote that id there even when the
  save had removed the record: the row that becomes a redirect, on the screen that
  exists to answer it. Reloading the page, or opening the address again later, asked the
  database for a record that was gone. The index is now told to select nothing when the
  save emptied it.

- **An address naming a record that is no longer there closes the editor instead of
  failing.** `?id=` outlives the row in a bookmark and in a shared link, and asking for
  it threw a `ModelNotFoundException` inside a Livewire request, which the panel could
  only show as an error over the screen. The editor closes and the id leaves the address
  bar, so it does not happen again on the next load.

## [1.17.0] — 2026-09-09

### Added

- **A slug is checked for shape, and the field shapes what is typed into it.** Nothing
  checked this before, so whatever was typed was stored: a site running Leap ended up
  with a page whose slug was "flora en fauna", and the spaces made its `sitemap.xml`
  invalid XML — every address in the file, not only that one. It was not a one-off
  either; the same site had "Dry needling" and "Manuele therapie" before an editor
  cleaned them up.

  Lowercase letters, digits and single hyphens between them. An accent is allowed, since
  a Dutch or German word reads better with one and a sitemap encodes it anyway; an
  uppercase letter is not, because a URL path is case sensitive and a site with both
  `/Praktijk` and `/praktijk` collects redirects it did not mean to need. `/` stays the
  homepage's, and empty still means "derive one from the title" — or, in a locale nobody
  has translated yet, that the page has no address there.

  The input shapes the value while you type: a space becomes a hyphen, a capital becomes
  lowercase, and the caret stays where it was. That is what makes correcting it polite
  rather than presumptuous — you watch it happen instead of finding out later — and it
  is why the server does not quietly rewrite a slug someone typed, which would go
  against `Editor`'s own "offer it, never overwrite".

  It applies to any field declared with `slugFrom()` or named by `slugify()`, in every
  project, and per locale for a translatable one. An existing slug that does not fit
  keeps working until someone saves that record.

## [1.16.1] — 2026-09-09

### Fixed

- **A record that takes itself away on save no longer leaves the editor asking for it.**
  `save()` reopened the record it had just written, which is right until saving removes
  it: answering a missing address turns it into a redirect and the worklist row is done,
  and the panel met a `ModelNotFoundException` on the one action that screen exists for.
  The editor closes on a record that answered its own question.

- **A zero survives a save.** Writing an attribute used `?:`, which catches `0` and
  `"0"` as well as `""`, so an integer column holding zero was nulled on every save and
  a `NOT NULL` one refused the write outright. Strict now, the way the section values
  beside it already were. Also why the worklist's counters are index-only: they are
  counted, not edited.

## [1.16.0] — 2026-09-09

### Added

- **A missing address is its own thing now: `leap_not_founds`, with a screen of its
  own.** 1.15 wrote a captured 404 into the redirects table as a rule with no
  destination, which was clever and wrong. The two look alike and behave nothing alike:
  a rule is written by a person and stays, while a captured address is written by
  whoever knocked on the door and is disposable. Sharing a table meant a screen where
  the handful of rules drowned in a week of crawler noise, and columns that meant
  something for only half the rows. Filling in the new address on the worklist is what
  promotes one: the rule is created and the row is done, so the list only ever holds
  what still needs an answer. The button on that screen says **Create redirect** rather
  than Save, through a new optional `Resource::$saveLabel`, and the new address is
  required, since there is nothing else there to save. The screen has no create: a
  missing address arrives by being asked for. Writing a rule by hand or importing one clears the
  matching row too. Existing captured rows are moved over by the migration.

- **`leap.redirects.capture.retention_days`, and a ceiling that makes room instead of
  refusing.** `max` used to simply stop the capture once reached, which is the wrong way
  to fail: the throttle is per path, so a scanner walking a wordlist of ten thousand
  addresses fills the table in minutes and from then on nothing is written down at all,
  the dead links the feature exists to find included. A full table now drops what has
  gone unasked for `retention_days` (90 by default), and if that was not enough, the
  address with the fewest hits and, between equals, the one longest quiet. A one-off
  probe sits at one and goes; an address Google keeps crawling climbs and stays. Rules
  are never touched: the ceiling is the worklist's. Both only run at the ceiling, so the
  ordinary case costs one count and no writes.

### Changed

- **`leap_redirects` keeps only what a rule needs.** `detected`, `referers`,
  `user_agents` and `ip_addresses` describe a missing address rather than a rule and
  moved with it, and `destination` is required now: a rule with nowhere to go was the
  captured address, and that lives elsewhere. Any rule still without one is moved to the
  worklist by the migration rather than deleted.

- **`Resource::$saveLabel`** names the save button when "Save" is not what pressing it
  means. Null keeps `leap::resource.save`, so nothing changes anywhere else.

- **`Resource::$allowClone`** hides "save as copy" on a screen where a copy means
  nothing. It defaults to true, so nothing changes anywhere else. Narrowing
  `$default_permissions` does not hide that button on its own: it is gated on the create
  permission, and a superuser has every permission for every module through
  `all_permissions`.

- **`Redirects::capture()` and `Redirects::captureEnabled()` are deprecated**, forwarding
  to `NotFounds::record()` and `NotFounds::enabled()`. They still work and go in 2.0.

### Fixed

- **A captured 404 no longer keeps the control characters it arrived with.** Decoding
  the path is what makes an accented address match whether the browser sent it encoded
  or not, and it was also how `%00` and `%0A` got in: a scanner probing for
  `/kinderfysiotherapie%00sftp-config.json` was written down as one path with a null
  byte in the middle, which reads in the panel as a word nobody ever typed. Such a path
  is a probe rather than an address anyone linked to, so it is not captured at all now,
  and a rule typed or imported with control characters in it has them stripped on save.

- **`docs/modules-and-resources.md` no longer claims the index paginates.** It does not;
  `Resource::rows()` fetches the whole table. Worth knowing before pointing a resource
  at something large.

## [1.15.0] — 2026-09-09

### Added

- **Redirects: the old addresses of a site, and where they go now.** A `leap_redirects`
  table and a panel screen for it, so a site that moves can send its previous addresses
  to their replacement instead of handing every visitor and every search result an error
  page. A rule is a path and a destination, or a path ending in `/*` for everything
  below it; exact beats wildcard, and between wildcards the longest prefix wins. Paths
  are normalized on save, so `/Praktijk/` and `praktijk` are one rule and the unique
  index says so, and a destination is made absolute — without the leading slash a
  browser resolves it against the directory the old address was in, which is the kind of
  mistake that only surfaces on the one rule that happened to be nested. The query
  string comes along. 301 by default, 302 for a rule that might be reversed. The screen
  takes a CSV, because a redirect map arrives as a spreadsheet far more often than it is
  typed.

  Resolved from the 404 handler rather than from middleware, and that is the whole
  design: a request that finds its page never asks the database whether it should have
  been a redirect, so a working site pays nothing for having this on. Registered ahead
  of the 404 log, so an address with a rule is sent on its way instead of also being
  written down as a broken link — what redirects is not a 404.

- **`leap.redirects.capture`: 404s that write down their own to-do.** Off by default.
  Switched on, an address that was asked for and matched nothing is written into the
  same table with no destination and switched off: an unfinished redirect. Someone says
  where it should go, switches it on, and it works. That turns "which links are broken"
  from something you read out of a log into a list you work down until it is empty,
  which is what the weeks after a migration actually need.

  Four guards keep it a worklist rather than a transcript of other people's wordlists:
  the panel's own prefix is never captured (a module answers a role without read
  permission with a 404 precisely so its existence stays hidden), an `ignore` list of
  glob patterns covers the rest of the scanner vocabulary, the same path is noted once
  per `throttle_minutes`, and `max` caps how many captured rows there can be.

  A captured address also keeps who asked: the pages that carried the dead link, and
  optionally the user agents and addresses, each as a set with a count. The last two are
  off by default — they describe the visitor rather than the site, and this table is
  open to everyone with panel access; the address is anonymized unless that is switched
  off too. Each set is capped, and the last slot always goes to the most recent value,
  because keeping purely the most seen means a link that broke this week arrives on a
  count of one, is dropped in the same breath, and is the one you never find out about.

## [1.14.0] — 2026-09-08

### Added

- **`leap.allowed_ips`: an address allowlist for the panel.** IPs and CIDR ranges from
  `LEAP_ALLOWED_IPS`, comma separated; everyone else gets a 404 on every panel route,
  the login screen and the panel's own Livewire updates included, so the panel stays
  invisible from outside the office or VPN. Empty means no restriction, which is the
  default. What an nginx allowlist did before, now in the application where it travels
  with the deploy and needs no server configuration.

## [1.13.3] — 2026-09-08

### Security

- **Renaming a file in the filemanager now checks the extension allowlist.** Uploads did,
  renames did not: a valid PDF with PHP inside could be renamed to `.php`, and on a disk
  inside the web root that is remote code execution for anyone with update permission on
  the filemanager. The rename goes through the same `hasExtension()` gate as an upload and
  is refused with `leap::filemanager.rename_invalid_extension`.

- **Adding or removing a passkey requires a freshly confirmed password.** The management
  routes (`/user/passkeys`) sit at the site root, outside leap's own middleware, so every
  authenticated user on the guard could reach them, and leap had switched the package's
  `password.confirm` middleware off. A borrowed session could register a permanent
  passwordless credential on any account. The Profile screen now has a confirm-password
  step (rate limited, logged as `password-confirmed`) that satisfies Laravel's
  `password.confirm` middleware for `auth.password_timeout`; the passkey buttons appear
  after it. Also restores a throttle on every passkey route: Fortify rewrites
  `passkeys.throttle` from its own limiter and leaves `null` when a host has none.

- **SVG uploads are sanitised by `enshrined/svg-sanitize` instead of a regex.** The regex
  missed SMIL attribute injection (`<set attributeName="onload">`,
  `<animate attributeName="href" values="javascript:...">`), which is stored XSS in an
  admin's session because SVGs are served same-origin. New dependency.

- **CSV export neutralises spreadsheet formulas.** A cell starting with `=`, `+`, `-`, `@`,
  tab or CR gets a leading quote, so a self-registered name such as `=HYPERLINK(...)`
  opens as text in Excel.

### Fixed

- **Every accepted role counts.** `RequireRole` honoured only the first role by id; a user
  with two roles had the second silently ignored. Permissions are now combined: an ability
  is granted when any of the user's roles grants it, so a second role can only add access.
  `Leap::context()->roleName()` still names the first role.

- **A name column that doubles as the login name stays unique.** With
  `leap.name_column` set to a credential column (`username`), the Profile screen validates
  uniqueness instead of letting the database index answer with a 500, which was also a
  username oracle for panel users.

## [1.13.2] — 2026-09-07

### Fixed

- **`leap.credentials` can name a column other than `email`.** The login form bound its
  fields to fixed `$email` and `$password` properties, so a host that authenticates on
  `username` (as the config comment suggested it could) got `No property found for
  validation: [username]` on the first keystroke and could not log in at all. The
  component now keeps the fields in a `credentials` array keyed by the configured
  columns, so whatever `config('leap.credentials')` lists is what the form asks for and
  what `Auth::attempt()` receives. Validation messages name the field by its
  `leap::auth.<column>` label; `username` is added to the translations.

## [1.13.1] — 2026-09-05

### Fixed

- **A section the resource no longer defines no longer takes the whole editor down.** A
  record keeps whatever `_name` it was saved with, so a block that was renamed, removed, or
  never defined in the first place still sits in the column. The editor has no fields to
  draw for it and falls back to dumping the stored key/value pairs, which is the right call:
  content nobody can see is content nobody can rescue.

  That dump assumed every value was a string. Section fields are just as often arrays, a
  translation set above all, and `e()` calls `htmlspecialchars()`, which does not take one:
  `Argument #1 ($string) must be of type string, array given`, fatal, on every request that
  opened the record. One orphaned block made a page unopenable in the panel. Arrays are now
  shown as JSON, so the content is visible and the record can be edited again.

## [1.13.0] — 2026-08-14

### Added

- **`HasReadingTime`: how long an article takes to read, counted rather than stored.** Add
  `NickDeKruijk\Leap\Traits\HasReadingTime` to a model with sections and it answers
  `readingTime()` and `wordCount()`, both per locale.

  Counting is the point. One `reading_time` integer per row is wrong the moment an article
  exists in two languages that are not the same length (a real one measured 2209 words in
  English against 2334 in Dutch), and it ages silently as soon as someone adds a paragraph.
  A `reading_time` column still wins when a model has one, so the count is a default rather
  than a verdict on someone else's reading speed. This package ships no migration for that
  column: it stays a project's own choice, and the trait works with and without it.

  What it counts is what the visitor sees: the same locale rules the frontend renders with,
  which means `Leap::localize()` for section fields, including its fall back to the first
  translation, and Spatie's own resolution for translatable attributes. A page showing
  another locale's text therefore gets that text's reading time instead of none, and a
  monolingual site (`leap.locales` null) counts one language rather than adding up every
  locale the seeders wrote. Sections switched off in the editor are skipped, markup and
  entities are stripped before counting, and the result is never rounded down to nothing.
  `null` means there is nothing to read, so a view can leave the line out.

  Two things to override per model: `readingTimeFields()` (`intro`, `head`, `body`, `text`
  by default) and `wordsPerMinute()` (225, the middle of the 200 to 250 range usually quoted
  for adult reading of ordinary prose). See [template.md](docs/template.md#hasreadingtime).

## [1.12.0] — 2026-08-14

### Added

- **Leap serves `/robots.txt`.** The line that file is really there for is `Sitemap:`, and that
  has to be an absolute URL, so it cannot live in git: the address differs per environment. It is
  a route (`leap.robots`) rendered from `resources/views/robots.blade.php`, which means a fix
  reaches every site through composer instead of leaving each one with its own frozen copy.

  What it says comes from the new `leap.robots` config: `enabled`, `disallow` (paths, repeated in
  every group, because a crawler obeys the group that names it and reads no other), `sitemap` (a
  route name, a URL, or `false`; a name nothing answers to leaves the line out rather than
  pointing at a 404) and `ai_crawlers` (the crawlers behind the answer engines, allowed in a
  group of their own by default: what they may do does not change, but writing it down keeps a
  later blanket `Disallow` from taking them out by accident). Publish the view with
  `--tag=leap-views` to write the whole file by hand.

  Two things to know. **A file at `public/robots.txt` wins over the route** and nothing says so:
  the web server answers it without reaching PHP, so the route works in your test suite and never
  in production. Laravel's skeleton ships one, so delete it. And on a site that already answers
  `/robots.txt` from its own route, one of the two never runs: a route collection is keyed on
  method plus URI, so the project's replaces leap's. Nothing is broken by that, but two routes
  for one address is a thing to resolve rather than to keep. Set `leap.robots.enabled` to `false`
  there, or drop the project's route.

- **`php artisan leap:robots`** prints what a crawler gets and reports what is in the way of it: a
  file in `public/`, a second route on the same address, a `Sitemap:` line left out because the
  route it names does not exist, and a site closed to crawlers. `--check` says nothing when
  nothing is wrong and fails when something is, for a deploy.

### Changed

- **Outside production, the site is closed to crawlers by default** (`leap.robots.disallow_all`,
  overridable with `LEAP_ROBOTS_DISALLOW_ALL`). A staging copy is the same site to a crawler and
  is picked as the canonical one often enough to matter. The other side of that default: an
  `APP_ENV` that is not quite `production` takes the live site out of the index, silently, which
  is why `leap:robots --check` fails on a production site that disallows everything.

  Note that this forbids crawling and not indexing. A URL that is linked to can still be listed
  without a snippet, and a crawler that may not fetch the page never sees an `X-Robots-Tag:
  noindex` either. To get a staging URL back out of an index, allow crawling and send that
  header; to keep people out, use HTTP auth in the web server.

## [1.11.0] — 2026-08-14

### Fixed

- **Media URLs are encoded.** A storage path went into the markup exactly as it was stored, so a
  file named `Luchtfoto Muiderpoort, Muiden.jpg` produced a `srcset` a browser cannot read: it
  splits on commas first and on whitespace second, so two real candidates became three that do
  not exist, the whole `<source>` was dropped, and the avif and webp ladder was off for that
  picture with nothing logging, failing or otherwise saying so. The same unencoded URL went into
  `og:image` and JSON-LD, where scrapers and validators choke on it.

  Everything leap writes goes through `ImageUrl`, so `$media->url()`, `srcset()`, `sources()` and
  `<x-leap::responsive-image>` are all covered, originals included. Encoding happens to the
  finished URL and only where the driver put the path, so a driver that encodes on its own (S3)
  is left alone and no query string is touched. The new
  `NickDeKruijk\Leap\Classes\ImageUrl::encodePath()` is public and idempotent: a `%20` never
  becomes `%2520`. The comma is encoded even though RFC 3986 allows it in a path, because
  `srcset` separates on it. Accents are left as they are, so the bytes asked for stay the bytes
  on the disk.

  Nothing has to be re-uploaded or renamed, and no resized copy is invalidated: the paths on disk
  are unchanged and only the URL written into the page is different.

- **`ogImageUrl()` and `mediaAsset()` went around all of that.** Both composed a URL by hand out
  of `storage/` plus the stored path, so `og:image`, `twitter:image` and the JSON-LD `image` the
  template builds on top of them carried a raw space into the one tag a scraper reads on its own.
  `HasDocumentMeta::ogImageUrl()` now goes through `ImageUrl` like everything else, which also
  means it asks the disk the file actually lives on instead of assuming one, and it makes the
  result absolute (a disk that answers with a host of its own is left as it is).
  `HasMedia::mediaAsset()` keeps its `$mediaAssetPrefix`, which is the project's and not a file
  name, and encodes the path after it.

### Added

- **`leap.filemanager.slug_uploads`**, on by default. A new file is stored under a slugged name
  with its extension kept, so `Zomer 2024, strand.jpg` becomes `zomer-2024-strand.jpg`. It
  applies to uploads, renames and crop-as-new, which are the three places a file name is chosen.
  The fix above repairs the files that are already there; this keeps the next space or comma from
  getting in at all. Set it to `false` to keep the names people upload. Files already on the disk
  are never renamed, and a name that slugs away to nothing (one written entirely in a script
  `Str::slug` drops) is kept as it is.

### Changed

- **Resized images are written to `storage/app/leap-images` instead of `public/img`**, and served
  from `public/img` through the symlink `php artisan storage:link` makes. They are a cache, and
  in `public/` they were a cache that could not survive a deploy: a release-based deploy (Forge,
  Envoyer) builds a new `public/` every time, so every size of every image on the site was
  thrown away with the old release and regenerated one visitor at a time. `storage/` is shared
  between releases.

  In a directory of their own rather than in `storage/app/public`, which is already reachable as
  `public/storage`: every copy would then answer at `/storage/img/…` as well as at `/img/…`, and
  one picture at two addresses is a thing to explain to a search engine rather than a thing to
  ship.

  Leap registers the link itself, so nothing has to be added to `config/filesystems.php`. That
  now includes a disk the project defined itself, since defining one is usually about a setting
  on it and not about giving up the link; a path the project already lists is never touched, and
  a disk there is nothing to link to (s3, or a root already inside `public/`) is left alone.

  Existing sites: `rm -rf public/img` (`storage:link` refuses to replace a real directory), then
  `php artisan storage:link`, and add that command to the deploy script. Without the link nothing
  breaks; every request misses on disk and is answered by `ImageController` out of storage, which
  is what already happens for the first request of any URL. It is only slower, and slower in a
  way nothing reports, which is why plain `php artisan leap:images` now checks the link and says
  when it is missing or when a real directory is standing where it should be. See
  [upgrading.md](docs/upgrading.md).

## [1.10.0] — 2026-08-13

### Added

- **A preview button in the editor.** It opens the frontend of the record being edited, without
  looking its address up first, and it works on the records that have no address at all: one
  that is switched off, one that is not published yet, one written in a language
  `leap.locales_published` leaves out. The comment under that setting has promised this since
  it was added; here it is.

  A preview is not a public link. It answers to `Leap::validatePermission('read')` on the module
  the record belongs to, the same check as opening that module, and 404 rather than 403 for the
  same reason `Module::boot()` gives that answer. Nothing about it widens what the frontend
  serves: the record is fetched by id, so no scope was relaxed anywhere, and a page that is
  switched off still answers 404 on its own URL while its preview is open. The response carries
  `X-Robots-Tag: noindex, nofollow, noarchive` and `Cache-Control: private, no-store`.

  The application does the rendering, because only it knows how one of its records becomes a
  page. The module says how, by implementing the new `NickDeKruijk\Leap\Contracts\Previewable`:

  ```php
  class Page extends Resource implements Previewable
  {
      public function previewResponse(Model $record): View
      {
          return view('page', ['page' => $record]);
      }
  }
  ```

  On the module rather than the model, because that is where a project already describes this
  screen and the route is addressed by module slug, and it keeps the model free of it. Render
  through the same view the live route uses, or the preview will slowly stop resembling the
  page it previews. A module that does not implement it has no preview and no button, which is
  what an existing project sees until it adds the method. `leap-template` 2.3.0 ships it on
  the `Page` module and the generated content modules. `Leap::isPreview()`, `Leap::preview()` and
  `Leap::previewIsUnsaved()` are there for a page that wants to say it is a preview; they
  change no query.

  What you see is the form as it stands, not the last save: the button stashes the editor's
  values in your own session and the preview writes them onto the record without saving it,
  through the same code saving uses. Images and linked records are the exception, because those
  exist only once they are written, so those come from the saved version, and
  `Leap::previewIsUnsaved()` is how a page can say so.

  The button is what updates a preview. It stashes on the click and reuses one named tab, so
  clicking it again refreshes the page you are looking at. Reloading that tab yourself repeats
  the stash instead, showing the form as it was at the last click.

  Nothing to configure: the contract is the switch, and a stash expires after half an hour so a
  tab left open overnight shows the record rather than yesterday's typing. The stash holds the
  form as it is, sections and all, which the `cookie` session driver is too small for.

- **The editor warns before unsaved changes are thrown away.** Clicking another row, starting a
  new record or leaving the page asks first. It was silent, and closing an editor by accident
  cost whatever was in it.

  Whether there is anything to lose is answered on the server, because most of what changes an
  editor never reaches the browser as a typed character: media picked or reordered, a section
  added, a pivot toggled, a translation filled in by the AI. The browser adds what the server
  cannot see yet, typing that has not been sent, and rich text reports itself on change, since
  TinyMCE lives in its own iframe and hands its content over on blur.

  It asks only when there is really something to lose. "Something was typed" is not "something
  is different", so every way out that can wait for an answer (the close button, escape, another
  row, a new record) flushes the form to the server first and drops the question if
  nothing changed after all. Only leaving the page cannot wait for that, so there it errs
  towards asking.

### Changed

- **`x-leap::button` passes its attributes through on a link.** The `href` branch dropped them,
  so `target` and `rel` could not be set, and it always added `wire:navigate`, right inside the
  panel, wrong for a link that leaves it. The new `navigate` prop defaults to true, so nothing
  changes for existing callers.

## [1.9.0] — 2026-08-13

### Fixed

- **Media links no longer outlive the model carrying them.** `HasMedia` had no delete hook at
  all, so hard-deleting a record left its rows in `leap_mediables` behind with a `mediable_id`
  pointing at nothing. Two things followed. The file manager decides whether a file is still
  in use by counting those rows, so one orphan made that file undeletable forever, and the
  editor saw `media_in_use` with no way to find out whose link it was, because that record no
  longer existed. And ids restart at 1 after a `migrate:fresh`, so the next record to be given
  number 12 inherited the pictures of the one that had it before: 566 orphaned rows on one site
  after a single reimport.

  A model now takes its links along when it goes, but only when it really goes. Nearly every
  content model soft deletes, and a deleted record can be restored, so detaching on a plain
  `delete()` would empty the gallery of a record that is coming back. The links go on a
  `forceDelete()`, and on a plain `delete()` of a model that does not soft delete at all.

  The Media row itself is left standing on purpose: the file is still on disk, and a media row
  with no links left is exactly what the file manager needs in order to be allowed to delete
  it, which is the thing that did not work before.

  A project that relied on links surviving a hard delete — an import that deletes a record and
  writes it back under the same id — has to attach the media again.

### Added

- **`php artisan leap:media`**, for the links deleting a model never saw: everything left
  behind before this release, and what happens out of leap's sight — a mass
  `Model::where(...)->delete()`, a truncate, an import that renumbers. It reports by default
  and deletes with `--prune`, with `--dry-run` in between.

  The only question it asks is whether the record is still there, and it asks without a single
  scope: a soft deleted record counts as in use, and so does one hidden behind a project's own
  global scope. Media rows are never touched. A `mediable_type` naming a class the application
  does not have is reported and kept, because a renamed or moved model reads exactly like a
  deleted one; `--unknown` prunes those too, once you are sure.

- **`HasMedia::detachAllMedia()`**, the same cleanup by hand, for the deletes model events
  cannot reach.

- **`leap.locales_published`, the locales a visitor is served.** `leap.locales` decides what an
  editor can write, which is a different question from what the site publishes: a translation is
  usually entered long before it is finished, and until it is done it should be reachable from the
  admin and from nowhere else. `locales_published` names the subset that gets URLs. A prefix that
  is configured but not published falls through to a page lookup and 404s, `Leap::localeDefault()`
  answers with the first published locale instead of the first configured one, and a language the
  site does not serve yet cannot turn up in a sitemap or an hreflang set. Left at `null` it means
  every configured locale, so nothing changes for a project that does not set it.

### Changed

- **The focus point says what it does.** Its label in the file manager read "Set focus
  point", which editors reasonably take to mean "this part comes to the middle". It does
  not: `object-position` aligns the chosen point of the image with the same point of the
  frame, so a focus at 20% ends up 20% down the frame, and only 50% centres, by coincidence
  of being the midpoint.

  That behaviour is the useful one and stays: a point near an edge stays near that edge, so
  the subject is never pushed out of frame and no empty band appears. Centring a point
  exactly is not possible in CSS regardless, since it depends on the height of the frame,
  which only the browser knows at render time. So the wording changed rather than the
  behaviour, to "keep this part in view when the image is cropped", and
  `Media::focusPosition()` now spells the same out for whoever reads the code first.

## [1.8.1] — 2026-08-13

### Fixed

- **A section keeps rendering after a language is dropped from `leap.locales`.** A stored
  translation set was only recognised when *every* one of its keys was a configured
  locale, so removing a language (launching with one, say) made values written before that
  fail the test. `Leap::localize()` was then skipped and the raw array reached the view,
  where `htmlspecialchars()` refuses it. Sections feed the navigation too, so this was a
  500 on every page rather than one broken section.

  `HasSections` now treats a value as a translation set when at least one key is a
  configured locale and every key reads as a locale code. `{"en": "…", "nl": "…"}` on an
  English-only site is a translation set whose Dutch entry is ignored, and a data array
  (`{"width": …, "height": …}`) still is not, because none of its keys is a locale. The
  shape check on every key keeps a json field that happens to carry a locale-shaped key
  (`{"columns": 3, "nl": "…"}`) out of it as well, which is what the editor side already
  assumed. A monolingual site (`leap.locales` null) is untouched.

  The lower bound is deliberate: a value holding only dropped locales (`{"nl": "…"}` on an
  English-only site) has no configured locale among its keys and is left as it is, because
  nothing separates it from a data array whose keys happen to be two or three lowercase
  letters, such as `{"id": …, "url": …}`.

- **A gallery comes back in the order it was sorted in.** `HasMedia::media()` ordered by
  `mediable_attribute` alone and did not even load the pivot's `sort`, so within one
  attribute the order was whatever the database returned, in practice by media id. That is
  the same thing right up until two models share a file: media rows are keyed on the file's
  sha256, so a photo already used by an older model keeps that model's lower id and floats
  to the front. Since a frontend card shows a model's first image, a gallery that merely
  looked shuffled put the wrong picture on every overview listing it. The relation now
  loads `sort` and orders by it, with `media_id` breaking a tie so equal sorts do not
  reshuffle between requests.

- **An unknown width no longer costs an element its `<picture>`.** `ImageUrl::sources()`
  read the offered formats from the first rung of the ladder only. A caller may pass a
  width the project does not have, a 300 where `leap.images.widths` starts at 600, and
  `srcset()` skips those without complaint, but `ImagePreset::find()` returned null for
  that same rung, "no formats at all" followed, and the component fell back to a bare
  `<img>` in the default encoding: no `<source>`, no AVIF, and nothing anywhere reporting
  it. The formats now come from the first rung that resolves, so the two halves agree on
  being tolerant. A ladder holding nothing recognisable still offers no sources, because
  there is no preset to read an honest answer from.

## [1.8.0] — 2026-08-12

### Added

- **The cookie table names the session cookie instead of describing it.** It was declared
  as `*-session`, which is a pattern, not a name: a visitor who opens their browser to
  check finds `acme-session` and no row that matches it. The registry now declares
  `:session` and `Consent::cookies()` fills in `config('session.cookie')` when it is read,
  so the table shows the name that is really there — including on a site that renamed it.
  The placeholder is resolved at read time because config files load alphabetically and
  `leap.php` is parsed before `session.php` exists. A site with a published
  `config/leap.php` needs to change nothing: `*-session` resolves the same way, so it gets
  the real name too.

  `ConsentCookieDeclarationTest` is new and holds the registry to that: it walks the
  `Set-Cookie` headers of a request through the `web` middleware and fails on any cookie
  the server sets without declaring. Cookies written by JavaScript are invisible to it, so
  a site that loads Matomo or GA4 still checks that half in its own browser suite.

- **The table explains its asterisks.** `_pk_id*` stays a wildcard, because Matomo really
  does hang a varying part on the end, but the table now renders one sentence saying what
  the asterisk stands for (`leap::consent.wildcard_note`, nl and en). It appears only when
  a declared name contains one, so a site with fixed names gets no footnote about a
  character it does not show.

### Fixed

- **Renotating the session cookie no longer expires everyone's consent.** The fingerprint
  that expires a stored choice now folds the session cookie in under a fixed token instead
  of its name, so `*-session`, `:session` and the resolved name all hash the same. It is
  the same cookie either way, and a visitor has nothing to say about how it is spelled.
  Adding a service still changes the fingerprint, which is what it is for.

## [1.7.0] — 2026-08-12

### Added

- **`accept_all`: the accept button reads differently once the preferences panel is open.**
  Closed, the button is the only way to say yes and a project is free to shorten its label.
  Open, it stands next to "save choice", and the difference between the two is the whole
  reason the panel exists: one grants everything regardless of the switches, the other grants
  what the switches say. "Toestaan" and "Keuze opslaan" side by side do not tell anyone that.

  Both keys ship, reading the same out of the box, so nothing changes for a site that upgrades
  and leaves the labels alone. The point is the site that shortens `accept`: a translation
  override falls through to the package for the keys it does not define, so the panel keeps
  saying "Alles accepteren" without anyone having to think of it. The state you were not
  looking at fixes itself, which is the state where this goes wrong.

  The two labels are two `<span>`s in the same button, switched on `settings`, and only
  rendered when `granular` is on — without the panel there is no second state to tell apart.
  The one that shows first carries no `x-cloak`: `settings` starts false, so cloaking the
  closed label would leave the button blank until Alpine boots.

## [1.6.1] — 2026-08-10

### Fixed

- **The driver fix in 1.6.0 read a config key that does not exist.** It asked for
  `config('images.driver')`; Laravel's is `config('images.default')`. That branch therefore
  never fired, and `IMAGE_DRIVER=imagick` went on being ignored exactly as before — the thing
  1.6.0 said it had fixed. Nothing regressed, but nothing improved either.

  The order between the two keys is reversed with it, and that is the more important half.
  `config('images.default')` answers `gd` on an app that never chose one, since that is the
  framework's own default, and it cannot be asked whether anyone meant it. Reading it first
  would have moved every site with a published `config/image.php` from Imagick to GD, taking
  the avif tier and the webp `effort` setting with it. So the older key wins now: it can only
  be there on purpose. A project that wants `.env` to decide deletes `config/image.php`.

## [1.6.0] — 2026-08-10

### Changed

- **`intervention/image-laravel` is gone; this package now depends on `intervention/image ^4.0`
  directly.** It was only ever a supplier: the facade and the container binding it registers are
  used nowhere here, and `Media::imageManager()` already built its own manager to step around the
  `image` container key that Laravel 13's own image feature claims as well.

  Keeping it was blocking every host app. `intervention/image-laravel` pins
  `intervention/image ^3.11`, `Illuminate\Image` requires `^4.0`, so a site on Laravel 13 could not
  install Laravel's `Image` facade for its own code as long as it had Leap. It can now.

  Laravel 12 is unaffected — `intervention/image ^4` is framework-agnostic and wants PHP 8.3, which
  this package already required.

  A project that used the `Image::` facade or `config/image.php` from `intervention/image-laravel`
  has to require that package itself, or move to Laravel's `Image` facade.

### Fixed

- **`IMAGE_DRIVER=imagick` was ignored.** The driver was read from `config('image.driver')` only —
  intervention/image-laravel's key, holding a driver classname. Laravel 13 reads
  `config('images.driver')`, the plain names `gd` and `imagick`, from `IMAGE_DRIVER`. A site that
  set that got Laravel's Image on Imagick and this package still silently on GD: a weaker avif
  encoder, and `effort` quietly doing nothing, since libwebp's `method` is only reachable through
  Imagick.

  `Media::imageDriver()` now reads `images.driver` first and falls back to `image.driver`, so one
  setting covers both. `ImageResizer::supports()` memoizes on that resolved driver instead of on
  the raw config value, which was `null` on any app that never set the old key — one answer then
  stood for both drivers, exactly what the key was there to prevent.

## [1.5.3] — 2026-08-10

### Fixed

- **An original whose extension is not lowercase was a 404 on Linux.** `targetPath()`
  lowercased the source's extension when composing a copy's address, so
  `news/PHOTO.JPG` was offered as `news/PHOTO-750e0179.jpg.webp`.
  `parseTargetPath()` is the inverse and has only that address to work from, so the
  request went looking for `news/PHOTO.jpg`, which on a case sensitive filesystem is
  a different file — and one that is not there. The extension is now carried over
  exactly as the source spells it.

  Nobody saw this while developing: macOS does not tell the two names apart, so the
  original was found and the copy written. It only shows on the server.

  Copies already written under the lowercased name are orphaned by this, since the
  address changed. `leap:images --prune` takes them along; the new address is written
  on the next request either way.

- **Validation on blur came back on Livewire 4.** Fourteen inputs across login, profile,
  two factor, forgot-password and reset-password used `wire:model.blur`, which in Livewire 4
  only syncs client-side: no request, so no `updated()`, so no per-field validation until
  submit. They now use `wire:model.live.blur`. Identical behaviour on Livewire 3, where
  `isLive` and `onBlur` are separate flags and the setter only commits when neither `lazy`
  nor `blur` is set — so this is the same code path either version resolves to.

## [1.5.2] — 2026-08-10

### Fixed

- **`leap:images --prune` deleted good copies when artisan ran on a PHP the site does not use.**
  Found on a live server: a site on PHP 8.5 with Imagick, serving avif to every visitor, and a
  default `php` still on 8.4 without the extension. One prune, and the copies behind the lightbox
  were gone.

  Nothing was wrong with the files. `ImagePreset::format()` drops the formats the driver cannot
  encode, because offering a `<source>` no copy can ever be written for is worse than not offering
  it. With no encoder for any of them there is nothing left to drop to, so it answers "the source's
  own format", and `parseTargetPath()` then reads `photo-a1b2c3d4.jpg.webp` as a name this package
  would never have written. `isOrphan()` says so, in as many words, and prune believes it. The hash
  and the original are never even looked at.

  `--prune` and `--warm` now refuse to start when a preset offers formats and the driver can write
  none of them, and name the PHP binary they are running under:

  ```
  The image driver cannot encode avif or webp, which leap.images asks every preset for.
    Every copy already written that way then reads as a layout this package does not write:
    --prune would delete all of them and --warm would rewrite them at addresses nothing asks for.
    Almost always a command line running a different PHP than the site. The driver is
    imagick; check that this PHP has it: /usr/bin/php8.4
  ```

  Before the dry run, deliberately. A `--prune --dry-run` under the wrong binary reports how many
  files it would delete, which reads as an answer while the question was wrong.

  A preset offering one format is untouched: that is a plain string and it passes through whether
  the driver has the encoder or not, exactly as before.

  On Forge this is two settings in two places: the site's PHP version, and the server's CLI
  version. A scheduled job runs on whichever `php` resolves to, and `update-alternatives --display
  php` says which one that is. See docs/images.md.

## [1.5.1] — 2026-08-07

### Fixed

- **The image format tests asserted the machine they were written on.** Nothing in the package
  changed: `ImageResizer::supports()` probes because which formats a driver can write is a property
  of the build, and that is still what it does. The tests around it did not follow their own
  reasoning, naming avif and expecting GD to lack it. CI runs a GD that writes avif and an Imagick
  that does not, so five of them failed there while passing locally. They now use a format no build
  has, and the one test that does need a real encoder skips on the probe rather than on
  `Imagick::queryFormats()`, which lists avif on builds that then fail to encode it.

  The documentation said "GD has no avif encoder at all" in three places. It is a common
  configuration, not a rule, and the same CI disproves it. It now says how to find out instead, and
  says to ask over HTTP: `php artisan tinker` runs under the CLI binary, and CLI and PHP-FPM
  routinely load different extensions, so a server whose terminal reports no avif can be serving
  avif on every request.

## [1.5.0] — 2026-08-07

### Added

- **`format` now takes a list: AVIF and webp from one `<x-leap::responsive-image>`, with a fallback
  that still works.** A string is one encoding for everyone, as before. An array is an ordered offer,
  best first: the component wraps its `<img>` in a `<picture>` and gives each entry a `<source>`, so
  the browser takes the first type it recognises.

  ```php
  'format' => ['avif' => ['quality' => 55], 'webp' => []],
  ```

  Quality is per format, and wants to be: avif reaches the same picture at a markedly lower number
  than webp, and carrying webp's 80 over would make the avif copy the larger of the two: the whole
  point thrown away.

  Each format is the same preset asked for differently, `{preset}.{format}`, so a copy per format
  lands in a directory of its own. It stays a per-preset option, so a named preset may offer a
  different set from the widths around it, and the allowlist is that preset's own list.

  **A lone URL takes the last entry.** `$media->url()`, an og:image, a video poster: none of them can
  negotiate, and the list is best first, so the last is the most compatible. Handing a scraper avif
  because it was listed first is how a social preview goes blank.

  A second format costs nothing until something asks for it: a browser downloads exactly one
  `<source>` and a copy is written on first request, so the ladder a visitor cannot read is never
  generated.

  A format the active driver cannot encode is left out of the markup rather than offered and served
  broken; a `<picture>` commits to the first `type` it recognises and never falls back to the `<img>`.
  What the driver can do stays, so on GD `['avif', 'webp']` is simply a webp source and the fallback.
  Probed rather than assumed from a list: whether a build has an encoder is a property of the
  machine, not of the driver's name: this package's own CI turned out to run a GD that writes avif
  and an Imagick that does not, and Imagick::queryFormats() lists avif on builds that then fail to
  encode it. Check the machine that will serve the site rather than trusting a rule of thumb.

  A lone URL skips formats the driver cannot encode when picking its own, so a list of nothing but
  avif on GD resolves to the source format rather than to `.avif` addresses no copy can be written
  for. A lone `'format' => 'avif'` *string* is an explicit instruction and is left alone, but it also
  has no `<picture>` and so no fallback for browsers without avif, which is what the list form is for.

- **`fallback`: a per-preset option for what the `<img>` inside a `<picture>` gets.** An override on
  top of the preset itself, addressed as `{preset}.fallback`, so `width`, `height` and `fit` come
  along. That is the point of it being an override: a square preset whose fallback was a loose width
  would hand a legacy browser a different shape than every `<source>` above it, and the layout would
  jump on exactly the machines least able to cope. Narrow it with `width` where the full size is
  wasted on the few who land there.

  Its format defaults to the source's own, deliberately: forcing jpg would flatten every transparent
  png onto black, and avif and webp both carry alpha, so this is the only step that could lose it. It
  is also what Google Images indexes, since Google reads the `<img src>` and not a `srcset`.

  With `format` a plain string there is no `<picture>` and no fallback preset, and the component
  emits exactly the `<img>` and ladder it did before. Existing projects generate the same copies at
  the same URLs.

- **`leap.not_found_log`: a line in the log when a page is asked for that is not there.**
  Off by default — a missing page is not a fault of the application, and most 404s are a
  scanner working through a wordlist rather than anything to fix. Switch it on when you
  are chasing broken links, after a migration or while writing a redirect map.

  The line answers two questions: which link is broken and where does it live, and was
  this a visitor or a machine. The second one is why the anonymized IP and the user agent
  are on — a bare path cannot tell them apart, and that answer decides whether there is
  anything to fix at all.

  ```php
  'not_found_log' => [
      'enabled' => env('LEAP_NOT_FOUND_LOG', false),
      'channel' => env('LEAP_NOT_FOUND_LOG_CHANNEL'), // null = the default channel
      'level' => 'info',
      'throttle_minutes' => 60,
      'referer' => true,                 // the page that linked here
      'referer_query_string' => true,    // including its query string
      'ip_address' => true,              // log the visitor's IP
      'ip_address_anonymized' => true,   // with its last part taken off
      'user_agent' => true,              // log the user agent string
  ],
  ```

  The address is written as `198.51.100.xxx` — enough to tell one network from another,
  which is what a log is ever asked, and not enough to tell one person from another.
  Switching `ip_address_anonymized` off gives the whole thing, and is a decision worth
  making on purpose. The same key names as the `logging` block, with the same meaning;
  both now share one implementation, `Leap::anonymizeIp()`.

  The referer is kept whole, query string and all: `?page=3` says which page of a listing
  carried the dead link and `?utm_source=…` says the newsletter did. It is also nearly
  always one of your own URLs — browsers have defaulted to
  `strict-origin-when-cross-origin` for years, so a referer from somewhere else arrives as
  a bare origin with no path and no query at all. `referer_query_string => false` keeps
  only the path, for a site whose own URLs carry something it would rather not log.

  `channel` names a channel from `config/logging.php`, so these can go to a file of their
  own instead of into the middle of everything else.

  `throttle_minutes` is how long the same path stays quiet after it has been written once.
  Without it a scanner writes a line per guess: a log nobody can read, on a disk that
  fills at whatever rate a stranger chooses.

  Hung off the exception handler's `render()`, not `report()`. Symfony's `HttpException`
  is on Laravel's internal do-not-report list, so a report callback is never handed a 404
  at all — and taking it off that list to reach one would hand every 403 and every
  `abort()` to whatever else is reporting, Sentry included. The callback returns null, so
  the error page renders exactly as before.

  This lives here rather than in `leap-template` because `leap-template` is a dev
  dependency: its service provider is absent on the server, which is the only place a 404
  log is worth anything.

## [1.4.0] — 2026-08-07

### Changed

- **The consent banner works under Alpine's CSP build.** Its behaviour used to be an
  inline `x-data` object that called `window.consent` and `document.addEventListener`
  from inside the markup. Alpine's CSP build — the one a site needs in order to keep
  `'unsafe-eval'` out of its Content-Security-Policy — refuses both: method shorthand in
  an object literal is not in its grammar, and every value that sits on `globalThis` is
  rejected outright. On such a site the banner threw on load and never appeared, which
  means it also never asked.

  The behaviour moved into `resources/js/consent.js`, as `Alpine.data('leapConsent')`. It
  closes over the same `api` the file already builds, so it reaches for no global at all —
  the restriction is met rather than worked around, and there is one place that knows how
  consent is stored instead of two. Every other directive in the banner is unchanged.

  The "change your choice" button in the cookie table gets its own scope,
  `Alpine.data('leapConsentReopen')`. It used to borrow whatever `x-data` the host layout
  happened to put on `<body>` and call `window.consent.open()` through it — so on a page
  without such a wrapper it silently did nothing.

  **Nothing is required of a site that is not using the CSP build**: both components are
  ordinary `Alpine.data()` registrations and work the same under the standard build. A
  site that has published its own copy of `consent-banner.blade.php` keeps working too,
  since the old inline object still calls a `window.consent` that is still there — but it
  will not survive a move to the CSP build until it takes this change.

  Bundling `resources/js/consent.js` before Alpine, as the frontend template does, is
  still the better order — but it is no longer a requirement. `alpine:init` fires once and
  a listener added afterwards never hears it, so a bundle in the wrong order would have
  registered nothing and the banner would simply never have appeared, which looks exactly
  like a visitor who had already answered. The file now checks whether Alpine is already
  present and, if so, registers immediately and re-initialises the two elements that name
  these components.

## [1.3.1] — 2026-08-05

### Changed

- **`leap.images.defaults.lossless_from` is now empty**, where 1.3.0 shipped `['png']`.
  The reasoning behind that default — text in a screenshot turns to mush at quality 80 —
  was never measured. It is: against quality 80 at the same width, lossless webp is 5.4x
  the bytes for a screenshot and 8.5x for a photograph that happens to have been saved as
  a PNG. Nobody should pay that without asking for it. The setting stays, for the sites
  whose PNGs really are line art or UI: add `'png'` back and re-run
  `php artisan leap:images --prune --warm`.

## [1.3.0] — 2026-08-05

### Added

- **Resized images, with a cache that cannot go stale.** Leap now serves resized copies of
  the images on the filemanager disk: `<x-leap::responsive-image>` for a full srcset,
  `$media->url(1200)` for a single size, `Leap::image($path, 1200)` for an image with no
  Media row. Copies are generated on the first request and served straight off disk by the
  web server after that, so PHP runs once per URL and never again.
  Each URL carries the first eight characters of the file's sha256
  (`/img/1200/photos/office-a1b2c3d4.jpg.webp`). Replace an image with a different one
  under the same name and every URL pointing at it changes, so the browser, the CDN and
  the web server serving the file without asking all move on together. There is nothing to
  invalidate — only orphaned copies to sweep with `php artisan leap:images --prune`.
  This is what the separate `nickdekruijk/imageresize` package could not do: its cache path
  came from the file's name alone, so a replaced image kept serving the old one until
  someone deleted the whole directory by hand.
  Deleting, renaming or replacing an image through leap takes its copies along at that
  moment — the path and hash they were made under are known exactly there — so pruning is
  only for what happens out of leap's sight.
  **Off by default** (`leap.images.enabled`), because a site still running imageresize
  would otherwise have two packages answering overlapping routes. Nothing changes for an
  existing install until it is turned on: no route, no disk, no migration, no helper. See
  [docs/images.md](docs/images.md), including how to migrate off imageresize.
- **`php artisan leap:images`** — `--warm` to generate everything up front (a post-deploy
  step, since a fresh release directory starts with an empty cache), `--prune` to delete
  copies nothing points at, `--sync` to re-read files written from outside leap (an rsync,
  a deploy script, an import — nothing else re-reads the row those URLs are built from),
  `--clear` to start over, `--dry-run` on any of them.
- **`Media::syncFromDisk()`** — re-reads size, mime type and content hash and drops the
  cached dimensions. Anything that writes over an existing file should call it.
- **`$media->url` and `$media->srcset`** also read as properties, giving the file's own
  URL and the default srcset ladder. Not sugar: Eloquent resolves a property it has no
  attribute for by looking for a method of that name and insisting it return a
  relationship, so the new `url()`/`srcset()` methods would otherwise make reading
  `$media->url` throw where it used to be null.
- **`leap.filemanager.upload_replace`** — an upload with the name of a file that is
  already there still lands beside it as `name-1.jpg` by default. Set this to `true` and
  it writes over the old one instead, keeping the same Media row, so everything already
  pointing at that image shows the new one: "upload a new version" doing what it says.
  The numbering exists because a resized copy used to be addressed by file name alone,
  which made replacing a file something that could not be seen; the hash in the URL is
  what makes the choice safe to offer. Off by default all the same — writing over a file
  changes every page using it at once — and only for someone with update permission;
  anyone else gets the numbered copy.

### Fixed

- **Cropping an image over itself left the wrong dimensions behind.** The file manager
  updated the row's size, hash and history but not the cached `meta.width`/`meta.height`,
  and `dimensions()` returns those as soon as they are set. Every crop therefore left the
  frontend reserving the aspect ratio of the picture as it was before, for good. The crop
  now re-reads the file through `syncFromDisk()`.
- **A photo off a phone measured as landscape.** `Media::dimensions()` read the raw pixel
  size and ignored the EXIF orientation tag, so a portrait photo with `Orientation=6` was
  stored as 4000×3000 while every browser displayed it 3000×4000 — the `<img>` reserved a
  box of the wrong shape and the page jumped when the picture loaded. Dimensions and
  resized copies are both taken from the image the right way up now. Existing rows are
  corrected by `leap:images --warm`.

## [1.2.2] — 2026-08-04

### Fixed

- **Alt text can now be generated for a photo out of a camera.** The button failed on
  every image straight off a phone, camera or drone. `describe()` sent the file as it
  sat on disk, and providers cap an image at a few megabytes once base64 encoded —
  which adds a third to whatever the file already was. A 7 MB drone photo travelled as
  9.3 MB and was refused before anything was described.
  The copy that travels is now bounded by `leap.ai.alt_text.max_width`, default 1568
  pixels on its **longest side** — width and height both, because a portrait photo of
  6048 pixels is just as far over as a landscape one. That number is where the vision
  models resize server-side anyway, so everything above it was paid for and thrown
  away. It only ever scales down, so a small image passes through untouched, and the
  file on disk is not modified. The copy is sent as JPEG whatever the source was;
  transparency is of no consequence for describing a picture. Set it to `null` to send
  the original.
- **A failed alt text leaves a trace.** Both places that catch it — the file manager
  button and the automatic pass after generating an image — dropped the exception on
  the floor. That is right in the sense that a failed suggestion must not cost the
  upload or the image that was just paid for, but it left nothing to act on: a
  provider refusing an oversized image looked exactly like a missing API key. Both now
  `report()` first, so it lands wherever the project already sends its exceptions. The
  toast, the upload and the generated image are unchanged.

  **Note:** alt text still shows no price. `prompt()` discards the token usage the
  provider reports, and no rates ship for chat or vision models, so `cost()` has
  nothing to work with — only image generation is priced. Measuring a chat task is a
  separate change.

## [1.2.1] — 2026-08-04

### Fixed

- **Section fields are readable in the editor on a monolingual site.** With `leap.locales`
  unset, every section field showed *"[object Object]"* whenever the column held a
  per-locale array — which it does on any site seeded by `leap-template`, since the seeders
  ship every language. `editorLocales()` is empty without configured locales, so the field's
  `dataName` gets no locale and the input binds to the stored value itself. `HasSections`
  has resolved exactly this on the frontend for as long as it has existed, so a page
  rendered fine while its editor did not; the collapsed section title was the one exception,
  and the giveaway — it is the only place that goes through `Leap::localize()`
  unconditionally.
  It was destructive as well: the editor writes its data back unchanged, so the first
  keystroke in such a field replaced the whole array with a single string.
  The editor now resolves a leftover per-locale array to the site's locale, the same way the
  frontend does. Collapsing is gated on `leap.locales` rather than on `editorLocales()`:
  that one is also empty for a module whose model has no translatable columns, and
  collapsing there would throw away languages the site still serves. Only sub-fields marked
  `translatable()` are touched — an `Attribute::json()` value is an associative array too,
  and flattening it would destroy it.
  **Switching a site between one language and several keeps working in both directions and
  is now covered by tests.** Turning `leap.locales` on keeps the text a field already had
  as its default locale (that wrap was already there, but untested); turning it off resolves
  the array back to one string. Neither direction rewrites the column — the editor converts
  what it finds when a page is opened, and a page nobody edits keeps the shape it has.

## [1.2.0] — 2026-08-04

### Changed

- **`leap.ai.show_costs` now defaults to `false`.** The estimate and the amount are computed
  from the rates in `leap.ai.pricing`, never reported by the provider, so they exclude VAT
  and any free tier and will not match an invoice. Close enough to report on, not close
  enough to put in front of an editor who did not ask for it — so the panel stays quiet
  unless a project says otherwise, which is the right way round for a figure that can be
  wrong. Set it to `true` where the person generating is the person paying.
  `record_costs` stays `true`: nothing recomputes the amount afterwards, so turning that off
  loses what an image cost for good. A config that names `show_costs` explicitly is
  unaffected.

### Fixed

- **An index that lists a pivot attribute eager loads it.** Rendering a pivot column reads
  the relation off every row, so a resource that did not name it in `$with` paid one query
  per row — and on a project running `Model::preventLazyLoading()` (which the frontend
  template's own `AppServiceProvider` turns on locally) opening the index threw
  *"Attempted to lazy load [tags] on model […] but lazy loading is disabled"* instead.
  Which relations the index reads is something the resource already knows from its
  attributes, so it loads them itself rather than asking every resource to repeat it. A
  resource that does name the relation in `$with` keeps its own version, constraints and
  all.
- **A published config no longer hides keys that a later release added below the top level.**
  Laravel's `mergeConfigFrom` is a single `array_merge`, so a project's `config/leap.php`
  replaced whole sections: publishing before 1.1.0 meant `leap.ai.record_costs` read `null`
  rather than the `true` this package ships, and every future nested key would have arrived
  the same way — off, with nothing to notice. The package config is now merged in at every
  level, so a config only has to hold what it wants to differ.
  **Lists are deliberately exempt:** an array with numeric keys replaces its counterpart
  whole, so trimming `default_modules` leaves it trimmed and `'presets' => []` means none.
  Only arrays keyed by name are combined, and a value whose shape differs between the two
  is taken from the project as-is.
  Note the one case where this changes behaviour rather than fixing it: a section you
  *shortened* to turn something off is now filled back in from the package. Set the key
  explicitly instead of deleting it.
- **`leap.ai.image.max_width` follows the `null` it documents.** The code fell back to
  `1600` when the key was absent, while the published config and the 1.1.0 notes both say
  the model's own resolution is kept. A config that names a number is unaffected.

## [1.1.0] — 2026-08-04

### Added

- **Image generation takes named presets, so the editor picks the model.** `leap.ai.image.presets`
  maps a label to a model id with an optional `:quality` suffix
  (`'medium' => 'gpt-image-1-mini:medium'`). The provider follows from the model name, so one
  preset can run on Gemini and the next on OpenAI, and a preset whose provider has no api key is
  not offered. `max_width` and `jpeg_quality` stay global — they are post-processing the provider
  never sees.
  Two presets or more add a **Quality** select to the generate dialog, each option carrying its own
  price estimate; one preset leaves the dialog exactly as it was. Keys are free-form —
  `low`/`medium`/`high` are translated, anything else is shown as written. The picked preset
  travels as a key, never as a model name, so the browser cannot ask for a model the config does
  not offer. See [ai.md](docs/ai.md#image-presets).
- **The file manager says which images a model made.** Selecting a generated image puts an **A.I.**
  badge next to its name; clicking that unfolds the prompt it came from, the model that answered
  (and its quality) and what the call cost. Which files were generated is worth seeing at a glance,
  the rest only now and then, so the details stay folded away. It reads `meta['ai']` on the media
  row, so it works for images generated long before this release — and the cost line follows
  `leap.ai.show_costs` like everywhere else.
- **Costs can be hidden without losing them.** `leap.ai.show_costs` (default `true`) controls the
  estimate and the amount shown in the panel; `leap.ai.record_costs` (default `true`) controls
  whether the amount is kept in the media row's `meta['ai']['cost']`. Separate switches: a computed
  figure you would rather not show an editor is still worth having for reporting. The row now also
  records the quality the image was generated at.

### Changed

- **The generate dialog asks for a shape instead of an aspect ratio, and no longer crops.**
  Landscape, portrait and square are the three canvases the providers actually offer, so the
  request maps onto them exactly (OpenAI a canvas size, Gemini a 4:3 / 3:4 / 1:1 hint). The stored
  JPEG now keeps the proportions the model produced: cutting a strip off to force `16:9` threw away
  part of an image that had been paid for and approved in the preview. For the same reason
  **`leap.ai.image.max_width` now defaults to `null`** — the resolution the model answered with is
  kept, and how large an image is *displayed* is a frontend concern. Set a number to cap it on a
  site that serves the stored file straight into a page. Encoding to JPEG at `jpeg_quality` still
  happens; providers answer in PNG. `leap.ai.image.aspect_ratios` is gone
  from the published config and no longer read; a ratio string passed to `ImageGenerator::generate()`
  or `generateImage()` is reduced to its orientation, so existing calls keep working.
  `ImageGenerator::ratio()` is deprecated in favour of `ImageGenerator::orientation()`.
- **The file manager's generate button moved into the folder's own button row**, next to *New
  folder* and *Upload*, instead of sitting top right in the screen header. Generating puts a file
  in the folder that is open, so it belongs with the other two ways of doing that rather than
  among the screen-level actions.

### Deprecated

- **`leap.ai.image.provider`, `model` and `quality`.** They still decide when a config sets them
  (behaving as a single unnamed preset), so existing installs are unaffected, but `presets` replaces
  all three and they are scheduled for removal in **2.0**.

## [1.0.2] — 2026-07-24

### Fixed

- **Two modules claiming one slug now yield one module.** A slug is a module's identity —
  the navigation entry and the route name `leap.module.{slug}` — but nothing enforced
  that, so a duplicate produced two navigation items and two `Route::get()` calls under
  the same name. It surfaces the moment a package starts shipping a module a project
  already keeps its own copy of: `nickdekruijk/settings` 1.3.0 registers its own settings
  screen, and every project with an `app/Leap/Setting.php` then listed Settings twice.
  Modules are now keyed by slug, and because the `app/Leap/` scan runs after
  `leap.default_modules`, a project's own module replaces the one a package registered —
  which is the override a project means by keeping the file. Delete your copy to move to
  the package's version. Navigation items with `$slug = false` (Logout) register no route
  and are exempt. See [modules-and-resources.md](docs/modules-and-resources.md#discovery).

## [1.0.1] — 2026-07-23

### Added

- **PHP 8.5 is tested and supported.** The CI matrix gains it as a third runtime, so it
  now runs PHP 8.3/8.4/8.5 × Laravel 12/13 × prefer-lowest/prefer-stable.

### Changed

- **The documented runtimes read PHP 8.3–8.5.** `composer.json` already required
  `^8.3`, which allowed 8.5 all along — so a project could run on it while nothing ever
  tested that combination. Nothing changes for an existing install; this closes the gap
  between what the constraint permits and what is actually verified.

## [1.0.0] — 2026-07-23

The stable release. The API frozen at 0.9.0 has held through the whole 0.10.x line, and
this tag makes that guarantee binding under semver: breaking changes now wait for 2.0.

**What semver covers:** the module DSL you write against — the fluent builders on
`Attribute` and `Section`, and the `Module`/`Resource` classes you extend (their
properties and overridable methods). Plus three things a project depends on without
calling any PHP: the consent banner's markup, class names and `window.consent`; the path
`resources/js/consent.js`, which the frontend template bundles straight out of the
package; and the published view names under `leap::`. Methods marked `@internal` are the
package's own rendering and plumbing that happen to be `public` — not supported API, and
free to change in a minor. See [docs/upgrading.md](docs/upgrading.md).

Nothing in this release changes behaviour for an existing project. Upgrading from
0.10.18 is a constraint bump; `^0.10` never resolves to 1.0.0 on its own.

### Security

- **A password set in the admin is now hashed by the panel itself.** The editor wrote the
  typed value to the model and relied on the application's user model to cast it —
  `'password' => 'hashed'`, which a stock Laravel model has and a hand-written one may
  not. Without that cast the password was stored exactly as typed, and since Fortify
  verifies with `Hash::check()` the account could then never log in. The editor now
  hashes password attributes unless the model already casts them, so the stock case is
  byte-for-byte unchanged and the unsafe one is fixed.

### Changed

- **`leap.login_image` defaults to `null`** instead of a random `https://picsum.photos`
  photo, so a login page no longer calls a third party out of the box. The picsum URL
  stays in the config comment as a ready example. Only a freshly published
  `config/leap.php` is affected — an existing config keeps whatever it has.

### Fixed

- **The Users module follows the configured auth provider.** It derived its model from
  its own class name (`App\Models\User`), so a project authenticating anything else —
  `App\Models\Admin`, or a `User` outside `App\Models` — got a module pointed at a class
  that does not exist. It now reads the model from the auth provider.

- **`owenvoke/blade-fontawesome` must be 3.2.2 or newer.** The constraint was `^3.1`, and
  v3.2.1 of that package declares `"php": "^8.3"` while still using PHP 8.4-only syntax in
  `SyncIconsCommand`. On PHP 8.3 that file is a `ParseError`, and because its service
  provider registers the command, *every* artisan call fatals — not only the icon sync.
  v3.1.0 was safe (it correctly required php ^8.4, so Composer skipped it on 8.3); v3.2.1
  is the version that claims support it does not have.

- **`laravel/pint` must be 1.18.1 or newer.** Pint ships a prebuilt phar and the v1.18.0
  build is broken on its own: every run dies with `Call to undefined method
  PhpCsFixer\Config::setParallelConfig()`. Only a `--prefer-lowest` install picked it up.

- **Stale caching documentation.** `docs/upgrading.md` claimed `leap.cache` defaults to
  on and can be disabled with `LEAP_CACHE=false`, contradicting the same document a few
  lines down: the page-tree cache was removed and `LEAP_CACHE` is a no-op. `docs/template.md`
  still explained the consent design in terms of server-side page caching.
  `docs/caching.md` was already correct and is unchanged.

### Added

- **Releases are published from the changelog.** Pushing a tag now creates a GitHub
  release with that version's `CHANGELOG.md` section as its notes. Packagist reads tags
  and never needed them, which is why the first 78 tags produced none.

### Tests

360 tests, up from 291. New coverage for the `LeapAuth` middleware, the logout route, the
passkeys asset route (both enabled and disabled), the Dashboard/Navigation/Toasts
components, user and role management (including the two password bugs above), the
`NavigationItem` trait, `HasMedia`, the `Mediable` pivot, `ToastsValidationErrors` and
`ImageGenerator`. `tests/TestCase.php` now registers the `Leap` facade alias and the
blade-icons providers that package discovery gives a real application, so a full page
render works in a test.

## [0.10.18] — 2026-07-23

### Changed

- **The login, forgot-password, reset-password and 2FA screens share one scaffold.** The
  identical dialog/logo/status wrapper is now an `x-leap::auth-card` component. The status
  message it shows (`.form-message`) had no styling at all and now has some.

- **CSS tokens replace repeated literals.** `--leap-tint-dark` and `--leap-line-light` stand in
  for the two most-repeated `rgb(…)` values, `--leap-radius-lg` for the recurring 6px radius, and
  a hard-coded `#0cb` became `var(--leap-blue-light)`. Two opt-in utilities, `.leap-center` and
  `.leap-overlay`, are available for the repeated flex-center and full-screen-backdrop patterns.

- **The AI image pipeline lives in one trait.** The generate→park→preview→accept→store→describe
  flow existed twice, nearly line for line, in the editor and the filemanager. Both now use
  `InteractsWithAiImages`; the components only declare their permission, target folder and
  language file, and keep their own handling of the accepted image.

- **Repeated snippets became shared helpers.** `Leap::localize()` resolves a per-locale array to
  one string (was open-coded six times), `toastValidationErrors()` turns a failed validator into
  toasts (was copied three times), `Media::TYPES` is the single list of which extensions and MIME
  types count as image/bitmap/audio/video (was two drifting copies), `ImageGenerator::ratio()` is
  the one aspect-ratio parser, and `Attribute::foreign()`/`pivot()` share one relation builder.

- **`Resource::translatable()` resolves itself.** `hasTranslation()` used to return wrong results
  until something happened to call `getModel()` first (the editor called it just to prime the
  property). The translatable attribute list is now resolved lazily on first use.

- **Saving no longer asks the database three times whether pivots changed**, and the
  "N columns updated" toast now counts pivot changes too.

### Security

- **A permission only grants when it is strictly `true`.** An operator-precedence slip
  (`?? false === true` parses as `?? (false === true)`) meant the permission gate returned the
  raw stored value instead of comparing it to `true`, so any truthy value — `1`, `"yes"` — passed.
  The comparison is now explicit and covered by a regression test.

- **Uploaded SVGs are sanitized.** SVG is XML that can carry scripts, and the filemanager disk is
  typically public and same-origin — an SVG with an embedded `<script>` would run in the session
  of anyone opening its URL. Uploads now strip script and foreignObject blocks, inline event
  handlers and `javascript:` URLs before storing. Opt out with
  `leap.filemanager.sanitize_svg => false`.

- **Destructive filemanager operations re-validate their paths.** `$selectedFiles` and
  `$openFolders` are public Livewire properties a hostile client can set directly; delete, crop,
  focus-point, alt-text and upload now refuse dot-segments and absolute paths the same way rename
  already did.

- **The JSON read-only field escapes its values.** The `json` attribute renders stored JSON —
  often user-submitted data such as form submissions — and printed keys and values unescaped,
  allowing stored XSS in the admin. Same for the 2FA status message, escaped for consistency.

- **Disabling e-mail 2FA always checks permission.** `disableTwoFactorEmail()` took a
  `$silent` flag that skipped the permission check, and Livewire methods are client-callable with
  arbitrary arguments. The silent variant is now a protected method the client cannot reach.

### Fixed

- **Logging with a string context no longer crashes when another module is active.** The
  module-mismatch branch in `CanLog::log()` wrote an array key onto the string before the
  string-to-array normalisation ran — a PHP 8 fatal. The context is now normalised first.

- **Upload size config accepts lowercase suffixes.** `bytes()` only knew `K/M/G`, so a
  `upload_max_filesize` of `'20m'` was read as 20 bytes and rejected nearly every upload.

- **A module priority of `0` is honoured.** Module discovery and `getPriority()` used `?:`,
  which treats `0` as unset and overwrote it with a fallback; both now use `??`. Module discovery
  also no longer trips over an empty module list.

- **AI replies wrapped in prose decode reliably.** The JSON object in a provider reply was
  extracted with a greedy brace match, which corrupts the decode as soon as the surrounding prose
  contains a `}`. Replies are now decoded directly (code fences stripped) with a balanced-brace
  fallback, shared by translation and alt-text generation as `AiTask::decodeReply()`.

- **The disable-2FA and delete-passkey buttons are red again.** Profile used a `danger` button
  variant that has no CSS; they now use the same `secondary` variant as every other destructive
  button.

- **Debug leftovers removed.** A stray red `OPTION` style in the select styling, a red
  placeholder background on the file-browser dialog, a dead `padding` declaration and a
  commented-out `dd()`.

- **A slug only has to be unique among its siblings.** `HasSlug` has always scoped slug
  generation to siblings (the same slug may repeat under a different parent — `/a/options` and
  `/b/options` are different addresses), but the editor's `unique()` rule was global and rejected
  exactly that: a second "Options" page could not be created under another parent. The rule now
  carries the same sibling scope the model uses, taken from the parent being edited, so it
  re-scopes when you move the page. Flat models without a parent column keep global uniqueness.

- **Only a root page can claim the reserved "/" slug.** Sibling-scoped uniqueness (above) would
  otherwise allow one "/" per parent, and such a page is broken: "/" deeper in the tree resolves
  to its parent's own path, so the page is unreachable, shows up twice in the sitemap and can
  displace the real homepage. Giving "/" to a page that has a parent is now a validation error
  that says so, instead of silently producing a duplicate URL.

## [0.10.17] — 2026-07-23

### Added

- **A slug can follow its title, on your terms.** When you change a title in the editor, an
  unedited slug on a freshly created record follows it automatically (you are still setting the
  page up). On an older record — or once you have edited the slug by hand — the change instead
  offers an inline "update the slug to …?" suggestion right under the slug field, so a live,
  indexed URL is never changed without a click. The window is configurable via the new
  `leap.slug_follow_minutes` config (default 60, `0` = always ask). The suggestion renders on the
  slug field's own label row, right after its hint. `leap:module` now also emits the slug field
  directly after its title (whatever the column order), so a generated module shows the prompt
  where you are looking.

### Fixed

- **Editing a title no longer crashes the editor on a multilingual page.** The editor refreshes a
  slug field's placeholder from its source field as you type, but on a translatable source Livewire
  can hand the hook the whole per-locale array rather than the active locale's string. `Str::slug()`
  was then given an array and threw "Array to string conversion" — hit, for example, when changing
  the Dutch title of a page that has no English content. The value is now narrowed to the active
  locale first, exactly as `refreshSlugPlaceholders()` already does.

- **A page written in only one language no longer forces the default locale.** A required
  translatable field was required specifically in the default (first configured) locale, so on a
  site whose first locale is English a Dutch-only page failed with "the title field is required" for
  the empty English tab. A required translatable field is now required in at least one locale, with
  a single clear message when no locale is filled.

- **An untranslated locale no longer borrows another locale's slug.** `HasSlug` derived a locale's
  slug from the default-locale title when its own title was empty, so saving a page written in only
  English gave its Dutch slug the English title's slug. Each locale now derives its slug from its own
  title only; a locale without a title gets no slug (empty = not routable there). Already-borrowed
  slugs are left untouched — clear the field and save to drop one.

- **Editor validation messages name the field and its language.** A per-locale validation error
  showed the raw `data.title.en` path, and live (as-you-type) validation used Laravel's default
  wording — so emptying a title showed both "…required when none of data.title.nl are present" while
  typing and a second message on save. The editor now supplies its own messages and per-locale field
  labels (e.g. "Title (English)"), so live and save-time validation read the same and every
  per-locale message names the field and language instead of a dotted path.

## [0.10.16] — 2026-07-22

### Fixed

- **A translated field shows its translation straight away, and without escaped slashes.** Two
  faults in the same click. The prompt was built with `json_encode()` but without
  `JSON_UNESCAPED_SLASHES`, so the model was handed `<\/p>` and — told to preserve the markup
  exactly — handed it back verbatim, into the editor and then into the database. And a rich-text
  field sits in `wire:ignore` and is only read into TinyMCE when the editor opens, so a value
  written on the server reached neither the editor nor the click-to-edit preview: the translation
  arrived, invisibly, and only showed itself after switching language tabs, which rebuilds the
  field. Translating now announces itself and the field pulls the new value back in.

- **The spinners spin, and the upload row fades out.** Both `@keyframes` blocks sat nested inside
  a selector, and CSS nesting only permits conditional at-rules there — so browsers dropped them,
  the animation names were never defined, and every `animation` referring to them did nothing at
  all. The AI alt-text button had therefore never turned while it worked, and a finished upload
  never faded. Both are at the top level now, and a test walks the served stylesheet to keep them
  there. The translate button had a second fault of the same kind: it sets `leap-alt-generating`
  alone while the rule demanded `.leap-alt-generate-btn` as well, so it matched nothing.

- **A dialog opened from the editor covers the window instead of the panel.** The editor slides in
  with a `transform`, and a transformed element becomes the containing block for everything
  `position: fixed` inside it. Every modal opened there was therefore bounded by the panel and
  scrolled along with its content rather than staying put over the page. They are rendered at the
  admin root now, through a `teleport` prop on the modal component — at `.leap` rather than the
  body, because the font lives there and outside it a dialog falls back to the browser default.

- **A module that allows CSV import no longer dies on its own index page.** The index template
  read `$this->allowImport['type']` — a key nothing sets, generates or documents, and that no
  other code reads. A resource declaring `$allowImport` the way it is meant to, with the columns
  a file may hold and the attributes they fill, therefore threw `Undefined array key "type"`
  before drawing a single row. CSV is the only import there is, so the check now defaults to it;
  set the key explicitly to hide the button.

### Added

- **Generate an image with AI, next to the button that browses for one.** A media field had one way
  in: pick a file that already exists. Filling a fresh page section therefore stalled on finding
  stock photography before the section could be finished. A wand button beside the browse button
  now opens a dialog whose prompt is **prefilled from the section's own content** — the record
  title plus that section's text, at the language tab being edited, markup stripped — so the image
  is about the copy it sits next to. The file manager's header has the same button for a free-form
  prompt.

  Off by default, like the other AI features: set `leap.ai.image.provider` to `gemini` or `openai`
  (Anthropic has no image API). Generating only produces a preview — the bytes wait in the cache
  and *Use image* is what stores the file, so a result you reject leaves nothing behind. The result
  is always a JPEG at the aspect ratio you picked, cropped by Leap rather than left to whichever
  canvas sizes the provider happens to offer, and clicking it opens it full screen before you
  commit. Alt text is generated for the new image in the same pass, when the `alt_text` task is
  configured and `leap.ai.image.alt_text` is left on.

  Images are stored **per module**: `leap.ai.image.folder` defaults to `{module}`, so a Page's
  images land in `pages/` and a News item's in `news/`. The folder name comes from the module
  class, not its translated title — it does not move when the admin language changes.

  The dialog shows what a generation costs: an estimate before, the actual amount after. Both are
  computed from a rate per model rather than reported by the provider, which returns token counts
  only — so the amounts exclude VAT and ignore free tiers. The rates ship with the package rather
  than in the published config, where they would freeze on the day they were published; they are
  refreshed with an update, and `leap.ai.pricing` overrides one. Where a provider charges by
  quality — OpenAI does, up to 35x between low and high — the estimate follows
  `leap.ai.image.quality`, quoting the ceiling while that is left at the provider's `auto`. A model
  with no known rate shows no price rather than a wrong zero. Every generated image records its
  model, prompt and cost in the media row's `meta['ai']`.

  See [docs/ai.md](docs/ai.md).

- **Live demo site.** [leap.nickdekruijk.nl](https://leap.nickdekruijk.nl) runs a stock
  `leap:template` install; log in on [/admin](https://leap.nickdekruijk.nl/admin) with
  `info@example.com` / `leapdemo`. The site resets itself to its seeded state 15 minutes
  after the last change, so visitors can safely try everything.

## [0.10.15] — 2026-07-21

### Fixed

- **A section switched off no longer takes a wrapper's opening or closing tag with it.**
  `sections()` marked `_first` and `_last` across every section it read, active or not, and left
  the filtering to the template — which then dropped whichever section carried the mark. A
  carousel is a run of slide sections: the first opens `<section class="slider">` and the last
  closes it. Deactivate the last slide and the closing tag went with it, so the sections below
  rendered *inside* the carousel — fixed height, `overflow: hidden` — and drew over it. With two
  slides, switching off either one broke it.

  `sections()` drops inactive sections itself now, before the run is marked, so a template can no
  longer get the order wrong. A section with no `active` key at all is kept, as before.

  Templates filtering with `->where('active', true)` keep working; the filter is simply redundant
  now. The stub views in leap-template have had theirs removed.

## [0.10.14] — 2026-07-20

### Fixed

- **`showIf()` reads a translatable trigger at the locale being edited.** The `x-show` it
  produced pointed at the trigger field itself, which is right for a plain one — but a translatable
  section field is stored per locale, `{"nl": "", "en": ""}`, and in JavaScript an object is always
  truthy. So the dependent field appeared the moment the trigger was touched in any language, and
  stayed once it was cleared again: the one thing the option exists to prevent.

  The path now reaches into the active locale when the trigger is translatable, with optional
  chaining because the key does not exist until the field is first written to. A plain trigger is
  read exactly as before, and a trigger naming a field that is not in the section falls back to the
  old path rather than raising.

- **A hidden field no longer leaves a gap where its row was.** The `x-show` went on a `<div>`
  wrapped around the field, which put an element between the fieldset and its children — and the
  fieldset lays those out itself, so a hidden field still took up its row. It sits on the field's
  own `<label>` now, which is the root every input component renders, so one place covers all
  eleven of them and the wrapper is gone.

### Changed

- **`showWhenTrue()` is now `showIf()`.** The old name promised a boolean, while any truthy value
  has always shown the field — a text field with something in it counts, which is the whole point
  of the fix above. `showWhenTrue()` stays as a deprecated alias and sets the same thing, so
  projects using it keep working untouched.

## [0.10.13] — 2026-07-20

A user without a role sees nothing in the panel — `RequireRole` 403s them — and `leap:user`
could only fix that by asking a question, which a scripted install has nobody to answer.

### Added

- **`leap:user --role` attaches a role without a prompt.** Bare (`--role`) takes the first
  role, `--role=superuser` or `--role=1` names one. An unknown name fails with a message
  instead of leaving an account that cannot log into anything.

### Fixed

- **A pending invitation no longer counts as a role.** The "does this user already have a
  role" check ignored the pivot's `accepted` column, so a user whose only role was still
  unaccepted was left alone — and then 403'd by `RequireRole`, which only looks at accepted
  ones. Such a row is now accepted rather than duplicated.

## [0.10.12] — 2026-07-17

A translatable attribute is stored as json, and three things asked the database for it by
column name — getting `{"nl": "Aap", "en": "Ape"}` where they meant the text in it. Ordering
was reported; the other two turned up looking for more of the same. An index filter had a
fault of the same shape: it read what the index had rendered instead of asking the database.

### Fixed

- **An index filters a foreign or pivot column by id, not by the text it renders.** A pivot
  column renders as the values of the row joined into one string, and the filter was built
  from that string: an article tagged both Update and Announcement offered "Update,
  Announcement" as a filter option of its own, and picking Update alone returned nothing — the
  filter was an exact match in PHP on the rendered value, so a single tag could never equal a
  joined pair.

  Both ends now speak ids, and the options come from `Attribute::getValues()`, so the `scope`,
  `orderBy` and `index` columns of the attribute keep deciding what an option reads like and
  in which order. Only values that are in use are offered, so no option can return an empty
  index. A pivot on a `MorphToMany` reads its options with the morph constraint: the pivot
  table is shared, and without it a vocabulary tagging several content types would offer the
  tags of one resource in the filter of another.

  The id-keyed filters are applied to the query — a pivot through `whereHas`, a foreign
  through a plain `where` — rather than to the fetched rows. Every other type keeps filtering
  on its rendered value, because a json key, an accessor or a checkbox only exists once the
  row is rendered.

  The option list does not look at `$active` or the treeview branch, so a value attached only
  to an inactive row is still offered. One query for the whole column is worth that: the old
  option list read the entire table again for every filterable column.

- **An index search no longer matches the json.** `title LIKE '%nl%'` searched the raw
  `{"nl": .., "en": ..}`, so searching an index for "nl" or "en" returned every row — they are
  keys of every value. A translatable attribute is now searched per language, values only.

  It searches all of them, not just the active one: the panel is the one place a site's
  languages sit side by side, and being in the Dutch panel is no reason to be unable to find a
  page by its English title.

- **`unique` validates translatable attributes again.** The rule named the column plainly, so
  it asked where `slug = 'over-ons'` while slug held `{"nl": "over-ons", ..}` — a json object
  never equals a string, so it matched nothing and every duplicate passed. Worse than a missing
  check: `HasSlug` then quietly appended a `-2` on save, leaving the editor neither warned nor
  given the slug they typed. Each language is unique in its own right; the rule now says so.

- **An index ordered by a translatable column now sorts by the text, not the json.** A
  translatable attribute is stored as `{"nl": "Aap", "en": "Ape"}`, and the index ordered by
  the column itself — so MySQL compared json objects rather than the text in them. Every row
  sorted equal: ordering by a title did nothing, and descending read exactly the same as
  ascending. Ordering now addresses the json path of the active locale, which the query
  builder turns into the driver's own accessor.

  Reported as descending being broken on text columns, which it looked like from the outside:
  a plain column (a name, an email) was never affected, and ascending on a translatable one
  was just as broken — only less obviously, since there was no order to be wrong about.

  It hid behind SQLite, which has no json type: the column is text, so ordering it compares
  the raw json string, which sorts by whichever locale spatie writes first — right by
  accident, as long as that is the locale you are reading. The suite says so where it can:
  only the active-locale case can fail on SQLite, and it does against the old code.

## [0.10.11] — 2026-07-16

### Fixed

- **An index only groups into letters when it is ordered by text.** The group header is the
  first character of the ordered value, which says something for a title and nothing for
  anything else: ordering by a date put one "2" over every row of this century, an id grouped
  by its leading digit, and a select column headed "1" and "2" over rows reading "Active" and
  "Inactive" — the index renders a select's label, not the value it would group by.

  The guard was a single exception, `type != 'number'`, which could never have covered the
  first two: `Attribute::$type` defaults to `'text'`, so an id — never given a type — was
  indistinguishable from a title. `Resource::indexGroupable()` now asks three things instead:
  what the attribute says it is, what it renders, and what the model casts the column to.
  `getCasts()` always carries the primary key, so an id is caught for being an int rather than
  for being called "id". A column that declares nothing and is cast to nothing still groups.

  `indexGroupChar()`'s `$attribute` parameter is now optional and no longer passed: the index
  handed it whatever the header loop had left in scope, never the ordered column, and the
  method reads that from `$this` anyway.

## [0.10.10] — 2026-07-16

### Added

- **`HasDocumentMeta::metaDescription()`** — the `description`, falling back to the `intro` a
  listed content item already carries as its card text, else `''`. Both fields are nullable, so
  an item with only an intro used to emit no meta/OG description at all, while its JSON-LD used
  the intro and ignored the description. One method now answers "the descriptive text of this
  record" for the layout, the structured data and the search excerpt alike.
  See [docs/template.md](docs/template.md#hasdocumentmeta).

### Fixed

- **`HasDocumentMeta` no longer throws on a partly translatable model.** It checked only whether
  a model had `getTranslation()`, then called it for every meta attribute — but a translatable
  model asked for an attribute outside its `$translatable` throws `AttributeIsNotTranslatable`.
  Attributes are now checked against the model's translatable set and read as plain attributes
  otherwise, making good on the trait's promise to work on any model.

## [0.10.9] — 2026-07-16

### Changed

- **Documented that content types are named in English**, whatever language the site speaks.
  The name is code — the class, the table, the `leap.content` key, the section name — and
  never a URL: an overview lives at the slug of the page whose section lists that type, and
  detail pages at `{that slug}/{item slug}`. Both are per locale and the editor's to change,
  so a Dutch site is `/berichten` and its English twin `/news` from one `News` model. A Dutch
  class name buys nothing a visitor can see, and costs `Str::plural()` its accuracy.
  See [docs/content-types.md](docs/content-types.md).

## [0.10.8] — 2026-07-16

### Fixed

- **An unprefixed URL now renders the locale that claims it.** `Leap::detectLocale()` only
  ever set a locale for a *prefixed* URL, so `/` was left at whatever `APP_LOCALE` said. On a
  site whose first `leap.locales` entry was `nl`, an `.env` carrying `APP_LOCALE=en` rendered
  `/` in English while every URL rule still treated `/` as the Dutch page: English answered
  on both `/` and `/en`, Dutch on nothing at all, and the language switcher, canonicals and
  sitemap all pointed at the wrong one. One line in an untracked file, and the whole URL
  structure was wrong — silently, and differently per environment.

  Which locale is unprefixed is declared by `leap.locales` in `config/leap.php`, which is
  deployed with the code; `detectLocale()` now applies it explicitly. `APP_LOCALE` is left to
  what it is for — the console, queues and mail — and can no longer reach the frontend's URLs.

  The `Route::leapLocalized()` macro was never affected: it attaches `SetLeapLocale` to every
  locale group, the default one included.

  This also makes the two settings mean separate things, and lets them disagree on purpose:
  `leap.locales` decides the site's URLs, `APP_LOCALE` decides the admin, console, queues and
  mail. An English admin on a Dutch site is now a supported setup rather than a broken one.
  See [docs/multilingual.md](docs/multilingual.md#leaplocales-vs-app_locale). (On a
  monolingual site nothing is prefixed, so `APP_LOCALE` still decides the language outright.)

## [0.10.7] — 2026-07-16

### Added

- **`NickDeKruijk\Leap\Traits\HasSections`.** The read side of the sections editor — media
  merged in, per-locale fields resolved to the current locale, sorted, `_first`/`_last`
  flags — now lives here instead of being copied into every project by `leap:template`.

  Everything it knows is this package's own: the shape `Attribute::sections()` stores, the
  `Mediable` rows uploads land in, the `_sort`/`_name` keys the editor adds, and
  `leap.locales`. Change the editor and this has to change with it, so keeping them apart
  meant a fix could not travel. It already cost something: the monolingual crash fixed in
  leap-template 0.10.4 never reached any site installed before it, because their copy was
  frozen. Sites only escaped by being multilingual, where the broken branch happened to be
  the right one.

  `leap-template` 0.10.8 stops shipping its stub; the models use this trait directly, as they
  already could have for `HasSlug` and `Classes\Video`.

## [0.10.6] — 2026-07-16

### Changed

- **The passkey login button only shows once a passkey exists.** On a fresh install the
  button could not work for anyone, and said so to no one: with an empty `passkeys` table
  the browser opens an empty picker, and the `NotAllowedError` from dismissing it is
  swallowed by `passkeys.js` — so the click did nothing at all. Registration lives behind
  the login (Profile), so hiding the button until the first passkey is registered locks
  nobody out; it appears by itself once someone has one.

  The check is deliberately global rather than per-account: keying it on the typed email
  would let anyone probe which accounts exist and which of them have a passkey. It costs
  one indexed `EXISTS` per login render. `leap.auth_passkeys.enabled` still switches
  passkeys off entirely, login *and* Profile.

### Removed

- **The `brick/math` requirement, and the `-W` it existed for.** Install with a plain
  `composer require nickdekruijk/leap` again. The require was never about using
  brick/math — Leap has no such code. It was there to pull brick/math into Composer's
  update whitelist so that a partial `composer require` was allowed to *downgrade* it to
  the `^0.17` the WebAuthn chain accepted; without that, Composer silently installed an
  ancient Leap instead of erroring (0.9.10), and `-W` was the documented workaround.

  That whole chain now accepts `brick/math` `^0.18`: `spomky-labs/cbor-php` 3.3.0,
  `web-auth/cose-lib` 4.6.0 and `spomky-labs/pki-framework` 1.5.0. Nothing caps it below
  what a fresh Laravel already locks, so no downgrade is ever needed and the require has
  nothing left to do. Verified against a fresh `laravel/framework` install: a plain
  `composer require` pulls in the current Leap with `brick/math` staying at 0.18.0.

## [0.10.5] — 2026-07-16

### Changed

- **Reverted 0.10.4's `brick/math` widening**, back to `^0.17`. It made no practical
  difference at the time — the WebAuthn chain still capped `brick/math` at `^0.17`
  regardless of what this package allowed. Superseded by 0.10.6, which drops the require
  altogether.

## [0.10.4] — 2026-07-16

### Changed

- **`brick/math` now accepts `^0.18`.** `spomky-labs/cbor-php` 3.3.0 lifted its `^0.17`
  cap, so the mirrored constraint here follows. Leap does not use brick/math in code: the
  require exists only to pull it into Composer's update whitelist, so that
  `composer require nickdekruijk/leap` is allowed to downgrade it to whatever the WebAuthn
  chain still accepts (see 0.9.10). The constraint's *value* barely matters while
  something downstream caps it lower — its presence is the point — but it must not be the
  thing capping everyone once nothing else does.

  Once no package in that chain caps `brick/math` any more, **drop the require entirely**
  rather than widening it again: it exists to permit a downgrade that would no longer
  happen. `composer why-not brick/math 0.18` says whether that day has come.

## [0.10.3] — 2026-07-15

### Removed

- **The "installed as a dev-only dependency" console warning** (added in 0.10.1). It
  called `Composer\InstalledVersions::isDevRequirement()`, which only exists on Composer
  2.2+, so on older Composer it threw "Call to undefined method" on every console command.
  A package policing how it was required is scope creep — the two-package install is
  documented in the README instead. The `composer-runtime-api` requirement stays (used by
  `InstalledVersions::getInstallPath()` for the passkey routes).

## [0.10.2] — 2026-07-15

### Fixed

- **`Media::dimensions()` on Laravel 13.** Laravel 13 ships a native `Illuminate\Image`
  bound to the same `image` container key that intervention/image-laravel's facade uses,
  so `Image::read()` resolved to Laravel's manager — whose Intervention bridge calls a
  method absent in intervention/image 3.x — and dimension detection returned null. Build
  the Intervention `ImageManager` directly (`Media::imageManager()`), bypassing the facade.

## [0.10.1] — 2026-07-15

### Added

- **Console warning when leap is installed as a dev-only dependency.** leap is the
  runtime admin panel, so it must be a normal (non-dev) requirement; if it is only a
  dev requirement, `composer install --no-dev` removes it and `/admin` vanishes in
  production. Detected via `Composer\InstalledVersions::isDevRequirement()` (adds a
  `composer-runtime-api: ^2.0` requirement); shown on the console only, and never while
  developing leap itself. *(Removed again in 0.10.3.)*

## [0.10.0] — 2026-07-15

A breaking release. See [docs/upgrading.md](docs/upgrading.md) for the migration steps.

### Added

- **Frontend content types (news / events / generic).** Models rendered as a card row: a
  teaser on a page, a filterable overview of their own, and a section-based detail page
  each. Registered in the new `config('leap.content')`, which drives routing, the Page
  editor's card-row sections, live search and `sitemap.xml`. Generate one with the new
  `php artisan leap:content <Name>` (three archetypes — news is chronological with a
  required `published_at`, event has date/time + `future()`/`past()` and a scheduled
  `published_at`, generic is hand-ordered). See [docs/content-types.md](docs/content-types.md).
- **Shared tag filter** (`app/Traits/HasTags.php` + a polymorphic, translatable `Tag`),
  opt-out with `leap:template --no-tags`. Cards fill their row's height, are one clickable
  link, and have hover/keyboard-focus states; detail pages carry JSON-LD.
- **`app/Leap/Concerns/ContentSections.php`** — the Page resource's section blocks,
  shared with every content type.

### Changed

- **`leap:template`/`leap:content` moved to the dev-only package
  `nickdekruijk/leap-template`** (`composer require --dev`). `leap:module` and `leap:user`
  stay in core. `leap:module` and `leap:content` now refuse to run on production without
  `--force`.
- **`sitemap.xml` and live search read `config('leap.content')`**; `leap.sitemap.models`
  is kept only for models outside that registry.

### Removed

- **The `highlights` section** (demo-only) — replaced by model-backed content types.
- **The page-tree cache** (`config('leap.cache')`, `PageController::flushPageCache()` and
  the `Page` cache-flush events). `getPages()` is memoized per request with `once()`;
  remove `LEAP_CACHE` from `.env`.

## [0.9.17] — 2026-07-14

### Fixed

- **`leap:template` wrote routes that fail Pint.** It added the catch-all and the sitemap
  route with the controller fully qualified inline, which `fully_qualified_strict_types`
  rejects — so every scaffolded project started out failing its own style check, on a file
  it never wrote. The controller is now imported and named plainly. Projects that already
  have the old form are recognised (the check matches the controller reference, not the
  whole line), so re-running the installer does not end up adding the routes twice.

## [0.9.16] — 2026-07-14

### Fixed

- **The template's test suite could not run on CI.** Minify's import paths are relative
  (`../resources/css/`), which only resolve when the working directory is `public/` — true
  for a web request, false for anything run through artisan — and `testing` sat in its
  `skip_environment`, so during tests it did not compile at all but pointed at
  `public/css/builds/app.css` and hoped it was there. Together that left the suite
  depending on a build left behind by an earlier browser request: green on a developer's
  machine, five hundred errors on a fresh checkout. Worse, tests that read the compiled
  CSS were checking whatever a dev build had produced rather than the sources in the
  repository. `leap:template` now installs a `config/minify.php` with absolute import
  paths that compiles during tests, and the layout refers to vendor assets by absolute
  path.

## [0.9.15] — 2026-07-14

### Added

- **Cookie consent** (`leap.consent`). Banner, cookie table, CSS and JS ship with the
  package rather than as template stubs: a fix to something that has to hold up legally
  should reach every site through `composer update`, not leave each one on its own frozen
  copy.

  - **Nothing loads before it is allowed.** Pages are cached, so the HTML is identical for
    everyone and never contains a tracker or an `<iframe>`. Anything needing permission
    sits in a `<template data-consent="…">`, which the browser parses but does not run —
    no script executes, no request goes out, not even for an external `src`. It is cloned
    into the page only once that category is granted. So an editor pastes GA4, Meta or
    Hotjar's own snippet into a `scripts_<category>` setting and it works unchanged; the
    template knows nothing about any of them.
  - **The registry is a manifest, not decoration.** Purpose and retention are declared by
    hand, because no scanner can tell you what a cookie is *for* — and that is exactly
    what a privacy statement must state. `leap::cookie-table` renders it on the privacy
    page, and a browser test measures the real site against it: **a cookie that turns up
    without being declared fails the build.** Adding a service changes the registry's
    fingerprint, which expires consent already given — it covered what was on the table at
    the time, and no longer does.
  - **Matomo** is supported directly, because its cookieless mode is worth having: with
    `requireCookieConsent` it measures every visitor without setting a cookie, so the
    cookie law is never triggered and the people who refuse still show up in the figures.
    Consent only switches its cookies on. Nothing else can do this.
  - **The banner is a bar, never a wall**: no backdrop, no focus trap, no scroll lock. A
    visitor who ignores it can use the whole site. Refusing is one click, exactly like
    accepting, and nothing is pre-ticked — a banner that holds the content hostage is a
    cookie wall, and consent given to be rid of a barrier is not freely given, which makes
    it worthless.
  - Switchable per project: `enabled`, `default` (`denied`/`granted`) and `granular`
    (per-category screen, or plain accept/refuse). `window.consent.has()` answers in every
    configuration, so gated code stays on one path whether a banner exists or not.

  The banner's markup, class names and `window.consent` are **public API** — projects
  style it from their own stylesheet, so renaming a class breaks their overrides.

- **Video section** in the frontend template. YouTube or Vimeo, told apart by the id —
  Vimeo's are numeric. Nothing third-party sits in the page: the player is built in the
  click handler, and the poster is fetched from the provider once and stored locally,
  because hotlinking it would call on YouTube on every page view — the very thing a
  click-to-load player exists to avoid. Behind the "embeds" consent category, with a
  two-click way out so refusing embeds site-wide does not mean never watching anything.

  The logic lives in `NickDeKruijk\Leap\Classes\Video`, with a thin `App\Support\Video`
  stub around it (the `HasSlug` pattern), because it carries a fair amount of hard-won
  knowledge: YouTube only has a maxresdefault poster for HD uploads, Vimeo will only tell
  you where its poster is through oEmbed, and Safari refuses to autoplay a cross-origin
  YouTube frame with sound no matter what — youtube.com instead of youtube-nocookie.com,
  playsinline and the IFrame API were all tried and all blocked. None of that is worth
  rediscovering per project.

- **Cookie overview section** for the privacy page, rendering `leap::cookie-table`.

- **`leap:template` links `public/storage`.** Leap stores media on the `public` disk and
  the template serves it from `/storage`. Without the link nothing an editor uploads
  renders, and the failure points the wrong way: the file is plainly there on disk, but
  `asset_resized()` reports the *original* as missing. It was only mentioned in the
  closing notes, which is not enough for something every image depends on.
- **`leap:template` keeps generated assets out of version control.** `public/css/builds`
  and `public/js/builds` are written on request by `nickdekruijk/minify` from the sources
  under `resources/`, and the resize cache is filled by `nickdekruijk/imageresize` — but
  nothing stopped a project from committing any of it. Every branch then carries rebuilt
  artifacts that conflict on merge, and a stale copy can mask a broken source. The command
  now adds them to `.gitignore` (skipping rules that are already there). They regenerate
  on the first request, directories and all.

### Changed

- **The template's resize route is now `resized`, not `media/resized`.** Nothing else ever
  lived under `media/`, so it was an empty wrapper — a leftover from an older admin system.
  Only the template's own `config/imageresize.php` changes; the `nickdekruijk/imageresize`
  default is untouched, so no existing project moves.

## [0.9.14] — 2026-07-13

### Changed

- **Submenus no longer fold inside the hamburger panel.** On a phone there is room to
  simply list a submenu under its parent, one step smaller — a dropdown inside an
  already-open panel is a tap for nothing. Desktop keeps the caret and the fold. Alpine
  writes `display:none` inline on a hidden submenu, which no stylesheet can override, so
  `navigation()` gained a reactive `isMobile` (via `matchMedia`, so it also survives a
  window resize) and the submenu shows on `subOpen || isMobile`.

### Fixed

- **A cramped navigation bar broke menu items in half** instead of giving way. With a
  wide logo and a long menu, items like "Over ons" wrapped onto two lines. Menu links are
  now `nowrap`, and the logo is what yields: it shrinks (capped with `max-height`, so it
  scales down proportionally rather than squashing) while the menu keeps its size. The new
  `--logo-min-width` token sets how small it may get before the hamburger should take over.

## [0.9.12] — 2026-07-13

### Added

- **Shrinking navigation bar in the frontend template** — the sticky bar now animates
  from `--nav-height` down to `--nav-height-compact` as soon as the page scrolls, and
  starts out compact on mobile, where there is no room for the tall state. A tall
  header reads well on arrival but wastes vertical space while reading. It reuses the
  `.scrolling` class Alpine already sets, so no new JavaScript. Both a text logo
  (`--logo-font-size` / `--logo-font-size-compact`) and an `<img>` logo
  (`--logo-height` / `--logo-height-compact`) shrink along with it; duration is
  `--nav-shrink-duration`. Unset the `*-compact` tokens for a bar of fixed height.

### Fixed

- **`leap:user` did not work non-interactively at all** (`--no-interaction`, CI, a
  provisioning script). It leaned on prompts that cannot be asked:
  - Without an e-mail argument it crashed with Prompts'
    `NonInteractiveValidationException` instead of saying what was missing.
  - With one, the password prompt came back blank, so it fell back to a randomly
    generated password — and never printed it. The account was created and immediately
    unreachable, since nothing stores that password in the clear.

  The command now prompts only when it is actually running interactively, always shows a
  generated password, and falls back to the e-mail's name part when no name is given. It
  also warns when the new user ends up without a role (the role prompt defaults to "no",
  leaving an account that sees nothing in the admin panel), and no longer crashes when no
  roles exist yet. The command had no tests; it has seven now.
- **`leap:module` generated a module PHP could not load.** The resource normally
  carries its model's basename (`App\Leap\Project` for `App\Models\Project`), and the
  generated file imported the model — colliding with the class it was declaring:
  *"Cannot redeclare class App\Leap\Project (previously declared as local import)"*.
  It also emitted `public $model = App\Models\Project::class` without a leading
  backslash, which resolves relative to `App\Leap`. The model is now referenced fully
  qualified and never imported. The command was effectively unusable for any model
  whose name is used as-is, i.e. the default. The existing test only asserted on the
  generated *source text*, so it never noticed; it now lints and loads the file.
- **In-page anchors no longer land under the navigation bar** in the frontend template:
  `scroll-margin-top` now uses the compact height, since a jump to an anchor always
  happens with the bar already shrunk.
- **The logo no longer disappears behind the open mobile menu.** `.nav-main-container`
  is a fixed panel pinned to the top of the viewport, so it covered the whole bar; the
  hamburger lifted itself above it but the logo did not. Longstanding, unrelated to the
  shrinking bar.

## [0.9.11] — 2026-07-12

### Added

- **`leap-development` Boost skill** (`resources/boost/skills/leap-development/SKILL.md`)
  — on-demand agent guidance covering resources/modules, the `Attribute` API, roles
  and permissions, multilingual editing, sections, the frontend template and AI
  features, with pointers into the package's `docs/` directory. Complements the
  existing always-on `resources/boost/guidelines/leap.blade.php`.

## [0.9.10] — 2026-07-12

### Fixed

- **`composer require nickdekruijk/leap` failed without `-W`.** `brick/math`
  wasn't a direct dependency, so on projects where it was already locked to a
  version newer than `spomky-labs/cbor-php` (pulled in via
  `laravel/passkeys` → `web-auth/webauthn-lib`) supports, Composer's partial
  update refused to touch it and the install failed. Declaring `brick/math`
  directly, capped to the range `cbor-php` accepts, puts it in the update
  whitelist so a plain `composer require` resolves it correctly.

## [0.9.9] — 2026-07-10

### Fixed

- **Disabled translate badge no longer hints at an interaction it doesn't have.**
  When AI translate has no provider/key configured, the per-field locale badge
  (e.g. `NL`) correctly went non-clickable, but still showed the `.leap-hint`
  hover color and the global `.leap :focus` blue outline ring — both borrowed
  from the enabled/clickable variant. Now only the tooltip reacts to
  hover/focus, matching the badge's actual (non-interactive) state.
- **`<x-responsive-image>` crashed on SVG media.** `asset_resized()` has no
  decode path for SVG (only bitmap formats); the component now serves SVGs as
  a plain `<img src>` (they're already infinitely scalable, no responsive
  breakpoints needed), branching on `Media::isBitmap()`.

## [0.9.8] — 2026-07-10

### Added

- **`Media::focusPosition()`** — the crop focus point set in the file manager
  (`meta['image_focus']`), as CSS-ready `{x, y}` percentages, or `null` when unset.
  Mirrors `Media::alt()`. Pairs with `object-fit: cover` and inline
  `object-position` to keep the focus point visible when an image is cropped by
  its container's aspect ratio.
- **`<x-responsive-image>` template component**
  (`resources/views/components/responsive-image.blade.php`). Consolidates the
  `srcset`/`sizes`/`alt`/dimensions/focus-point boilerplate that was duplicated
  across the section views (`default`, `slide`, `highlights`) into one component;
  those views now use it. Uses `Media::alt()` and the new `focusPosition()`
  automatically — a focus point set in the admin now actually shows up on the
  frontend, which no section view previously read. See
  [docs/template.md](docs/template.md#x-responsive-image).

## [0.9.7] — 2026-07-10

### Changed

- **Filemanager: rename and alt-text moved into the always-visible button bar.**
  Rename was a small pencil icon next to a deceptively-clickable filename; alt-text
  was only reachable by hovering the image. Both are now `Rename file` / `Set alt
  text` buttons in the top bar next to Close/Delete (single file selected only).
  Focus-point and crop stay on the image itself — they're inherently "click a point
  on the image" actions. The filename in the stats panel is now plain text.
- **`leap.filemanager.image_crop_enabled` / `image_focus_enabled` accept `true`** as
  shorthand for "every bitmap format" (via the existing `isBitmap()` helper, which
  already excludes `svg`), enabled by default. The array form still works for finer
  control — e.g. excluding `gif` from crop (breaks animation) while keeping it for
  focus point.
- Added `:focus-within` alongside `:hover` on `.leap-focus-actions` so the
  focus-point/crop overlay buttons are visible to keyboard users tabbing onto them,
  not just mouse hover.

### Fixed

- **Filemanager: selected folder/file row lost its teal highlight**, rendering as
  near-invisible white-on-white text instead. Regression from the 0.9.5 CSS
  consolidation: `filemanager.css` (loaded last) unconditionally set
  `.leap-index-row TD { background-color: transparent }`, which tied in specificity
  with `leap.css`'s `.leap-index-row-selected TD` rule and won on source order,
  cancelling the selected-row background while `color: white` still applied.
  Scoped the transparent override to `.leap-index-row:not(.leap-index-row-selected)`
  so the two rules no longer compete regardless of file load order.

## [0.9.6] — 2026-07-10

### Changed

- **`HasSlug` now works on flat (non-tree) models.** Slug uniqueness was always
  scoped to a `parent` column, which threw on models without one. It is now scoped
  to siblings only when a sibling column exists — auto-detected as `parent` via the
  new `slugSiblingColumn()` (override to use a different column, or return `null`
  for global uniqueness). Page trees are unchanged; standalone models (services,
  stories, blog posts) can now use `HasSlug` for per-locale slug generation too.

## [0.9.5] — 2026-07-10

### Changed

- **Panel CSS rewritten from SCSS to plain CSS, and consolidated from 12 files to 3.**
  `resources/css/*.scss` → `leap.css` (core admin chrome), `filemanager.css`,
  `editor.css`. Colors are now CSS custom properties (`--leap-*`) alongside the
  existing spacing tokens, so host apps re-theme by overriding variables instead of
  overriding selectors — no recompile needed. Shared components like `.leap-button`
  now carry a real default background via `--leap-button-bg`/`--leap-button-bg-hover`
  instead of being re-styled in multiple files per context.
- `AssetController::css()` no longer compiles with ScssPhp — it concatenates the
  (now plain) CSS files directly. `nickdekruijk/minify` (and its transitive
  `scssphp/scssphp`) is no longer a leap-core dependency; it moved to `suggest` and
  is offered/installed only for the scaffolded frontend template, which still uses
  it for its own SCSS/JS.
- The Open Sans `@import url(...)` moved out of the compiled CSS into a `<link>` tag
  in the admin layout `<head>` (native `@import` must precede all other rules, which
  file concatenation no longer guarantees).

### Breaking

- The per-file host CSS override path (`resources/css/leap/<file>.scss`) now expects
  the new filenames (`leap.css`, `filemanager.css`, `editor.css`) — a host overriding
  the old per-feature `.scss` files (e.g. `nav.scss`, `forms.scss`, `login.scss`)
  needs to migrate that override to the consolidated files.
- If `nickdekruijk/minify` was relied upon transitively through `nickdekruijk/leap`
  outside of the template, add it to the host's own `composer.json`.

## [0.9.4] — 2026-07-10

### Fixed

- Test suite only: `HasLocaleRoutingTest` refreshes the router's name lookup after
  registering routes so `route()` resolves them without a preceding request,
  fixing a failure under `--prefer-lowest` (Laravel 12). No shipped code changed
  from 0.9.3.

## [0.9.3] — 2026-07-10

### Added

- **Reusable multilingual routing/SEO building blocks.** The locale-aware
  frontend logic that used to live only in the template stub is now part of the
  package, so projects with content types outside the page tree (e.g. services,
  stories, blogs on their own routes) get the same behaviour without copying it:
  - `Leap::localeDefault()`, `Leap::localePrefix()` and `Leap::detectLocale()` —
    one source of truth for the default locale, the `/xx` URL prefix rule and
    stripping a leading locale segment. The template `PageController` now uses
    these instead of its own private copies (behaviour unchanged).
  - `Middleware\SetLeapLocale` and the `Route::leapLocalized()` macro — register
    a frontend route once and get one group per configured locale, each with the
    right prefix (default locale unprefixed) and the request locale applied per
    request (never at route-registration time). The URL segment can differ per
    locale (e.g. `diensten` in nl, `services` in en).
  - `Traits\HasLocaleRouting` — per-locale URLs (`localeUrls()` / `localeUrl()`)
    and a default `Sitemapable` implementation for a flat translatable model
    whose routes follow the macro's `<name>.<locale>` naming.
- **Pluggable sitemap.** `Contracts\Sitemapable` plus `Classes\Sitemap` and the
  new `leap.sitemap.models` config let any model contribute entries to
  `sitemap.xml`; the helper merges them (skipping missing/non-Sitemapable
  classes). The template's `Page` implements it and the sitemap route falls back
  to a page-tree-only sitemap when no models are configured, so existing sites
  are unaffected.
- **`Section::translatableOnly()` / `translatableExcept()`.** Mark section
  sub-fields translatable in bulk. `translatableOnly('head', 'body')` is the
  explicit, safe form; `translatableExcept()` auto-marks only textual fields
  (text/textarea/rich-text) and skips switches, media, selects, dates, etc.,
  reducing the chance of forgetting a field. Individual `Attribute::translatable()`
  calls are unchanged.
- **`Traits\HasSlug` and `Traits\HasDocumentMeta` moved into the package.** The
  per-locale slug generation and the `documentTitle()` / `ogImageUrl()` head
  metadata are now package traits (fixable via `composer update`). The template
  ships a thin `App\Traits\HasSlug` wrapper so the application namespace is
  stable, and `HasDocumentMeta` degrades gracefully on models without
  media/sections.

## [0.9.2] — 2026-07-10

### Added

- `leap:module` artisan command: generates a resource from an existing Eloquent model,
  detecting field types, required/unique/sortable, foreign keys, enums, `$active` and
  `$orderBy` from the model's schema and casts. Re-running against an existing module
  merges in only the new columns instead of overwriting hand-written attributes.

### Fixed

- Template's `sitemap.xml` is now multilingual: every page gets one `<url>` entry per
  locale it has a routable slug translation for (cascading from its parent chain), each
  with `<xhtml:link>` hreflang alternates — matching the language-switcher already
  rendered in the page head. Monolingual sites are unaffected.

## [0.9.1] — 2026-07-10

### Fixed

- Correct the dependency constraints: require **PHP ^8.3** (runtime deps and the typed
  constants need it) and raise **laravel/fortify to ^1.31**, the floor that has
  `Fortify::currentEncrypter()` used by the 2FA flow.
- Test on Laravel 13 too: widen the dev tooling to Testbench `^10|^11` and PHPUnit
  `^11|^12`, and run the CI matrix as PHP 8.3–8.4 × Laravel 12/13. (PHP 8.2 is dropped —
  runtime deps require 8.3.) Fixed one enrollment test whose expected value only matched
  under PHPUnit 11's loose comparison.

## [0.9.0] — 2026-07-10

Release candidate for 1.0.0, tagged for real-world testing before the stable release. The
public fluent API (`Attribute`, `Section`, `Module`, `Resource`) is stabilising and treated
as frozen; the 1.0.0 tag will make that guarantee binding under semver. As a 0.x release,
semver still allows adjustments if testing surfaces something.

**Stability:** semver covers the module DSL you write — the fluent builders on
`Attribute`/`Section` and the `Module`/`Resource` classes you extend (their properties
and overridable methods). Methods marked `@internal` are Leap's own rendering/plumbing
that happen to be `public` (PHP has no package-private); they are **not** part of the
supported API and may change in a minor release. Don't call them from application code.

### Added

- **Multilingual content editing.** Set `leap.locales` to an associative array
  (e.g. `['nl' => 'Nederlands', 'en' => 'English']`) to edit translatable fields
  per locale in the admin. The editor shows a language switcher in the button bar
  (abbreviated tabs for up to three locales, a dropdown for four or more), a
  per-field locale badge, and
  validates the default locale as required with the others optional. Gated on
  `leap.locales`: when it is `null` (the default) behaviour is byte-for-byte
  identical to before. Mark section sub-fields with `Attribute::translatable()`;
  top-level fields derive translatability from the model's `$translatable`.
  Legacy monolingual values (plain strings from before a field became
  translatable) are wrapped into the default locale on load, so upgrading a
  record preserves its content instead of overwriting it on the first save.
- **AI content assistance.** With an AI provider configured under `leap.ai`
  (Gemini, Claude, OpenAI, or DeepL for translation), the admin can generate
  image **alt texts** per locale in the file manager and **translate** editor
  content into the active locale — per field or all fields at once (including
  section sub-fields), with an empty-only or overwrite scope. HTML markup is
  preserved, slug fields stay slugified, and results fill the form for review
  (nothing is saved automatically). Disabled by default; each task picks its own
  provider and model, and calls are per-user rate-limited and time-bounded. See
  [docs/ai.md](docs/ai.md).
- **Lazy click-to-edit rich-text.** Rich-text fields can show their rendered
  HTML as a preview and only initialize TinyMCE when clicked (torn down again on
  save), so editors with many rich-text sections open fast. Toggled by
  `leap.tinymce.lazy` (top-level fields, default off) and
  `leap.tinymce.lazy_sections` (section fields, default on).
- **`Attribute::slugFrom('source')`.** Declared on the slug field — the slug-field
  form of the slug relationship, mirroring `slugify()` (which declares the same thing
  on the source field). The source field is made live so the slug placeholder updates
  as you type. Works per locale.
- **`Attribute::label()`, `placeholder()` and `hint()` accept a per-locale array**
  (e.g. `->label(['nl' => 'Titel', 'en' => 'Title'])`), resolved to the current
  locale. `hint()` renders as an `(i)` tooltip next to the field label.
- **`Leap::context()` / `LeapContext`** — a request-scoped store for the active
  module, permission map and role name.
- **`leap.cache`** config option (default on). The frontend template caches its
  page tree and invalidates automatically on page save/delete.
- **`leap:template --diff`** reports how a project's template files differ from
  the current stubs without changing anything.
- Frontend template modernised: self-contained `slide`/`default`/`highlights`/
  `cta`/`quote` sections with optional per-section background photos, a carousel,
  a keyboard-accessible horizontal scroller, locale-aware live search (title,
  description and section content matched against the active locale only), an
  admin-editable
  footer, per-page SEO meta (Open Graph, Twitter, canonical, hreflang) and a
  `sitemap.xml`. Bilingual (nl+en) out of the box, per project switchable.
- Template ships `public/css/tinymce.css` and `leap:template` points
  `leap.tinymce.content_css` at it, so rich-text in the editor is styled like the
  frontend (buttons, headings, links). The seeded homepage now demonstrates every
  section layout (all `default` image positions, quote, cta, slider, highlights).
- `App\Traits\HasSlug` for the template: per-locale, sibling-and-locale-unique
  slugs, with `/` reserved for the homepage.
- **Responsive images (frontend template).** Section images and background photos are
  served through `nickdekruijk/imageresize`: `config/imageresize.php` (shipped by
  `leap:template`) defines width presets (600–2560) and the views emit `srcset`/`sizes`;
  full-bleed backgrounds are lazy `<img>` elements. Leap caches each image's intrinsic
  dimensions in `media.meta` via `Media::dimensions()`, so the section `<img>` carries
  `width`/`height` and reserves the correct box (no layout shift, no cropping). Requires
  `php artisan storage:link`.
- **Per-section "dark background" toggle** in the template's `default`/`highlights`/`cta`/
  `quote` sections — white text with the background photo (a legibility overlay) or a
  gradient fallback — plus a text-only image position.

### Changed

- Request-scoped state (active module, permissions, role) moved from Laravel's
  `Context` hidden keys to the scoped `LeapContext` service, so it no longer
  leaks into queued jobs or logs. **Backward compatible:** the old
  `leap.module` / `leap.permissions` / `leap.role.name` Context keys are still
  mirrored throughout 1.x (see Deprecated).
- The frontend template's homepage is the page whose slug is `/`
  (order-independent), and no longer also reachable at `/home`.

### Deprecated

- The `Context` hidden keys `leap.module`, `leap.permissions` and
  `leap.role.name` are mirrored for backward compatibility only and will be
  removed in 2.0. Read them through `Leap::context()` instead.

### Fixed

- Logging no longer writes a `user_id` for a session that points at a user who no
  longer exists (which could hit the `leap_logs` foreign key after a
  `migrate:refresh`). The user is resolved through the auth provider and stored as
  `null` when gone.

### Security

- **File manager uploads are re-validated server-side.** `$uploads` is a public
  (client-controllable) Livewire property, so the extension/size checks in
  `uploadStart` and the target path could be bypassed by setting the array directly
  (`error=false`, a forged name/path) and calling `uploadDone` — writing an
  arbitrary-named file anywhere on the disk with only `create` permission. `uploadDone`
  now re-checks the allow-list and size against the actual file and rebuilds the target
  directory from the open folders.

### Notes on upgrading

- Template/stub changes only apply when you re-run `php artisan leap:template`;
  existing projects are unaffected by `composer update` alone. Use
  `leap:template --diff` first to preview drift.
- Enabling `leap.cache` is safe everywhere because page edits invalidate it;
  disable with `LEAP_CACHE=false` or clear with `php artisan cache:clear`.
- Supported runtimes: PHP 8.3–8.4, Laravel 12/13, Livewire 3/4.

## [0.3.2] and earlier

See the Git history for pre-1.0 changes.
