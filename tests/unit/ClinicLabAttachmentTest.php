<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\ClinicLabResultModel;
use App\Services\Clinic\ClinicAttachmentService;
use CodeIgniter\Test\CIUnitTestCase;
use InvalidArgumentException;
use ReflectionProperty;

final class ClinicLabAttachmentTest extends CIUnitTestCase
{
    private string $tempRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempRoot = WRITEPATH . 'uploads/test_clinic_labs_' . uniqid('', true);
    }

    protected function tearDown(): void
    {
        $this->deleteDirectory($this->tempRoot);
        parent::tearDown();
    }

    public function testStoresValidPdfAndResolvesStrictlyWithinRoot(): void
    {
        $service = new ClinicAttachmentService($this->tempRoot);
        $pdfBytes = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF";

        $meta = $service->storeBytes($pdfBytes, '../../xray_report (2026).pdf', 1, 42);

        $this->assertStringStartsWith('branch_1/person_42/', $meta['attachment_disk_path']);
        $this->assertSame('application/pdf', $meta['attachment_mime']);
        $this->assertSame('xray_report (2026).pdf', $meta['attachment_original_name']);
        $this->assertSame(strlen($pdfBytes), $meta['attachment_size_bytes']);
        $this->assertSame(hash('sha256', $pdfBytes), $meta['attachment_sha256']);

        $resolved = $service->resolvePath($meta['attachment_disk_path']);
        $this->assertNotNull($resolved);
        $this->assertFileExists($resolved);

        // Path traversal attempts must return null.
        $this->assertNull($service->resolvePath('../secret.txt'));
        $this->assertNull($service->resolvePath('branch_1/../../etc/passwd'));
        $this->assertNull($service->resolvePath('/abs/path.pdf'));

        $service->deleteRelativePath($meta['attachment_disk_path']);
        $this->assertFileDoesNotExist($resolved);
    }

    public function testReencodesValidPngAndRejectsInvalidMime(): void
    {
        $service = new ClinicAttachmentService($this->tempRoot);

        $img = imagecreatetruecolor(8, 8);
        $white = imagecolorallocate($img, 255, 255, 255);
        imagefill($img, 0, 0, $white);
        ob_start();
        imagepng($img);
        $pngBytes = (string) ob_get_clean();
        imagedestroy($img);

        $meta = $service->storeBytes($pngBytes, 'cbc.png', 1, 9);
        $this->assertSame('image/png', $meta['attachment_mime']);
        $this->assertFileExists((string) $service->resolvePath($meta['attachment_disk_path']));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(422);
        $service->storeBytes('<?php echo 1; ?>', 'shell.php', 1, 9);
    }

    public function testRejectsOversizePayload(): void
    {
        $service = new ClinicAttachmentService($this->tempRoot);
        $tooBig = "%PDF-1.4\n" . str_repeat('A', ClinicAttachmentService::MAX_BYTES);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(422);
        $service->storeBytes($tooBig, 'huge.pdf', 1, 9);
    }

    public function testClinicLabResultModelPermitsAttachmentMetadataColumns(): void
    {
        $prop = new ReflectionProperty(ClinicLabResultModel::class, 'allowedFields');
        $allowed = $prop->getDefaultValue();

        foreach ([
            'attachment_disk_path',
            'attachment_original_name',
            'attachment_mime',
            'attachment_size_bytes',
            'attachment_sha256',
        ] as $column) {
            $this->assertContains($column, $allowed);
        }
    }

    private function deleteDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }
}
