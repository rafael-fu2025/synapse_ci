<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Guidance\GuidanceDocumentService;
use App\Services\Reporting\GuidanceMultipleIntelligenceLatex;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Executing coverage for the SEC-08 verification-code entropy fix.
 *
 * The code guards a public, unauthenticated verification endpoint, so it must not be brute-forceable.
 * It was previously 'SYN-DOC-' + random_bytes(4) = 8 hex characters = 32 bits.
 */
final class GuidanceDocumentVerificationCodeTest extends CIUnitTestCase
{
    private const PREFIX = 'SYN-DOC-';

    public function testIssuedVerificationCodeCarries128BitsOfEntropy(): void
    {
        $code = GuidanceDocumentService::generateVerificationCode();

        self::assertStringStartsWith(self::PREFIX, $code);

        $hex = substr($code, strlen(self::PREFIX));

        self::assertSame(32, strlen($hex), 'Expected 32 hex characters (16 random bytes = 128 bits).');
        self::assertMatchesRegularExpression('/\A[0-9A-F]{32}\z/', $hex);
        self::assertSame(40, strlen($code), 'Total length must fit the widened VARCHAR(64) column.');
    }

    public function testIssuedVerificationCodesAreUnique(): void
    {
        $codes = [];
        for ($i = 0; $i < 200; $i++) {
            $codes[GuidanceDocumentService::generateVerificationCode()] = true;
        }

        self::assertCount(200, $codes, 'Verification codes must not collide.');
    }

    public function testMultipleIntelligenceFallbackCodeAlsoCarries128Bits(): void
    {
        // GuidanceMultipleIntelligenceLatex had its own random_bytes(4) fallback, missed by the audit.
        // It is only used when no registered issuance code is supplied, but a weak code must never be
        // rendered onto a document.
        $source = file_get_contents(APPPATH . 'Services/Reporting/GuidanceMultipleIntelligenceLatex.php');
        self::assertIsString($source);

        self::assertStringContainsString(
            "random_bytes(16)",
            $source,
            'The MI fallback must use 16 random bytes, not 4.'
        );
        self::assertStringNotContainsString(
            "random_bytes(4)",
            $source,
            'The weak 4-byte fallback must be gone.'
        );
    }
}
