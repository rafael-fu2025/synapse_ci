<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Clinic\ClinicAttachmentService;
use App\Services\Guidance\SurveyEvidenceAttachmentService;
use CodeIgniter\Test\CIUnitTestCase;
use InvalidArgumentException;
use ReflectionMethod;
use RuntimeException;

final class Phase3SecurityHardeningTest extends CIUnitTestCase
{
    public function testClearanceSlipOmitsFreeTextClinicalNotes(): void
    {
        $src = (string) file_get_contents(APPPATH . 'Services/Reporting/ClinicMedicalCertificateLatex.php');
        self::assertStringNotContainsString('Clinical Clearance Notes:', $src);
        $parts = explode('function forIsolationClearance', $src);
        self::assertCount(2, $parts);
        self::assertStringNotContainsString('__NOTES__', $parts[1]);
    }

    public function testPersonPhotoExcludesInternsAndSuperadmin(): void
    {
        $src = (string) file_get_contents(APPPATH . 'Controllers/ProfileSettingsController.php');
        self::assertMatchesRegularExpression('/\$allowedRoles\s*=\s*\[[^\]]+\];/', $src);
        preg_match('/\$allowedRoles\s*=\s*(\[[^\]]+\]);/', $src, $m);
        $line = $m[1] ?? '';
        self::assertStringNotContainsString("'clinic_intern'", $line);
        self::assertStringNotContainsString("'guidance_intern'", $line);
        self::assertStringNotContainsString("'superadmin'", $line);
    }

    public function testModelsEnforceBranchIdOnCaseAndQueueJoins(): void
    {
        $sessionSrc = (string) file_get_contents(APPPATH . 'Models/CounsellingSessionModel.php');
        self::assertStringContainsString("where('branch_id', CurrentBranch::id())", $sessionSrc);

        $queueSrc = (string) file_get_contents(APPPATH . 'Models/QueueEntryModel.php');
        self::assertStringContainsString('p.branch_id = queue_entries.branch_id', $queueSrc);
        self::assertStringContainsString('sp.branch_id = queue_entries.branch_id', $queueSrc);
        self::assertStringContainsString('ep.branch_id = queue_entries.branch_id', $queueSrc);
    }

    public function testLabAttachmentForcesAttachmentDisposition(): void
    {
        $src = (string) file_get_contents(APPPATH . 'Controllers/ClinicController.php');
        self::assertStringContainsString("\$disposition = 'attachment';", $src);
    }

    public function testPdfUploadsRejectActiveJavaScriptAndOpenAction(): void
    {
        $badPdf = "%PDF-1.4\n1 0 obj\n<< /OpenAction << /S /JavaScript /JS (app.alert(1)) >> >>\nendobj\n%%EOF";

        $clinicSvc = new ClinicAttachmentService(sys_get_temp_dir());
        $clinicMethod = new ReflectionMethod(ClinicAttachmentService::class, 'validatePdfBytes');
        $clinicMethod->setAccessible(true);
        $clinicRejected = false;
        try {
            $clinicMethod->invoke($clinicSvc, $badPdf);
        } catch (InvalidArgumentException $e) {
            $clinicRejected = $e->getCode() === 422;
        }
        self::assertTrue($clinicRejected, 'ClinicAttachmentService must reject PDF with /OpenAction /JS (422).');

        $surveySvc = new SurveyEvidenceAttachmentService(sys_get_temp_dir());
        $surveyMethod = new ReflectionMethod(SurveyEvidenceAttachmentService::class, 'validatePdfBytes');
        $surveyMethod->setAccessible(true);
        $surveyRejected = false;
        try {
            $surveyMethod->invoke($surveySvc, $badPdf);
        } catch (RuntimeException $e) {
            $surveyRejected = $e->getCode() === 422;
        }
        self::assertTrue($surveyRejected, 'SurveyEvidenceAttachmentService must reject PDF with /OpenAction /JS (422).');
    }

    public function testEvaluationVisitTypeDistributionSuppressesSmallBuckets(): void
    {
        $src = (string) file_get_contents(APPPATH . 'Services/Guidance/GuidanceServiceEvaluationService.php');
        self::assertStringContainsString('self::MIN_COHORT_SIZE', $src);
        self::assertMatchesRegularExpression('/\$visitDistribution\[.*\]\s*=\s*null;/', $src);
    }

    public function testWebSecurityHeadersEnforcesBaseCsp(): void
    {
        $src = (string) file_get_contents(APPPATH . 'Filters/WebSecurityHeaders.php');
        self::assertStringContainsString("base-uri 'self'; object-src 'none'; frame-ancestors 'self'; form-action 'self'", $src);
    }
}
