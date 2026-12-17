<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Filters\HeavyActionThrottleFilter;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\URI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\Mock\MockCache;
use CodeIgniter\Throttle\Throttler;
use CodeIgniter\Throttle\ThrottlerInterface;
use Config\App;
use Config\Services;
use RuntimeException;

final class HeavyActionThrottleFilterTest extends CIUnitTestCase
{
    private array $savedSession = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedSession = $_SESSION ?? [];
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->savedSession;
        Services::reset(true);
        parent::tearDown();
    }

    public function testPerUserBucketsIsolateUsersSharingCampusNatIp(): void
    {
        $throttler = new Throttler(new MockCache());
        $filter = new HeavyActionThrottleFilter($throttler, 2, 60);

        $savedRemote = $_SERVER['REMOTE_ADDR'] ?? null;
        $_SERVER['REMOTE_ADDR'] = '203.0.113.50';
        try {
            // User 101 exhausts their 2-request budget
            session()->set('user', ['id' => 101]);
            $req1 = $this->jsonRequest('http://example.com/reports/export/operational');
            $this->assertNull($filter->before($req1, ['export', '2', '60']));
            $this->assertNull($filter->before($req1, ['export', '2', '60']));

            $blocked = $filter->before($req1, ['export', '2', '60']);
            $this->assertNotNull($blocked);
            $this->assertSame(429, $blocked->getStatusCode());
            $this->assertNotSame('', $blocked->getHeaderLine('Retry-After'));

            // User 202 behind the exact same campus NAT IP is unaffected
            session()->set('user', ['id' => 202]);
            $req2 = $this->jsonRequest('http://example.com/reports/export/operational');
            $this->assertNull($filter->before($req2, ['export', '2', '60']));
        } finally {
            if ($savedRemote === null) {
                unset($_SERVER['REMOTE_ADDR']);
            } else {
                $_SERVER['REMOTE_ADDR'] = $savedRemote;
            }
        }
    }

    public function testUnauthenticatedFallbackNormalizesIpv4MappedIpv6(): void
    {
        $keyV4 = HeavyActionThrottleFilter::bucketKey('pdf', null, '203.0.113.50');
        $keyV6 = HeavyActionThrottleFilter::bucketKey('pdf', null, '::ffff:203.0.113.50');

        $this->assertSame($keyV4, $keyV6);
        $this->assertStringStartsWith('heavy_pdf_ip_', $keyV4);
        $this->assertStringNotContainsString('203.0.113.50', $keyV4);
    }

    public function testFailsClosedWith503WhenThrottlerThrows(): void
    {
        $broken = new class () implements ThrottlerInterface {
            public function check(string $key, int $capacity, int $seconds, int $cost = 1): bool
            {
                throw new RuntimeException('Redis unreachable', 503);
            }

            public function getTokenTime(): int
            {
                return 0;
            }
        };

        $filter = new HeavyActionThrottleFilter($broken, 5, 60);
        $response = $filter->before($this->jsonRequest('http://example.com/reports/export/operational'), ['export']);

        $this->assertNotNull($response);
        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame('60', $response->getHeaderLine('Retry-After'));
    }

    public function testRoutesWireHeavyThrottleOnExpensiveEndpoints(): void
    {
        $source = file_get_contents(APPPATH . 'Config/Routes.php');
        $this->assertIsString($source);
        $this->assertStringContainsString("ReportExportController::operational', ['filter' => 'heavy_throttle:", $source);
        $this->assertStringContainsString("ClinicController::summaryReportPdf', ['filter' => 'heavy_throttle:", $source);
        $this->assertStringContainsString("GuidanceClinicalController::pdf/\$1', ['filter' => 'heavy_throttle:", $source);
        $this->assertStringContainsString("BmgUsbController::build/\$1', ['filter' => 'heavy_throttle:", $source);
    }

    private function jsonRequest(string $url): IncomingRequest
    {
        $req = new IncomingRequest(new App(), new URI($url), null, new UserAgent());
        $req->setHeader('Accept', 'application/json');

        return $req;
    }
}
