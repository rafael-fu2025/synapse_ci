<?php

declare(strict_types=1);

namespace App\Services\Clinic;

use App\Models\PersonModel;
use App\Services\CurrentTenant;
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
     * @return array{pdf: string, filename: string}
     */
    public function compileEncounterCertificate(EncounterService $encounterService, int $encounterId, string $signerName): array
    {
        $details = $encounterService->getEncounterDetails($encounterId);
        $tex = ClinicMedicalCertificateLatex::forEncounter($details, $signerName);
        $pdf = LatexReportCompiler::compile($tex);

        return ['pdf' => $pdf, 'filename' => 'clinic-certificate-enc-' . $encounterId . '.pdf'];
    }

    /**
     * @return array{pdf: string, filename: string}
     */
    public function compileClearanceCertificate(int $clearanceId, string $signerName): array
    {
        $clearance = $this->db->table('clinic_enrollment_clearances c')
            ->select('c.*, u.username AS cleared_by_name')
            ->join('users u', 'u.id = c.cleared_by_user_id AND u.tenant_id = c.tenant_id', 'left')
            ->where('c.tenant_id', CurrentTenant::id())
            ->where('c.id', $clearanceId)
            ->where('c.deleted_at', null)
            ->get()
            ->getRowArray();
        if ($clearance === null) {
            throw new InvalidArgumentException('Clearance record not found.', 404);
        }

        $person = $this->personModel->scoped()->find((int) $clearance['person_id']);
        if ($person === null) {
            throw new InvalidArgumentException('Patient not found.', 404);
        }

        $tex = ClinicMedicalCertificateLatex::forClearance($person, $clearance, $signerName);
        $pdf = LatexReportCompiler::compile($tex);

        return ['pdf' => $pdf, 'filename' => 'clinic-clearance-' . $clearanceId . '.pdf'];
    }
}
