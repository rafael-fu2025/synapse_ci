<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\CurrentBranch;
use App\Services\Guidance\GuidanceServiceEvaluationService;
use CodeIgniter\Test\CIUnitTestCase;
use RuntimeException;

/**
 * P1-5 regression test: providers must not issue evaluation tokens for their own sessions.
 */
final class GuidanceEvaluationNoSelfIssueTest extends CIUnitTestCase
{
    private array $savedKey = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedKey = [getenv('COUNSELLING_KEY'), $_ENV['COUNSELLING_KEY'] ?? null, $_SERVER['COUNSELLING_KEY'] ?? null];
        $key = str_repeat('ef', 32);
        putenv('COUNSELLING_KEY=' . $key);
        $_ENV['COUNSELLING_KEY'] = $_SERVER['COUNSELLING_KEY'] = $key;
        CurrentBranch::set(1);
    }

    protected function tearDown(): void
    {
        CurrentBranch::reset();
        [$env, $e, $s] = $this->savedKey;
        putenv($env === false ? 'COUNSELLING_KEY' : 'COUNSELLING_KEY=' . $env);
        if ($e === null) unset($_ENV['COUNSELLING_KEY']); else $_ENV['COUNSELLING_KEY'] = $e;
        if ($s === null) unset($_SERVER['COUNSELLING_KEY']); else $_SERVER['COUNSELLING_KEY'] = $s;
        parent::tearDown();
    }

    public function testServiceRejectsSelfIssuedEvaluationTokenWith403(): void
    {
        $service = new GuidanceServiceEvaluationService();
        try {
            $service->issueEvaluationToken(
                17,
                GuidanceServiceEvaluationService::TYPE_COUNSELING,
                9,
                ['session_id' => 2],
                1,
                ['id' => 9, 'branch_id' => 1, 'role' => 'counsellor']
            );
            self::fail('Expected self-issuance to throw 403.');
        } catch (RuntimeException $e) {
            self::assertSame(403, $e->getCode());
            self::assertSame('Providers cannot issue evaluation tokens for their own sessions.', $e->getMessage());
        }
    }

    public function testControllerRejectsSelfIssuedEvaluationTokensAndDropsSuperadminProvider(): void
    {
        $ctrl = (string) file_get_contents(APPPATH . 'Controllers/GuidanceEvaluationController.php');
        self::assertStringNotContainsString("'guidance_admin', 'superadmin'", $ctrl);
        self::assertStringContainsString('=== $providerUserId', $ctrl);
        self::assertStringContainsString('Providers cannot issue evaluation tokens for their own sessions.', $ctrl);
    }
}
