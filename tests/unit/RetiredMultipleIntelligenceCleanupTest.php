<?php

declare(strict_types=1);

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;

final class RetiredMultipleIntelligenceCleanupTest extends CIUnitTestCase
{
    private const RETIRED_FILES = [
        'app/Controllers/GuidanceMultipleIntelligenceController.php',
        'app/Models/GuidanceMultipleIntelligenceAssignmentModel.php',
        'app/Models/GuidanceMultipleIntelligenceSubmissionModel.php',
        'app/Services/Guidance/GuidanceMultipleIntelligenceService.php',
        'app/Services/Reporting/GuidanceMultipleIntelligenceLatex.php',
        'app/Views/guidance/assessments/mi_index.php',
        'app/Views/portal/assessments/mi_list.php',
        'app/Views/portal/assessments/mi_results.php',
        'app/Views/portal/assessments/mi_survey.php',
    ];

    public function testRetiredMultipleIntelligenceFilesDoNotExist(): void
    {
        foreach (self::RETIRED_FILES as $rel) {
            self::assertFileDoesNotExist(ROOTPATH . $rel, "Retired MI file still exists: {$rel}");
        }
    }

    public function testRetiredAssessmentPermissionsRemovedFromSeederAndModels(): void
    {
        foreach ([
            'app/Database/Seeds/PermissionsAndRolesSeeder.php',
            'app/Models/UserModel.php',
            'app/Services/AuthenticatedUser.php',
        ] as $rel) {
            $source = (string) file_get_contents(ROOTPATH . $rel);
            self::assertStringNotContainsString('guidance.assessments.take', $source, "Found guidance.assessments.take in {$rel}");
            self::assertStringNotContainsString('guidance.assessments.view', $source, "Found guidance.assessments.view in {$rel}");
        }
    }

    public function testGuidanceDocumentServiceDoesNotReferenceRetiredMiLatex(): void
    {
        $source = (string) file_get_contents(APPPATH . 'Services/Guidance/GuidanceDocumentService.php');
        self::assertStringNotContainsString('GuidanceMultipleIntelligenceLatex', $source);
        self::assertStringNotContainsString('renderMultipleIntelligencePdf', $source);
    }
}
