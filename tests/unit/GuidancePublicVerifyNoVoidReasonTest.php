<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\GuidanceDocumentIssuanceModel;
use App\Services\CurrentBranch;
use App\Services\Guidance\GuidanceDocumentService;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;

final class GuidancePublicVerifyNoVoidReasonTest extends CIUnitTestCase
{
    public function testVerifyCodeOmitsVoidReasonAndReturnsVoidedAt(): void
    {
        $db = Database::connect([
            'DSN'         => '',
            'hostname'    => '',
            'username'    => '',
            'password'    => '',
            'database'    => ':memory:',
            'DBDriver'    => 'SQLite3',
            'DBPrefix'    => '',
            'pConnect'    => false,
            'DBDebug'     => true,
            'charset'     => 'utf8',
            'DBCollat'    => 'utf8_general_ci',
            'swapPre'     => '',
            'encrypt'     => false,
            'compress'    => false,
            'strictOn'    => false,
            'failover'    => [],
            'port'        => 0,
            'foreignKeys' => true,
            'busyTimeout' => 1000,
            'dateFormat'  => ['date' => 'Y-m-d', 'datetime' => 'Y-m-d H:i:s', 'time' => 'H:i:s'],
        ], false);
        $db->initialize();
        CurrentBranch::set(1);

        try {
            $db->query("CREATE TABLE guidance_form_instances (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                branch_id INTEGER NOT NULL,
                record_kind TEXT NOT NULL DEFAULT 'document_issuance',
                parent_instance_id INTEGER NULL,
                form_revision_id INTEGER NULL,
                verification_code TEXT NULL,
                pdf_sha256 TEXT NULL,
                renderer_version TEXT NULL,
                issued_by_user_id INTEGER NULL,
                issued_at TEXT NULL,
                status TEXT NOT NULL DEFAULT 'void',
                void_reason TEXT NULL,
                voided_by_user_id INTEGER NULL,
                voided_at TEXT NULL,
                created_at TEXT NULL,
                updated_at TEXT NULL
            )");

            $db->table('guidance_form_instances')->insert([
                'branch_id'         => 1,
                'record_kind'       => 'document_issuance',
                'verification_code' => 'SYN-DOC-P07TEST',
                'pdf_sha256'        => 'abc123hash',
                'issued_at'         => '2026-12-26 01:00:00',
                'status'            => 'void',
                'void_reason'       => 'SECRET-VOID-SENTINEL-P07',
                'voided_at'         => '2026-12-26 02:00:00',
                'created_at'        => '2026-12-26 01:00:00',
                'updated_at'        => '2026-12-26 02:00:00',
            ]);

            $service = new GuidanceDocumentService(
                issuanceModel: new GuidanceDocumentIssuanceModel($db),
                db: $db
            );

            $result = $service->verifyCode('SYN-DOC-P07TEST');
            $this->assertNotNull($result);
            $this->assertSame('void', $result['status']);
            $this->assertSame('2026-12-26 02:00:00', $result['voided_at'] ?? null);
            $this->assertArrayNotHasKey('void_reason', $result);
            $this->assertStringNotContainsString('SECRET-VOID-SENTINEL-P07', json_encode($result) ?: '');
        } finally {
            $db->close();
            CurrentBranch::reset();
        }
    }

    public function testVerifyControllerAndViewDoNotDiscloseVoidReason(): void
    {
        $controller = (string) file_get_contents(APPPATH . 'Controllers/GuidanceFormsController.php');
        $cStart = strpos($controller, 'public function verify(');
        $this->assertNotFalse($cStart);
        $cEnd = strpos($controller, 'private function wantsJson(', (int) $cStart);
        $cMethod = substr($controller, (int) $cStart, (int) ($cEnd - $cStart));
        $this->assertStringNotContainsString("'void_reason'", $cMethod, 'GuidanceFormsController::verify() must not disclose void_reason.');

        $view = (string) file_get_contents(APPPATH . 'Views/guidance/verify.php');
        $this->assertStringNotContainsString('void_reason', $view, 'guidance/verify.php must not render void_reason.');
    }
}
