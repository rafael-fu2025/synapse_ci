<?php

declare(strict_types=1);

namespace App\Services\System;

/**
 * Builds a least-privilege environment for child processes.
 *
 * `proc_open()` with `null` for the environment — or with `getenv()` — hands the child the entire parent
 * environment. CodeIgniter's DotEnv calls `putenv()` for every `.env` value, so that includes
 * COUNSELLING_KEY, SURVEY_KEY, FUMIS_API_KEY and database credentials. A compromised or merely curious
 * parser/toolchain (pdftotext, arduino-cli) would inherit all of them (CWE-526).
 *
 * Two layers, because an allowlist alone drifts:
 *  1. Only known-safe OS/toolchain variables are passed through.
 *  2. Any variable whose name looks secret-bearing is dropped even if it is allowlisted.
 */
final class SafeProcessEnv
{
    /**
     * OS and toolchain variables a child process genuinely needs.
     *
     * @var list<string>
     */
    private const ALLOW = [
        'PATH', 'Path', 'PATHEXT', 'COMSPEC',
        'SYSTEMROOT', 'SystemRoot', 'WINDIR', 'windir',
        'HOME', 'USERPROFILE', 'HOMEDRIVE', 'HOMEPATH',
        'APPDATA', 'LOCALAPPDATA', 'PROGRAMDATA',
        'TEMP', 'TMP', 'TMPDIR',
        'LANG', 'LC_ALL', 'TZ',
        'NUMBER_OF_PROCESSORS', 'PROCESSOR_ARCHITECTURE',
    ];

    /**
     * Substrings that mark a variable as secret-bearing. Checked case-insensitively against the whole
     * name, so a future allowlist addition cannot accidentally re-expose a credential.
     *
     * @var list<string>
     */
    private const DENY_PATTERNS = [
        'KEY', 'SECRET', 'TOKEN', 'PASSWORD', 'PASSWD', 'PASS',
        'CREDENTIAL', 'AUTH', 'SESSION', 'COOKIE', 'PRIVATE',
        'CERT', 'DSN', 'SALT', 'SIGNATURE',
    ];

    /**
     * @param array<string, string> $overrides Values the caller needs to force (e.g. a workspace temp dir).
     * @return array<string, string>
     */
    public static function minimal(array $overrides = []): array
    {
        $source = getenv();
        if (! is_array($source)) {
            $source = [];
        }

        $env = [];

        foreach (self::ALLOW as $name) {
            if (isset($source[$name]) && ! self::isSecretName($name)) {
                $env[$name] = (string) $source[$name];
            }
        }

        foreach ($overrides as $name => $value) {
            if (! self::isSecretName((string) $name)) {
                $env[(string) $name] = (string) $value;
            }
        }

        return $env;
    }

    public static function isSecretName(string $name): bool
    {
        $upper = strtoupper($name);

        foreach (self::DENY_PATTERNS as $pattern) {
            if (str_contains($upper, $pattern)) {
                return true;
            }
        }

        return false;
    }
}
