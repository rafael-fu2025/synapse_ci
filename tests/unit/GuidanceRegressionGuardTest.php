<?php

declare(strict_types=1);

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;

/**
 * Executing coverage for Phase 0.5 / Phase 0.3 static guards not reachable via lightweight HTTP harness.
 * Retired Multiple Intelligence guard tests were removed in P2-2.
 */
final class GuidanceRegressionGuardTest extends CIUnitTestCase
{
    /** STATIC: the decrypted-response failure path must not log a stack trace. */
    public function testSurveyControllerDoesNotLogStackTraces(): void
    {
        $source = file_get_contents(APPPATH . 'Controllers/SurveyController.php');
        self::assertIsString($source);

        self::assertStringNotContainsString(
            'getTraceAsString',
            $source,
            'SurveyController must not log stack traces after decrypting survey responses.'
        );
    }

    /** STATIC: the issuance path must query the real patient_charts table. */
    public function testEvaluationIssuanceQueriesTheRealSessionsTable(): void
    {
        $source = file_get_contents(APPPATH . 'Controllers/GuidanceEvaluationController.php');
        self::assertIsString($source);

        self::assertStringNotContainsString(
            'guidance_sessions',
            $source,
            'guidance_sessions does not exist; the query must use patient_charts.'
        );
        self::assertStringContainsString(
            'patient_charts',
            $source,
            'The session ownership check must query patient_charts.'
        );
    }
}
