<?php

declare(strict_types=1);

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\Database;
use RuntimeException;

/**
 * Safe CLI database backup using mysqldump (argv array, MYSQL_PWD env) + SHA-256 sidecar.
 * Never embeds .env or encryption keys (COUNSELLING_KEY / encryption.key) in the SQL dump.
 */
class BackupDatabase extends BaseCommand
{
    protected $group       = 'Synapse';
    protected $name        = 'synapse:backup';
    protected $description = 'Create a timestamped SQL backup with SHA-256 checksum and offline encryption-key custody checklist.';
    protected $usage       = 'synapse:backup [--output <dir>] [--mysqldump <path>]';
    protected $options     = [
        '--output'    => 'Destination directory for backup files (default: writable/backups).',
        '--mysqldump' => 'Explicit path to the mysqldump binary.',
    ];

    public function run(array $params)
    {
        $outputDir = (string) (CLI::getOption('output') ?? $params['output'] ?? (WRITEPATH . 'backups'));
        $outputDir = rtrim(trim($outputDir), "/\\");
        if ($outputDir === '') {
            $outputDir = rtrim(WRITEPATH, "/\\") . DIRECTORY_SEPARATOR . 'backups';
        }

        $overrideBinary = CLI::getOption('mysqldump') ?? $params['mysqldump'] ?? null;
        $binary = self::resolveMysqldumpBinary(is_string($overrideBinary) && $overrideBinary !== '' ? $overrideBinary : null);
        if ($binary === null) {
            CLI::error('mysqldump binary not found. Pass --mysqldump <path> or add mysqldump to PATH.');
            return EXIT_ERROR;
        }

        $db = Database::connect();
        $defaults = config(Database::class)->default;
        $dbConfig = [
            'hostname' => (string) ($db->hostname !== '' ? $db->hostname : ($defaults['hostname'] ?? '127.0.0.1')),
            'port'     => (int) ($db->port ?: ($defaults['port'] ?? 3306)),
            'username' => (string) ($db->username !== '' ? $db->username : ($defaults['username'] ?? '')),
            'password' => (string) ($db->password !== '' ? $db->password : ($defaults['password'] ?? '')),
            'database' => (string) ($db->getDatabase() !== '' ? $db->getDatabase() : ($defaults['database'] ?? '')),
        ];

        if ($dbConfig['database'] === '') {
            CLI::error('Active database name is empty; aborting backup.');
            return EXIT_ERROR;
        }

        if (!is_dir($outputDir) && !mkdir($outputDir, 0700, true) && !is_dir($outputDir)) {
            CLI::error("Unable to create backup directory: {$outputDir}");
            return EXIT_ERROR;
        }

        $safeDb = preg_replace('/[^A-Za-z0-9_-]/', '_', $dbConfig['database']) ?: 'database';
        $timestamp = gmdate('Ymd_His') . 'Z';
        $sqlFilename = "synapse_{$safeDb}_{$timestamp}.sql";
        $sqlPath = $outputDir . DIRECTORY_SEPARATOR . $sqlFilename;
        $checksumPath = $sqlPath . '.sha256';

        $argv = self::buildDumpCommand($dbConfig, $binary);
        $env = self::buildDumpEnvironment($dbConfig);

        $sqlHandle = @fopen($sqlPath, 'wb');
        if ($sqlHandle === false) {
            CLI::error("Unable to open backup file for writing: {$sqlPath}");
            return EXIT_ERROR;
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => $sqlHandle,
            2 => ['pipe', 'w'],
        ];

        $stderr = '';
        $exitCode = -1;
        try {
            $process = @proc_open($argv, $descriptors, $pipes, null, $env);
            if (!is_resource($process)) {
                throw new RuntimeException('Failed to spawn mysqldump process.');
            }
            fclose($pipes[0]);
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);
        } catch (\Throwable $e) {
            fclose($sqlHandle);
            @unlink($sqlPath);
            CLI::error('Backup execution failed: ' . $e->getMessage());
            return EXIT_ERROR;
        }
        fclose($sqlHandle);

        if ($exitCode !== 0 || !is_file($sqlPath) || filesize($sqlPath) === 0) {
            @unlink($sqlPath);
            $detail = trim($stderr);
            CLI::error('mysqldump failed (exit ' . $exitCode . ')' . ($detail !== '' ? ': ' . $detail : '.'));
            return EXIT_ERROR;
        }

        $sha256 = hash_file('sha256', $sqlPath);
        if ($sha256 === false) {
            @unlink($sqlPath);
            CLI::error('Failed to compute SHA-256 checksum for backup file.');
            return EXIT_ERROR;
        }

        $sidecarWritten = @file_put_contents($checksumPath, "{$sha256}  {$sqlFilename}\n", LOCK_EX);
        if ($sidecarWritten === false) {
            CLI::error("Backup SQL created, but failed to write checksum sidecar: {$checksumPath}");
            return EXIT_ERROR;
        }

        CLI::write("Backup complete: {$sqlPath}", 'green');
        CLI::write("Size: " . number_format((int) filesize($sqlPath)) . ' bytes');
        CLI::write("SHA-256: {$sha256}");
        CLI::write("Checksum file: {$checksumPath}");
        CLI::newLine();
        CLI::write('MANDATORY OFFLINE KEY CUSTODY CHECKLIST (not included in SQL dump):', 'yellow');
        CLI::write('  [ ] Back up COUNSELLING_KEY (current + any prior versioned keys) in an offline encrypted vault.');
        CLI::write('  [ ] Record COUNSELLING_KEY_VERSION and any rotated key versions.');
        CLI::write('  [ ] Back up encryption.key (CI4 app key) separately from the SQL dump.');
        CLI::write('  [ ] Store the SQL dump, .sha256 sidecar, and encryption keys in separate access-controlled locations.');
        CLI::write('  [ ] Periodically test restore + decryption on a disposable database (see docs/BACKUP_AND_RECOVERY.md).');

        return EXIT_SUCCESS;
    }

    /**
     * Build a safe mysqldump argv array. Passwords are NEVER placed on CLI arguments.
     *
     * @param array{hostname?:string,port?:int|string,username?:string,password?:string,database?:string} $dbConfig
     * @return list<string>
     */
    public static function buildDumpCommand(array $dbConfig, string $binary): array
    {
        $argv = [
            $binary,
            '--single-transaction',
            '--routines',
            '--triggers',
            '--hex-blob',
            '--default-character-set=utf8mb4',
        ];

        $host = trim((string) ($dbConfig['hostname'] ?? ''));
        if ($host !== '') {
            $argv[] = '-h';
            $argv[] = $host;
        }

        $port = (int) ($dbConfig['port'] ?? 0);
        if ($port > 0) {
            $argv[] = '-P';
            $argv[] = (string) $port;
        }

        $username = trim((string) ($dbConfig['username'] ?? ''));
        if ($username !== '') {
            $argv[] = '-u';
            $argv[] = $username;
        }

        $argv[] = (string) ($dbConfig['database'] ?? '');

        return $argv;
    }

    /**
     * Build child process environment passing DB password only via MYSQL_PWD.
     *
     * @param array{password?:string} $dbConfig
     * @return array<string, string>
     */
    public static function buildDumpEnvironment(array $dbConfig): array
    {
        $env = [];
        foreach (getenv() ?: [] as $k => $v) {
            if (is_string($k) && is_string($v)) {
                $env[$k] = $v;
            }
        }

        $password = (string) ($dbConfig['password'] ?? '');
        if ($password !== '') {
            $env['MYSQL_PWD'] = $password;
        } else {
            unset($env['MYSQL_PWD']);
        }

        return $env;
    }

    /** Locate mysqldump safely without invoking a shell. */
    public static function resolveMysqldumpBinary(?string $explicitPath = null): ?string
    {
        if ($explicitPath !== null) {
            return is_file($explicitPath) ? $explicitPath : null;
        }

        $pathEnv = (string) (getenv('PATH') ?: '');
        $extList = DIRECTORY_SEPARATOR === '\\' ? ['.exe', ''] : [''];
        foreach (explode(PATH_SEPARATOR, $pathEnv) as $dir) {
            $dir = rtrim(trim($dir), "/\\");
            if ($dir === '') {
                continue;
            }
            foreach ($extList as $ext) {
                $candidate = $dir . DIRECTORY_SEPARATOR . 'mysqldump' . $ext;
                if (is_file($candidate)) {
                    return $candidate;
                }
            }
        }

        if (DIRECTORY_SEPARATOR === '\\') {
            $windowsFallbacks = [
                'C:\\Users\\udtoh_lmtzs7k\\xampp\\mysql\\bin\\mysqldump.exe',
                'C:\\xampp\\mysql\\bin\\mysqldump.exe',
            ];
            foreach ($windowsFallbacks as $candidate) {
                if (is_file($candidate)) {
                    return $candidate;
                }
            }
        }

        return null;
    }
}
