<?php

namespace NickDeKruijk\Leap\Tests\Feature;

use NickDeKruijk\Leap\Classes\BackupArchive;
use NickDeKruijk\Leap\Tests\BackupTestCase;
use PDO;
use ZipArchive;

class BackupArchiveTest extends BackupTestCase
{
    public function test_a_database_backup_holds_the_database_and_a_readme_only(): void
    {
        $this->seedFiles();
        $this->seedDatabase();

        $zip = $this->openZip($this->makeBackup('database'));

        $this->assertSame(['README.txt', 'database.sqlite'], $this->entries($zip));
    }

    public function test_the_structure_only_tables_are_empty_in_the_copy_and_the_rest_is_not(): void
    {
        $this->seedDatabase();
        $user = $this->superuser();

        $zip = $this->openZip($this->makeBackup('database'));
        $copy = tempnam(sys_get_temp_dir(), 'leap-backup-test');
        file_put_contents($copy, $zip->getFromName('database.sqlite'));

        $pdo = new PDO('sqlite:'.$copy);
        $this->assertSame(0, (int) $pdo->query('select count(*) from sessions')->fetchColumn());
        $this->assertSame(0, (int) $pdo->query('select count(*) from cache')->fetchColumn());
        $this->assertSame($user->email, $pdo->query('select email from users')->fetchColumn());
        $this->assertSame(1, (int) $pdo->query("select count(*) from leap_roles where name = 'superuser'")->fetchColumn());

        $pdo = null;
        unlink($copy);
    }

    public function test_the_live_database_keeps_its_rows(): void
    {
        $this->seedDatabase();

        $this->makeBackup('database');

        $this->assertSame(1, $this->app['db']->table('sessions')->count());
    }

    public function test_a_files_backup_holds_the_files_without_hidden_ones_or_resized_images(): void
    {
        $this->seedFiles();

        $zip = $this->openZip($this->makeBackup('files'));

        $this->assertSame(['README.txt', 'files/docs/terms.pdf', 'files/photos/boat.jpg'], $this->entries($zip));
    }

    public function test_a_backup_of_both_holds_the_database_and_the_files(): void
    {
        $this->seedFiles();

        $zip = $this->openZip($this->makeBackup('both'));

        $this->assertSame(['README.txt', 'database.sqlite', 'files/docs/terms.pdf', 'files/photos/boat.jpg'], $this->entries($zip));
        $this->assertSame(str_repeat('jpeg', 1000), $zip->getFromName('files/photos/boat.jpg'));
    }

    public function test_no_env_file_goes_in_anywhere(): void
    {
        $this->seedFiles();

        $zip = $this->openZip($this->makeBackup('both'));

        foreach ($this->entries($zip) as $entry) {
            $this->assertStringNotContainsString('.env', $entry);
            $this->assertStringNotContainsString('.git', $entry);
            if (str_starts_with($entry, 'files/')) {
                $this->assertStringNotContainsString('secret', (string) $zip->getFromName($entry));
            }
        }
    }

    public function test_images_are_stored_and_other_files_are_compressed(): void
    {
        $this->seedFiles();

        $zip = $this->openZip($this->makeBackup('files'));

        $this->assertSame(ZipArchive::CM_STORE, $zip->statName('files/photos/boat.jpg')['comp_method']);
        $this->assertSame(ZipArchive::CM_DEFLATE, $zip->statName('files/docs/terms.pdf')['comp_method']);
    }

    public function test_folders_limit_what_goes_in(): void
    {
        $this->seedFiles();
        config(['leap.backup.files.folders' => ['photos']]);

        $zip = $this->openZip($this->makeBackup('files'));

        $this->assertSame(['README.txt', 'files/photos/boat.jpg'], $this->entries($zip));
    }

    public function test_the_readme_says_what_it_is_and_how_to_restore_it(): void
    {
        $this->seedFiles();

        $readme = $this->openZip($this->makeBackup('both'))->getFromName('README.txt');

        $this->assertStringContainsString('Backup of Test Site', $readme);
        $this->assertStringContainsString('Leap version:', $readme);
        $this->assertStringContainsString('database.sqlite', $readme);
        $this->assertStringContainsString('files/', $readme);
        $this->assertStringContainsString('APP_KEY', $readme);
    }

    public function test_the_archive_is_written_to_the_private_backup_folder_with_its_size(): void
    {
        $backup = $this->makeBackup('database');

        $this->assertStringStartsWith('backups/test-site-backup-', $backup->path);
        $this->assertStringEndsWith('-database.zip', $backup->path);
        $this->assertSame(filesize(BackupArchive::disk()->path($backup->path)), $backup->size);
        $this->assertDirectoryDoesNotExist(BackupArchive::make()->workDirectory($backup));
    }

    public function test_the_archive_and_its_folder_are_for_the_owner_only(): void
    {
        $backup = $this->makeBackup('database');
        $path = BackupArchive::disk()->path($backup->path);

        $this->assertSame('600', substr(sprintf('%o', fileperms($path)), -3));
        $this->assertSame('700', substr(sprintf('%o', fileperms(dirname($path))), -3));
    }

    public function test_an_unsupported_database_driver_is_not_offered(): void
    {
        config([
            'database.connections.pg' => ['driver' => 'pgsql', 'database' => 'x'],
            'leap.backup.database.connection' => 'pg',
        ]);

        $kinds = BackupArchive::make()->kinds();

        $this->assertNotNull($kinds['database']);
        $this->assertNotNull($kinds['both']);
        $this->assertNull($kinds['files']);
    }
}
