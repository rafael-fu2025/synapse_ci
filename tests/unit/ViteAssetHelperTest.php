<?php

declare(strict_types=1);

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;

/**
 * Executing coverage for the Vite manifest / filemtime cache-busting helper (Phase 4).
 */
final class ViteAssetHelperTest extends CIUnitTestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        helper('vite');
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'synapse_vite_' . bin2hex(random_bytes(4));
        mkdir($this->tempDir . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'js', 0750, true);
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->tempDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($this->tempDir);
        parent::tearDown();
    }

    public function testResolvesHashedEntryFromViteManifestWhenPresent(): void
    {
        $manifest = $this->tempDir . DIRECTORY_SEPARATOR . 'manifest.json';
        file_put_contents($manifest, json_encode([
            'assets/js/core/main.js' => ['file' => 'assets/main-9f8e7d6c.js', 'isEntry' => true],
        ], JSON_THROW_ON_ERROR));

        $resolved = vite_asset('assets/js/core/main.js', $manifest, $this->tempDir);

        self::assertStringEndsWith('assets/build/assets/main-9f8e7d6c.js', $resolved);
    }

    public function testFallsBackToFilemtimeQueryHashWhenManifestMissing(): void
    {
        $asset = $this->tempDir . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'js' . DIRECTORY_SEPARATOR . 'app.js';
        file_put_contents($asset, 'console.log(1);');
        touch($asset, 1735689600);

        $resolved = vite_asset('assets/js/app.js', $this->tempDir . DIRECTORY_SEPARATOR . 'nonexistent.json', $this->tempDir);

        self::assertStringEndsWith('assets/js/app.js?v=1735689600', $resolved);
    }

    public function testRootPackageJsonAndViteConfigExistWithManifestEnabled(): void
    {
        $pkg = json_decode((string) file_get_contents(ROOTPATH . 'package.json'), true);
        self::assertIsArray($pkg);
        self::assertArrayHasKey('build', $pkg['scripts'] ?? []);

        $viteConfig = (string) file_get_contents(ROOTPATH . 'vite.config.mjs');
        self::assertStringContainsString('manifest: true', $viteConfig);
    }
}
