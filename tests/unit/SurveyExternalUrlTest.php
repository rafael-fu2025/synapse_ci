<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\PersonModel;
use App\Models\UserModel;
use App\Services\Api\ApiContext;
use App\Services\AuthenticatedUser;
use App\Services\CurrentBranch;
use App\Services\Guidance\SurveyEvidenceAttachmentService;
use App\Services\Guidance\SurveyService;
use CodeIgniter\HTTP\Files\UploadedFile;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * @internal
 */
final class SurveyExternalUrlTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate   = true;
    protected $refresh   = false;
    protected $namespace = 'App';
    protected $seed      = 'App\Database\Seeds\PermissionsAndRolesSeeder';

    private int $adminUserId;
    private int $studentUserId;

    protected function setUp(): void
    {
        parent::setUp();
        CurrentBranch::set(1);

        $unique = bin2hex(random_bytes(4));
        $persons = new PersonModel();
        $users = new UserModel();

        $adminPersonId = (int) $persons->insert([
            'branch_id' => 1,
            'kind' => 'employee',
            'mis_id' => 'SURV_ADM_' . $unique,
            'first_name' => 'Guidance',
            'last_name' => 'Admin',
        ]);
        $this->adminUserId = (int) $users->insert([
            'branch_id' => 1,
            'person_id' => $adminPersonId,
            'username' => 'surv_adm_' . $unique,
            'role' => 'guidance_admin',
            'status' => 'active',
        ]);

        $studentPersonId = (int) $persons->insert([
            'branch_id'  => 1,
            'kind'       => 'student',
            'mis_id'     => 'SURV_STU_' . $unique,
            'first_name' => 'Student',
            'last_name'  => 'Responder',
            'program'    => 'BSIT',
            'year_level' => 1,
        ]);
        $this->studentUserId = (int) $users->insert([
            'branch_id' => 1,
            'person_id' => $studentPersonId,
            'username' => 'surv_stu_' . $unique,
            'role' => 'student',
            'status' => 'active',
        ]);
    }

    protected function tearDown(): void
    {
        ApiContext::clear();
        AuthenticatedUser::clear();
        session()->destroy();
        CurrentBranch::reset();
        parent::tearDown();
    }

    private function actingAs(int $userId): void
    {
        CurrentBranch::set(1);
        $actor = (new AuthenticatedUser())->forIdentity($userId, 1);
        self::assertNotNull($actor);
        ApiContext::set($actor, str_repeat('a', 64));
        $now = time();
        session()->set([
            'branch_id' => 1,
            'user' => $actor,
            '_auth' => [
                'started_at' => $now,
                'last_seen_at' => $now,
                'version' => (int) ($actor['auth_version'] ?? 1),
                'session_id' => session_id(),
            ],
        ]);
    }

    public static function invalidExternalUrls(): iterable
    {
        yield 'empty' => [''];
        yield 'whitespace only' => ['   '];
        yield 'javascript scheme' => ['javascript:alert(1)'];
        yield 'ftp scheme' => ['ftp://docs.google.com/forms/123'];
        yield 'embedded space' => ['https://docs.google.com/forms/d/e/with space/viewform'];
        yield 'userinfo credentials' => ['https://user:secret@docs.google.com/forms/d/e/123/viewform'];
        yield 'too long' => ['https://docs.google.com/forms/' . str_repeat('a', 2040)];
    }

    #[DataProvider('invalidExternalUrls')]
    public function testInvalidExternalUrlsAreRejected(string $url): void
    {
        $this->actingAs($this->adminUserId);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(422);

        (new SurveyService())->create([
            'title' => 'External Check',
            'description' => 'Google Form',
            'audience' => 'all',
            'survey_mode' => 'external',
            'external_url' => $url,
            'questions' => [],
        ]);
    }

    public function testCreateSwitchPublishSubmitAndExportExternalSurvey(): void
    {
        $service = new SurveyService();
        $this->actingAs($this->adminUserId);

        $created = $service->create([
            'title' => 'Wellbeing Check Google Form',
            'description' => 'Complete this form in Google Forms.',
            'audience' => 'students',
            'survey_mode' => 'external',
            'external_url' => '  https://docs.google.com/forms/d/e/1FAIpQLSdExample/viewform  ',
            'questions' => [],
        ]);

        self::assertSame('draft', $created['status']);
        self::assertSame('https://docs.google.com/forms/d/e/1FAIpQLSdExample/viewform', $created['external_url']);
        self::assertSame([], $created['questions']);

        // Switch draft to internal mode (clears external_url) then back to forms.gle external link.
        $switchedInternal = $service->update((int) $created['id'], [
            'version' => $created['version'],
            'title' => 'Wellbeing Check',
            'description' => 'Internal questions temporarily',
            'audience' => 'students',
            'survey_mode' => 'internal',
            'external_url' => '',
            'questions' => [
                ['type' => 'text', 'label' => 'How are you today?', 'required' => true, 'options' => []],
            ],
        ]);
        self::assertNull($switchedInternal['external_url']);
        self::assertCount(1, $switchedInternal['questions']);

        $updatedExternal = $service->update((int) $created['id'], [
            'version' => $switchedInternal['version'],
            'title' => 'Wellbeing Check Google Form',
            'description' => 'Complete this form via short link.',
            'audience' => 'students',
            'survey_mode' => 'external',
            'external_url' => 'https://forms.gle/abc123XYZ',
            'questions' => [],
        ]);
        self::assertSame('https://forms.gle/abc123XYZ', $updatedExternal['external_url']);
        self::assertSame([], $updatedExternal['questions']);

        $service->publish((int) $created['id'], $updatedExternal['version']);

        // Targeted student sees external_url in available() and form(), can mark complete with [].
        $this->actingAs($this->studentUserId);
        $available = $service->available();
        $found = null;
        foreach ($available['items'] as $item) {
            if ((int) $item['id'] === (int) $created['id']) {
                $found = $item;
                break;
            }
        }
        self::assertNotNull($found);
        self::assertSame('https://forms.gle/abc123XYZ', $found['external_url']);

        $formSurvey = $service->form((int) $created['id']);
        self::assertSame('https://forms.gle/abc123XYZ', $formSurvey['external_url']);
        self::assertSame([], $formSurvey['questions']);

        try {
            $service->submit((int) $created['id'], ['unexpected']);
            self::fail('External survey should reject non-empty question payloads.');
        } catch (RuntimeException $e) {
            self::assertSame(422, $e->getCode());
        }

        $responseId = $service->submit((int) $created['id'], []);
        self::assertGreaterThan(0, $responseId);

        // Staff views response detail and exports CSV without error.
        $this->actingAs($this->adminUserId);
        $detail = $service->responseDetail((int) $created['id'], $responseId);
        self::assertTrue((bool) ($detail['answers']['_external_link_completed'] ?? false));
        self::assertSame('https://forms.gle/abc123XYZ', $detail['answers']['external_url'] ?? null);

        $analytics = $service->responses((int) $created['id']);
        self::assertSame(1, $analytics['analytics']['total_submissions']);
        self::assertSame([], $analytics['analytics']['questions']);

        $today = (new \DateTimeImmutable('now', \App\Services\Scheduling\SchedulingClock::timezone()))->format('Y-m-d');
        $export = $service->exportResponses((int) $created['id'], [
            'purpose' => 'External completion verification',
            'confirm_identified' => '1',
            'from' => $today,
            'to' => $today,
        ]);
        self::assertStringContainsString('"External Link"', $export['csv']);
        self::assertStringContainsString('"Completed via external form"', $export['csv']);
        self::assertStringContainsString('https://forms.gle/abc123XYZ', $export['csv']);
    }

    public function testExternalSurveyStoresOptionalEvidenceImageVisibleToStudentAndGuidanceStaff(): void
    {
        $service = new SurveyService();
        $tempRoot = WRITEPATH . 'uploads/test_ext_survey_e2e_' . uniqid('', true);
        $attachmentStorage = new SurveyEvidenceAttachmentService($tempRoot);

        $img = imagecreatetruecolor(16, 16);
        $maroon = imagecolorallocate($img, 128, 0, 0);
        imagefill($img, 0, 0, $maroon);
        ob_start();
        imagepng($img);
        $pngBytes = (string) ob_get_clean();
        imagedestroy($img);

        $tmpFile = tempnam(sys_get_temp_dir(), 'ext_proof_');
        self::assertIsString($tmpFile);
        file_put_contents($tmpFile, $pngBytes);

        try {
            $this->actingAs($this->adminUserId);
            $created = $service->create([
                'title'        => 'Partner Institution Assessment',
                'description'  => 'Complete on partner site and upload a screenshot if available.',
                'audience'     => 'students',
                'survey_mode'  => 'external',
                'external_url' => 'https://partner.example.edu/assessment',
                'questions'    => [],
            ]);
            $service->publish((int) $created['id'], $created['version']);

            // Student submits external survey WITH an optional PNG evidence screenshot.
            $this->actingAs($this->studentUserId);
            $uploaded = new class ($tmpFile, 'completion_screenshot.png', 'image/png', filesize($tmpFile) ?: 0, UPLOAD_ERR_OK) extends UploadedFile {
                public function isValid(): bool
                {
                    return $this->getError() === UPLOAD_ERR_OK;
                }
            };
            $responseId = $service->submit((int) $created['id'], [], [], $uploaded, $attachmentStorage);
            self::assertGreaterThan(0, $responseId);

            // Student end: form() exposes submitted_attachment metadata and portalAttachment() serves the stored PNG.
            $studentForm = $service->form((int) $created['id']);
            self::assertTrue($studentForm['submitted']);
            self::assertIsArray($studentForm['submitted_attachment']);
            self::assertSame('completion_screenshot.png', $studentForm['submitted_attachment']['name']);
            self::assertSame('image/png', $studentForm['submitted_attachment']['mime']);
            self::assertTrue($studentForm['submitted_attachment']['is_image']);

            $studentFile = $service->portalAttachment((int) $created['id'], $attachmentStorage);
            self::assertSame('image/png', $studentFile['mime']);
            self::assertFileExists($studentFile['full_path']);

            // Guidance staff end: responses() & responseDetail() expose attachment metadata and staffAttachment() serves the stored PNG.
            $this->actingAs($this->adminUserId);
            $listed = $service->responses((int) $created['id']);
            self::assertCount(1, $listed['items']);
            self::assertIsArray($listed['items'][0]['attachment']);
            self::assertSame('completion_screenshot.png', $listed['items'][0]['attachment']['name']);

            $detail = $service->responseDetail((int) $created['id'], $responseId);
            self::assertIsArray($detail['response']['attachment']);
            self::assertTrue($detail['response']['attachment']['is_image']);

            $staffFile = $service->staffAttachment((int) $created['id'], $responseId, $attachmentStorage);
            self::assertSame($studentFile['full_path'], $staffFile['full_path']);
            self::assertSame('image/png', $staffFile['mime']);
            self::assertFileExists($staffFile['full_path']);
        } finally {
            @unlink($tmpFile);
            if (is_dir($tempRoot)) {
                $it = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($tempRoot, \FilesystemIterator::SKIP_DOTS),
                    \RecursiveIteratorIterator::CHILD_FIRST
                );
                foreach ($it as $entry) {
                    $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
                }
                @rmdir($tempRoot);
            }
        }
    }
}

