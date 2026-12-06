<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Logging\SafeExceptionLogger;
use CodeIgniter\Test\CIUnitTestCase;
use RuntimeException;

/**
 * Executing coverage for the PII-free exception logger (PRV-03 / CWE-532 / CWE-209).
 *
 * The logger must record enough to triage (class, origin, context) and nothing that can leak
 * decrypted clinical payloads: no message, no stack trace, no credential-bearing metadata.
 */
final class SafeExceptionLoggerTest extends CIUnitTestCase
{
    private function throwWithSecretMessage(): RuntimeException
    {
        try {
            throw new RuntimeException('Failed to decrypt narrative for maria.santos@foundationu.com');
        } catch (RuntimeException $e) {
            return $e;
        }
    }

    public function testComposedLineRecordsClassAndOrigin(): void
    {
        $exception = $this->throwWithSecretMessage();
        $line = SafeExceptionLogger::compose($exception, 'guidance.audit.intake');

        self::assertStringContainsString('guidance.audit.intake', $line);
        self::assertStringContainsString(RuntimeException::class, $line);
        self::assertStringContainsString($exception->getFile(), $line);
        self::assertStringContainsString((string) $exception->getLine(), $line);
    }

    public function testComposedLineNeverContainsTheMessageOrTrace(): void
    {
        $exception = $this->throwWithSecretMessage();
        $line = SafeExceptionLogger::compose($exception, 'guidance.audit.intake');

        self::assertStringNotContainsString('maria.santos@foundationu.com', $line);
        self::assertStringNotContainsString('Failed to decrypt narrative', $line);
        self::assertStringNotContainsString('throwWithSecretMessage', $line, 'Stack frames must not be logged.');
        self::assertStringNotContainsString('#0', $line, 'Stack trace numbering must not be logged.');
    }

    public function testSensitiveMetadataKeysAreDroppedNotMasked(): void
    {
        $exception = $this->throwWithSecretMessage();
        $line = SafeExceptionLogger::compose($exception, 'ctx', [
            'password'        => 'hunter2',
            'raw_token'       => 'abc123',
            'authorization'   => 'Bearer xyz',
            'narrative'       => 'student disclosed self-harm',
            'diagnosis'       => 'dengue',
            'email'           => 'student@example.test',
            'form_instance_id' => 42,
        ]);

        foreach (['hunter2', 'abc123', 'Bearer xyz', 'self-harm', 'dengue', 'student@example.test'] as $leak) {
            self::assertStringNotContainsString($leak, $line, 'Sensitive metadata must never reach the log line.');
        }

        self::assertStringContainsString('form_instance_id', $line, 'Non-sensitive metadata must survive.');
        self::assertStringContainsString('42', $line);
    }

    public function testLongStringValuesAreTruncated(): void
    {
        $exception = $this->throwWithSecretMessage();
        $long = str_repeat('a', 500);

        $scrubbed = SafeExceptionLogger::scrub(['trace_id' => $long]);

        self::assertArrayHasKey('trace_id', $scrubbed);
        self::assertLessThan(200, strlen((string) $scrubbed['trace_id']));
        self::assertStringEndsWith('…', (string) $scrubbed['trace_id']);
    }

    public function testCompositeValuesAreSummarisedByTypeNotContent(): void
    {
        $scrubbed = SafeExceptionLogger::scrub(['rows' => ['secret' => 'value'], 'count' => 3, 'ok' => true]);

        self::assertSame('[array]', $scrubbed['rows']);
        self::assertSame(3, $scrubbed['count']);
        self::assertTrue($scrubbed['ok']);
        self::assertStringNotContainsString('value', json_encode($scrubbed));
    }

    public function testSensitiveTraceConfigurationIsPopulated(): void
    {
        $config = config(\Config\Exceptions::class);

        self::assertNotSame([], $config->sensitiveDataInTrace, 'sensitiveDataInTrace must not be empty.');

        foreach (['password', 'raw_token', 'authorization', 'narrative', 'diagnosis', 'email'] as $key) {
            self::assertContains($key, $config->sensitiveDataInTrace, $key . ' must be redacted from debug traces.');
        }
    }
}
