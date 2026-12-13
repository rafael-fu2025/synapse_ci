<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Branding\ProfileCardLogoService;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\Files\UploadedFile;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use RuntimeException;

final class ProfileCardLogoServiceTest extends CIUnitTestCase
{
    private BaseConnection $sqlite;
    private string $tempDir;
    private ProfileCardLogoService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertTrue(extension_loaded('gd') && function_exists('imagepng'), 'GD with PNG is required.');

        $this->tempDir = sys_get_temp_dir() . '/synapse-card-logo-' . bin2hex(random_bytes(8));
        mkdir($this->tempDir, 0700, true);

        $this->sqlite = Database::connect([
            'DBDriver' => 'SQLite3',
            'database' => ':memory:',
            'DBPrefix' => '',
            'DBDebug'  => true,
        ], false);

        $this->sqlite->query('CREATE TABLE portal_card_branding (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            branch_id INTEGER NOT NULL UNIQUE,
            asset_file TEXT NULL,
            mime_type TEXT NULL,
            width INTEGER NULL,
            height INTEGER NULL,
            content_hash TEXT NULL,
            school_year_label TEXT NULL,
            updated_by_user_id INTEGER NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )');

        $this->service = new ProfileCardLogoService($this->sqlite, $this->tempDir . '/store', FCPATH);
    }

    protected function tearDown(): void
    {
        $this->sqlite->close();
        if (is_dir($this->tempDir)) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->tempDir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($iterator as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($this->tempDir);
        }
        parent::tearDown();
    }

    private function mockUpload(string $path, string $clientName, bool $valid = true): UploadedFile
    {
        $file = $this->createMock(UploadedFile::class);
        $file->method('isValid')->willReturn($valid);
        $file->method('hasMoved')->willReturn(false);
        $file->method('getTempName')->willReturn($path);
        $file->method('getClientName')->willReturn($clientName);
        return $file;
    }

    /** @return array<string, mixed> */
    private function actor(string $role = 'superadmin', int $tenantId = 1, int $id = 1): array
    {
        return ['id' => $id, 'branch_id' => $tenantId, 'role' => $role];
    }

    public function testDefaultsAreReturnedWhenUnconfiguredOrTableMissing(): void
    {
        $meta = $this->service->currentMetadata(1);
        $this->assertTrue($meta['is_default']);
        $this->assertSame('image/svg+xml', $meta['mime_type']);
        $this->assertSame('default', $meta['version']);
        $this->assertSame(638, $meta['width']);
        $this->assertSame(529, $meta['height']);
        $this->assertStringContainsString('assets/img/brand/levin7-white-fade.svg', $meta['web_url']);

        $bytes = $this->service->readBytes(1);
        $this->assertTrue($bytes['is_default']);
        $this->assertSame('image/svg+xml', $bytes['mime_type']);
        $this->assertStringContainsString('<svg', $bytes['bytes']);

        // Graceful fallback when migration hasn't run yet.
        $emptyDb = Database::connect([
            'DBDriver' => 'SQLite3',
            'database' => ':memory:',
            'DBPrefix' => '',
            'DBDebug'  => true,
        ], false);
        try {
            $fallbackService = new ProfileCardLogoService($emptyDb, $this->tempDir . '/store', FCPATH);
            $this->assertTrue($fallbackService->currentMetadata(1)['is_default']);
            $this->assertTrue($fallbackService->mobilePayload(1)['is_default']);
        } finally {
            $emptyDb->close();
        }
    }

    public function testOnlySuperadminCanUploadUpdateLabelOrReset(): void
    {
        $svgPath = $this->tempDir . '/logo.svg';
        file_put_contents($svgPath, '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100"><circle cx="50" cy="50" r="40" fill="white"/></svg>');

        foreach (['clinic_admin', 'guidance_admin', 'student', 'employee'] as $role) {
            try {
                $this->service->upload($this->mockUpload($svgPath, 'logo.svg'), 'AY 2026-2027', $this->actor($role));
                $this->fail("Expected 403 for role {$role} on upload");
            } catch (RuntimeException $e) {
                $this->assertSame(403, $e->getCode());
            }

            try {
                $this->service->updateLabel('AY 2026-2027', $this->actor($role));
                $this->fail("Expected 403 for role {$role} on updateLabel");
            } catch (RuntimeException $e) {
                $this->assertSame(403, $e->getCode());
            }

            try {
                $this->service->resetToDefault($this->actor($role));
                $this->fail("Expected 403 for role {$role} on resetToDefault");
            } catch (RuntimeException $e) {
                $this->assertSame(403, $e->getCode());
            }
        }
    }

    public function testSvgSanitizerPreservesLevin7LogoAndStripsDangerousContent(): void
    {
        // Real committed asset passes sanitization with paths & gradients intact, filters stripped.
        $realSvg = (string) file_get_contents(FCPATH . 'assets/img/brand/levin7-white-fade.svg');
        $cleanReal = $this->service->sanitizeSvg($realSvg);
        $this->assertSame(638, $cleanReal['width']);
        $this->assertSame(529, $cleanReal['height']);
        $this->assertStringContainsString('<linearGradient', $cleanReal['svg']);
        $this->assertStringContainsString('url(#paint0_linear_1_13)', $cleanReal['svg']);
        $this->assertStringNotContainsString('<filter', $cleanReal['svg']);
        $this->assertStringNotContainsString('filter="url(#filter0_d_1_13)"', $cleanReal['svg']);

        // Malicious SVG gets stripped cleanly.
        $malicious = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 100" onload="alert(1)">'
            . '<script>alert("xss")</script>'
            . '<foreignObject><body xmlns="http://www.w3.org/1999/xhtml"><img src="x" onerror="alert(2)"/></body></foreignObject>'
            . '<path d="M0 0 L10 10" fill="url(https://evil.example/a#b)" onclick="alert(3)" style="background:url(javascript:alert(4))"/>'
            . '<rect x="0" y="0" width="50" height="50" fill="white"/>'
            . '</svg>';
        $sanitized = $this->service->sanitizeSvg($malicious);
        $this->assertSame(200, $sanitized['width']);
        $this->assertSame(100, $sanitized['height']);
        $this->assertStringNotContainsString('script', strtolower($sanitized['svg']));
        $this->assertStringNotContainsString('foreignobject', strtolower($sanitized['svg']));
        $this->assertStringNotContainsString('onload', strtolower($sanitized['svg']));
        $this->assertStringNotContainsString('onclick', strtolower($sanitized['svg']));
        $this->assertStringNotContainsString('javascript:', strtolower($sanitized['svg']));
        $this->assertStringNotContainsString('evil.example', strtolower($sanitized['svg']));
        $this->assertStringContainsString('<rect', $sanitized['svg']);

        // XXE DOCTYPE/ENTITY is rejected outright.
        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(422);
        $this->service->sanitizeSvg('<!DOCTYPE svg [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><svg xmlns="http://www.w3.org/2000/svg">&xxe;</svg>');
    }

    public function testRasterPngUploadResizesPreservesAlphaIsolatesTenantsAndResets(): void
    {
        $pngPath = $this->tempDir . '/yearly.png';
        $img = imagecreatetruecolor(2048, 1024);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        $transparent = imagecolorallocatealpha($img, 0, 0, 0, 127);
        imagefilledrectangle($img, 0, 0, 2048, 1024, $transparent);
        $white = imagecolorallocatealpha($img, 255, 255, 255, 0);
        imagefilledrectangle($img, 400, 200, 1600, 800, $white);
        imagepng($img, $pngPath);
        imagedestroy($img);

        $meta = $this->service->upload($this->mockUpload($pngPath, 'yearly.png'), 'AY 2026-2027', $this->actor('superadmin', 1));
        $this->assertFalse($meta['is_default']);
        $this->assertSame('image/png', $meta['mime_type']);
        $this->assertSame(1024, $meta['width']);
        $this->assertSame(512, $meta['height']);
        $this->assertSame('AY 2026-2027', $meta['school_year_label']);
        $this->assertStringContainsString('portal/profile-card-logo?v=', $meta['web_url']);

        // Read back bytes for tenant 1 and verify PNG magic header.
        $bytes = $this->service->readBytes(1);
        $this->assertFalse($bytes['is_default']);
        $this->assertSame('image/png', $bytes['mime_type']);
        $this->assertStringStartsWith("\x89PNG\r\n\x1a\n", $bytes['bytes']);

        // Tenant 2 stays strictly isolated on default.
        $tenant2Meta = $this->service->currentMetadata(2);
        $this->assertTrue($tenant2Meta['is_default']);
        $this->assertTrue($this->service->readBytes(2)['is_default']);

        // Update label without replacing the image.
        $updatedLabel = $this->service->updateLabel('AY 2027-2028 · Levin 8', $this->actor('superadmin', 1));
        $this->assertFalse($updatedLabel['is_default']);
        $this->assertSame('AY 2027-2028 · Levin 8', $updatedLabel['school_year_label']);
        $this->assertSame($meta['version'], $updatedLabel['version']);

        // Reset removes stored file and restores default.
        $storedFiles = glob($this->tempDir . '/store/1/profile_card_*.png') ?: [];
        $this->assertCount(1, $storedFiles);

        $resetMeta = $this->service->resetToDefault($this->actor('superadmin', 1));
        $this->assertTrue($resetMeta['is_default']);
        $this->assertNull($resetMeta['school_year_label']);
        $this->assertSame([], glob($this->tempDir . '/store/1/profile_card_*.png') ?: []);
        $this->assertTrue($this->service->readBytes(1)['is_default']);
    }

    public function testInvalidFileTypeIsRejected(): void
    {
        $txtPath = $this->tempDir . '/not-an-image.txt';
        file_put_contents($txtPath, 'hello world not an image');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(422);
        $this->service->upload($this->mockUpload($txtPath, 'not-an-image.txt'), null, $this->actor());
    }
}
