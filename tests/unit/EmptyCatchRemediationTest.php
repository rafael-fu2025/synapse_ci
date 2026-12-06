<?php

declare(strict_types=1);

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;

require_once ROOTPATH . 'tools/no-empty-catch-detector.php';

/**
 * Contract for every file whose silent catch blocks have been remediated (CWE-390).
 *
 * Each remediated guard keeps its original best-effort behaviour — the point was never to turn a
 * degraded path into a hard failure — but it must now record the failure through
 * App\Services\Logging\SafeExceptionLogger instead of discarding it. Before remediation a schema
 * fault, a broken query, or an active attack was indistinguishable from "nothing to show".
 *
 * The contract lives in tools/no-empty-catch-contracts.json so it can be regenerated and reviewed
 * as data rather than as a wall of constants. Every assertion fails if the corresponding fix is
 * reverted.
 *
 * Two invariants are tracked separately and must not be conflated:
 *   - "no empty catch"     — every file in `remediated`. Enforced by the CI ratchet.
 *   - "every catch binds"  — only files in `fullyBound`. Stricter, and deliberately not universal:
 *                            130 unbound catches remain across app/, many of which are deliberate
 *                            sanitising conversions rather than silent swallows.
 *
 * The detector is loaded directly rather than shelled out to, so this test cannot pass while the CI
 * ratchet fails.
 */
final class EmptyCatchRemediationTest extends CIUnitTestCase
{
    private const CONTRACTS = 'tools/no-empty-catch-contracts.json';
    private const BASELINE  = 'tools/no-empty-catch-baseline.json';

    /**
     * @return array{remediated: array<string, list<string>>, fullyBound: list<string>, lastResortSinks: array<string, int>}
     */
    private static function contracts(): array
    {
        $path = ROOTPATH . self::CONTRACTS;
        self::assertFileExists($path, self::CONTRACTS . ' must exist.');

        $decoded = json_decode((string) file_get_contents($path), true);
        self::assertIsArray($decoded, self::CONTRACTS . ' must be valid JSON.');

        foreach (['remediated', 'fullyBound', 'lastResortSinks'] as $key) {
            self::assertArrayHasKey($key, $decoded, self::CONTRACTS . ' must define "' . $key . '".');
        }

        return $decoded;
    }

    private function source(string $relative): string
    {
        $path = ROOTPATH . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        self::assertFileExists($path, $relative . ' must exist.');

        return (string) file_get_contents($path);
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function remediatedProvider(): array
    {
        $cases = [];
        foreach (self::contracts()['remediated'] as $file => $contexts) {
            $cases[$file] = [$file, $contexts];
        }

        return $cases;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function fullyBoundProvider(): array
    {
        $cases = [];
        foreach (self::contracts()['fullyBound'] as $file) {
            $cases[$file] = [$file];
        }

        return $cases;
    }

    public function testContractIsWellFormed(): void
    {
        $contracts = self::contracts();

        self::assertNotSame([], $contracts['remediated'], 'The remediation contract must not be empty.');
        self::assertNotSame([], $contracts['fullyBound'], 'The fully-bound list must not be empty.');

        foreach ($contracts['fullyBound'] as $file) {
            self::assertArrayHasKey(
                $file,
                $contracts['remediated'],
                $file . ' is listed as fully bound but has no remediation contract.'
            );
        }

        foreach ($contracts['lastResortSinks'] as $file => $count) {
            self::assertArrayHasKey($file, $contracts['remediated'], $file . ' declares a last-resort sink but no contract.');
            self::assertGreaterThan(0, $count, 'A last-resort sink count must be positive.');
        }
    }

    /**
     * @param list<string> $contexts
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('remediatedProvider')]
    public function testRemediatedFileHasNoSilentCatchBlock(string $file, array $contexts): void
    {
        self::assertSame(
            [],
            emptyCatchLines($this->source($file)),
            $file . ' still contains a catch block that swallows its exception without logging or '
            . 'recovery (CWE-390). Best-effort behaviour is fine; silence is not.'
        );
    }

    /**
     * @param list<string> $contexts
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('remediatedProvider')]
    public function testEachGuardLogsItsOwnContext(string $file, array $contexts): void
    {
        $source = $this->source($file);

        $sinks = substr_count($source, 'SafeExceptionLogger::log($')
            + substr_count($source, '@error_log(');

        self::assertSame(
            count($contexts) + (self::contracts()['lastResortSinks'][$file] ?? 0),
            $sinks,
            $file . ' must log every remediated guard exactly once.'
        );

        foreach ($contexts as $context) {
            self::assertSame(
                1,
                substr_count($source, "'" . $context . "'"),
                'Expected exactly one guard in ' . $file . ' logging context "' . $context . '".'
            );
        }
    }

    /**
     * @param list<string> $contexts
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('remediatedProvider')]
    public function testLogsStayPiiFree(string $file, array $contexts): void
    {
        $source = $this->source($file);

        self::assertStringNotContainsString(
            'SafeExceptionLogger::log($error->getMessage()',
            $source,
            'The raw exception message must never be logged; it can embed identifiers (CWE-532).'
        );
        self::assertStringNotContainsString(
            'getTraceAsString',
            $source,
            'A stack trace must never be logged; traces carry decrypted payloads and SQL text (CWE-532).'
        );
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('fullyBoundProvider')]
    public function testFullyBoundFileBindsEveryCatch(string $file): void
    {
        preg_match_all('/catch\s*\(([^)]*)\)/', $this->source($file), $matches);

        self::assertNotSame([], $matches[1], 'No catch blocks found in ' . $file . '; the guards must not have been removed.');

        foreach ($matches[1] as $signature) {
            self::assertMatchesRegularExpression(
                '/\$\w+/',
                $signature,
                'A catch block must bind its exception so the failure can be logged: catch (' . $signature . ')'
            );
        }
    }

    public function testRatchetBaselineMatchesTheActualEmptyCatchCount(): void
    {
        $found = findEmptyCatches(rtrim(ROOTPATH, '/\\'));

        $baselinePath = ROOTPATH . self::BASELINE;
        self::assertFileExists($baselinePath, self::BASELINE . ' must exist.');

        $decoded = json_decode((string) file_get_contents($baselinePath), true);
        self::assertIsArray($decoded);
        self::assertArrayHasKey('count', $decoded, 'The baseline must record a numeric ceiling.');

        // Equality, not <=: a fix that lowers the count without lowering the ceiling leaves the
        // ratchet loose, and the next regression would slip through unnoticed.
        self::assertSame(
            (int) $decoded['count'],
            count($found),
            'tools/no-empty-catch-baseline.json is stale. Run `php tools/no-empty-catch.php --write-baseline` '
            . 'after fixing a block so the ceiling tracks the real count.'
        );
    }

    public function testBaselineIsDocumentedAsACeilingNotAnApproval(): void
    {
        $decoded = json_decode((string) file_get_contents(ROOTPATH . self::BASELINE), true);

        self::assertIsArray($decoded);
        self::assertArrayHasKey('note', $decoded, 'The baseline must explain what it represents.');
        self::assertStringContainsString(
            'NOT an approval',
            (string) $decoded['note'],
            'The ceiling must never be read as an endorsement of the remaining blocks.'
        );
    }
}
