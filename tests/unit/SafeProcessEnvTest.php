<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\System\SafeProcessEnv;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Executing coverage for the subprocess environment helper (SEC-08 / CWE-526).
 *
 * CodeIgniter's DotEnv calls putenv() for every .env value, so a child process launched with `null` or
 * `getenv()` inherits COUNSELLING_KEY, SURVEY_KEY, FUMIS_API_KEY and database credentials.
 *
 * Values set here are obvious test fixtures, never real credentials.
 */
final class SafeProcessEnvTest extends CIUnitTestCase
{
    /** @var list<string> */
    private array $injected = [];

    protected function tearDown(): void
    {
        foreach ($this->injected as $name) {
            putenv($name);
        }
        $this->injected = [];

        parent::tearDown();
    }

    private function inject(string $name, string $value): void
    {
        putenv($name . '=' . $value);
        $this->injected[] = $name;
    }

    public function testSecretBearingVariablesAreExcluded(): void
    {
        $this->inject('COUNSELLING_KEY', 'fixture-value-not-a-real-secret');
        $this->inject('SURVEY_KEY', 'fixture-value-not-a-real-secret');
        $this->inject('FUMIS_API_KEY', 'fixture-value-not-a-real-secret');
        $this->inject('DATABASE_PASSWORD', 'fixture-value-not-a-real-secret');
        $this->inject('SOME_API_TOKEN', 'fixture-value-not-a-real-secret');
        $this->inject('SMTP_CREDENTIAL', 'fixture-value-not-a-real-secret');

        $env = SafeProcessEnv::minimal();

        foreach ([
            'COUNSELLING_KEY',
            'SURVEY_KEY',
            'FUMIS_API_KEY',
            'DATABASE_PASSWORD',
            'SOME_API_TOKEN',
            'SMTP_CREDENTIAL',
        ] as $name) {
            self::assertArrayNotHasKey($name, $env, $name . ' must not reach a child process.');
        }
    }

    public function testNoReturnedValueContainsAnInjectedSecretValue(): void
    {
        $secretValue = 'fixture-value-not-a-real-secret';
        $this->inject('COUNSELLING_KEY', $secretValue);
        $this->inject('SURVEY_KEY', $secretValue);

        $env = SafeProcessEnv::minimal();

        foreach ($env as $name => $value) {
            self::assertNotSame(
                $secretValue,
                $value,
                'No child-process variable may carry an injected secret value (' . $name . ').'
            );
        }
    }

    public function testSafeOperatingSystemVariablesAreRetained(): void
    {
        $this->inject('PATH', '/usr/local/bin:/usr/bin');

        $env = SafeProcessEnv::minimal();

        self::assertArrayHasKey('PATH', $env);
        self::assertSame('/usr/local/bin:/usr/bin', $env['PATH']);
    }

    public function testNonSecretOverridesAreApplied(): void
    {
        $env = SafeProcessEnv::minimal(['TMPDIR' => '/tmp/workspace', 'TEMP' => '/tmp/workspace']);

        self::assertSame('/tmp/workspace', $env['TMPDIR']);
        self::assertSame('/tmp/workspace', $env['TEMP']);
    }

    public function testSecretLookingOverridesAreDropped(): void
    {
        $env = SafeProcessEnv::minimal(['MY_SECRET_KEY' => 'fixture-value-not-a-real-secret']);

        self::assertArrayNotHasKey('MY_SECRET_KEY', $env);
    }

    public function testSecretNameDetection(): void
    {
        foreach (['COUNSELLING_KEY', 'api_token', 'DbPassword', 'SMTP_SECRET', 'SESSION_ID'] as $name) {
            self::assertTrue(SafeProcessEnv::isSecretName($name), $name . ' should be treated as secret.');
        }

        foreach (['PATH', 'TEMP', 'HOME', 'SYSTEMROOT', 'LANG', 'TMPDIR'] as $name) {
            self::assertFalse(SafeProcessEnv::isSecretName($name), $name . ' must not be treated as secret.');
        }
    }

    public function testRealChildProcessInheritsZeroApplicationSecrets(): void
    {
        $this->inject('COUNSELLING_KEY', 'fixture-secret-counselling-001');
        $this->inject('SURVEY_KEY', 'fixture-secret-survey-002');
        $this->inject('DATABASE_PASSWORD', 'fixture-secret-db-003');

        $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = @proc_open(
            [PHP_BINARY, '-r', 'echo json_encode(getenv());'],
            $spec,
            $pipes,
            null,
            SafeProcessEnv::minimal(),
            ['bypass_shell' => true]
        );
        self::assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($proc));

        $childEnv = json_decode($stdout, true);
        self::assertIsArray($childEnv);
        self::assertArrayNotHasKey('COUNSELLING_KEY', $childEnv);
        self::assertArrayNotHasKey('SURVEY_KEY', $childEnv);
        self::assertArrayNotHasKey('DATABASE_PASSWORD', $childEnv);
    }

    public function testSubprocessCallSitesUseSafeProcessEnvMinimal(): void
    {
        $extractorSrc = (string) file_get_contents(APPPATH . 'Services/Guidance/SurveySourceTextExtractor.php');
        self::assertGreaterThanOrEqual(
            2,
            substr_count($extractorSrc, 'SafeProcessEnv::minimal('),
            'SurveySourceTextExtractor must pass SafeProcessEnv::minimal() to both proc_open() calls.'
        );

        $bmgSrc = (string) file_get_contents(APPPATH . 'Services/Facilities/BmgBuildService.php');
        self::assertStringNotContainsString(
            '$env = getenv();',
            $bmgSrc,
            'BmgBuildService must never pass full parent getenv() to arduino-cli.'
        );
        self::assertGreaterThanOrEqual(
            2,
            substr_count($bmgSrc, 'SafeProcessEnv::minimal('),
            'BmgBuildService must pass SafeProcessEnv::minimal() to compiler and terminator proc_open() calls.'
        );
    }
}
