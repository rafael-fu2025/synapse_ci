<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controllers\CarouselAssetController;
use App\Models\CarouselSlideModel;
use App\Services\Carousel\CarouselAssetStore;
use App\Services\Carousel\CarouselService;
use App\Services\CurrentBranch;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\URI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\Mock\MockCache;
use Config\App;
use Config\Database;
use Config\Services;
use ReflectionProperty;

final class CarouselDdosProtectionTest extends CIUnitTestCase
{
    private string $tempRoot = '';
    private string $originalStoreRoot = '';
    private string|false $originalAccel = false;

    protected function setUp(): void
    {
        parent::setUp();
        CurrentBranch::reset();
        $this->originalAccel = getenv('CAROUSEL_X_ACCEL_ENABLED');
        $carouselConfig = config('Carousel');
        $this->originalStoreRoot = $carouselConfig->storeRoot;
        $this->tempRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'synapse-carousel-ddos-' . bin2hex(random_bytes(6));
        mkdir($this->tempRoot . DIRECTORY_SEPARATOR . 'default', 0700, true);
        $carouselConfig->storeRoot = $this->tempRoot;
    }

    protected function tearDown(): void
    {
        config('Carousel')->storeRoot = $this->originalStoreRoot;
        if ($this->originalAccel === false) {
            putenv('CAROUSEL_X_ACCEL_ENABLED');
            unset($_ENV['CAROUSEL_X_ACCEL_ENABLED'], $_SERVER['CAROUSEL_X_ACCEL_ENABLED']);
        } else {
            putenv('CAROUSEL_X_ACCEL_ENABLED=' . $this->originalAccel);
            $_ENV['CAROUSEL_X_ACCEL_ENABLED'] = $this->originalAccel;
        }
        $this->removeDir($this->tempRoot);
        CurrentBranch::reset();
        Services::reset(true);
        parent::tearDown();
    }

    public function testLoginSlidesAreCachedAndInvalidated(): void
    {
        $sqlite = Database::connect([
            'DBDriver' => 'SQLite3', 'database' => ':memory:', 'DBPrefix' => '', 'DBDebug' => true,
        ], false);
        $instances = new ReflectionProperty(Database::class, 'instances');
        $savedConnections = $instances->getValue();
        $instances->setValue(null, ['tests' => $sqlite]);

        try {
            $sqlite->query('CREATE TABLE carousel_slides (
                id INTEGER PRIMARY KEY, branch_id INTEGER NOT NULL, title TEXT, subtitle TEXT,
                light_image TEXT, dark_image TEXT, fit_mode TEXT, sort_order INTEGER NOT NULL,
                is_active INTEGER NOT NULL, created_at TEXT, updated_at TEXT
            )');
            $sqlite->table('carousel_slides')->insert([
                'id' => 10,
                'branch_id' => 1,
                'title' => 'Cached Slide V1',
                'subtitle' => null,
                'light_image' => 'uploads/carousel/default/FoundationU-Light.jpg',
                'dark_image' => null,
                'fit_mode' => 'cover',
                'sort_order' => 1,
                'is_active' => 1,
            ]);

            $cache = new MockCache();
            $service = new CarouselService(new CarouselSlideModel($sqlite), null, new CarouselAssetStore($this->tempRoot), $cache, 60);

            $first = $service->getSlidesForLogin();
            $this->assertSame('Cached Slide V1', $first[0]['title']);

            // Mutate DB row directly: a cached read must still return V1 without hitting DB.
            $sqlite->table('carousel_slides')->where('id', 10)->update(['title' => 'Cached Slide V2']);
            $second = $service->getSlidesForLogin();
            $this->assertSame('Cached Slide V1', $second[0]['title'], 'Second call must be served from cache.');

            // Explicit invalidation must force a fresh DB read returning V2.
            CarouselService::invalidateLoginSlidesCache(CurrentBranch::id(), $cache);
            $third = $service->getSlidesForLogin();
            $this->assertSame('Cached Slide V2', $third[0]['title'], 'Invalidation must refresh from DB.');
        } finally {
            $instances->setValue(null, $savedConnections);
            $sqlite->close();
        }
    }

    public function testCarouselAssetControllerSupportsEtag304AndXAccelOffload(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aK1EAAAAASUVORK5CYII=');
        $this->assertIsString($png);
        file_put_contents($this->tempRoot . DIRECTORY_SEPARATOR . 'default' . DIRECTORY_SEPARATOR . 'hero.png', $png);

        // 1. Default streaming mode returns body + ETag
        putenv('CAROUSEL_X_ACCEL_ENABLED=false');
        $_ENV['CAROUSEL_X_ACCEL_ENABLED'] = 'false';

        $res1 = $this->dispatchCarousel('default', 'hero.png');
        $this->assertSame(200, $res1->getStatusCode());
        $this->assertSame($png, $res1->getBody());
        $etag = $res1->getHeaderLine('ETag');
        $this->assertNotSame('', $etag);
        $this->assertSame('', $res1->getHeaderLine('X-Accel-Redirect'));

        // 2. Conditional GET with matching If-None-Match returns 304 + empty body
        $res304 = $this->dispatchCarousel('default', 'hero.png', ['If-None-Match' => $etag]);
        $this->assertSame(304, $res304->getStatusCode());
        $this->assertSame('', (string) $res304->getBody());

        // 3. X-Accel-Redirect enabled emits Nginx internal header with empty body
        putenv('CAROUSEL_X_ACCEL_ENABLED=true');
        $_ENV['CAROUSEL_X_ACCEL_ENABLED'] = 'true';

        $resAccel = $this->dispatchCarousel('default', 'hero.png');
        $this->assertSame(200, $resAccel->getStatusCode());
        $this->assertSame('/_internal/carousel/default/hero.png', $resAccel->getHeaderLine('X-Accel-Redirect'));
        $this->assertSame('image/png', $resAccel->getHeaderLine('Content-Type'));
        $this->assertSame('', (string) $resAccel->getBody());
    }

    /**
     * @param array<string, string> $headers
     */
    private function dispatchCarousel(string $scope, string $file, array $headers = []): Response
    {
        $request = new IncomingRequest(new App(), new URI("http://example.com/uploads/carousel/{$scope}/{$file}"), null, new UserAgent());
        foreach ($headers as $k => $v) {
            $request->setHeader($k, $v);
        }
        $response = new Response(new App());
        $controller = new CarouselAssetController();
        $controller->initController($request, $response, Services::logger());

        /** @var Response $out */
        $out = $controller->show($scope, $file);

        return $out;
    }

    private function removeDir(string $dir): void
    {
        if ($dir === '' || !is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            is_dir($path) ? $this->removeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
