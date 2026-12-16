<?php

namespace NickDeKruijk\Leap\Tests\Feature;

use Illuminate\Support\Facades\DB;
use NickDeKruijk\Leap\Classes\BackupArchive;
use NickDeKruijk\Leap\Tests\BackupTestCase;
use NickDeKruijk\Leap\Tests\Fixtures\FakeBackupArchive;

/**
 * mysqldump is stood in for by a script that notes how it was called, so the command
 * line, the option file and the two passes can be checked without a MySQL server.
 */
class BackupMysqlDumpTest extends BackupTestCase
{
    private const PASSWORD = 'p@ss"word#1';

    private string $log;

    protected function setUp(): void
    {
        parent::setUp();

        $this->log = tempnam(sys_get_temp_dir(), 'leap-mysqldump');
        // Symfony Process hands the child $_SERVER and $_ENV, not what putenv() set.
        $_SERVER['LEAP_FAKE_MYSQLDUMP_LOG'] = $_ENV['LEAP_FAKE_MYSQLDUMP_LOG'] = $this->log;

        config([
            'database.connections.shop' => [
                'driver' => 'mysql',
                'host' => '127.0.0.1',
                'port' => 3306,
                'database' => 'shop',
                'username' => 'shopuser',
                'password' => self::PASSWORD,
                'prefix' => '',
            ],
            'leap.backup.database.connection' => 'shop',
            'leap.backup.database.mysqldump' => dirname(__DIR__).'/Fixtures/bin/mysqldump',
        ]);

        FakeBackupArchive::reset();
        FakeBackupArchive::$tables = ['cache', 'sessions'];
        $this->app->bind(BackupArchive::class, FakeBackupArchive::class);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['LEAP_FAKE_MYSQLDUMP_LOG'], $_ENV['LEAP_FAKE_MYSQLDUMP_LOG']);
        @unlink($this->log);
        FakeBackupArchive::reset();

        parent::tearDown();
    }

    /**
     * @return array<int, array{argv: array<int, string>, perms: string|null, defaults: string|null, defaults_path: string|null}>
     */
    private function calls(): array
    {
        return array_map(fn ($line) => json_decode($line, true), array_filter(explode("\n", (string) file_get_contents($this->log))));
    }

    public function test_mysql_is_offered_when_mysqldump_is_found(): void
    {
        $this->assertNull(BackupArchive::make()->kinds()['database']);

        config(['leap.backup.database.mysqldump' => '/nonexistent/mysqldump']);

        $this->assertNotNull(BackupArchive::make()->kinds()['database']);
    }

    public function test_the_dump_is_gzipped_in_two_passes(): void
    {
        $zip = $this->openZip($this->makeBackup('database'));

        $this->assertSame(['README.txt', 'database.sql.gz'], $this->entries($zip));
        $this->assertSame("-- data\n-- structure only\n", gzdecode($zip->getFromName('database.sql.gz')));

        $calls = $this->calls();
        $this->assertCount(2, $calls);

        $first = $calls[0]['argv'];
        $this->assertStringStartsWith('--defaults-extra-file=', $first[0]);
        foreach (['--single-transaction', '--quick', '--no-tablespaces', '--ignore-table=shop.cache', '--ignore-table=shop.sessions'] as $flag) {
            $this->assertContains($flag, $first);
        }
        $this->assertNotContains('--no-data', $first);
        $this->assertSame('shop', end($first));

        $second = $calls[1]['argv'];
        $this->assertContains('--no-data', $second);
        $this->assertSame(['shop', 'cache', 'sessions'], array_slice($second, -3));
    }

    public function test_the_password_is_never_on_the_command_line(): void
    {
        $this->makeBackup('database');
        $this->assertCount(2, $this->calls());

        foreach ($this->calls() as $call) {
            foreach ($call['argv'] as $argument) {
                $this->assertStringNotContainsString('p@ss', $argument);
            }
        }
    }

    public function test_the_option_file_is_private_and_gone_afterwards(): void
    {
        $this->makeBackup('database');
        $this->assertCount(2, $this->calls());

        foreach ($this->calls() as $call) {
            $this->assertSame('600', $call['perms']);
            $this->assertStringContainsString('[client]', $call['defaults']);
            $this->assertStringContainsString("password='".self::PASSWORD."'", $call['defaults']);
            $this->assertStringContainsString('user="shopuser"', $call['defaults']);
            $this->assertFileDoesNotExist($call['defaults_path']);
        }
    }

    public function test_the_bytes_exported_so_far_are_written_while_the_dump_runs(): void
    {
        $sizes = [];
        DB::listen(function ($query) use (&$sizes): void {
            if (str_starts_with($query->sql, 'update "leap_backups" set "size"')) {
                $sizes[] = $query->bindings[0];
            }
        });

        $this->makeBackup('database');

        $this->assertContains(strlen("-- data\n"), $sizes);
    }

    public function test_without_structure_only_tables_there_is_one_pass(): void
    {
        FakeBackupArchive::$tables = [];

        $zip = $this->openZip($this->makeBackup('database'));

        $this->assertCount(1, $this->calls());
        $this->assertSame("-- data\n", gzdecode($zip->getFromName('database.sql.gz')));
    }
}
