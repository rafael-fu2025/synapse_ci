<?php

declare(strict_types=1);

namespace App\Services\Guidance;

use App\Libraries\TablePage;
use App\Models\GuidanceEpisodeModel;
use App\Services\Database\SchemaCapabilities;
use App\Services\Logging\SafeExceptionLogger;
use CodeIgniter\Database\BaseConnection;
use Config\Database;

/**
 * Hydrates secondary context panels for the Guidance Case Workspace view with explicit,
 * structured degradation logging (extracted from GuidanceController::caseView).
 */
final class GuidanceCaseViewAssembler
{
    private BaseConnection $db;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? Database::connect();
    }

    /**
     * @param array<string, mixed> $case
     * @param array<string, mixed> $actor
     * @return array<string, mixed>
     */
    public function assemble(int $caseId, int $tenantId, array $case, array $actor, TablePage $formsPage): array
    {
        $clinicalHistory = [
            'controlled_forms'     => [],
            'formsPagination'      => $formsPage->metadata(0, 0),
            'interviews'           => [],
            'contact_forms'        => [],
            'contact_sheets'       => [],
            'legacy_session_notes' => [],
            'timeline'             => [],
        ];
        try {
            $clinicalHistory = (new GuidanceClinicalFormService())->getClinicalHistoryForCase($caseId, $tenantId, $actor, $formsPage);
        } catch (\Throwable $error) {
            // Keep case workspace accessible even if clinical forms history is unavailable.
            SafeExceptionLogger::log($error, 'guidance.case.clinical_history', [
                'case_id'   => $caseId,
                'branch_id' => $tenantId,
            ], 'warning');
        }

        $episode = null;
        if (SchemaCapabilities::tableExists($this->db, 'guidance_episodes')) {
            try {
                $episode = (new GuidanceEpisodeModel($this->db))->scoped($tenantId)
                    ->where('case_id', $caseId)
                    ->orderBy('id', 'DESC')
                    ->first();
            } catch (\Throwable $error) {
                SafeExceptionLogger::log($error, 'guidance.case.episode', [
                    'case_id'   => $caseId,
                    'branch_id' => $tenantId,
                ], 'warning');
                $episode = null;
            }
        }

        $assignments = [];
        $transfers = [];
        if (SchemaCapabilities::tableExists($this->db, 'guidance_case_assignments')) {
            try {
                $transferService = new GuidanceTransferService();
                $assignments = $transferService->getAssignmentHistory($caseId, $tenantId);
                if (SchemaCapabilities::tableExists($this->db, 'guidance_case_transfers')
                    || SchemaCapabilities::fieldExists($this->db, 'transfer_type', 'guidance_case_assignments')) {
                    $transfers = $transferService->getCaseTransfers($caseId, $tenantId);
                }
            } catch (\Throwable $error) {
                SafeExceptionLogger::log($error, 'guidance.case.assignments_transfers', [
                    'case_id'   => $caseId,
                    'branch_id' => $tenantId,
                ], 'warning');
                $assignments = [];
                $transfers = [];
            }
        }

        $safetyHistory = null;
        $safetyHistoryUnavailable = false;
        if (SchemaCapabilities::tableExists($this->db, 'guidance_safety_assessments')) {
            try {
                $safetyHistory = (new GuidanceSafetyService())->getSafetyHistory((int) $case['person_id'], $actor);
            } catch (\Throwable $error) {
                // A silently empty safety history in a counselling case view reads as "no risk
                // recorded", which is the opposite of what a failed fetch means (CWE-390).
                SafeExceptionLogger::log($error, 'guidance.case.safety_history', [
                    'case_id'   => $caseId,
                    'branch_id' => $tenantId,
                ]);
                $safetyHistory = null;
                $safetyHistoryUnavailable = true;
            }
        }

        $practitionerProfile = null;
        $canFinalizeDirectly = false;
        $hasEligibleClinicalProfile = false;
        if (SchemaCapabilities::tableExists($this->db, 'unit_staff')) {
            try {
                $practitionerService = new GuidancePractitionerService();
                $practitionerProfile = $practitionerService->getPractitionerProfile((int) $actor['id'], $tenantId);
                $canFinalizeDirectly = $practitionerService->canFinalizeDirectly((int) $actor['id'], $tenantId);
                $hasEligibleClinicalProfile = $practitionerProfile !== null
                    && ($practitionerProfile['professional_standing'] ?? '') === 'active'
                    && (int) ($practitionerProfile['is_active'] ?? 0) === 1
                    && in_array((string) ($practitionerProfile['credential_tier'] ?? ''), ['counselor_associate', 'licensed_counselor', 'guidance_supervisor'], true)
                    && (empty($practitionerProfile['credential_expiry']) || (string) $practitionerProfile['credential_expiry'] >= \App\Services\Scheduling\SchedulingClock::today());
            } catch (\Throwable $error) {
                SafeExceptionLogger::log($error, 'guidance.case.practitioner_profile', [
                    'case_id'   => $caseId,
                    'branch_id' => $tenantId,
                ], 'warning');
                $practitionerProfile = null;
                $canFinalizeDirectly = false;
                $hasEligibleClinicalProfile = false;
            }
        }

        $counselorRows = [];
        $userDirectory = [];
        try {
            $counselorRows = $this->db->table('user_accounts u')
                ->select('u.id, u.username, u.role, p.first_name, p.last_name')
                ->join('university_users p', 'p.id = u.person_id AND p.branch_id = u.branch_id AND p.deleted_at IS NULL', 'left')
                ->where('u.branch_id', $tenantId)
                ->where('u.deleted_at', null)
                ->where('u.status', 'active')
                ->whereIn('u.role', ['counsellor', 'guidance_supervisor', 'guidance_admin'])
                ->orderBy('p.last_name', 'ASC')
                ->orderBy('u.username', 'ASC')
                ->get()->getResultArray();

            foreach ($this->db->table('user_accounts u')
                ->select('u.id, u.username, p.first_name, p.last_name')
                ->join('university_users p', 'p.id = u.person_id AND p.branch_id = u.branch_id', 'left')
                ->where('u.branch_id', $tenantId)
                ->get()->getResultArray() as $uRow) {
                $full = trim(($uRow['first_name'] ?? '') . ' ' . ($uRow['last_name'] ?? ''));
                $userDirectory[(int) $uRow['id']] = $full !== '' ? $full : (string) ($uRow['username'] ?? 'Staff #' . $uRow['id']);
            }
        } catch (\Throwable $error) {
            SafeExceptionLogger::log($error, 'guidance.case.counselor_directory', [
                'case_id'   => $caseId,
                'branch_id' => $tenantId,
            ], 'warning');
            $counselorRows = [];
            $userDirectory = [];
        }

        $practitionerDirectory = [];
        try {
            $practitionerDirectory = (new GuidancePractitionerService(db: $this->db))->getPractitionerDirectory($tenantId);
        } catch (\Throwable $error) {
            SafeExceptionLogger::log($error, 'guidance.case.practitioner_directory', [
                'case_id'   => $caseId,
                'branch_id' => $tenantId,
            ], 'warning');
            $practitionerDirectory = [];
        }

        $isConsultationPartner = false;
        $canWriteCasePolicy = false;
        try {
            $accessPolicy = new GuidanceAccessPolicy(db: $this->db);
            $isConsultationPartner = $accessPolicy->isConsultationPartner($case, $actor);
            $canWriteCasePolicy = !$isConsultationPartner
                && (($actor['role'] ?? '') === 'superadmin' || in_array('guidance.cases.write', $actor['permissions'] ?? [], true))
                && $accessPolicy->canWriteCase($case, $actor);
        } catch (\Throwable $error) {
            // Defaulting to false silently removes a legitimate access path; the fault must be
            // distinguishable from "not a consultation partner" (CWE-390).
            SafeExceptionLogger::log($error, 'guidance.case.consultation_partner', [
                'case_id'   => $caseId,
                'branch_id' => $tenantId,
            ], 'warning');
            $isConsultationPartner = false;
            $canWriteCasePolicy = false;
        }

        return [
            'clinicalHistory'            => $clinicalHistory,
            'episode'                    => $episode,
            'assignments'                => $assignments,
            'transfers'                  => $transfers,
            'safetyHistory'              => $safetyHistory,
            'safetyHistoryUnavailable'   => $safetyHistoryUnavailable,
            'practitionerProfile'        => $practitionerProfile,
            'practitionerDirectory'      => $practitionerDirectory,
            'canFinalizeDirectly'        => $canFinalizeDirectly,
            'hasEligibleClinicalProfile' => $hasEligibleClinicalProfile,
            'isConsultationPartner'      => $isConsultationPartner,
            'canWriteCasePolicy'         => $canWriteCasePolicy,
            'counselors'                 => $counselorRows,
            'userDirectory'              => $userDirectory,
        ];
    }
}
