<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Filters\ApiAuthFilter;
use App\Services\Security\StrictThrottler;
use CodeIgniter\Cache\Handlers\DummyHandler;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\URI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\Mock\MockCache;
use CodeIgniter\Throttle\Throttler;
use Config\App;
use Config\Services;
use RuntimeException;

final class StrictThrottlerTest extends CIUnitTestCase
{
    protected function tearDown(): void
    {
        Services::reset(true);
        parent::tearDown();
    }

    public function testFailsClosedWhenDummyCacheIsActiveAndEnforced(): void
    {
        $dummy = new DummyHandler();
        $strict = new StrictThrottler(new Throttler($dummy), $dummy, true);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(503);
        $strict->check('test-bucket', 5, 60);
    }

    public function testDelegatesAndEnforcesLimitsWithRealCacheBackend(): void
    {
        $cache = new MockCache();
        $strict = new StrictThrottler(new Throttler($cache), $cache, true);

        $this->assertTrue($strict->check('strict-quota', 2, 60));
        $this->assertTrue($strict->check('strict-quota', 2, 60));
        $this->assertFalse($strict->check('strict-quota', 2, 60));
    }

    public function testApiAuthFilterReturns503WithRetryAfterWhenThrottlerFailsClosed(): void
    {
        $dummy = new DummyHandler();
        Services::injectMock('strictThrottler', new StrictThrottler(new Throttler($dummy), $dummy, true));

        $request = new IncomingRequest(new App(), new URI('http://example.com/api/v1/me'), null, new UserAgent());
        $request->setHeader('Authorization', 'Bearer ' . str_repeat('a', 64));

        $response = (new ApiAuthFilter())->before($request);

        $this->assertNotNull($response);
        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame('60', $response->getHeaderLine('Retry-After'));
    }

    public function testSpoofedForwardedHeaderIsIgnoredWhenProxyIpsIsEmpty(): void
    {
        $appConfig = new App();
        $this->assertSame([], $appConfig->proxyIPs);

        $savedRemote = $_SERVER['REMOTE_ADDR'] ?? null;
        $savedXff = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null;
        try {
            $_SERVER['REMOTE_ADDR'] = '203.0.113.10';
            $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.99';

            $request = new IncomingRequest($appConfig, new URI('http://example.com/auth/login'), null, new UserAgent());
            $request->setHeader('X-Forwarded-For', '198.51.100.99');

            $this->assertSame('203.0.113.10', $request->getIPAddress());
        } finally {
            if ($savedRemote === null) {
                unset($_SERVER['REMOTE_ADDR']);
            } else {
                $_SERVER['REMOTE_ADDR'] = $savedRemote;
            }
            if ($savedXff === null) {
                unset($_SERVER['HTTP_X_FORWARDED_FOR']);
            } else {
                $_SERVER['HTTP_X_FORWARDED_FOR'] = $savedXff;
            }
        }
    }
}
