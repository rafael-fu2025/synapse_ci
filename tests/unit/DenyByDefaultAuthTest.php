<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Config\RouteAccessPolicy;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Services;

/**
 * Executing coverage for the Phase 1.1 fail-closed route authorization gate.
 *
 * A route is reachable only when it attaches an authenticating filter (auth / api_auth /
 * portal_access) or is explicitly listed in RouteAccessPolicy::PUBLIC_ROUTES.
 */
final class DenyByDefaultAuthTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    protected function tearDown(): void
    {
        // This class mutates shared services (routes, router, filters, request, response, session).
        // Without a full reset every later test class in the same process inherits that state, which
        // the deny-by-default gate then correctly refuses — observed as full-suite failures in
        // GuidanceReadAuthorizationTest, LoginPipelineTest, MisSyncAuditTest and MobileLoginCarouselTest.
        \App\Services\AuthenticatedUser::clear();

        foreach ([
            'routes',
            'router',
            'filters',
            'request',
            'uri',
            'response',
            'redirectresponse',
            'renderer',
            'security',
            'session',
        ] as $name) {
            Services::resetSingle($name);
        }

        $_SESSION = [];
        unset($_SERVER['HTTP_HOST']);
        service('superglobals')->setCookieArray([]);

        parent::tearDown();
    }

    private function hasAuthenticatingFilter(array $filters): bool
    {
        foreach ($filters as $filter) {
            if (!is_string($filter)) {
                continue;
            }
            $name = trim(explode(':', $filter, 2)[0]);
            if (in_array($name, RouteAccessPolicy::AUTHENTICATING_ALIASES, true)
                || in_array($name, RouteAccessPolicy::AUTHENTICATING_FILTERS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Fresh production route collection.
     *
     * FeatureTestTrait::withRoutes() replaces the shared routes service, so any earlier test in this
     * class would otherwise leak synthetic routes into the whole-table audits below.
     */
    private function productionRoutes(): \CodeIgniter\Router\RouteCollection
    {
        Services::resetSingle('routes');
        $routes = service('routes');
        $routes->loadRoutes();

        return $routes;
    }

    public function testRouteWithoutAuthenticatingFilterAndNotPublicIsDenied(): void
    {
        $this->withRoutes([
            ['GET', 'unprotected/probe', static fn () => 'handler reached'],
        ]);

        $response = $this->withHeaders(['Accept' => 'application/json'])->get('unprotected/probe');

        $response->assertStatus(403);
        $this->assertStringContainsString('route_not_authorized', (string) $response->getJSON());
        $response->assertDontSee('handler reached');
    }

    public function testDenialEmitsTheRfc9457EnvelopeWithLegacyKeys(): void
    {
        $this->withRoutes([
            ['GET', 'unprotected/probe', static fn () => 'handler reached'],
        ]);

        $response = $this->withHeaders(['Accept' => 'application/json'])->get('unprotected/probe');
        $response->assertStatus(403);

        $body = json_decode((string) $response->getJSON(), true);
        self::assertIsArray($body);

        // RFC 9457 canonical fields
        self::assertSame(
            \App\Services\Http\ProblemDetailsResponder::TYPE_BASE . 'route_not_authorized',
            $body['type']
        );
        self::assertSame(403, $body['status']);
        self::assertArrayHasKey('title', $body);
        self::assertArrayHasKey('detail', $body);
        self::assertStringStartsWith('urn:synapse:request:', $body['instance']);

        // Legacy keys preserved for existing web/mobile clients
        self::assertSame('route_not_authorized', $body['error']['code']);
        self::assertFalse($body['success']);
    }

    public function testRouteWithAuthFilterIsNotBlockedByTheGate(): void
    {
        $this->withRoutes([
            ['GET', 'gated/probe', static fn () => 'handler reached', ['filter' => 'auth']],
        ]);

        $response = $this->withHeaders(['Accept' => 'application/json'])->get('gated/probe');

        $this->assertStringNotContainsString(
            'route_not_authorized',
            (string) $response->getJSON(),
            'The gate must not deny routes that attach an authenticating filter.'
        );
    }

    public function testRouteWithApiAuthFilterIsNotBlockedByTheGate(): void
    {
        $this->withRoutes([
            ['POST', 'api/v1/gated/probe', static fn () => 'handler reached', ['filter' => 'api_auth']],
        ]);

        $response = $this->withHeaders(['Accept' => 'application/json'])->post('api/v1/gated/probe');

        $this->assertStringNotContainsString('route_not_authorized', (string) $response->getJSON());
    }

    public function testPublicRouteIsReachableWithoutAnAuthenticatingFilter(): void
    {
        $this->withRoutes([
            ['GET', 'privacy-policy', static fn () => 'privacy policy body'],
        ]);

        $response = $this->get('privacy-policy');

        $response->assertStatus(200);
        $response->assertSee('privacy policy body');
    }

    public function testPublicAllowlistIsMethodSensitive(): void
    {
        // auth/login GET is public; a PUT to the same path is not and must be denied by the gate.
        $this->assertTrue(RouteAccessPolicy::isPublic('GET', 'auth/login'));
        $this->assertFalse(RouteAccessPolicy::isPublic('PUT', 'auth/login'));
        $this->assertFalse(RouteAccessPolicy::isPublic('DELETE', 'auth/login'));

        $this->withRoutes([
            ['PUT', 'auth/login', static fn () => 'handler reached'],
        ]);

        $response = $this->withHeaders(['Accept' => 'application/json'])->put('auth/login');

        $response->assertStatus(403);
        $this->assertStringContainsString('route_not_authorized', (string) $response->getJSON());
    }

    public function testUnlistedPathIsNeverPublic(): void
    {
        $this->assertFalse(RouteAccessPolicy::isPublic('GET', 'admin/audit'));
        $this->assertFalse(RouteAccessPolicy::isPublic('POST', 'guidance/evaluations/issue'));
        $this->assertFalse(RouteAccessPolicy::isPublic('GET', 'clinic/patients/5'));
        $this->assertFalse(RouteAccessPolicy::isPublic('GET', 'api/v1/me'));
        $this->assertFalse(RouteAccessPolicy::isPublic('GET', 'auth/login/../admin/audit'));
    }

    /**
     * Whole-route-table audit: every production route must be either filtered or explicitly public.
     * This fails when a new route is added without an authenticating filter and without a policy entry.
     */
    public function testEveryProductionRouteIsFilteredOrExplicitlyPublic(): void
    {
        $routes = $this->productionRoutes();

        $unguarded = [];

        foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'CLI'] as $verb) {
            foreach (array_keys($routes->getRoutes($verb)) as $path) {
                if (!is_string($path) || $path === '' || $path === '/') {
                    continue;
                }

                $filters = $routes->getFiltersForRoute($path, $verb);
                if ($this->hasAuthenticatingFilter($filters)) {
                    continue;
                }

                if (RouteAccessPolicy::isPublic($verb, $path)) {
                    continue;
                }

                $unguarded[] = $verb . ' ' . $path;
            }
        }

        $this->assertSame(
            [],
            $unguarded,
            "Routes without an authenticating filter and not in RouteAccessPolicy::PUBLIC_ROUTES:\n"
            . implode("\n", $unguarded)
        );
    }

    public function testEveryPublicPolicyEntryMatchesAtLeastOneProductionRoute(): void
    {
        $routes = $this->productionRoutes();

        $allPaths = [];
        foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $verb) {
            foreach (array_keys($routes->getRoutes($verb)) as $path) {
                if (is_string($path) && $path !== '') {
                    $allPaths[] = strtoupper($verb) . ' ' . trim($path, '/');
                }
            }
        }

        $orphans = [];
        foreach (RouteAccessPolicy::PUBLIC_ROUTES as $entry) {
            $needle = $entry['method'] . ' ' . $entry['path'];
            $matched = false;
            foreach ($allPaths as $candidate) {
                [$candidateMethod, $candidatePath] = explode(' ', $candidate, 2);
                if ($candidateMethod !== $entry['method']) {
                    continue;
                }
                if (preg_match('~\A' . $entry['path'] . '\z~D', $candidatePath) === 1) {
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                $orphans[] = $needle;
            }
        }

        $this->assertSame(
            [],
            $orphans,
            "RouteAccessPolicy::PUBLIC_ROUTES entries that match no production route:\n" . implode("\n", $orphans)
        );
    }

    public function testStandaloneFiltersRunResolvesRouteFiltersWhenSharedRouterIsUnhandled(): void
    {
        Services::resetSingle('routes');
        Services::resetSingle('router');
        $routes = Services::routes();
        $routes->loadRoutes();

        $app = clone config('App');
        $app->baseURL = 'http://example.com/';
        $app->indexPage = '';

        // Protected production route: standalone Filters::run() must NOT falsely reject with 403
        // route_not_authorized when the shared router singleton has not handled a request yet.
        $protectedUri = new \CodeIgniter\HTTP\SiteURI($app, 'clinic/insights');
        $protectedReq = new \CodeIgniter\HTTP\IncomingRequest($app, $protectedUri, null, new \CodeIgniter\HTTP\UserAgent());
        $protectedReq->setMethod('GET');
        $protectedReq->setHeader('Accept', 'application/json');
        Services::injectMock('request', $protectedReq);
        Services::injectMock('response', new \CodeIgniter\HTTP\Response($app));

        $gate = new \App\Filters\DenyByDefaultAuthFilter();
        self::assertNull(
            $gate->before($protectedReq),
            'Authenticated route must pass the fail-closed gate even when shared router is unhandled.'
        );

        // Unlisted, unfiltered route must still fail closed with 403 route_not_authorized.
        $unlistedUri = new \CodeIgniter\HTTP\SiteURI($app, 'definitely/unregistered/probe');
        $unlistedReq = new \CodeIgniter\HTTP\IncomingRequest($app, $unlistedUri, null, new \CodeIgniter\HTTP\UserAgent());
        $unlistedReq->setMethod('GET');
        $unlistedReq->setHeader('Accept', 'application/json');
        Services::injectMock('request', $unlistedReq);
        Services::injectMock('response', new \CodeIgniter\HTTP\Response($app));

        $denied = $gate->before($unlistedReq);
        self::assertInstanceOf(\CodeIgniter\HTTP\ResponseInterface::class, $denied);
        self::assertSame(403, $denied->getStatusCode());
        self::assertStringContainsString('route_not_authorized', (string) $denied->getBody());
    }
}
