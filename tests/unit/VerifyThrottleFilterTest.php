<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Filters\VerifyThrottleFilter;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Throttle\ThrottlerInterface;
use Config\App;
use Config\Filters;
use RuntimeException;

/**
 * Executing coverage for public document verification throttling (`GET guidance/verify/:code`,
 * Phase 0.4 / SEC-08).
 */
final class VerifyThrottleFilterTest extends CIUnitTestCase
{
    private function makeRequest(string $ip, bool $json = false): IncomingRequest
    {
        $appConfig = new App();
        $uri = new SiteURI($appConfig, 'guidance/verify/SYN-DOC-TEST');
        $request = new IncomingRequest($appConfig, $uri, null, new UserAgent());
        $request->setGlobal('server', ['REMOTE_ADDR' => $ip]);
        if ($json) {
            $request->setHeader('Accept', 'application/json');
        }

        return $request;
    }

    private function inMemoryThrottler(): ThrottlerInterface
    {
        return new class () implements ThrottlerInterface {
            /** @var array<string, int> */
            private array $counts = [];
            private int $tokenTime = 0;

            public function check(string $key, int $capacity, int $seconds, int $cost = 1): bool
            {
                $this->counts[$key] = ($this->counts[$key] ?? 0) + $cost;
                if ($this->counts[$key] > $capacity) {
                    $this->tokenTime = max(1, $seconds);

                    return false;
                }
                $this->tokenTime = 0;

                return true;
            }

            public function getTokenTime(): int
            {
                return $this->tokenTime;
            }

            public function remove(string $key): self
            {
                unset($this->counts[$key]);

                return $this;
            }
        };
    }

    public function testAllowsWithinBudgetThenReturns429WithRetryAfterForJsonAndHtml(): void
    {
        $throttler = $this->inMemoryThrottler();
        $filter = new VerifyThrottleFilter($throttler, capacity: 3, windowSeconds: 60);

        for ($i = 0; $i < 3; $i++) {
            self::assertNull($filter->before($this->makeRequest('203.0.113.10', true)));
        }

        // 4th request exceeds budget -> 429 JSON
        $jsonResp = $filter->before($this->makeRequest('203.0.113.10', true));
        self::assertNotNull($jsonResp);
        self::assertSame(429, $jsonResp->getStatusCode());
        self::assertSame('60', $jsonResp->getHeaderLine('Retry-After'));
        self::assertStringContainsString('no-store', $jsonResp->getHeaderLine('Cache-Control'));
        $payload = json_decode((string) $jsonResp->getBody(), true);
        self::assertSame('error', $payload['status'] ?? null);

        // HTML client also receives 429 with Retry-After
        $htmlResp = $filter->before($this->makeRequest('203.0.113.10', false));
        self::assertNotNull($htmlResp);
        self::assertSame(429, $htmlResp->getStatusCode());
        self::assertSame('60', $htmlResp->getHeaderLine('Retry-After'));
        self::assertStringContainsString('Too many verification requests', (string) $htmlResp->getBody());
    }

    public function testDistinctIpsAreIsolatedAndIpv4MappedIpv6SharesBucket(): void
    {
        self::assertSame(
            VerifyThrottleFilter::bucketKey('198.51.100.7'),
            VerifyThrottleFilter::bucketKey('::ffff:198.51.100.7'),
            'IPv4-mapped IPv6 addresses must share the same bucket as their IPv4 equivalent.'
        );
        self::assertStringNotContainsString(
            '198.51.100.7',
            VerifyThrottleFilter::bucketKey('198.51.100.7'),
            'Bucket keys must hash client IPs rather than storing them raw.'
        );

        $throttler = $this->inMemoryThrottler();
        $filter = new VerifyThrottleFilter($throttler, capacity: 1, windowSeconds: 60);

        self::assertNull($filter->before($this->makeRequest('198.51.100.7', true)));
        self::assertSame(429, $filter->before($this->makeRequest('::ffff:198.51.100.7', true))?->getStatusCode());

        // Different client IP still gets its own full budget
        self::assertNull($filter->before($this->makeRequest('198.51.100.8', true)));
    }

    public function testThrottlerFailureFailsClosedWith503(): void
    {
        $broken = new class () implements ThrottlerInterface {
            public function check(string $key, int $capacity, int $seconds, int $cost = 1): bool
            {
                throw new RuntimeException('Cache backend unreachable');
            }

            public function getTokenTime(): int
            {
                return 0;
            }

            public function remove(string $key): self
            {
                return $this;
            }
        };

        $filter = new VerifyThrottleFilter($broken, capacity: 30, windowSeconds: 60);
        $resp = $filter->before($this->makeRequest('203.0.113.20', true));

        self::assertNotNull($resp);
        self::assertSame(503, $resp->getStatusCode());
        self::assertSame('60', $resp->getHeaderLine('Retry-After'));
    }

    public function testFilterIsRegisteredAndWiredOntoPublicVerifyRoute(): void
    {
        $filters = new Filters();
        self::assertSame(VerifyThrottleFilter::class, $filters->aliases['verify_throttle'] ?? null);

        $routesSrc = (string) file_get_contents(APPPATH . 'Config/Routes.php');
        self::assertMatchesRegularExpression(
            "~guidance/verify/\\(:segment\\)[^\\n]*verify_throttle~",
            $routesSrc,
            'GET guidance/verify/(:segment) must apply the verify_throttle filter.'
        );
    }
}
