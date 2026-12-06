<?php

declare(strict_types=1);

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;

require_once ROOTPATH . 'tools/no-empty-catch-detector.php';

/**
 * PortalController's degraded-panel guards must be observable, not silent.
 *
 * The portal dashboard wraps six optional data sources (call slips, MI assignments, announcements,
 * surveys, evaluation dispatch, branding) in try/catch so a missing table or a failing query
 * degrades the page instead of 500-ing it. That graceful degradation is correct and must stay.
 *
 * What was wrong is that each guard caught \Throwable and did nothing at all (CWE-390): a schema
 * fault, a broken query, or an active attack was indistinguishable from "this person simply has no
 * call slips". These tests pin the remediation — every guard now logs a distinct, PII-free context
 * through SafeExceptionLogger — and they fail if any guard is reverted to silence.
 *
 * The detector used here is the same code the CI ratchet runs, loaded directly rather than shelled
 * out to, so this test cannot pass while the gate fails.
 */
final class PortalDegradedPanelLoggingTest extends CIUnitTestCase
{
    private const CONTROLLER = 'app/Controllers/PortalController.php';

    private const BASELINE = 'tools/no-empty-catch-baseline.json';

    /**
     * One context per guard. Collapsing them into a single string would make the log unactionable:
     * an operator could no longer tell which panel actually failed.
     */
    private const CONTEXTS = [
        'portal.dashboard.guidance_self_service',
        'portal.dashboard.announcements',
        'portal.dashboard.surveys',
        'portal.dashboard.evaluations',
        'portal.dashboard.branding',
        'portal.call_slips.listing',
    ];

    /**
     * Default initialisers that must survive. The remediation added logging only; if any of these
     * disappear, graceful degradation has been replaced by a hard failure.
     */
    private const FALLBACKS = [
        '$pendingCallSlips = [];',
        '$activeMiAssignments = [];',
        '$pinnedAdvisories = [];',
        '$recentAnnouncements = [];',
        '$unreadAnnouncementsCount = 0;',
        '$availableSurveysCount = 0;',
        '$pagedCallSlips = [];',
        '$profileCardLogoUrl = base_url(\App\Services\Branding\ProfileCardLogoService::DEFAULT_PUBLIC_ASSET);',
        '$evaluationSummary = [\'pending\' => [], \'by_appointment\' => [], \'evaluated_appointments\' => []];',
        '$counts = [\'all\' => 0, \'pending\' => 0, \'acknowledged\' => 0, \'history\' => 0];',
    ];

    private function source(): string
    {
        $path = ROOTPATH . self::CONTROLLER;
        self::assertFileExists($path, self::CONTROLLER . ' must exist.');

        return (string) file_get_contents($path);
    }

    public function testControllerHasNoSilentCatchBlock(): void
    {
        self::assertSame(
            [],
            emptyCatchLines($this->source()),
            self::CONTROLLER . ' still contains a catch block that swallows its exception without '
            . 'logging or recovery (CWE-390). A degraded portal panel must stay observable.'
        );
    }

    public function testEveryCatchBindsTheThrowableItSwallows(): void
    {
        preg_match_all('/catch\s*\(([^)]*)\)/', $this->source(), $matches);
        $signatures = $matches[1];

        self::assertNotSame([], $signatures, 'No catch blocks found; the guards must not have been removed.');

        foreach ($signatures as $signature) {
            self::assertMatchesRegularExpression(
                '/\$\w+/',
                $signature,
                'A catch block must bind its exception so the failure can be logged: catch (' . $signature . ')'
            );
        }
    }

    public function testEachDegradedPanelGuardLogsItsOwnContext(): void
    {
        $source = $this->source();

        self::assertSame(
            6,
            substr_count($source, 'SafeExceptionLogger::log($error,'),
            'Each of the six degraded-panel guards must log through SafeExceptionLogger.'
        );

        foreach (self::CONTEXTS as $context) {
            self::assertSame(
                1,
                substr_count($source, "'" . $context . "'"),
                'Expected exactly one guard logging context "' . $context . '".'
            );
        }
    }

    public function testLogsStayPiiFreeAndNeverCarryTheRawMessageOrTrace(): void
    {
        $source = $this->source();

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

    public function testDegradedFallbacksArePreserved(): void
    {
        $source = $this->source();

        foreach (self::FALLBACKS as $fallback) {
            self::assertStringContainsString(
                $fallback,
                $source,
                'Graceful degradation must be preserved: the fix added logging, it must not turn a '
                . 'missing optional table into a hard failure.'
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
}
