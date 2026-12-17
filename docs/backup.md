# Backup

A module where a user with full access makes an archive of the site and downloads it:
the database, the files, or both, optionally protected with a password. It is meant for
the owner of a site who wants a copy of their own, at a moment and in a place they
choose. It is not a backup system: nothing is sent anywhere and nothing runs on a
schedule.

Off by default. A site that updates Leap gets an empty `leap_backups` table and notices
nothing else.

## Switching it on

```dotenv
LEAP_BACKUP=true
```

Or `'backup' => ['enabled' => true]` in `config/leap.php`. The module then appears in
the navigation after Roles.

It needs:

- **A queue worker.** The archive is made by a queued job, because a few hundred
  megabytes of photos take longer than a web request may run. The module refuses when
  the queue runs on `sync`, and when no worker was seen on the queue in the last three
  minutes. A worker reports itself through the cache, so a worker started before the
  update is only seen after it restarts, which a deploy does. `queue:work`,
  `queue:listen` (which `composer dev` runs) and Horizon all count.
- **The zip extension**, with AES support in libzip for a password. Without AES the
  password field is not shown.
- **`mysqldump`** for MySQL and MariaDB. SQLite is copied without it. Other drivers are
  not offered, and the screen says so. On a Mac with Herd, PHP-FPM often does not find
  `mysqldump`, because Herd and DBngin keep it outside the PATH it sees. Point
  `LEAP_BACKUP_MYSQLDUMP` in `.env` at the binary, for example
  `/Users/Shared/DBngin/mysql/8.4.2/bin/mysqldump`. On Forge it is in the PATH.

## Who can use it

Only a role with **full access** (`all_modules` with `all_permissions`), like the
`superuser` role the migrations create. The module is not in the permission list of
Roles, and a permission a role holds for it anyway does not count. Everyone else gets a
404 on the module and on a download link.

A module of your own can do the same:

```php
protected $full_access_only = true;
```

## What is in the archive

One zip, named after the site, the time, and what is in it:

- `database.sql.gz`: a dump made with `--single-transaction --quick --no-tablespaces`.
  The tables in `leap.backup.database.structure_only` (cache, sessions, jobs and the
  like) are in it with their structure only. For SQLite this is `database.sqlite`, a
  copy made with `VACUUM INTO`, with those tables emptied.
- `files/`: the files of the filemanager disk, the originals. Hidden files and folders
  (a name starting with a dot, so `.env` and `.git` too) never go in, nor do symlinks,
  nor do the resized images of [leap.images](images.md), which Leap makes again on
  request. Images and other compressed formats are stored without compressing them
  again, which saves a lot of time on an archive that is mostly photos.
- `README.txt`: what is in it, from which site, when, with which version of Leap, and
  how to put it back.

The archive is readable by its owner only (600, in a folder of 700), like a `.env`: on
a server shared by several sites the others can not read it.

The `.env` of the site is never in it. Keep your own copy: without its `APP_KEY`,
encrypted values in the database can not be read.

## The password

Required, and a strong one, by default: at least 12 characters, with an upper case
letter, a lower case letter, a number and a symbol. The field says so. An archive holds
every user and every form entry of the site, and once downloaded it ends up on a laptop
or a USB stick: a lost copy should be unreadable.

Every entry in the zip is encrypted with AES-256. The password is not stored: it goes to
the job encrypted in the cache, the job takes it out when it starts, and it is never in
the job payload, the database or the log. Lost is lost.

Each part of the policy can be lowered in `leap.backup.password`. With
`LEAP_BACKUP_REQUIRE_PASSWORD=false` a password is optional, but one that is entered
still has to meet the other rules: a weak password only looks safe. Whether it is a
known leaked password is not checked, because that would send part of its hash to an
outside service. A server whose zip extension can not encrypt offers no backup at all
while a password is required.

AES zips open in 7-Zip, Keka and The Unarchiver. The `unzip` that comes with most
systems can not open them.

## While it runs

The list shows "Busy..." and the page polls until the archive is ready, then the
download button appears. While the database is exported the size so far is shown;
while the zip is written, a percentage.

There is one archive on the server at a time. Making a new one deletes the previous
one, after a confirmation. The server is not where a series of backups belongs, the
download is. The delete button is there to remove an archive right after downloading
it, so a copy of the database does not stay on the server for a day.

There has to be room for it: the module refuses when the files plus the database, with
a tenth to spare, would leave less than `leap.backup.min_free_mb` free on the disk, 1 GB
by default. The archive it replaces counts as free.

The job may run `leap.backup.timeout` seconds, an hour by default, and that counts
instead of the worker's own `--timeout`. On redis and database queues the queue hands a
job that runs longer than its `retry_after` to a second worker. That is harmless here:
the job claims its row first, and a second pick up finds it claimed and ends.

A failure removes the half written archive and shows the error in the list. A backup
whose worker went away is marked failed once it has been busy longer than the timeout.

## Cleaning up

An archive stays `leap.backup.retention_hours` hours, 24 by default, or until a new one
replaces it, and is then deleted with its row. Downloading one past its time is refused even before that. Leap
registers the cleanup in the scheduler every hour (`leap:backups-prune`), also while the
site is down for maintenance, and the module also cleans up whenever it is opened, so a
site without `schedule:run` is covered too.
Loose files in the backup folder that no row owns are removed once they are past the
same time.

The folder of the archives has to be outside the filemanager disk. An archive is for full
access only, and the filemanager lets other roles download and move what is in it. The
module says so and makes no archive when the folder is inside it.

Making, downloading and deleting an archive are written to the Leap log.

## Configuration

```php
'backup' => [
    'enabled' => env('LEAP_BACKUP', false),
    'retention_hours' => 24,
    'disk' => 'local', // A local disk that is not public, outside the filemanager
    'path' => 'backups', // storage/app/private/backups on the default local disk
    'timeout' => 3600,
    'min_free_mb' => 1024, // Free space to leave on the disk after the archive
    'password' => [
        'required' => env('LEAP_BACKUP_REQUIRE_PASSWORD', true),
        'min' => 12,
        'letters' => true,
        'mixed_case' => true, // An upper and a lower case letter
        'numbers' => true,
        'symbols' => true,
    ],
    'files' => [
        'disk' => null, // null = leap.filemanager.disk
        'folders' => null, // null = everything, or ['media', 'downloads']
    ],
    'database' => [
        'connection' => null, // null = the default connection
        'mysqldump' => env('LEAP_BACKUP_MYSQLDUMP', 'mysqldump'), // The binary, or a full path to it
        'structure_only' => ['cache', 'cache_locks', 'failed_jobs', 'job_batches', 'jobs', 'sessions'],
    ],
    'queue' => [
        'connection' => null, // null = the default queue connection
        'queue' => null, // null = the default queue of that connection
        'check_worker' => true, // Refuse when no worker was seen on that queue lately
    ],
],
```

## Restoring

In outline, as the README in every archive says:

1. Database: create an empty database and load the dump,
   `gunzip < database.sql.gz | mysql -u user -p databasename`. For SQLite, put
   `database.sqlite` where `DB_DATABASE` points.
2. Files: put the contents of `files/` back on the disk (usually `storage/app/public`)
   and run `php artisan storage:link` when the link is missing.
3. Use the `APP_KEY` of the original `.env`.
