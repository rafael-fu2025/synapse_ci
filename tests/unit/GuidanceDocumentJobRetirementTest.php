<?php

declare(strict_types=1);

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;

/**
 * Contract for retiring the unconsumed guidance_document_jobs queue and hardening issuance.
 *
 * Verified facts behind this change:
 * - Nothing anywhere in the codebase ever read guidance_document_jobs to process a job; its rows
 *   accumulated forever and inflated the admin dashboard's "pending document jobs" counter.
 * - guidance_document_issuances stores only metadata (verification_code, pdf_sha256,
 *   renderer_version, status ENUM('active','superseded','void')) — never PDF bytes or a file path,
 *   so a worker would compile, hash, and immediately discard the rendered document.
 * - issueDocument() previously inserted a NEW 'active' row on every download, leaving multiple
 *   conflicting publicly verifiable verification codes for the same revision.
 *
 * Limitation, stated plainly: these are source contracts. A behavioural test of issueDocument()
 * is blocked by a PRE-EXISTING failure in GuidanceFormServiceTest::testDraftPreviewAndFinalDocumentIssuance
 * (FK fk_gdi_rev on guidance_document_issuances), which reproduces identically with
 * GuidanceDocumentService fully reverted.
 */
final class GuidanceDocumentJobRetirementTest extends CIUnitTestCase
{
    private function source(string $relative): string
    {
        $path = ROOTPATH . $relative;
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }

    public function testFinalizeNoLongerEnqueuesADocumentJob(): void
    {
        $src = $this->source('app/Services/Guidance/GuidanceFormService.php');

        self::assertStringNotContainsString(
            'queueJob(',
            $src,
            'finalizeInstance() must not enqueue an unconsumed guidance_document_jobs row.'
        );
        self::assertStringContainsString(
            "'job' => null",
            $src,
            "The return shape must keep 'job' => null so existing callers stay compatible."
        );
    }

    public function testAdminDashboardNoLongerReportsDocumentJobCounters(): void
    {
        $controller = $this->source('app/Controllers/DashboardController.php');
        $view = $this->source('app/Views/dashboard/index.php');

        foreach (['docJobsPending', 'docJobsFailed', 'guidance_document_jobs'] as $needle) {
            self::assertStringNotContainsString($needle, $controller, "DashboardController must not query {$needle}.");
        }

        self::assertStringNotContainsString('docJobsPending', $view);
        self::assertStringNotContainsString('docJobsFailed', $view);
    }

    public function testIssueDocumentSupersedesPriorActiveRowBeforeInserting(): void
    {
        $src = $this->source('app/Services/Guidance/GuidanceDocumentService.php');
        $start = strpos($src, 'public function issueDocument');
        self::assertNotFalse($start);
        $end = strpos($src, 'public function generateDraftPreview', $start);
        self::assertNotFalse($end);
        $body = substr($src, $start, $end - $start);

        $supersedePos = strpos($body, "'status' => 'superseded'");
        $insertPos = strpos($body, "'status' => 'active'");

        self::assertNotFalse($supersedePos, 'issueDocument() must supersede the prior active issuance.');
        self::assertNotFalse($insertPos, 'issueDocument() must still insert a new active issuance.');
        self::assertLessThan(
            $insertPos,
            $supersedePos,
            'The prior active row must be superseded before the new active row is inserted.'
        );
        self::assertStringContainsString(
            'FOR UPDATE',
            $body,
            'Concurrent issuances must lock the parent form instance row before superseding active codes.'
        );
        self::assertStringContainsString(
            'transBegin',
            $body,
            'Supersede + insert must be atomic so exactly one active verification code survives.'
        );
        self::assertStringContainsString('transRollback', $body);
    }

    public function testIssueDocumentModelsShareTheTransactionConnection(): void
    {
        $src = $this->source('app/Services/Guidance/GuidanceDocumentService.php');
        $start = strpos($src, 'public function __construct');
        self::assertNotFalse($start);
        $body = substr($src, $start, 700);

        self::assertStringContainsString(
            'new GuidanceDocumentIssuanceModel($this->db)',
            $body,
            'The issuance model must use the injected connection, otherwise the transaction does not cover the insert.'
        );
        self::assertStringContainsString('new GuidanceDocumentJobModel($this->db)', $body);
    }

    public function testCompileReleasesTheSessionLockBeforeRendering(): void
    {
        $src = $this->source('app/Services/Guidance/GuidanceDocumentService.php');
        $start = strpos($src, 'private function compileOrFail');
        self::assertNotFalse($start);
        $end = strpos($src, 'public function verifyCode', $start);
        $body = substr($src, $start, ($end === false ? 1200 : $end) - $start);

        $closePos = strpos($body, 'session_write_close');
        $compilePos = strpos($body, 'LatexReportCompiler::compile');

        self::assertNotFalse($closePos, 'compileOrFail() must release the PHP session lock.');
        self::assertNotFalse($compilePos);
        self::assertLessThan(
            $compilePos,
            $closePos,
            'The session lock must be released BEFORE the slow pdflatex compile so other tabs are not blocked.'
        );
    }
}
