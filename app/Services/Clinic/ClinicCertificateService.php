<?php

declare(strict_types=1);

namespace App\Services\Clinic;

use App\Models\PersonModel;
use App\Services\CurrentBranch;
use App\Services\Reporting\ClinicMedicalCertificateLatex;
use App\Services\Reporting\ClinicSummaryReportLatex;
use App\Services\Reporting\ClinicSummaryReportService;
use App\Services\Reporting\LatexReportCompiler;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use InvalidArgumentException;

/**
 * Compiles official Clinic summary reports and medical/clearance certificates into PDF payloads
 * (extracted from ClinicController to separate reporting/PDF rendering from HTTP routing).
 */
final class ClinicCertificateService
{
    private BaseConnection $db;
    private PersonModel $personModel;

    public function __construct(?BaseConnection $db = null, ?PersonModel $personModel = null)
    {
        $this->db = $db ?? Database::connect();
        $this->personModel = $personModel ?? new PersonModel($this->db);
    }

    /**
     * @param array<string, mixed> $input
     * @return array{pdf: string, filename: string}
     */
    public function compileSummaryReportPdf(array $input): array
    {
        $format = $input['format'] ?? 'pdf';
        if (! is_string($format) || $format !== 'pdf') {
            throw new InvalidArgumentException('Choose PDF format.', 422);
        }

        $service = new ClinicSummaryReportService($this->db);
        $summary = $service->buildSummary($input);
        $tex = ClinicSummaryReportLatex::source($summary);
        $pdf = LatexReportCompiler::compile($tex);

        $presetSlug = preg_replace('/[^a-z0-9_-]/', '', strtolower((string) $summary['period']['preset'])) ?: 'report';
        $fromSlug = preg_replace('/[^0-9-]/', '', (string) $summary['period']['from']);
        $toSlug = preg_replace('/[^0-9-]/', '', (string) $summary['period']['to']);
        $slug = 'clinic-summary-' . $presetSlug
            . ($fromSlug !== '' && $toSlug !== '' ? '_' . $fromSlug . '_' . $toSlug : '')
            . '.pdf';

        return ['pdf' => $pdf, 'filename' => $slug];
    }

    /**
     * Validated, Manila-formatted encounter certificate data shared by PDF and print-fallback views.
     *
     * @return array<string, mixed>
     */
    public function buildEncounterCertificateData(EncounterService $encounterService, int $encounterId, string $signerName): array
    {
        $details = $encounterService->getEncounterDetails($encounterId);
        $enc = $details['encounter'] ?? [];
        if (! in_array((string) ($enc['status'] ?? ''), ['completed', 'referred'], true)) {
            throw new \RuntimeException('Medical certificates can only be issued for sealed encounters.', 409);
        }

        $p = $details['patient'] ?? [];
        $treat = $details['treatment'] ?? [];
        $fullName = trim(((string) ($p['last_name'] ?? '')) . ', ' . ((string) ($p['first_name'] ?? '')) . ' ' . ((string) ($p['middle_name'] ?? '')));
        $visitTime = ClinicMedicalCertificateLatex::formatManilaTimestamp((string) ($enc['visited_at'] ?? $enc['started_at'] ?? ''));
        $resolvedSigner = (string) ($details['attending_display_name'] ?? $details['attending_user_name'] ?? $signerName);
        if (trim($resolvedSigner) === '') {
            $resolvedSigner = $signerName;
        }
        $disposition = ucwords(str_replace('_', ' ', (string) ($enc['disposition'] ?? 'discharged')));
        $notes = trim((string) ($enc['disposition_notes'] ?? ''));

        return [
            'details'          => $details,
            'title'            => 'Medical Certificate · CLINIC-ENC-' . $encounterId,
            'heading'          => 'Medical Consultation Certificate',
            'referenceCode'    => 'CLINIC-ENC-' . $encounterId,
            'fullName'         => $fullName,
            'misId'            => (string) ($p['mis_id'] ?? '--'),
            'introHtml'        => 'This is to certify that <strong>' . esc($fullName) . '</strong> (University ID: <strong>' . esc((string) ($p['mis_id'] ?? '--')) . '</strong>) was seen and evaluated at the Foundation University Clinic.',
            'rows'             => [
                'Reference No.'               => 'CLINIC-ENC-' . $encounterId,
                'Visit Date / Time (Manila)'  => $visitTime,
                'Chief Complaint'             => (string) ($enc['chief_complaint'] ?? 'Consultation'),
                'Clinical Impression'         => (string) ($treat['diagnosis'] ?? 'Clinically evaluated at University Clinic'),
                'Disposition / Recommendation' => $disposition . ' — ' . ($notes !== '' ? $notes : 'Advised rest / medical follow-up as indicated.'),
            ],
            'signerName'       => $resolvedSigner,
            'signerTitle'      => 'University Clinic Personnel / Attending Clinician',
            'verificationNote' => 'This certificate reflects sealed clinical encounter record #' . $encounterId . ' and is intended for academic excuse or return-to-class verification.',
        ];
    }

    /**
     * @return array{pdf: string, filename: string}
     */
    public function compileEncounterCertificate(EncounterService $encounterService, int $encounterId, string $signerName): array
    {
        $data = $this->buildEncounterCertificateData($encounterService, $encounterId, $signerName);
        $tex = ClinicMedicalCertificateLatex::forEncounter($data['details'], $data['signerName']);
        $pdf = LatexReportCompiler::compile($tex);

        return ['pdf' => $pdf, 'filename' => 'clinic-certificate-enc-' . $encounterId . '.pdf'];
    }

    /**
     * Validated clearance certificate data shared by PDF and print-fallback views.
     *
     * @return array<string, mixed>
     */
    public function buildClearanceCertificateData(int $clearanceId, string $signerName): array
    {
        $clrBuilder = $this->db->table('clinic_cases c')
            ->select('c.*, u.username AS cleared_by_name, p_staff.first_name AS cleared_first, p_staff.last_name AS cleared_last')
            ->join('user_accounts u', 'u.id = c.cleared_by_user_id AND u.branch_id = c.branch_id', 'left')
            ->join('university_users p_staff', 'p_staff.id = u.person_id AND p_staff.branch_id = u.branch_id AND p_staff.deleted_at IS NULL', 'left')
            ->where('c.branch_id', CurrentBranch::id())
            ->where('c.id', $clearanceId)
            ->where('c.deleted_at', null);
        if (\App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'case_type', 'clinic_cases')) {
            $clrBuilder->where('c.case_type', 'enrollment_clearance');
        }
        $clearance = $clrBuilder->get()->getRowArray();
        if ($clearance === null) {
            throw new InvalidArgumentException('Clearance record not found.', 404);
        }

        $person = $this->personModel->scoped()->find((int) $clearance['person_id']);
        if ($person === null) {
            throw new InvalidArgumentException('Patient not found.', 404);
        }

        $fullName = trim(((string) ($person['last_name'] ?? '')) . ', ' . ((string) ($person['first_name'] ?? '')) . ' ' . ((string) ($person['middle_name'] ?? '')));
        $staffFull = trim(((string) ($clearance['cleared_first'] ?? '')) . ' ' . ((string) ($clearance['cleared_last'] ?? '')));
        $resolvedSigner = $staffFull !== '' ? $staffFull : ((string) ($clearance['cleared_by_name'] ?? '') !== '' ? (string) $clearance['cleared_by_name'] : $signerName);
        $clearance['cleared_by_display_name'] = $resolvedSigner;
        $statusLabel = strtoupper(str_replace('_', ' ', (string) ($clearance['clearance_status'] ?? 'pending')));

        return [
            'person'           => $person,
            'clearance'        => $clearance,
            'title'            => 'Health Clearance · CLINIC-CLR-' . $clearanceId,
            'heading'          => 'Annual / Enrollment Health Clearance',
            'referenceCode'    => 'CLINIC-CLR-' . $clearanceId,
            'fullName'         => $fullName,
            'misId'            => (string) ($person['mis_id'] ?? '--'),
            'introHtml'        => 'This is to certify the University Clinic health examination record of <strong>' . esc($fullName) . '</strong> (University ID: <strong>' . esc((string) ($person['mis_id'] ?? '--')) . '</strong>).',
            'rows'             => [
                'Clearance Ref.'      => 'CLINIC-CLR-' . $clearanceId,
                'School Year / Term'  => (string) ($clearance['school_year'] ?? '') . ' (' . (string) ($clearance['semester'] ?? '') . ')',
                'Clearance Status'    => $statusLabel,
                'Remarks'             => (string) ($clearance['remarks'] ?? 'Required enrollment health examination and laboratories reviewed.'),
            ],
            'signerName'       => $resolvedSigner,
            'signerTitle'      => 'University Clinic Health Officer / Attending Nurse',
            'verificationNote' => 'Issued for University enrollment and annual health clearance verification.',
        ];
    }

    /**
     * @return array{pdf: string, filename: string}
     */
    public function compileClearanceCertificate(int $clearanceId, string $signerName): array
    {
        $data = $this->buildClearanceCertificateData($clearanceId, $signerName);
        $tex = ClinicMedicalCertificateLatex::forClearance($data['person'], $data['clearance'], $data['signerName']);
        $pdf = LatexReportCompiler::compile($tex);

        return ['pdf' => $pdf, 'filename' => 'clinic-clearance-' . $clearanceId . '.pdf'];
    }

    /**
     * Validated return-to-class isolation clearance certificate data (RA 10173: omits raw diagnosis).
     *
     * @return array<string, mixed>
     */
    public function buildIsolationClearanceCertificateData(int $caseId, string $signerName): array
    {
        $tenantId = CurrentBranch::id();
        $isoBuilder = $this->db->table('clinic_cases c')
            ->select('c.*, u.username AS cleared_by_name, p_staff.first_name AS cleared_first, p_staff.last_name AS cleared_last')
            ->join('user_accounts u', 'u.id = c.cleared_by_user_id AND u.branch_id = c.branch_id', 'left')
            ->join('university_users p_staff', 'p_staff.id = u.person_id AND p_staff.branch_id = u.branch_id AND p_staff.deleted_at IS NULL', 'left')
            ->where('c.branch_id', $tenantId)
            ->where('c.id', $caseId)
            ->where('c.deleted_at', null);
        if (\App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'case_type', 'clinic_cases')) {
            $isoBuilder->where('c.case_type', 'isolation');
        }
        $rawCase = $isoBuilder->get()->getRowArray();
        if ($rawCase === null) {
            throw new InvalidArgumentException('Isolation case not found.', 404);
        }
        if ((string) ($rawCase['clearance_status'] ?? '') !== 'cleared') {
            throw new \RuntimeException('Return-to-campus clearance slips can only be issued after the case is marked Cleared.', 409);
        }
        $case = IsolationTrackingService::decryptRow($rawCase, $tenantId);

        $person = $this->personModel->scoped()->find((int) $case['person_id']);
        if ($person === null) {
            throw new InvalidArgumentException('Patient not found.', 404);
        }

        $fmtDate = static function (?string $iso): string {
            $raw = trim((string) $iso);
            if ($raw === '') {
                return '--';
            }
            try {
                return (new \DateTimeImmutable($raw, new \DateTimeZone('Asia/Manila')))->format('M j, Y');
            } catch (\Throwable) {
                return $raw;
            }
        };

        $fullName = trim(((string) ($person['last_name'] ?? '')) . ', ' . ((string) ($person['first_name'] ?? '')) . ' ' . ((string) ($person['middle_name'] ?? '')));
        $staffFull = trim(((string) ($case['cleared_first'] ?? '')) . ' ' . ((string) ($case['cleared_last'] ?? '')));
        $resolvedSigner = $staffFull !== '' ? $staffFull : ((string) ($case['cleared_by_name'] ?? '') !== '' ? (string) $case['cleared_by_name'] : $signerName);
        $case['cleared_by_display_name'] = $resolvedSigner;
        $days = max(1, (int) ($case['isolation_days'] ?? 1));
        $windowLabel = $fmtDate((string) ($case['isolation_start_date'] ?? '')) . ' to ' . $fmtDate((string) ($case['isolation_end_date'] ?? '')) . ' (' . $days . ($days === 1 ? ' day' : ' days') . ')';
        $notes = trim((string) ($case['notes'] ?? ''));

        return [
            'person'           => $person,
            'case'             => $case,
            'title'            => 'Return-to-Campus Clearance · CLINIC-ISO-' . $caseId,
            'heading'          => 'Return-to-Class / Work Medical Clearance',
            'referenceCode'    => 'CLINIC-ISO-' . $caseId,
            'fullName'         => $fullName,
            'misId'            => (string) ($person['mis_id'] ?? '--'),
            'introHtml'        => 'This is to certify that <strong>' . esc($fullName) . '</strong> (University ID: <strong>' . esc((string) ($person['mis_id'] ?? '--')) . '</strong>) has completed the required University Clinic monitoring period and is <strong>CLEARED TO RETURN TO CLASS / WORK</strong>.',
            'rows'             => [
                'Clearance Ref.'           => 'CLINIC-ISO-' . $caseId,
                'Monitoring Window'        => $windowLabel,
                'Clearance Status'         => 'CLEARED TO RETURN TO CLASS / WORK',
                'Cleared Date / Time'      => ClinicMedicalCertificateLatex::formatManilaTimestamp((string) ($case['cleared_at'] ?? '')),
                'Clinical Clearance Notes' => $notes !== '' ? $notes : 'Isolation period completed and clinically cleared to resume campus activities.',
            ],
            'signerName'       => $resolvedSigner,
            'signerTitle'      => 'University Clinic Health Officer / Attending Clinician',
            'verificationNote' => 'Issued for academic/work return-to-campus clearance verification. Specific diagnosis details are omitted to safeguard patient privacy under RA 10173.',
        ];
    }

    /**
     * @return array{pdf: string, filename: string}
     */
    public function compileIsolationClearanceCertificate(int $caseId, string $signerName): array
    {
        $data = $this->buildIsolationClearanceCertificateData($caseId, $signerName);
        $tex = ClinicMedicalCertificateLatex::forIsolationClearance($data['person'], $data['case'], $data['signerName']);
        $pdf = LatexReportCompiler::compile($tex);

        return ['pdf' => $pdf, 'filename' => 'clinic-isolation-clearance-' . $caseId . '.pdf'];
    }
}
