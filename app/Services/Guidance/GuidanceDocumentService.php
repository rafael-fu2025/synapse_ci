<?php

declare(strict_types=1);

namespace App\Services\Guidance;

use App\Models\GuidanceDocumentIssuanceModel;
use App\Models\GuidanceDocumentJobModel;
use App\Services\CurrentTenant;
use App\Services\Reporting\GuidanceFormLatex;
use App\Services\Reporting\GuidanceMultipleIntelligenceLatex;
use App\Services\Reporting\LatexReportCompiler;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class GuidanceDocumentService
{
    private GuidanceDocumentJobModel $jobModel;
    private GuidanceDocumentIssuanceModel $issuanceModel;
    private BaseConnection $db;

    public function __construct(
        ?GuidanceDocumentJobModel $jobModel = null,
        ?GuidanceDocumentIssuanceModel $issuanceModel = null,
        ?BaseConnection $db = null
    ) {
        // Resolve the connection first and build both models on it: the issuance insert and the
        // supersede UPDATE must run on the SAME connection or the transaction below would not
        // actually cover them.
        $this->db = $db ?? Database::connect();
        $this->jobModel = $jobModel ?? new GuidanceDocumentJobModel($this->db);
        $this->issuanceModel = $issuanceModel ?? new GuidanceDocumentIssuanceModel($this->db);
    }

    /**
     * Enqueues a document compilation job.
     *
     * @deprecated Retired: official PDFs are compiled on demand by issueDocument().
     */
    public function queueJob(
        int $formInstanceId,
        ?int $formRevisionId,
        string $jobType,
        string $idempotencyKey,
        ?int $tenantId = null
    ): array {
        $tid = $tenantId ?? CurrentTenant::id();

        $existing = $this->jobModel->scoped($tid)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $id = $this->jobModel->insert([
            'tenant_id' => $tid,
            'form_instance_id' => $formInstanceId,
            'form_revision_id' => $formRevisionId,
            'job_type' => $jobType,
            'status' => 'queued',
            'idempotency_key' => $idempotencyKey,
            'renderer_version' => '1.0.0',
            'attempts' => 0,
        ]);

        if ($id === false) {
            throw new RuntimeException('Failed to enqueue guidance document job.', 500);
        }

        return $this->jobModel->find((int) $id);
    }

    /**
     * Generates a non-PII verification code for an issued document.
     *
     * 128 bits of entropy (16 random bytes). This code is the sole secret protecting the public,
     * unauthenticated verification endpoint, so it must not be brute-forceable; the previous 4-byte
     * (32-bit) value was. Requires the VARCHAR(64) column from
     * 2026-12-06-000001_WidenGuidanceDocumentVerificationCode.
     */
    public static function generateVerificationCode(): string
    {
        return 'SYN-DOC-' . strtoupper(bin2hex(random_bytes(16)));
    }

    /**
     * Compiles and registers an official issuance for a finalized form revision.
     *
     * @param array<string, mixed> $formInstance
     * @param array<string, mixed> $definition
     * @param array<string, mixed> $revision
     * @param array<string, mixed> $formData Decrypted form values
     * @param array<string, mixed> $attestation
     * @param array<string, mixed> $actor Authenticated issuing user
     * @param array<string, mixed> $options Rendering options (e.g. layout => 'single'|'quad')
     * @return array{issuance: array<string, mixed>, pdf: string}
     */
    public function issueDocument(
        array $formInstance,
        array $definition,
        array $revision,
        array $formData,
        array $attestation,
        array $actor,
        array $options = []
    ): array {
        $tid = (int) ($actor['tenant_id'] ?? CurrentTenant::id());
        $instanceId = (int) $formInstance['id'];
        $revisionId = $this->resolveFormRevisionId($tid, $instanceId, $formInstance, $revision, $attestation, $options);
        $userId = (int) ($actor['id'] ?? 0);

        // Generate verification code
        $verificationCode = self::generateVerificationCode();

        // Render LaTeX source
        $key = (string) ($definition['internal_key'] ?? '');
        $code = (string) ($definition['form_code'] ?? '');

        if ($key === 'guidance_appointment_form' || str_contains($code, 'GAP-006')) {
            $snapshot = [
                'instance' => $formInstance,
                'definition' => $definition,
                'revision' => $revision,
                'data' => $formData,
                'attestation' => $attestation,
                'verification_code' => $verificationCode,
                'is_draft' => false,
            ];
            $source = GuidanceFormLatex::renderAppointmentSlip($snapshot, $options);
        } elseif ($key === 'guidance_call_slip' || str_contains($code, 'CSP-007')) {
            $snapshot = [
                'instance' => $formInstance,
                'definition' => $definition,
                'revision' => $revision,
                'data' => $formData,
                'attestation' => $attestation,
                'verification_code' => $verificationCode,
                'is_draft' => false,
            ];
            $source = GuidanceFormLatex::renderCallSlip($snapshot, $options);
        } elseif ($key === 'psychosocial_support_interview' || str_contains($code, 'PIF-008')) {
            $snapshot = [
                'instance' => $formInstance,
                'definition' => $definition,
                'revision' => $revision,
                'data' => $formData,
                'attestation' => $attestation,
                'verification_code' => $verificationCode,
                'is_draft' => false,
            ];
            $source = GuidanceFormLatex::renderPsychosocialInterview($snapshot, $options);
        } elseif ($key === 'psychosocial_support_contact' || str_contains($code, 'PCF-008')) {
            $snapshot = [
                'instance' => $formInstance,
                'definition' => $definition,
                'revision' => $revision,
                'data' => $formData,
                'attestation' => $attestation,
                'verification_code' => $verificationCode,
                'is_draft' => false,
            ];
            $source = GuidanceFormLatex::renderPsychosocialContact($snapshot, $options);
        } elseif ($key === 'counseling_contact_sheet' || str_contains($code, 'CCF-009')) {
            $snapshot = [
                'instance' => $formInstance,
                'definition' => $definition,
                'revision' => $revision,
                'data' => $formData,
                'attestation' => $attestation,
                'verification_code' => $verificationCode,
                'is_draft' => false,
            ];
            $source = GuidanceFormLatex::renderCounselingContact($snapshot, $options);
        } elseif ($key === 'psychosocial_support_evaluation' || str_contains($code, 'PEF-008')) {
            $snapshot = [
                'instance' => $formInstance,
                'definition' => $definition,
                'revision' => $revision,
                'data' => $formData,
                'attestation' => $attestation,
                'verification_code' => $verificationCode,
                'is_draft' => false,
            ];
            $source = GuidanceFormLatex::renderPsychosocialEvaluation($snapshot, $options);
        } elseif ($key === 'counseling_evaluation' || str_contains($code, 'CEF-009')) {
            $snapshot = [
                'instance' => $formInstance,
                'definition' => $definition,
                'revision' => $revision,
                'data' => $formData,
                'attestation' => $attestation,
                'verification_code' => $verificationCode,
                'is_draft' => false,
            ];
            $source = GuidanceFormLatex::renderCounselingEvaluation($snapshot, $options);
        } elseif ($key === 'guidance_multiple_intelligence' || str_contains($code, 'MIR-010') || str_contains($code, 'MI-')) {
            $snapshot = [
                'instance' => $formInstance,
                'definition' => $definition,
                'revision' => $revision,
                'data' => $formData,
                'attestation' => $attestation,
                'verification_code' => $verificationCode,
                'is_draft' => false,
            ];
            $source = GuidanceMultipleIntelligenceLatex::render($snapshot, $options);
        } else {
            $source = GuidanceFormLatex::render(
                $formInstance,
                $definition,
                $revision,
                $formData,
                $attestation,
                $verificationCode,
                false // Not a draft
            );
        }

        // Compile PDF via LatexReportCompiler. Fail closed: the issuance row below is committed with
        // status='active' and is publicly verifiable, so a compilation failure must never yield a
        // document. Previously every form except call slips silently fell back to a 108-byte stub
        // that was then registered as an active, publicly verifiable official issuance.
        $pdf = $this->compileOrFail($source, (string) $key);

        $pdfHash = hash('sha256', $pdf);

        $db = $this->db;
        $ownsTransaction = $db->transDepth === 0;
        if ($ownsTransaction) {
            $db->resetTransStatus();
            if (! $db->transBegin()) {
                throw new RuntimeException('Unable to begin guidance document issuance transaction.', 503);
            }
        }

        try {
            // Serialize concurrent issuances for the same form instance under READ COMMITTED:
            // without locking the parent instance row, two simultaneous download clicks can both
            // supersede 0 rows and each insert an 'active' verification code.
            if ($db->DBDriver === 'MySQLi') {
                $db->query(
                    'SELECT id FROM guidance_form_instances WHERE tenant_id = ? AND id = ? FOR UPDATE',
                    [$tid, $instanceId]
                );
            }

            // A repeated download must never leave two conflicting publicly verifiable 'active'
            // verification codes for the same revision: supersede the previous active row in the
            // same transaction that registers the new one, so exactly one is ever active.
            $db->table('guidance_document_issuances')
                ->where('tenant_id', $tid)
                ->where('form_instance_id', $instanceId)
                ->where('form_revision_id', $revisionId)
                ->where('status', 'active')
                ->update(['status' => 'superseded']);

            // Register issuance
            $issuanceId = $this->issuanceModel->insert([
                'tenant_id' => $tid,
                'form_instance_id' => $instanceId,
                'form_revision_id' => $revisionId,
                'verification_code' => $verificationCode,
                'pdf_sha256' => $pdfHash,
                'renderer_version' => '1.0.0',
                'issued_by_user_id' => $userId,
                'issued_at' => date('Y-m-d H:i:s'),
                'status' => 'active',
            ]);

            if ($issuanceId === false) {
                throw new RuntimeException('Failed to register guidance document issuance.', 500);
            }

            if ($ownsTransaction && (! $db->transStatus() || ! $db->transCommit())) {
                throw new RuntimeException('Failed to commit guidance document issuance.', 500);
            }
        } catch (Throwable $e) {
            if ($ownsTransaction) {
                $db->transRollback();
                $db->resetTransStatus();
            }
            throw $e;
        }

        $issuance = $this->issuanceModel->find((int) $issuanceId);

        return [
            'issuance' => $issuance,
            'pdf' => $pdf,
        ];
    }

    /**
     * Resolves the guidance_form_revisions.id (satisfying FK fk_gdi_rev) separately from the
     * guidance_form_definition_revisions metadata array passed in $revision for LaTeX headers.
     *
     * @param array<string, mixed> $formInstance
     * @param array<string, mixed> $revision
     * @param array<string, mixed> $attestation
     * @param array<string, mixed> $options
     */
    private function resolveFormRevisionId(
        int $tenantId,
        int $instanceId,
        array $formInstance,
        array $revision,
        array $attestation,
        array $options
    ): int {
        if (isset($options['form_revision_id']) && (int) $options['form_revision_id'] > 0) {
            return (int) $options['form_revision_id'];
        }

        // Callers passing a guidance_form_revisions row directly include form_instance_id.
        if (array_key_exists('form_instance_id', $revision) && (int) ($revision['id'] ?? 0) > 0) {
            return (int) $revision['id'];
        }

        if (isset($attestation['form_revision_id']) && (int) $attestation['form_revision_id'] > 0) {
            return (int) $attestation['form_revision_id'];
        }

        $builder = $this->db->table('guidance_form_revisions')
            ->select('id')
            ->where('tenant_id', $tenantId)
            ->where('form_instance_id', $instanceId);

        $currentRevNum = (int) ($formInstance['current_revision_number'] ?? 0);
        if ($currentRevNum > 0) {
            $exact = (clone $builder)->where('revision_number', $currentRevNum)->get()->getRowArray();
            if ($exact !== null && (int) ($exact['id'] ?? 0) > 0) {
                return (int) $exact['id'];
            }
        }

        $latest = $builder->orderBy('revision_number', 'DESC')->orderBy('id', 'DESC')->get(1)->getRowArray();
        if ($latest !== null && (int) ($latest['id'] ?? 0) > 0) {
            return (int) $latest['id'];
        }

        return (int) ($revision['id'] ?? 0);
    }

    /**
     * Generates a preview PDF or LaTeX for a draft record.
     *
     * @param array<string, mixed> $options Rendering options (e.g. layout => 'single'|'quad')
     */
    public function generateDraftPreview(
        array $formInstance,
        array $definition,
        array $revision,
        array $formData,
        array $options = []
    ): array {
        $key = (string) ($definition['internal_key'] ?? '');
        $code = (string) ($definition['form_code'] ?? '');

        if ($key === 'guidance_appointment_form' || str_contains($code, 'GAP-006')) {
            $snapshot = [
                'instance' => $formInstance,
                'definition' => $definition,
                'revision' => $revision,
                'data' => $formData,
                'attestation' => null,
                'verification_code' => null,
                'is_draft' => true,
            ];
            $source = GuidanceFormLatex::renderAppointmentSlip($snapshot, $options);
        } elseif ($key === 'guidance_call_slip' || str_contains($code, 'CSP-007')) {
            $snapshot = [
                'instance' => $formInstance,
                'definition' => $definition,
                'revision' => $revision,
                'data' => $formData,
                'attestation' => null,
                'verification_code' => null,
                'is_draft' => true,
            ];
            $source = GuidanceFormLatex::renderCallSlip($snapshot, $options);
        } elseif ($key === 'psychosocial_support_interview' || str_contains($code, 'PIF-008')) {
            $snapshot = [
                'instance' => $formInstance,
                'definition' => $definition,
                'revision' => $revision,
                'data' => $formData,
                'attestation' => null,
                'verification_code' => null,
                'is_draft' => true,
            ];
            $source = GuidanceFormLatex::renderPsychosocialInterview($snapshot, $options);
        } elseif ($key === 'psychosocial_support_contact' || str_contains($code, 'PCF-008')) {
            $snapshot = [
                'instance' => $formInstance,
                'definition' => $definition,
                'revision' => $revision,
                'data' => $formData,
                'attestation' => null,
                'verification_code' => null,
                'is_draft' => true,
            ];
            $source = GuidanceFormLatex::renderPsychosocialContact($snapshot, $options);
        } elseif ($key === 'counseling_contact_sheet' || str_contains($code, 'CCF-009')) {
            $snapshot = [
                'instance' => $formInstance,
                'definition' => $definition,
                'revision' => $revision,
                'data' => $formData,
                'attestation' => null,
                'verification_code' => null,
                'is_draft' => true,
            ];
            $source = GuidanceFormLatex::renderCounselingContact($snapshot, $options);
        } elseif ($key === 'psychosocial_support_evaluation' || str_contains($code, 'PEF-008')) {
            $snapshot = [
                'instance' => $formInstance,
                'definition' => $definition,
                'revision' => $revision,
                'data' => $formData,
                'attestation' => null,
                'verification_code' => null,
                'is_draft' => true,
            ];
            $source = GuidanceFormLatex::renderPsychosocialEvaluation($snapshot, $options);
        } elseif ($key === 'counseling_evaluation' || str_contains($code, 'CEF-009')) {
            $snapshot = [
                'instance' => $formInstance,
                'definition' => $definition,
                'revision' => $revision,
                'data' => $formData,
                'attestation' => null,
                'verification_code' => null,
                'is_draft' => true,
            ];
            $source = GuidanceFormLatex::renderCounselingEvaluation($snapshot, $options);
        } elseif ($key === 'guidance_multiple_intelligence' || str_contains($code, 'MIR-010') || str_contains($code, 'MI-')) {
            $snapshot = [
                'instance' => $formInstance,
                'definition' => $definition,
                'revision' => $revision,
                'data' => $formData,
                'attestation' => null,
                'verification_code' => null,
                'is_draft' => true,
            ];
            $source = GuidanceMultipleIntelligenceLatex::render($snapshot, $options);
        } else {
            $source = GuidanceFormLatex::render(
                $formInstance,
                $definition,
                $revision,
                $formData,
                null,
                null,
                true // Draft watermark
            );
        }

        $pdf = $this->compileOrFail($source, (string) ($key !== '' ? $key : 'draft_preview'));

        return [
            'latex' => $source,
            'pdf' => $pdf,
            'pdf_sha256' => hash('sha256', $pdf),
        ];
    }

    /**
     * Renders and compiles an Appointment Slip PDF.
     *
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $options Supports layout => 'single' | 'quad' | '4up'
     * @return array{latex: string, pdf: string, pdf_sha256: string}
     */
    public function renderAppointmentSlipPdf(array $snapshot, array $options = []): array
    {
        $source = GuidanceFormLatex::renderAppointmentSlip($snapshot, $options);
        $pdf = $this->compileOrFail($source, 'appointment_slip');

        return [
            'latex' => $source,
            'pdf' => $pdf,
            'pdf_sha256' => hash('sha256', $pdf),
        ];
    }

    /**
     * Renders and compiles a Call Slip PDF.
     *
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $options Supports layout => 'single' | 'quad' | '4up'
     * @return array{latex: string, pdf: string, pdf_sha256: string}
     */
    public function renderCallSlipPdf(array $snapshot, array $options = []): array
    {
        $source = GuidanceFormLatex::renderCallSlip($snapshot, $options);
        $pdf = $this->compileOrFail($source, 'call_slip');

        return [
            'latex' => $source,
            'pdf' => $pdf,
            'pdf_sha256' => hash('sha256', $pdf),
        ];
    }

    /**
     * Renders and compiles a Psychosocial Support Interview PDF.
     *
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $options
     * @return array{latex: string, pdf: string, pdf_sha256: string}
     */
    public function renderPsychosocialInterviewPdf(array $snapshot, array $options = []): array
    {
        $source = GuidanceFormLatex::renderPsychosocialInterview($snapshot, $options);
        $pdf = $this->compileOrFail($source, 'psychosocial_interview');

        return [
            'latex' => $source,
            'pdf' => $pdf,
            'pdf_sha256' => hash('sha256', $pdf),
        ];
    }

    /**
     * Renders and compiles a Psychosocial Support Contact Form PDF.
     *
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $options
     * @return array{latex: string, pdf: string, pdf_sha256: string}
     */
    public function renderPsychosocialContactPdf(array $snapshot, array $options = []): array
    {
        $source = GuidanceFormLatex::renderPsychosocialContact($snapshot, $options);
        $pdf = $this->compileOrFail($source, 'psychosocial_contact');

        return [
            'latex' => $source,
            'pdf' => $pdf,
            'pdf_sha256' => hash('sha256', $pdf),
        ];
    }

    /**
     * Renders and compiles a Counseling Contact Sheet PDF.
     *
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $options
     * @return array{latex: string, pdf: string, pdf_sha256: string}
     */
    public function renderCounselingContactPdf(array $snapshot, array $options = []): array
    {
        $source = GuidanceFormLatex::renderCounselingContact($snapshot, $options);
        $pdf = $this->compileOrFail($source, 'counseling_contact');

        return [
            'latex' => $source,
            'pdf' => $pdf,
            'pdf_sha256' => hash('sha256', $pdf),
        ];
    }

    /**
     * Renders and compiles a Multiple Intelligence Report PDF.
     *
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $options
     * @return string Compiled PDF bytes
     */
    public function renderMultipleIntelligencePdf(array $snapshot, array $options = []): string
    {
        return GuidanceMultipleIntelligenceLatex::renderPdf($snapshot, $options);
    }

    /**
     * Renders and compiles a Psychosocial Support Evaluation Form PDF.
     *
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $options
     * @return string Compiled PDF bytes
     */
    public function renderPsychosocialEvaluationPdf(array $snapshot, array $options = []): string
    {
        $source = GuidanceFormLatex::renderPsychosocialEvaluation($snapshot, $options);
        return $this->compileOrFail($source, 'psychosocial_evaluation');
    }

    /**
     * Renders and compiles a Counseling Evaluation Form PDF.
     *
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $options
     * @return string Compiled PDF bytes
     */
    public function renderCounselingEvaluationPdf(array $snapshot, array $options = []): string
    {
        $source = GuidanceFormLatex::renderCounselingEvaluation($snapshot, $options);
        return $this->compileOrFail($source, 'counseling_evaluation');
    }

    /**
     * Compiles LaTeX to PDF, failing closed.
     *
     * A stub PDF must never be returned from any render path: these bytes are streamed to the user as
     * application/pdf, and on the issuance path they are registered as a publicly verifiable 'active'
     * document. Four call sites previously swallowed compile failures and returned a ~110-byte stub
     * whose sha256 was then recorded as an official document hash.
     */
    private function compileOrFail(string $source, string $formKey): string
    {
        // Release the PHP session lock before the (slow) pdflatex compile so a long render never
        // blocks the user's other tabs. The response is still streamed normally afterwards.
        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_write_close();
        }

        try {
            return $this->compileLatex($source);
        } catch (Throwable $e) {
            log_message('error', 'Guidance PDF compilation failed for {formKey} ({exception})', [
                'formKey'   => $formKey,
                'exception' => $e::class,
            ]);
            throw new RuntimeException('PDF report compilation is unavailable.', 503);
        }
    }

    /**
     * Protected seam delegating to LatexReportCompiler so DB-free integration tests
     * can still exercise document routing and hashing on CI hosts without TeX Live.
     */
    protected function compileLatex(string $source): string
    {
        return LatexReportCompiler::compile($source);
    }

    /**
     * Public non-PII verification disclosure: discloses only document code, revision,
     * issuance date, and active/superseded/void status. Never discloses patient/person PII.
     *
     * @return array<string, mixed>|null
     */
    public function verifyCode(string $code): ?array
    {
        $code = trim(strtoupper($code));
        $issuance = $this->issuanceModel->withoutTenantScope()->where('verification_code', $code)->first();
        if ($issuance === null) {
            return null;
        }

        return [
            'verification_code' => $issuance['verification_code'],
            'status' => $issuance['status'],
            'issued_at' => $issuance['issued_at'],
            'pdf_sha256' => $issuance['pdf_sha256'],
            'void_reason' => $issuance['void_reason'],
        ];
    }
}
