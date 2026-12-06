<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controllers\BaseController;
use CodeIgniter\Test\CIUnitTestCase;

final class RefreshRegionDescriptorTest extends CIUnitTestCase
{
    private object $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->controller = new class extends BaseController {
            public function regions(string $owner, array $regions, ?string $url = null): array
            {
                return $this->refreshRegions($owner, $regions, $url);
            }

            public function navigation(string $url, string $history = 'push'): array
            {
                return $this->refreshNavigation($url, $history);
            }

            public function none(): array
            {
                return $this->refreshNone();
            }

            public function regionsOrNavigate(
                string $owner,
                array $regions,
                string $fallbackUrl,
                ?string $regionUrl = null,
                string $history = 'replace'
            ): ?array {
                return $this->refreshRegionsOrNavigate($owner, $regions, $fallbackUrl, $regionUrl, $history);
            }
        };
    }

    public function testBuildsCanonicalRegionNavigationAndNoneDescriptors(): void
    {
        self::assertSame([
            'mode' => 'regions',
            'owner' => 'appointments.staff.clinic',
            'regions' => ['appointments.pending', 'appointments.schedule'],
            'url' => '/clinic/appointments?date=2026-11-11',
        ], $this->controller->regions(
            'appointments.staff.clinic',
            ['appointments.pending', 'appointments.schedule', 'appointments.pending'],
            '/clinic/appointments?date=2026-11-11',
        ));
        self::assertSame([
            'mode' => 'regions',
            'owner' => 'announcements.staff.clinic',
            'regions' => ['announcements.list', 'announcements.read-history'],
        ], $this->controller->regions(
            'announcements.staff.clinic',
            ['announcements.list', 'announcements.read-history'],
        ));
        self::assertSame([
            'mode' => 'navigate',
            'url' => '/clinic/inventory/42',
            'history' => 'replace',
        ], $this->controller->navigation('/clinic/inventory/42', 'replace'));
        self::assertSame(['mode' => 'none'], $this->controller->none());
    }

    /** @dataProvider invalidRegionDescriptors */
    public function testRejectsInvalidOwnersAndRegions(string $owner, array $regions): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->controller->regions($owner, $regions, '/records');
    }

    public static function invalidRegionDescriptors(): array
    {
        return [
            'empty owner' => ['', ['records']],
            'selector owner' => ['#records', ['records']],
            'uppercase owner' => ['Records', ['records']],
            'empty regions' => ['records', []],
            'empty region' => ['records', ['']],
            'selector region' => ['records', ['[data-row]']],
            'non-string region' => ['records', [1]],
        ];
    }

    public function testRejectsInvalidNavigationHistory(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->controller->navigation('/records', 'reload');
    }

    public function testRegionsOrNavigateMatchesOriginHeaderAndFallsBackWhenUnmounted(): void
    {
        $request = \Config\Services::incomingrequest(null, false);
        $response = new \CodeIgniter\HTTP\Response(config('App'));
        $this->controller->initController($request, $response, new \Psr\Log\NullLogger());

        $config = new \Config\RefreshRegions();
        $config->enabled = false;
        $config->owners = ['appointments.portal'];
        \CodeIgniter\Config\Factories::injectMock('config', \Config\RefreshRegions::class, $config);

        try {
            self::assertNull($this->controller->regionsOrNavigate('appointments.portal', ['appointments.results'], '/portal'));

            $config->enabled = true;
            $request->removeHeader('X-Synapse-Refresh-Owner');
            self::assertSame(
                ['mode' => 'navigate', 'url' => '/portal', 'history' => 'replace'],
                $this->controller->regionsOrNavigate('appointments.portal', ['appointments.results'], '/portal')
            );

            $request->setHeader('X-Synapse-Refresh-Owner', 'other.owner');
            self::assertSame(
                ['mode' => 'navigate', 'url' => '/portal', 'history' => 'push'],
                $this->controller->regionsOrNavigate('appointments.portal', ['appointments.results'], '/portal', null, 'push')
            );

            $request->setHeader('X-Synapse-Refresh-Owner', 'appointments.portal');
            self::assertSame(
                ['mode' => 'regions', 'owner' => 'appointments.portal', 'regions' => ['appointments.results'], 'url' => '/portal/appointments'],
                $this->controller->regionsOrNavigate('appointments.portal', ['appointments.results'], '/portal', '/portal/appointments')
            );
        } finally {
            \CodeIgniter\Config\Factories::reset('config');
        }
    }
}
