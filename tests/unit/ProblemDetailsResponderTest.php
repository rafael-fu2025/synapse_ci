<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Http\ProblemDetailsResponder;
use CodeIgniter\Test\CIUnitTestCase;
use DomainException;
use InvalidArgumentException;
use RuntimeException;

/**
 * Executing coverage for the RFC 9457 problem-details responder (ARC-03).
 *
 * One canonical envelope plus the legacy keys existing web/mobile clients already parse, so the
 * schema can be adopted without a coordinated client release.
 */
final class ProblemDetailsResponderTest extends CIUnitTestCase
{
    public function testPayloadCarriesRfc9457Fields(): void
    {
        $payload = ProblemDetailsResponder::payload(403, 'route_not_authorized', 'Route not authorized', 'Nope.');

        self::assertSame(ProblemDetailsResponder::TYPE_BASE . 'route_not_authorized', $payload['type']);
        self::assertStringStartsWith('urn:synapse:problem:', $payload['type']);
        self::assertStringNotContainsString('https://', $payload['type']);
        self::assertSame('Route not authorized', $payload['title']);
        self::assertSame(403, $payload['status']);
        self::assertSame('Nope.', $payload['detail']);
        self::assertStringStartsWith('urn:synapse:request:', $payload['instance']);
    }

    public function testPayloadKeepsLegacyClientKeys(): void
    {
        $payload = ProblemDetailsResponder::payload(422, 'validation_failed', 'Validation failed', 'Bad input.');

        self::assertSame(['code' => 'validation_failed', 'message' => 'Bad input.'], $payload['error']);
        self::assertFalse($payload['success']);
        self::assertSame('Bad input.', $payload['message']);
    }

    public function testInstanceIsUniquePerResponse(): void
    {
        $first = ProblemDetailsResponder::payload(500, 'server_error', 'Server error', 'x');
        $second = ProblemDetailsResponder::payload(500, 'server_error', 'Server error', 'x');

        self::assertNotSame($first['instance'], $second['instance']);
    }

    public function testExplicitInstanceAndExtensionsArePreserved(): void
    {
        $payload = ProblemDetailsResponder::payload(
            422,
            'validation_failed',
            'Validation failed',
            'Bad input.',
            'urn:synapse:request:fixed',
            ['errors' => ['token' => ['Provide a valid token.']]]
        );

        self::assertSame('urn:synapse:request:fixed', $payload['instance']);
        self::assertSame(['token' => ['Provide a valid token.']], $payload['errors']);
    }

    public function testRespondSetsStatusAndHeaders(): void
    {
        $response = ProblemDetailsResponder::respond(
            service('response'),
            404,
            'not_found',
            'Not found',
            'The requested record was not found.'
        );

        self::assertSame(404, $response->getStatusCode());
        // CodeIgniter merges the response's default cache directives into this header.
        self::assertStringContainsString('private, no-store', $response->getHeaderLine('Cache-Control'));
        self::assertStringContainsString('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
    }

    public function testStatusForUsesExplicitHttpCodeWhenPresent(): void
    {
        self::assertSame(409, ProblemDetailsResponder::statusFor(new RuntimeException('conflict', 409)));
        self::assertSame(429, ProblemDetailsResponder::statusFor(new RuntimeException('slow down', 429)));
    }

    public function testStatusForCanonicalisesOtherwiseAmbiguousExceptions(): void
    {
        // InvalidArgumentException was previously 400 in some endpoints and 422 in others.
        self::assertSame(422, ProblemDetailsResponder::statusFor(new InvalidArgumentException('bad field')));
        self::assertSame(403, ProblemDetailsResponder::statusFor(new DomainException('not allowed')));
        self::assertSame(500, ProblemDetailsResponder::statusFor(new RuntimeException('boom')));
    }

    public function testCodeForAndTitleForCoverStandardHttpErrorStatuses(): void
    {
        self::assertSame('validation_failed', ProblemDetailsResponder::codeFor(422));
        self::assertSame('Unprocessable Entity', ProblemDetailsResponder::titleFor(422));
        self::assertSame('rate_limited', ProblemDetailsResponder::codeFor(429));
        self::assertSame('Too Many Requests', ProblemDetailsResponder::titleFor(429));
        self::assertSame('service_unavailable', ProblemDetailsResponder::codeFor(503));
        self::assertSame('Service Unavailable', ProblemDetailsResponder::titleFor(503));
    }

    public function testStandardizedWebControllersEmitRfc9457Envelopes(): void
    {
        $response = ProblemDetailsResponder::respond(
            new \CodeIgniter\HTTP\Response(config('App')),
            422,
            ProblemDetailsResponder::codeFor(422),
            ProblemDetailsResponder::titleFor(422),
            'Email is invalid.',
            null,
            ['csrf' => ['name' => 'csrf_test_name', 'hash' => 'abc']]
        );
        self::assertSame(422, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        $json = json_decode((string) $response->getBody(), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame(ProblemDetailsResponder::TYPE_BASE . 'validation_failed', $json['type']);
        self::assertSame('Unprocessable Entity', $json['title']);
        self::assertSame(422, $json['status']);
        self::assertSame('Email is invalid.', $json['detail']);
        self::assertStringStartsWith('urn:synapse:request:', $json['instance']);
        self::assertFalse($json['success']);
        self::assertSame('Email is invalid.', $json['message']);
        self::assertSame('validation_failed', $json['error']['code']);
        self::assertSame(['name' => 'csrf_test_name', 'hash' => 'abc'], $json['csrf']);

        foreach ([
            'app/Filters/DenyByDefaultAuthFilter.php',
            'app/Controllers/ClinicController.php',
            'app/Controllers/GuidanceFormsController.php',
            'app/Controllers/GuidanceEvaluationController.php',
            'app/Controllers/GuidanceMultipleIntelligenceController.php',
            'app/Controllers/PortalSurveyController.php',
            'app/Controllers/ProfileSettingsController.php',
            'app/Controllers/ReferralController.php',
            'app/Controllers/ReportExportController.php',
            'app/Controllers/SurveyController.php',
            'app/Controllers/AiConfigurationController.php',
            'app/Controllers/AiInsightsController.php',
        ] as $rel) {
            $src = (string) file_get_contents(ROOTPATH . $rel);
            self::assertStringContainsString('ProblemDetailsResponder::', $src, "{$rel} must emit RFC 9457 problem details.");
        }
    }
}
