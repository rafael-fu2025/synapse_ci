<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Crypto\EncryptionService;
use CodeIgniter\Security\Exceptions\SecurityException;
use CodeIgniter\Test\CIUnitTestCase;

final class GuidanceCryptoAadAndAuditFailClosedTest extends CIUnitTestCase
{
    public function testContextAadRejectsWrongContextAndSupportsLegacyEmptyAadFallback(): void
    {
        $savedKey = getenv('COUNSELLING_KEY');
        $savedVer = getenv('COUNSELLING_KEY_VERSION');
        putenv('COUNSELLING_KEY=' . str_repeat('cd', 32));
        putenv('COUNSELLING_KEY_VERSION=1');
        try {
            $enc = new EncryptionService();
            $aadA = EncryptionService::contextAad(1, 'counselling_notes', 'notes', 10);
            $aadB = EncryptionService::contextAad(2, 'counselling_notes', 'notes', 10);

            $packed = $enc->encrypt('SECRET-NOTE', null, $aadA);
            self::assertSame('SECRET-NOTE', $enc->decryptWithLegacyFallback($packed['cipher'], $packed['nonce'], $packed['tag'], $packed['key_version'], $aadA));

            // Wrong tenant/subject AAD must fail closed
            $rejected = false;
            try {
                $enc->decryptWithLegacyFallback($packed['cipher'], $packed['nonce'], $packed['tag'], $packed['key_version'], $aadB);
            } catch (SecurityException) {
                $rejected = true;
            }
            self::assertTrue($rejected, 'Wrong contextual AAD must fail decryption.');

            // Legacy empty-AAD row remains readable via decryptWithLegacyFallback
            $legacy = $enc->encrypt('LEGACY-NOTE');
            self::assertSame('LEGACY-NOTE', $enc->decryptWithLegacyFallback($legacy['cipher'], $legacy['nonce'], $legacy['tag'], $legacy['key_version'], $aadA));
        } finally {
            putenv($savedKey === false ? 'COUNSELLING_KEY' : "COUNSELLING_KEY={$savedKey}");
            putenv($savedVer === false ? 'COUNSELLING_KEY_VERSION' : "COUNSELLING_KEY_VERSION={$savedVer}");
        }
    }

    public function testActiveGuidanceServicesPassContextualAadToEncrypt(): void
    {
        $files = [
            'app/Services/Guidance/GuidanceAppointmentService.php',
            'app/Services/Guidance/GuidanceCaseService.php',
            'app/Services/Guidance/GuidanceEpisodeService.php',
            'app/Services/Guidance/GuidanceIntakeService.php',
            'app/Services/Guidance/GuidanceServiceEvaluationService.php',
        ];
        foreach ($files as $rel) {
            $src = (string) file_get_contents(ROOTPATH . $rel);
            self::assertDoesNotMatchRegularExpression(
                '/->encrypt\([^,\n]+\);/',
                $src,
                "{$rel} still calls ->encrypt() with empty default AAD."
            );
            self::assertStringContainsString('contextAad(', $src, "{$rel} must bind contextual AAD.");
        }
    }

    public function testEvaluationTokenEncryptionFailsClosed(): void
    {
        $src = (string) file_get_contents(APPPATH . 'Services/Guidance/GuidanceServiceEvaluationService.php');
        self::assertStringNotContainsString("\$insertData['encrypted_token'] = null;", $src);
    }

    public function testAuditWrappersFailClosed(): void
    {
        $files = [
            'app/Services/Guidance/GuidanceAppointmentService.php',
            'app/Services/Guidance/GuidanceCallSlipService.php',
            'app/Services/Guidance/GuidanceEpisodeService.php',
            'app/Controllers/ClinicController.php',
        ];
        foreach ($files as $rel) {
            $src = (string) file_get_contents(ROOTPATH . $rel);
            self::assertStringContainsString(
                "throw new \\RuntimeException('Audit log failure.', 503",
                str_replace('new RuntimeException(', 'new \\RuntimeException(', $src),
                "{$rel} audit helper must fail closed with 503 RuntimeException."
            );
        }
    }

    public function testGuidanceIntakeUsesResolvedAuthorityForInternSelfGuard(): void
    {
        $src = (string) file_get_contents(APPPATH . 'Services/Guidance/GuidanceIntakeService.php');
        self::assertDoesNotMatchRegularExpression(
            '/assertNotInternSelfPerson\([^;]+,\s*\$actor\s*\)/',
            $src,
            'GuidanceIntakeService must pass resolved $authority instead of raw $actor to assertNotInternSelfPerson().'
        );
    }
}
