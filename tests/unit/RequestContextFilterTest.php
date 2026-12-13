<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Filters\RequestContextFilter;
use App\Services\CurrentBranch;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;

final class RequestContextFilterTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    private string|false $tenantEnvironment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenantEnvironment = getenv('SYNAPSE_TENANT_ID');
        CurrentBranch::reset();
    }

    protected function tearDown(): void
    {
        CurrentBranch::reset();
        if ($this->tenantEnvironment === false) {
            putenv('SYNAPSE_TENANT_ID');
        } else {
            putenv('SYNAPSE_TENANT_ID=' . $this->tenantEnvironment);
        }

        // withRoutes() replaces the shared routes service; reset it so later classes in the same
        // process do not dispatch against this class's synthetic routes.
        foreach (['routes', 'router', 'filters', 'request', 'uri', 'response', 'redirectresponse', 'renderer', 'security', 'session'] as $name) {
            \Config\Services::resetSingle($name);
        }
        $_SESSION = [];

        parent::tearDown();
    }

    public function testFilterIsRequiredAtBothRequestBoundaries(): void
    {
        $config = new \Config\Filters();

        $this->assertSame(RequestContextFilter::class, $config->aliases['request_context']);
        $this->assertSame('request_context', $config->required['before'][0]);
        $this->assertSame('request_context', $config->required['after'][array_key_last($config->required['after'])]);
    }

    public function testPublicRequestClearsStaleTenantBeforeDispatchAndAfterResponse(): void
    {
        putenv('SYNAPSE_TENANT_ID=7');
        CurrentBranch::set(99);

        // Uses the real public path so the probe exercises the production RouteAccessPolicy allowlist
        // instead of an unlisted synthetic path, which DenyByDefaultAuthFilter correctly rejects.
        $response = $this->withRoutes([
            ['GET', 'auth/login', static fn () => service('response')->setBody((string) CurrentBranch::id())],
        ])->get('auth/login');

        $response->assertStatus(200);
        $this->assertStringContainsString('7', $response->getBody());

        putenv('SYNAPSE_TENANT_ID=8');
        $this->assertSame(8, CurrentBranch::id(), 'The request tenant must not remain cached after the response.');
    }

    public function testRejectedRouteStillClearsTenantAfterResponse(): void
    {
        putenv('SYNAPSE_TENANT_ID=11');
        CurrentBranch::set(99);
        $rejected = $this->withRoutes([
            ['GET', 'context/rejected', static fn () => service('response')->setBody('unreachable'), ['filter' => 'api_auth']],
        ])->get('context/rejected');
        $rejected->assertStatus(401);

        putenv('SYNAPSE_TENANT_ID=12');
        $this->assertSame(12, CurrentBranch::id(), 'An authentication rejection must not retain request state.');
    }
}
