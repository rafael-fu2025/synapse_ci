<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Commands\BackupDatabase;
use CodeIgniter\Test\CIUnitTestCase;

final class BackupDatabaseCommandTest extends CIUnitTestCase
{
    public function testBackupCommandClassAndArgvAvoidPasswordLeak(): void
    {
        self::assertTrue(class_exists(BackupDatabase::class), 'BackupDatabase command class must exist.');

        $argv = BackupDatabase::buildDumpCommand([
            'hostname' => '127.0.0.1',
            'port'     => 3306,
            'username' => 'backup_user',
            'password' => 'TopSecretPass!99',
            'database' => 'synapse_db',
        ], '/usr/bin/mysqldump');

        self::assertSame('/usr/bin/mysqldump', $argv[0]);
        self::assertContains('--single-transaction', $argv);
        self::assertContains('--routines', $argv);
        self::assertContains('--triggers', $argv);
        self::assertContains('--hex-blob', $argv);
        self::assertContains('--default-character-set=utf8mb4', $argv);
        self::assertContains('synapse_db', $argv);

        foreach ($argv as $arg) {
            self::assertStringNotContainsString('TopSecretPass!99', $arg, 'Password must never appear on CLI argv.');
            self::assertStringNotContainsString('--password', $arg, 'Must not pass --password on CLI argv.');
            self::assertDoesNotMatchRegularExpression('/^-p./', $arg, 'Must not pass -p<pw> on CLI argv.');
        }

        $env = BackupDatabase::buildDumpEnvironment([
            'password' => 'TopSecretPass!99',
        ]);
        self::assertSame('TopSecretPass!99', $env['MYSQL_PWD'] ?? null);

        $emptyEnv = BackupDatabase::buildDumpEnvironment(['password' => '']);
        self::assertArrayNotHasKey('MYSQL_PWD', $emptyEnv);
    }

    public function testResolveMysqldumpRejectsMissingBinary(): void
    {
        self::assertNull(BackupDatabase::resolveMysqldumpBinary('/nonexistent/path/to/mysqldump-missing'));
    }

    public function testBackupRecoveryDocExistsAndCoversKeyCustody(): void
    {
        $path = ROOTPATH . 'docs/BACKUP_AND_RECOVERY.md';
        self::assertFileExists($path);
        $content = (string) file_get_contents($path);
        self::assertStringContainsString('synapse:backup', $content);
        self::assertStringContainsString('COUNSELLING_KEY', $content);
        self::assertStringContainsString('sha256', strtolower($content));
    }
}
