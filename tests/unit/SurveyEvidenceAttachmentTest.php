<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Guidance\SurveyEvidenceAttachmentService;
use CodeIgniter\HTTP\Files\UploadedFile;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Services;
use DOMDocument;
use DOMXPath;
use RuntimeException;

final class SurveyEvidenceAttachmentTest extends CIUnitTestCase
{
    private string $tempRoot;

    protected function setUp(): void
    {
        parent::setUp();
        helper(['form', 'url']);
        Services::resetSingle('renderer');
        $this->tempRoot = WRITEPATH . 'uploads/test_survey_evidence_' . uniqid('', true);
    }

    protected function tearDown(): void
    {
        $this->deleteDirectory($this->tempRoot);
        parent::tearDown();
    }

    private function xpath(string $html): DOMXPath
    {
        $doc = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        try {
            $doc->loadHTML('<?xml encoding="utf-8" ?>' . $html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }

        return new DOMXPath($doc);
    }

    private function makePngBytes(): string
    {
        $img = imagecreatetruecolor(12, 12);
        $bg = imagecolorallocate($img, 128, 0, 0);
        imagefill($img, 0, 0, $bg);
        ob_start();
        imagepng($img);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        return $bytes;
    }

    public function testStoresValidPngAndPdfAndPreventsPathTraversal(): void
    {
        $service = new SurveyEvidenceAttachmentService($this->tempRoot);
        $pngBytes = $this->makePngBytes();

        $pngMeta = $service->storeBytes($pngBytes, '../../proof_screenshot (1).png', 1, 14, 88);
        self::assertStringStartsWith('branch_1/survey_14/person_88/', $pngMeta['attachment_disk_path']);
        self::assertSame('image/png', $pngMeta['attachment_mime']);
        self::assertSame('proof_screenshot (1).png', $pngMeta['attachment_original_name']);
        self::assertGreaterThan(0, $pngMeta['attachment_size_bytes']);
        self::assertSame(64, strlen($pngMeta['attachment_sha256']));
        self::assertTrue(SurveyEvidenceAttachmentService::isImageMime($pngMeta['attachment_mime']));

        $resolvedPng = $service->resolvePath($pngMeta['attachment_disk_path']);
        self::assertNotNull($resolvedPng);
        self::assertFileExists($resolvedPng);

        $pdfBytes = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF";
        $pdfMeta = $service->storeBytes($pdfBytes, 'receipt.pdf', 1, 14, 88);
        self::assertSame('application/pdf', $pdfMeta['attachment_mime']);
        self::assertFalse(SurveyEvidenceAttachmentService::isImageMime($pdfMeta['attachment_mime']));
        self::assertFileExists((string) $service->resolvePath($pdfMeta['attachment_disk_path']));

        self::assertNull($service->resolvePath('../secret.txt'));
        self::assertNull($service->resolvePath('branch_1/../../etc/passwd'));
        self::assertNull($service->resolvePath('/abs/path.png'));

        $service->deleteRelativePath($pngMeta['attachment_disk_path']);
        self::assertFileDoesNotExist($resolvedPng);
    }

    public function testStoresUploadedFileRejectsSpoofedPhpAndOversizeFiles(): void
    {
        $service = new SurveyEvidenceAttachmentService($this->tempRoot);

        $tmpFile = tempnam(sys_get_temp_dir(), 'surv_ev_');
        self::assertIsString($tmpFile);
        file_put_contents($tmpFile, $this->makePngBytes());
        try {
            $uploaded = new class ($tmpFile, 'completion_proof.png', 'image/png', filesize($tmpFile) ?: 0, UPLOAD_ERR_OK) extends UploadedFile {
                public function isValid(): bool
                {
                    return $this->getError() === UPLOAD_ERR_OK;
                }
            };
            $meta = $service->storeUploadedFile($uploaded, 1, 21, 99);
            self::assertSame('image/png', $meta['attachment_mime']);
            self::assertSame('completion_proof.png', $meta['attachment_original_name']);
            self::assertFileExists((string) $service->resolvePath($meta['attachment_disk_path']));
        } finally {
            @unlink($tmpFile);
        }

        try {
            $service->storeBytes('<?php system($_GET["c"]); ?>', 'evil.png', 1, 21, 99);
            self::fail('Spoofed PHP payload must be rejected.');
        } catch (RuntimeException $e) {
            self::assertSame(422, $e->getCode());
        }

        try {
            $service->storeBytes("%PDF-1.4\n" . str_repeat('A', SurveyEvidenceAttachmentService::MAX_BYTES), 'too_large.pdf', 1, 21, 99);
            self::fail('Oversize attachment must be rejected.');
        } catch (RuntimeException $e) {
            self::assertSame(422, $e->getCode());
        }
    }

    public function testExternalSurveyTakeViewRendersOptionalUploadBeforeSubmitAndImageAfterSubmit(): void
    {
        $preSubmitHtml = view('surveys/take', [
            'title'  => 'External Satisfaction Check',
            'survey' => [
                'id'                   => 42,
                'title'                => 'External Satisfaction Check',
                'description'          => 'Fill out our partner form.',
                'external_url'         => 'https://partner.example.edu/feedback',
                'questions'            => [],
                'submitted'            => false,
                'submitted_at'         => null,
                'submitted_answers'    => null,
                'submitted_attachment' => null,
                'ends_at'              => null,
            ],
        ], ['saveData' => false]);

        $xpath = $this->xpath($preSubmitHtml);
        self::assertSame(1, $xpath->query('//form[@id="survey-response-form" and @enctype="multipart/form-data"]')->length);
        self::assertSame(1, $xpath->query('//form[@id="survey-response-form"]//input[@type="file" and @name="evidence_attachment" and not(@required)]')->length);
        self::assertStringContainsString('(Optional)', $preSubmitHtml);

        Services::resetSingle('renderer');
        $postSubmitHtml = view('surveys/take', [
            'title'  => 'External Satisfaction Check',
            'survey' => [
                'id'                   => 42,
                'title'                => 'External Satisfaction Check',
                'description'          => 'Fill out our partner form.',
                'external_url'         => 'https://partner.example.edu/feedback',
                'questions'            => [],
                'submitted'            => true,
                'submitted_at'         => '2026-12-18 01:00:00',
                'submitted_answers'    => null,
                'submitted_attachment' => [
                    'name'       => 'proof_screenshot.png',
                    'mime'       => 'image/png',
                    'size_bytes' => 24576,
                    'is_image'   => true,
                ],
                'ends_at'              => null,
            ],
        ], ['saveData' => false]);

        $postXpath = $this->xpath($postSubmitHtml);
        self::assertSame(1, $postXpath->query('//img[contains(@src, "/portal/surveys/42/attachment")]')->length);
        self::assertSame(1, $postXpath->query('//a[contains(@href, "/portal/surveys/42/attachment?download=1")]')->length);
        self::assertStringContainsString('proof_screenshot.png', $postSubmitHtml);
    }

    public function testGuidanceStaffResponseAndListViewsRenderEvidenceImageAndBadge(): void
    {
        $detailHtml = view('surveys/response', [
            'title'  => 'Identified Survey Response',
            'survey' => [
                'id'           => 42,
                'title'        => 'External Satisfaction Check',
                'external_url' => 'https://partner.example.edu/feedback',
            ],
            'response' => [
                'id'                     => 77,
                'person_id'              => 88,
                'first_name'             => 'Maria',
                'last_name'              => 'Clara',
                'submitted_at'           => '2026-12-18 01:00:00',
                'interviewed_by_user_id' => null,
                'interviewed_at'         => null,
                'interviewer_name'       => null,
                'interviewer_tier'       => null,
                'staff_remarks'          => null,
                'attachment'             => [
                    'name'       => 'proof_screenshot.png',
                    'mime'       => 'image/png',
                    'size_bytes' => 24576,
                    'is_image'   => true,
                ],
            ],
            'answers' => [
                '_external_link_completed' => true,
                'external_url'             => 'https://partner.example.edu/feedback',
            ],
        ], ['saveData' => false]);

        $detailXpath = $this->xpath($detailHtml);
        self::assertSame(1, $detailXpath->query('//img[contains(@src, "/guidance/surveys/42/responses/77/attachment")]')->length);
        self::assertSame(1, $detailXpath->query('//a[contains(@href, "/guidance/surveys/42/responses/77/attachment?download=1")]')->length);
        self::assertStringContainsString('Uploaded Completion Evidence', $detailHtml);
        self::assertStringContainsString('proof_screenshot.png', $detailHtml);

        Services::resetSingle('renderer');
        $listHtml = view('surveys/responses', [
            'title'              => 'Survey Responses',
            'baseUrl'            => site_url('guidance/surveys/42/responses'),
            'survey'             => [
                'id'           => 42,
                'title'        => 'External Satisfaction Check',
                'status'       => 'published',
                'audience'     => 'all',
                'external_url' => 'https://partner.example.edu/feedback',
                'questions'    => [],
            ],
            'items'              => [[
                'id'                     => 77,
                'first_name'             => 'Maria',
                'last_name'              => 'Clara',
                'submitted_at'           => '2026-12-18 01:00:00',
                'interviewed_by_user_id' => null,
                'interviewed_at'         => null,
                'attachment'             => [
                    'name'       => 'proof_screenshot.png',
                    'mime'       => 'image/png',
                    'size_bytes' => 24576,
                    'is_image'   => true,
                ],
            ]],
            'pagination'         => ['page' => 1, 'pages' => 1, 'per_page' => 25, 'total' => 1, 'filtered' => 1, 'from' => 1, 'to' => 1],
            'filters'            => [],
            'analytics'          => ['total_submissions' => 1, 'overall_avg_rating' => null, 'questions' => [], 'daily_trend' => []],
            'canExportResponses' => false,
        ], ['saveData' => false]);

        self::assertStringContainsString('Evidence attached', $listHtml);
    }

    private function deleteDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path)) {
                $this->deleteDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
