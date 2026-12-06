<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Guidance\GuidanceDocumentService;
use App\Services\Reporting\GuidanceMultipleIntelligenceLatex;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\ReportExport;
use RuntimeException;

/**
 * Executing coverage for the SEC-08 "no synthetic PDF" fix.
 *
 * Four render paths previously swallowed a LaTeX compile failure and returned a ~110-byte stub that was
 * streamed to the user as application/pdf (and, on the issuance path, registered as a publicly
 * verifiable 'active' document). Every path must now fail closed with 503.
 *
 * Compile failure is forced deterministically: LatexReportCompiler::compile() throws when the configured
 * pdflatex binary path is empty.
 */
final class GuidancePdfFailClosedTest extends CIUnitTestCase
{
    private BaseConnection $conn;
    private string $originalPdflatex = 'pdflatex';

    protected function setUp(): void
    {
        parent::setUp();
        $this->conn = Database::connect([
            'DBDriver' => 'SQLite3',
            'database' => ':memory:',
            'DBDebug'  => true,
        ], false);

        $config = config(ReportExport::class);
        $this->originalPdflatex = $config->pdflatex;
        $config->pdflatex = '';
    }

    protected function tearDown(): void
    {
        config(ReportExport::class)->pdflatex = $this->originalPdflatex;
        parent::tearDown();
    }

    private function service(): GuidanceDocumentService
    {
        return new GuidanceDocumentService(db: $this->conn);
    }

    public function testPsychosocialEvaluationPdfFailsClosed(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(503);

        $this->service()->renderPsychosocialEvaluationPdf([]);
    }

    public function testCounselingEvaluationPdfFailsClosed(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(503);

        $this->service()->renderCounselingEvaluationPdf([]);
    }

    public function testAppointmentSlipPdfFailsClosed(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(503);

        $this->service()->renderAppointmentSlipPdf([]);
    }

    public function testMultipleIntelligencePdfFailsClosed(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(503);

        GuidanceMultipleIntelligenceLatex::renderPdf([]);
    }

    public function testNoSyntheticPdfStubRemainsInRenderPaths(): void
    {
        foreach ([
            APPPATH . 'Services/Guidance/GuidanceDocumentService.php',
            APPPATH . 'Services/Reporting/GuidanceMultipleIntelligenceLatex.php',
        ] as $path) {
            $source = file_get_contents($path);
            self::assertIsString($source);
            self::assertStringNotContainsString(
                '%PDF-1.4',
                $source,
                'No render path may return a synthetic PDF stub: ' . $path
            );
        }
    }
}
