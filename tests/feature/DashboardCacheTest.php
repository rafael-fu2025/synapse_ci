<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CurrentBranch;
use App\Services\DashboardCache;
use App\Services\Scheduling\SchedulingClock;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Contract for the page dashboards' cache key.
 *
 * The key is the only thing standing between two tenants, two counsellors and
 * two calendar days, so its composition is asserted directly rather than only
 * through a rendered page.
 */
final class DashboardCacheTest extends CIUnitTestCase
{
    protected function tearDown(): void
    {
        CurrentBranch::reset();
        DashboardCache::enable(null);
        parent::tearDown();
    }

    public function testTheKeyIsNamespacedByTenantAndManilaBusinessDate(): void
    {
        CurrentBranch::set(7);
        $key = DashboardCache::key('clinic.dashboard');

        $this->assertStringStartsWith('dashboard.7.', $key);
        $this->assertStringContainsString('.' . SchedulingClock::today() . '.', $key);
        $this->assertStringEndsWith('.clinic.dashboard', $key);
    }

    public function testTwoCounsellorsNeverShareAKey(): void
    {
        CurrentBranch::set(1);

        $this->assertNotSame(
            DashboardCache::key('guidance.dashboard.14'),
            DashboardCache::key('guidance.dashboard.15')
        );
    }

    public function testTheSameScopeInTwoTenantsNeverSharesAKey(): void
    {
        CurrentBranch::set(1);
        $first = DashboardCache::key('clinic.dashboard');

        CurrentBranch::set(2);
        $this->assertNotSame($first, DashboardCache::key('clinic.dashboard'));
    }

    public function testRememberServesASecondCallFromTheCacheAndForgetDropsIt(): void
    {
        CurrentBranch::set(1);
        DashboardCache::enable(true);
        $scope = 'contract.' . bin2hex(random_bytes(8));
        $calls = 0;
        $producer = static function () use (&$calls): array {
            return ['call' => ++$calls];
        };

        $this->assertSame(['call' => 1], DashboardCache::remember($scope, 60, $producer));
        $this->assertSame(['call' => 1], DashboardCache::remember($scope, 60, $producer));
        $this->assertSame(1, $calls);

        DashboardCache::forget($scope);
        $this->assertSame(['call' => 2], DashboardCache::remember($scope, 60, $producer));
    }

    public function testTheFourPageDashboardsCacheButTheLiveQueueCountsDoNot(): void
    {
        foreach (['ClinicController', 'GuidanceController', 'DashboardController', 'FacilitiesController'] as $controller) {
            $source = file_get_contents(APPPATH . 'Controllers/' . $controller . '.php');
            $this->assertNotFalse($source, $controller);
            $this->assertStringContainsString('DashboardCache::remember(', $source, $controller);
        }

        // The live-polled queue counter must always reflect the queue in real time.
        $live = file_get_contents(APPPATH . 'Controllers/QueueDashboardController.php');
        $this->assertNotFalse($live);
        $this->assertStringNotContainsString('DashboardCache', $live);
    }

    public function testForgetGroupInvalidatesAllVariantsInThatGroupWithoutAffectingOtherGroups(): void
    {
        CurrentBranch::set(1);
        DashboardCache::enable(true);

        $tag = bin2hex(random_bytes(4));
        $clinic7d = 'clinic.dashboard.' . $tag . '.7d';
        $clinic30d = 'clinic.dashboard.' . $tag . '.30d';
        $admin = 'admin.dashboard.' . $tag . '.1';
        $guidance = 'guidance.dashboard.' . $tag . '.14';

        $counts = ['c7' => 0, 'c30' => 0, 'adm' => 0, 'g' => 0];
        $this->assertSame(1, DashboardCache::remember($clinic7d, 60, static function () use (&$counts): int { return ++$counts['c7']; }));
        $this->assertSame(1, DashboardCache::remember($clinic30d, 60, static function () use (&$counts): int { return ++$counts['c30']; }));
        $this->assertSame(1, DashboardCache::remember($admin, 60, static function () use (&$counts): int { return ++$counts['adm']; }));
        $this->assertSame(1, DashboardCache::remember($guidance, 60, static function () use (&$counts): int { return ++$counts['g']; }));

        // forgetClinic() must invalidate every clinic.* AND admin.* variant, while leaving guidance.* warm.
        DashboardCache::forgetClinic();

        $this->assertSame(2, DashboardCache::remember($clinic7d, 60, static function () use (&$counts): int { return ++$counts['c7']; }));
        $this->assertSame(2, DashboardCache::remember($clinic30d, 60, static function () use (&$counts): int { return ++$counts['c30']; }));
        $this->assertSame(2, DashboardCache::remember($admin, 60, static function () use (&$counts): int { return ++$counts['adm']; }));
        $this->assertSame(1, DashboardCache::remember($guidance, 60, static function () use (&$counts): int { return ++$counts['g']; }));
    }

    public function testStampedeLockDoubleChecksCacheBeforeInvokingProducer(): void
    {
        CurrentBranch::set(1);
        DashboardCache::enable(true);

        $cacheConfig = config(\Config\Cache::class);
        $fileCache = new \CodeIgniter\Cache\Handlers\FileHandler($cacheConfig);
        $fileCache->initialize();
        \Config\Services::injectMock('cache', $fileCache);

        $scope = 'stampede.' . bin2hex(random_bytes(6));
        $key = DashboardCache::key($scope);
        $lockFile = DashboardCache::lockPath($key);
        @mkdir(dirname($lockFile), 0750, true);
        $storeFile = rtrim((string) $cacheConfig->file['storePath'], '/\\')
            . DIRECTORY_SEPARATOR
            . \CodeIgniter\Cache\Handlers\FileHandler::validateKey($key, $cacheConfig->prefix);

        // Child process acquires the exact per-key stampede lock, pauses, writes the cached
        // value to FileHandler's store, and releases; this process calls remember() while the
        // lock is held and must receive the leader's value without invoking its own producer.
        $childCode = sprintf(
            '<?php
            $lock = fopen(%s, "c");
            flock($lock, LOCK_EX);
            echo "LOCKED\n";
            flush();
            usleep(180000);
            file_put_contents(%s, serialize(["time" => time(), "ttl" => 60, "data" => ["value" => "from-leader"]]));
            flock($lock, LOCK_UN);
            fclose($lock);
            ',
            var_export($lockFile, true),
            var_export($storeFile, true)
        );

        try {
            $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $proc = proc_open([PHP_BINARY], $spec, $pipes, ROOTPATH, null, ['bypass_shell' => true]);
            $this->assertIsResource($proc);
            fwrite($pipes[0], $childCode);
            fclose($pipes[0]);
            $ready = trim((string) fgets($pipes[1]));
            $this->assertSame('LOCKED', $ready);

            $producerCalls = 0;
            $result = DashboardCache::remember($scope, 60, static function () use (&$producerCalls): string {
                ++$producerCalls;

                return 'from-waiter';
            });

            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);

            $this->assertSame('from-leader', $result, 'Waiter must read the cache entry populated by the lock holder instead of stampeding.');
            $this->assertSame(0, $producerCalls, 'Producer must not run when the lock holder already populated the cache.');
        } finally {
            DashboardCache::forget($scope);
            @unlink($storeFile);
            @unlink($lockFile);
            \Config\Services::resetSingle('cache');
        }
    }

    public function testPageCacheOnlyCachesHttp200AndLongEndpointsReleaseSessionLock(): void
    {
        $cacheConfig = new \Config\Cache();
        $this->assertSame([200], $cacheConfig->cacheStatusCodes, 'PageCache must never cache 4xx/5xx error responses.');

        foreach ([
            'Services/Reporting/LatexReportCompiler.php',
            'Services/Guidance/GuidanceDocumentService.php',
            'Controllers/MisSyncController.php',
            'Services/Facilities/BmgBuildService.php',
            'Controllers/SurveyController.php',
        ] as $relative) {
            $src = (string) file_get_contents(APPPATH . $relative);
            $this->assertStringContainsString('session_write_close', $src, $relative . ' must release the session lock before slow I/O.');
        }
    }
}
