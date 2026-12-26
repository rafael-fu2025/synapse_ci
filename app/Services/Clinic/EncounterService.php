<?php

declare(strict_types=1);

namespace App\Services\Clinic;

use App\Models\ClinicDispensationModel;
use App\Models\ClinicEncounterAddendumModel;
use App\Models\ClinicEncounterModel;
use App\Models\ClinicLabResultModel;
use App\Models\ClinicMedicineBatchModel;
use App\Models\ClinicMedicineModel;
use App\Models\ClinicTreatmentModel;
use App\Models\ClinicVitalsModel;
use App\Models\PersonModel;
use App\Services\CurrentBranch;
use App\Services\Scheduling\QueueService;

final class EncounterService
{
    private ClinicEncounterModel $encounterModel;
    private ClinicVitalsModel $vitalsModel;
    private ClinicTreatmentModel $treatmentModel;
    private ClinicMedicineModel $medicineModel;
    private ClinicMedicineBatchModel $batchModel;
    private ClinicDispensationModel $dispensationModel;
    private PersonModel $personModel;
    private QueueService $queueService;
    private \CodeIgniter\Database\BaseConnection $db;

    public const VITAL_BOUNDS = [
        'bp_systolic' => [30, 300, true], 'bp_diastolic' => [10, 200, true],
        'pulse_bpm' => [20, 300, true], 'temp_c' => [25, 45, false],
        'spo2_pct' => [0, 100, true], 'weight_kg' => [0.1, 500, false],
        'height_cm' => [10, 300, false],
    ];
    public const TEXT_LIMITS = [
        'chief_complaint' => 255, 'diagnosis' => 255,
        'assessment_notes' => 10000, 'treatment_plan' => 10000,
        'services_rendered' => 10000, 'disposition_notes' => 10000,
        'allergies' => 1000,
    ];
    public const VALID_BLOOD_TYPES = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];
    public const STRUCTURED_COMPLAINT_LIMITS = ['complaint_category' => 64, 'complaint_qualifier' => 120];
    public const DISPOSITIONS = ['discharged', 'admitted', 'referred_to_guidance', 'sent_home', 'sent_home_isolation', 'referred_to_hospital'];
    public const ADDENDUM_TYPES = ['lab_followup', 'clinical_note', 'time_correction'];

    public const COMPLAINT_CATALOG = [
        'headache' => ['label' => 'Headache', 'qualifiers' => ['Frontal', 'Temporal / Side', 'Occipital / Back', 'Radiating to Neck / Shoulder', 'Generalized']],
        'fever' => ['label' => 'Fever', 'qualifiers' => ['Low-grade', 'High-grade', 'With chills', 'Persistent (>2 days)']],
        'dizziness' => ['label' => 'Dizziness', 'qualifiers' => ['Lightheadedness', 'Vertigo / Spinning', 'Syncope / Near-fainting']],
        'abdominal pain' => ['label' => 'Abdominal Pain', 'qualifiers' => ['Epigastric / Upper', 'Periumbilical', 'Lower Abdominal', 'Crampy / Colicky']],
        'cough' => ['label' => 'Cough', 'qualifiers' => ['Dry Cough', 'Productive / With Phlegm', 'Persistent (>1 week)']],
        'colds' => ['label' => 'Colds / Nasal Congestion', 'qualifiers' => ['Nasal Congestion', 'Runny Nose / Rhinorrhea', 'With Sore Throat']],
        'toothache' => ['label' => 'Toothache / Dental', 'qualifiers' => ['Molar / Jaw', 'Swollen Gum', 'Post-extraction']],
        'injury' => ['label' => 'Injury / Wound', 'qualifiers' => ['Abrasion / Scrape', 'Laceration / Cut', 'Sprain / Strain', 'Burn / Scald', 'Contusion / Bruise']],
        'nausea' => ['label' => 'Nausea', 'qualifiers' => ['Post-meal', 'Motion / Morning', 'With Dizziness']],
        'vomiting' => ['label' => 'Vomiting', 'qualifiers' => ['Acute / Recurrent', 'With Loose Stools']],
        'menstrual cramps' => ['label' => 'Menstrual Cramps', 'qualifiers' => ['Mild', 'Moderate', 'Severe / Rest Advised']],
        'checkup' => ['label' => 'Checkup / Clearance', 'qualifiers' => ['Enrollment Medical Exam', 'Return-to-Class Clearance', 'OJT / Athletic Clearance', 'Follow-up Checkup']],
        'communicable' => ['label' => 'Suspected Communicable / Rash', 'qualifiers' => ['Chickenpox / Vesicular Rash', 'Measles-like Rash', 'Suspected Dengue', 'COVID-19 / ILI', 'Other Contagious']],
        'other' => ['label' => 'Other Complaint (Specify)', 'qualifiers' => []],
    ];

    public function __construct(
        ?ClinicEncounterModel $encounterModel = null,
        ?ClinicVitalsModel $vitalsModel = null,
        ?ClinicTreatmentModel $treatmentModel = null,
        ?ClinicMedicineModel $medicineModel = null,
        ?ClinicMedicineBatchModel $batchModel = null,
        ?ClinicDispensationModel $dispensationModel = null,
        ?PersonModel $personModel = null,
        ?QueueService $queueService = null,
        ?\CodeIgniter\Database\BaseConnection $db = null
    ) {
        $this->db = $db ?? \Config\Database::connect();
        $this->encounterModel = $encounterModel ?? new ClinicEncounterModel($this->db);
        $this->vitalsModel = $vitalsModel ?? new ClinicVitalsModel($this->db);
        $this->treatmentModel = $treatmentModel ?? new ClinicTreatmentModel($this->db);
        $this->medicineModel = $medicineModel ?? new ClinicMedicineModel($this->db);
        $this->batchModel = $batchModel ?? new ClinicMedicineBatchModel($this->db);
        $this->dispensationModel = $dispensationModel ?? new ClinicDispensationModel($this->db);
        $this->personModel = $personModel ?? new PersonModel($this->db);
        $this->queueService = $queueService ?? new QueueService(db: $this->db);
    }

    /**
     * Start a new clinical encounter.
     *
     * @return array<string, mixed>
     */
    public function startEncounter(
        int $personId,
        int $attendingUserId,
        ?int $queueEntryId = null,
        ?int $appointmentId = null,
        ?string $chiefComplaint = null
    ): array {
        return $this->startEncounterIntake($personId, $attendingUserId, $queueEntryId, $appointmentId, $chiefComplaint);
    }

    /**
     * Start an encounter from a queue ticket.
     *
     * WebAccessFilter already requires the ticket to belong to today for
     * `clinic/encounters/start-for-ticket/{id}`. Repeating it here keeps the rule in the domain layer
     * so it does not depend on a path regex.
     *
     * This is deliberately a separate method rather than a guard inside startEncounter(): that method
     * is also the start-direct entry point, where the filter imposes no ticket-date rule, and it is
     * the retry path for an encounter opened on an earlier day. Adding the check there would impose a
     * NEW restriction on those flows rather than duplicating an existing one.
     *
     * @return array<string, mixed>
     */
    public function startEncounterForTicket(
        int $personId,
        int $attendingUserId,
        int $queueEntryId,
        ?int $appointmentId = null,
        ?string $chiefComplaint = null
    ): array {
        $ticket = $this->db->table('queue_entries')
            ->where('branch_id', CurrentBranch::id())
            ->where('unit', 'clinic')
            ->where('id', $queueEntryId)
            ->get()
            ->getRowArray();
        if ($ticket === null) {
            throw new \InvalidArgumentException('Queue ticket not found.', 404);
        }
        if ($ticket['queue_date'] !== \App\Services\Scheduling\SchedulingClock::today()) {
            throw new \RuntimeException('The queue ticket is not active today.', 409);
        }

        return $this->startEncounter($personId, $attendingUserId, $queueEntryId, $appointmentId, $chiefComplaint);
    }

    /**
     * Queue-free referral intake; the caller must commit or roll back the whole handoff.
     * No queue mutation or invalidation is permitted on this caller-owned path.
     */
    public function startReferralEncounter(int $personId, int $attendingUserId, ?string $chiefComplaint = null): array
    {
        if ($this->db->DBDriver !== 'MySQLi' || $this->db->transDepth !== 1 || !$this->db->transStatus()) {
            throw new \RuntimeException('Referral intake requires a healthy caller-owned transaction.', 409);
        }
        return $this->startEncounterIntake($personId, $attendingUserId, null, null, $chiefComplaint, true);
    }

    private function startEncounterIntake(
        int $personId,
        int $attendingUserId,
        ?int $queueEntryId,
        ?int $appointmentId,
        ?string $chiefComplaint,
        bool $callerOwned = false
    ): array {
        self::validateTexts(['chief_complaint' => $chiefComplaint]);
        if ($personId < 1 || $attendingUserId < 1 || ($queueEntryId !== null && $queueEntryId < 1)) {
            throw new \InvalidArgumentException('A patient, explicit actor and valid ticket are required.', 422);
        }
        $created = false;
        $operation = function () use ($personId, $attendingUserId, $queueEntryId, $appointmentId, $chiefComplaint, &$created): int {
            $db = $this->db;
            $tenant = CurrentBranch::id();
            // Serialize direct and queue starts even when no encounter exists yet.
            $person = $db->query('SELECT id FROM ' . $db->protectIdentifiers($db->prefixTable('university_users'))
                . ' WHERE branch_id=? AND id=? AND deleted_at IS NULL FOR UPDATE', [$tenant, $personId])->getRowArray();
            if ($person === null) {
                throw new \InvalidArgumentException('Patient not found.', 404);
            }
            if ($queueEntryId !== null) {
                $queueTable = $db->protectIdentifiers($db->prefixTable('queue_entries'));
                // No-show/check-in lock appointments before tickets. Discover linkage without
                // locking, then revalidate it after taking locks in that same order.
                $candidate = $db->query('SELECT * FROM ' . $queueTable
                    . ' WHERE branch_id=? AND id=? AND unit=?', [$tenant, $queueEntryId, 'clinic'])->getRowArray();
                if ($candidate === null || (int) $candidate['person_id'] !== $personId) {
                    throw new \InvalidArgumentException('Clinic ticket not found for this patient.', 404);
                }
                $linkedAppointmentId = empty($candidate['appointment_id']) ? null : (int) $candidate['appointment_id'];
                if ($appointmentId !== null && $appointmentId !== $linkedAppointmentId) {
                    throw new \RuntimeException('Ticket appointment changed. Reload before starting a visit.', 409);
                }
                $appointment = null;
                if ($linkedAppointmentId !== null) {
                    $appointment = $db->query('SELECT * FROM ' . $db->protectIdentifiers($db->prefixTable('appointments'))
                        . ' WHERE branch_id=? AND id=? AND unit=? AND deleted_at IS NULL FOR UPDATE',
                        [$tenant, $linkedAppointmentId, 'clinic'])->getRowArray();
                    if ($appointment === null || (int) $appointment['person_id'] !== $personId) {
                        throw new \RuntimeException('Linked Clinic appointment is unavailable for this patient.', 409);
                    }
                }
                $ticket = $db->query('SELECT * FROM ' . $queueTable
                    . ' WHERE branch_id=? AND id=? AND unit=? FOR UPDATE', [$tenant, $queueEntryId, 'clinic'])->getRowArray();
                if ($ticket === null || (int) $ticket['person_id'] !== $personId
                    || (empty($ticket['appointment_id']) ? null : (int) $ticket['appointment_id']) !== $linkedAppointmentId) {
                    throw new \RuntimeException('Ticket linkage changed. Reload before starting a visit.', 409);
                }
                $appointmentId = $linkedAppointmentId;
                $prior = $this->encounterModel->scoped()->where('queue_entry_id', $queueEntryId)->first();
                if ($prior !== null) {
                    if ((int) $prior['person_id'] !== $personId
                        || (empty($prior['appointment_id']) ? null : (int) $prior['appointment_id']) !== $appointmentId) {
                        throw new \RuntimeException('Ticket linkage differs from the existing visit.', 409);
                    }
                    return (int) $prior['id'];
                }
                if ($appointment !== null && $appointment['status'] !== 'checked_in') {
                    throw new \RuntimeException('Linked Clinic appointment is not checked in.', 409);
                }
                if (!in_array($ticket['status'], ['called', 'in_consultation'], true)) {
                    throw new \RuntimeException('Call this Clinic ticket before starting a visit.', 409);
                }
            } elseif ($appointmentId !== null) {
                throw new \InvalidArgumentException('Appointments must be started through their Clinic ticket.', 422);
            }
            $open = $this->encounterModel->scoped()->where('person_id', $personId)->where('status', 'in_progress')->first();
            if ($open !== null) {
                if ($queueEntryId !== null && (int) ($open['queue_entry_id'] ?? 0) !== $queueEntryId) {
                    $existingTicketId = (int) ($open['queue_entry_id'] ?? 0);
                    $existingTicketActive = false;
                    if ($existingTicketId > 0) {
                        $existingTicket = $db->query(
                            'SELECT status FROM ' . $queueTable . ' WHERE branch_id=? AND id=? AND unit=?',
                            [$tenant, $existingTicketId, 'clinic']
                        )->getRowArray();
                        $existingTicketActive = $existingTicket !== null
                            && in_array((string) ($existingTicket['status'] ?? ''), ['waiting', 'called', 'in_consultation'], true);
                    }
                    if ($existingTicketActive) {
                        throw new \RuntimeException('This patient already has an open visit. Resume it before starting another ticket.', 409);
                    }
                    // Seamlessly link this queue ticket to the patient's existing unlinked/orphaned open visit.
                    $linkUpdate = ['queue_entry_id' => $queueEntryId];
                    if ($appointmentId !== null && empty($open['appointment_id'])) {
                        $linkUpdate['appointment_id'] = $appointmentId;
                    }
                    $this->encounterModel->scoped()->update((int) $open['id'], $linkUpdate);
                    $this->queueService->startConsultation($queueEntryId, 'clinic');
                }
                return (int) $open['id'];
            }
            $now = gmdate('Y-m-d H:i:s');
            $encounterId = $this->encounterModel->insert([
                'branch_id'          => CurrentBranch::id(),
                'person_id'          => $personId,
                'attending_user_id'  => $attendingUserId,
                'encoded_by_user_id' => $attendingUserId,
                'appointment_id'     => $appointmentId,
                'queue_entry_id'     => $queueEntryId,
                'status'             => 'in_progress',
                'chief_complaint'    => $chiefComplaint,
                'started_at'         => $now,
                'visited_at'         => $now,
            ]);

            if ($encounterId === false || (int) $encounterId < 1) {
                throw new \RuntimeException('Could not create encounter.');
            }
            $created = true;
            // QueueService must join this connection's transaction, never commit independently.
            if ($queueEntryId !== null) {
                $this->queueService->startConsultation($queueEntryId, 'clinic');
            }
            return (int) $encounterId;
        };
        $encounterId = $callerOwned ? $operation() : $this->transaction($operation);
        if ($callerOwned && !$this->db->transStatus()) {
            throw new \RuntimeException('Referral intake transaction failed.', 409);
        }
        $package = $this->getEncounterDetails($encounterId);
        return $callerOwned ? $package + ['created' => $created] : $package;
    }

    /**
     * Record or update patient vitals for an encounter.
     * Automatically calculates BMI if height and weight are provided.
     *
     * @param array{
     *     bp_systolic?: ?int,
     *     bp_diastolic?: ?int,
     *     pulse_bpm?: ?int,
     *     temp_c?: ?float,
     *     spo2_pct?: ?int,
     *     weight_kg?: ?float,
     *     height_cm?: ?float
     * } $vitals
     * @return array<string, mixed>
     */
    public function recordVitals(int $encounterId, array $vitals, int $recordedByUserId): array
    {
        $vitals = self::validateVitals($vitals);
        return $this->transaction(function () use ($encounterId, $vitals, $recordedByUserId): array {
            $this->lockOpenEncounter($encounterId);
            if ($recordedByUserId < 1) {
                throw new \InvalidArgumentException('An explicit vitals recorder is required.', 422);
            }
            return $this->persistVitals($encounterId, $vitals, $recordedByUserId);
        });
    }

    /** The caller owns the transaction and holds the open encounter lock. */
    private function persistVitals(int $encounterId, array $vitals, int $recordedByUserId): array
    {
        $weight = $vitals['weight_kg'];
        $height = $vitals['height_cm'];
        $bmi = $weight !== null && $height !== null
            ? round($weight / (($height / 100.0) ** 2), 2) : null;
        $existing = $this->vitalsModel->findByEncounterId($encounterId);
        $data = $vitals + [
            'branch_id' => CurrentBranch::id(), 'encounter_id' => $encounterId,
            'bmi' => $bmi,
            'recorded_by_user_id' => $recordedByUserId,
            'recorded_at' => date('Y-m-d H:i:s'),
        ];
        $saved = $existing !== null
            ? $this->vitalsModel->scoped()->update($existing['id'], $data)
            : $this->vitalsModel->insert($data);
        if ($saved === false) {
            throw new \RuntimeException('Could not save vitals.');
        }
        return $this->vitalsModel->findByEncounterId($encounterId) ?? $data;
    }

    /**
     * Record chief complaint, clinical assessment, and treatment plan.
     */
    public function recordAssessment(
        int $encounterId,
        ?string $chiefComplaint = null,
        ?string $assessmentNotes = null,
        ?string $diagnosis = null,
        ?string $treatmentPlan = null,
        ?string $servicesRendered = null,
        ?string $complaintCategory = null,
        ?string $complaintQualifier = null,
        ?string $visitedAt = null
    ): array {
        self::validateTexts([
            'chief_complaint' => $chiefComplaint, 'complaint_category' => $complaintCategory,
            'complaint_qualifier' => $complaintQualifier, 'assessment_notes' => $assessmentNotes,
            'diagnosis' => $diagnosis, 'treatment_plan' => $treatmentPlan, 'services_rendered' => $servicesRendered,
        ]);
        $normalized = self::normalizeStructuredComplaint([
            'chief_complaint' => $chiefComplaint,
            'complaint_category' => $complaintCategory,
            'complaint_qualifier' => $complaintQualifier,
        ]);
        $visitedUtc = $visitedAt !== null && trim($visitedAt) !== '' ? self::parseVisitedAt($visitedAt) : null;

        return $this->transaction(function () use ($encounterId, $normalized, $assessmentNotes, $diagnosis, $treatmentPlan, $servicesRendered, $visitedUtc): array {
            $this->lockOpenEncounter($encounterId);
            $encounterUpdates = $normalized;
            if ($assessmentNotes !== null) {
                $encounterUpdates['assessment_notes'] = trim($assessmentNotes);
            }
            if ($visitedUtc !== null) {
                $encounterUpdates['visited_at'] = $visitedUtc;
            }
            if ($encounterUpdates !== [] && !$this->encounterModel->scoped()->update($encounterId, $encounterUpdates)) {
                throw new \RuntimeException('Could not save assessment.');
            }

            // Upsert treatment record
            $treatmentData = [
                'branch_id'         => CurrentBranch::id(),
                'encounter_id'      => $encounterId,
                'diagnosis'         => $diagnosis ? trim($diagnosis) : null,
                'treatment_plan'    => $treatmentPlan ? trim($treatmentPlan) : null,
                'services_rendered' => $servicesRendered ? trim($servicesRendered) : null,
            ];

            $this->persistTreatment($encounterId, $treatmentData);

            return $this->getEncounterDetails($encounterId);
        });
    }

    /**
     * @deprecated Use InventoryService::dispense() with an explicit actor and idempotency key.
     * Compatibility adapter for legacy integrations; stock logic lives exclusively in InventoryService.
     *
     * Dispense medicine using FEFO (First-Expired, First-Out).
     * Automatically allocates from the earliest-expiring batch first and adjusts inventory stock.
     *
     * @return array<int, array<string, mixed>> Created dispensation records
     */
    public function dispenseMedicine(
        int $encounterId,
        int $medicineId,
        mixed $requestedQuantity,
        ?string $instructions = null,
        int $dispensedByUserId = 0,
        ?string $idempotencyKey = null
    ): array {
        if ($dispensedByUserId <= 0 || $idempotencyKey === null || $idempotencyKey === '') {
            throw new \InvalidArgumentException('Dispensing requires an explicit actor and idempotency key.', 422);
        }
        return (new InventoryService($this->db))->dispense($encounterId, $medicineId, $requestedQuantity, $instructions, $dispensedByUserId, $idempotencyKey)['allocations'];
    }

    /**
     * Complete an encounter with final outcome and disposition.
     * Optional flat pending fields are patched under the completion lock before sealing.
     * Submitting chief_complaint opts into the aggregate UI requirement that it be nonempty.
     */
    public function completeEncounter(
        int $encounterId,
        string $disposition,
        ?string $dispositionNotes = null,
        ?string $followUpDate = null,
        ?array $pendingDraft = null,
        ?int $recordedByUserId = null,
        ?callable $withinTransaction = null
    ): array {
        if ($pendingDraft !== null) {
            $pendingDraft = self::normalizeDraft($pendingDraft);
            if (array_key_exists('disposition', $pendingDraft)) {
                $disposition = $pendingDraft['disposition'] ?? '';
            }
            self::assertDraftRecorder($pendingDraft, $recordedByUserId);
        }
        if (!in_array($disposition, self::DISPOSITIONS, true)) {
            throw new \InvalidArgumentException('Invalid clinical disposition.', 422);
        }
        self::validateTexts(['disposition_notes' => $dispositionNotes]);
        if ($followUpDate !== null && $followUpDate !== '') {
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $followUpDate);
            if ($date === false || $date->format('Y-m-d') !== $followUpDate) {
                throw new \InvalidArgumentException('Follow-up date must be a valid YYYY-MM-DD date.', 422);
            }
        }
        $db = $this->db;
        // Completion and dispensing serialize on the same encounter row, before inventory locks.
        if ($db->transDepth !== 0) {
            throw new \RuntimeException('Encounter completion cannot nest transactions.');
        }
        $db->resetTransStatus();
        if ($db->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED') === false || !$db->transBegin()) {
            throw new \RuntimeException('Could not begin encounter completion.');
        }
        $queueHints = [];
        try {
            $encounter = $db->query('SELECT * FROM ' . $db->protectIdentifiers($db->prefixTable('patient_charts')) . ' WHERE branch_id=? AND id=? AND deleted_at IS NULL FOR UPDATE', [CurrentBranch::id(), $encounterId])->getRowArray();
            if ($encounter !== null) {
                $encounter = \App\Services\Crypto\EncryptionService::decryptRowFields(
                    $encounter,
                    'patient_charts',
                    \App\Models\ClinicEncounterModel::ENCRYPTED_COLUMNS,
                    'person_id',
                    CurrentBranch::id()
                );
            }
            if ($encounter === null) {
                throw new \InvalidArgumentException("Encounter ID {$encounterId} not found.");
            }
            if ($encounter['status'] !== 'in_progress') {
                throw new \RuntimeException('Encounter is no longer open.', 409);
            }

            if ($pendingDraft !== null) {
                $this->persistDraft($encounterId, $pendingDraft, $recordedByUserId, (int) ($encounter['person_id'] ?? 0));
                $dispositionNotes = array_key_exists('disposition_notes', $pendingDraft)
                    ? $pendingDraft['disposition_notes'] : ($dispositionNotes ?? $encounter['disposition_notes'] ?? null);
                $followUpDate = array_key_exists('follow_up_date', $pendingDraft)
                    ? $pendingDraft['follow_up_date'] : ($followUpDate ?? $encounter['follow_up_date'] ?? null);
            }
            $now = gmdate('Y-m-d H:i:s');
            $status = ($disposition === 'referred_to_guidance') ? 'referred' : 'completed';
            $completionData = [
                'status'            => $status,
                'disposition'       => $disposition,
                'disposition_notes' => $dispositionNotes !== null && trim($dispositionNotes) !== '' ? trim($dispositionNotes) : null,
                'follow_up_date'    => !empty($followUpDate) ? $followUpDate : null,
                'completed_at'      => $now,
            ];
            if ($recordedByUserId !== null && $recordedByUserId > 0) {
                $completionData['attending_user_id'] = $recordedByUserId;
            }
            if (!$this->encounterModel->scoped()->update($encounterId, $completionData)) {
                throw new \RuntimeException('Could not update encounter.');
            }

            if (!empty($encounter['queue_entry_id'])) {
                $this->queueService->captureInvalidations(
                    fn () => $this->queueService->completeConsultation((int) $encounter['queue_entry_id'], 'clinic'),
                    $queueHints,
                );
            }
            if ($withinTransaction !== null) {
                $withinTransaction($encounter);
            }
            if (!$db->transStatus() || !$db->transCommit()) {
                throw new \RuntimeException('Could not complete encounter.');
            }
        } catch (\Throwable $e) {
            $db->transRollback();
            $db->resetTransStatus();
            throw $e;
        }
        $this->queueService->publishCommittedInvalidations($queueHints);
        \App\Services\DashboardCache::forgetClinic();
        return $this->getEncounterDetails($encounterId);
    }

    public const DRAFT_FIELDS = [
        'bp_systolic', 'bp_diastolic', 'pulse_bpm', 'temp_c', 'spo2_pct', 'weight_kg', 'height_cm',
        'blood_type', 'allergies',
        'chief_complaint', 'complaint_category', 'complaint_qualifier', 'visited_at',
        'assessment_notes', 'diagnosis', 'treatment_plan', 'services_rendered',
        'disposition', 'disposition_notes', 'follow_up_date',
    ];

    /** Missing fields are preserved; explicit empty values clear optional fields. */
    public function saveDraft(int $encounterId, array $draft, int $recordedByUserId, bool $requestReview = false): void
    {
        $draft = self::normalizeDraft($draft);
        self::assertDraftRecorder($draft, $recordedByUserId);
        $reviewRecorded = false;
        $this->transaction(function () use ($encounterId, $draft, $recordedByUserId, $requestReview, &$reviewRecorded): void {
            $encounter = $this->lockOpenEncounter($encounterId);
            if ($draft !== []) {
                $this->persistDraft($encounterId, $draft, $recordedByUserId, (int) ($encounter['person_id'] ?? 0));
            }
            if ($requestReview) {
                $now = gmdate('Y-m-d H:i:s');
                $hasReviewCols = \App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'review_requested_at', 'patient_charts')
                    && \App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'review_requested_by_user_id', 'patient_charts');
                if ($hasReviewCols) {
                    if (!$this->encounterModel->scoped()->update($encounterId, [
                        'review_requested_at'         => $now,
                        'review_requested_by_user_id' => $recordedByUserId > 0 ? $recordedByUserId : null,
                    ])) {
                        throw new \RuntimeException('Could not flag encounter for attending review.');
                    }
                }
                if (\App\Services\WorkflowNotifications::available($this->db)) {
                    $occurrence = 'review_' . gmdate('YmdHis');
                    if (!empty($encounter['review_requested_at'])) {
                        $occurrence = 'review_' . preg_replace('/[^0-9]/', '', (string) $encounter['review_requested_at']);
                    }
                    \App\Services\WorkflowNotifications::record(
                        $this->db,
                        'clinic_encounter_review_requested',
                        'clinic',
                        $encounterId,
                        $occurrence,
                        $recordedByUserId > 0 ? $recordedByUserId : null
                    );
                    $reviewRecorded = true;
                }
            }
        });
        if ($requestReview) {
            \App\Services\DashboardCache::forgetClinic();
            if ($reviewRecorded) {
                \App\Services\WorkflowNotifications::dispatchBestEffort(20, $this->db);
            }
        }
    }

    /**
     * Cancel an open encounter (wrong patient selected, walk-out before examination, etc.).
     * Blocks cancellation if any un-reversed medicine dispensations exist on the encounter.
     *
     * @return array<string, mixed>
     */
    public function cancelEncounter(int $encounterId, string $reason, int $actorUserId): array
    {
        if ($actorUserId < 1) {
            throw new \InvalidArgumentException('An authenticated clinician is required to cancel an encounter.', 422);
        }
        $cleanReason = trim($reason);
        if ($cleanReason === '' || mb_strlen($cleanReason) > 1000) {
            throw new \InvalidArgumentException('Cancellation reason must be between 1 and 1000 characters.', 422);
        }

        $this->transaction(function () use ($encounterId, $cleanReason, $actorUserId): void {
            $encounter = $this->lockOpenEncounter($encounterId);
            $tenant = CurrentBranch::id();

            // Block cancellation while any un-reversed medicine dispensations exist on this encounter.
            if (\App\Services\Database\SchemaCapabilities::tableExists($this->db, 'clinic_dispensations')) {
                $dispBuilder = $this->db->table('clinic_dispensations d')
                    ->where('d.branch_id', $tenant)
                    ->where('d.encounter_id', $encounterId);
                if (\App\Services\Database\SchemaCapabilities::tableExists($this->db, 'clinic_stock_ledger')
                    && \App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'operation_id', 'clinic_dispensations')) {
                    $dispBuilder
                        ->join('clinic_stock_ledger rev', 'rev.reversal_of = d.operation_id AND rev.branch_id = d.branch_id', 'left')
                        ->where('rev.id', null);
                }
                if ($dispBuilder->countAllResults() > 0) {
                    throw new \RuntimeException(
                        'Cannot cancel an encounter with active medicine dispensations. Reverse all dispensations first or seal the encounter.',
                        409
                    );
                }
            }

            $existingNotes = trim((string) ($encounter['disposition_notes'] ?? ''));
            $cancelLine = 'Cancelled: ' . $cleanReason;
            $combinedNotes = $existingNotes !== '' ? $existingNotes . "\n" . $cancelLine : $cancelLine;
            if (mb_strlen($combinedNotes) > self::TEXT_LIMITS['disposition_notes']) {
                $combinedNotes = mb_substr($combinedNotes, 0, self::TEXT_LIMITS['disposition_notes']);
            }

            $update = [
                'status'            => 'cancelled',
                'disposition_notes' => $combinedNotes,
                'completed_at'      => gmdate('Y-m-d H:i:s'),
                'attending_user_id' => $actorUserId,
            ];
            if (!$this->encounterModel->scoped()->update($encounterId, $update)) {
                throw new \RuntimeException('Could not cancel encounter.');
            }

            if (!empty($encounter['queue_entry_id'])) {
                $this->queueService->cancelConsultation((int) $encounter['queue_entry_id'], 'clinic');
            }
        });

        \App\Services\DashboardCache::forgetClinic();

        return $this->getEncounterDetails($encounterId);
    }

    private static function assertDraftRecorder(array $draft, ?int $actorId): void
    {
        if (array_intersect_key($draft, self::VITAL_BOUNDS) !== [] && ($actorId === null || $actorId < 1)) {
            throw new \InvalidArgumentException('An explicit vitals recorder is required.', 422);
        }
    }

    private static function normalizeDraft(array $draft): array
    {
        $draft = array_intersect_key($draft, array_flip(self::DRAFT_FIELDS));
        foreach ($draft as $field => $value) {
            if (isset(self::VITAL_BOUNDS[$field])) {
                // Validate supplied values now; validate merged BMI under the encounter lock.
                $draft[$field] = self::validateVitals([$field => $value])[$field];
                continue;
            }
            if ($value !== null && !is_string($value)) {
                throw new \InvalidArgumentException('Invalid ' . $field . '.', 422);
            }
            if (isset(self::TEXT_LIMITS[$field]) || isset(self::STRUCTURED_COMPLAINT_LIMITS[$field])) {
                self::validateTexts([$field => $value]);
            }
            $value = $value === null ? null : trim($value);
            $draft[$field] = $value === '' ? null : $value;
            if ($field === 'blood_type' && $draft[$field] !== null) {
                $bloodType = strtoupper($draft[$field]);
                if (!in_array($bloodType, self::VALID_BLOOD_TYPES, true)) {
                    throw new \InvalidArgumentException('Choose a valid blood type.', 422);
                }
                $draft[$field] = $bloodType;
            }
            if ($field === 'complaint_category' && $draft[$field] !== null && !isset(self::COMPLAINT_CATALOG[$draft[$field]])) {
                throw new \InvalidArgumentException('Invalid chief complaint category.', 422);
            }
            if ($field === 'visited_at' && $draft[$field] !== null) {
                $draft[$field] = self::parseVisitedAt($draft[$field]);
            }
            if ($field === 'disposition' && $draft[$field] !== null && !in_array($draft[$field], self::DISPOSITIONS, true)) {
                throw new \InvalidArgumentException('Invalid clinical disposition.', 422);
            }
            if ($field === 'follow_up_date' && $draft[$field] !== null) {
                if (!preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/D', $draft[$field])) {
                    throw new \InvalidArgumentException('Follow-up date must be a valid YYYY-MM-DD date.', 422);
                }
                $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $draft[$field]);
                if ($date === false || $date->format('Y-m-d') !== $draft[$field]) {
                    throw new \InvalidArgumentException('Follow-up date must be a valid YYYY-MM-DD date.', 422);
                }
            }
        }
        return self::normalizeStructuredComplaint($draft);
    }

    /** Patch only whitelisted fields, inside an existing transaction and encounter lock. */
    private function persistDraft(int $encounterId, array $draft, ?int $recordedByUserId, ?int $personId = null): void
    {
        $vitals = array_intersect_key($draft, self::VITAL_BOUNDS);
        if ($vitals !== []) {
            $existing = $this->vitalsModel->findByEncounterId($encounterId) ?? [];
            $this->persistVitals($encounterId, self::validateVitals(array_replace($existing, $vitals)), $recordedByUserId);
        }
        $healthFields = array_intersect_key($draft, array_flip(['blood_type', 'allergies']));
        if ($healthFields !== [] && $personId !== null && $personId > 0) {
            $savedHealth = $this->db->table('university_users')
                ->where('branch_id', CurrentBranch::id())
                ->where('id', $personId)
                ->where('deleted_at', null)
                ->update($healthFields + ['updated_at' => gmdate('Y-m-d H:i:s')]);
            if ($savedHealth === false) {
                throw new \RuntimeException('Could not save baseline health profile.');
            }
        }
        $treatment = array_intersect_key($draft, array_flip(['diagnosis', 'treatment_plan', 'services_rendered']));
        if ($treatment !== []) {
            $this->persistTreatment($encounterId, $treatment);
        }
        $encounter = array_intersect_key($draft, array_flip([
            'chief_complaint', 'complaint_category', 'complaint_qualifier', 'visited_at',
            'assessment_notes', 'disposition', 'disposition_notes', 'follow_up_date',
        ]));
        if ($encounter !== [] && !$this->encounterModel->scoped()->update($encounterId, $encounter)) {
            throw new \RuntimeException('Could not save encounter draft.');
        }
    }

    /** The caller owns the transaction and holds the open encounter lock. */
    private function persistTreatment(int $encounterId, array $treatment): void
    {
        $existing = $this->treatmentModel->findByEncounterId($encounterId);
        $saved = $existing !== null
            ? $this->treatmentModel->scoped()->update($existing['id'], $treatment)
            : $this->treatmentModel->insert($treatment + ['branch_id' => CurrentBranch::id(), 'encounter_id' => $encounterId]);
        if ($saved === false) {
            throw new \RuntimeException('Could not save treatment.');
        }
    }

    private static function validateTexts(array $values): void
    {
        foreach ($values as $field => $value) {
            $limit = self::TEXT_LIMITS[$field] ?? self::STRUCTURED_COMPLAINT_LIMITS[$field] ?? null;
            if ($value !== null && $limit !== null && (mb_strlen($value) > $limit || strlen($value) > 65535)) {
                throw new \InvalidArgumentException($field . ' exceeds the allowed length.', 422);
            }
        }
    }

    private static function validateVitals(array $values): array
    {
        $result = [];
        foreach (self::VITAL_BOUNDS as $field => [$min, $max, $integer]) {
            $value = $values[$field] ?? null;
            if ($value === null || $value === '') {
                $result[$field] = null;
                continue;
            }
            if ((!is_string($value) && !is_int($value) && !is_float($value)) || !is_numeric($value)
                || !is_finite((float) $value) || (float) $value < $min || (float) $value > $max
                || ($integer && floor((float) $value) !== (float) $value)) {
                throw new \InvalidArgumentException('Invalid ' . $field . ': expected ' . $min . ' to ' . $max . ($integer ? ' (whole number).' : '.'), 422);
            }
            $result[$field] = $integer ? (int) $value : (float) $value;
        }
        if ($result['weight_kg'] !== null && $result['height_cm'] !== null
            && round($result['weight_kg'] / (($result['height_cm'] / 100) ** 2), 2) > 999.99) {
            throw new \InvalidArgumentException('Height and weight produce a BMI outside the supported range.', 422);
        }
        return $result;
    }

    private function lockOpenEncounter(int $id): array
    {
        $db = $this->db;
        $encounter = $db->query('SELECT * FROM ' . $db->protectIdentifiers($db->prefixTable('patient_charts'))
            . ' WHERE branch_id=? AND id=? AND deleted_at IS NULL FOR UPDATE', [CurrentBranch::id(), $id])->getRowArray();
        if ($encounter !== null) {
            $encounter = \App\Services\Crypto\EncryptionService::decryptRowFields(
                $encounter,
                'patient_charts',
                \App\Models\ClinicEncounterModel::ENCRYPTED_COLUMNS,
                'person_id',
                CurrentBranch::id()
            );
        }
        if ($encounter === null) {
            throw new \InvalidArgumentException('Encounter not found.', 404);
        }
        if ($encounter['status'] !== 'in_progress') {
            throw new \RuntimeException('Encounter is no longer open.', 409);
        }
        return $encounter;
    }

    private function transaction(callable $operation): mixed
    {
        $db = $this->db;
        if ($db->transDepth !== 0) {
            throw new \RuntimeException('Clinic changes require an independent transaction.');
        }
        $db->resetTransStatus();
        if (!$db->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED') || !$db->transBegin()) {
            throw new \RuntimeException('Could not begin Clinic transaction.');
        }
        $queueHints = [];
        try {
            $result = $this->queueService->captureInvalidations($operation, $queueHints);
            if (!$db->transStatus() || !$db->transCommit()) {
                throw new \RuntimeException('Could not commit Clinic changes.');
            }
        } catch (\Throwable $e) {
            try {
                $db->transRollback();
            } finally {
                $db->resetTransStatus();
            }
            throw $e;
        }
        $this->queueService->publishCommittedInvalidations($queueHints);
        return $result;
    }

    public function appendAddendum(
        int $encounterId,
        int $authorUserId,
        string $addendumType,
        string $note,
        ?int $labResultId = null
    ): array {
        if ($authorUserId < 1) {
            throw new \InvalidArgumentException('An explicit addendum author is required.', 422);
        }
        if (!in_array($addendumType, self::ADDENDUM_TYPES, true)) {
            throw new \InvalidArgumentException('Invalid addendum type.', 422);
        }
        $cleanNote = trim($note);
        if ($cleanNote === '' || mb_strlen($cleanNote) > 5000) {
            throw new \InvalidArgumentException('Addendum note must be between 1 and 5000 characters.', 422);
        }
        return $this->transaction(function () use ($encounterId, $authorUserId, $addendumType, $cleanNote, $labResultId): array {
            $db = $this->db;
            $tenant = CurrentBranch::id();
            $encounter = $db->query('SELECT * FROM ' . $db->protectIdentifiers($db->prefixTable('patient_charts'))
                . ' WHERE branch_id=? AND id=? AND deleted_at IS NULL FOR UPDATE', [$tenant, $encounterId])->getRowArray();
            if ($encounter === null) {
                throw new \InvalidArgumentException('Encounter not found.', 404);
            }
            if (!in_array($encounter['status'], ['completed', 'referred'], true)) {
                throw new \RuntimeException('Addenda are only needed after an encounter is sealed.', 409);
            }
            $now = gmdate('Y-m-d H:i:s');
            $existingAddenda = [];
            if (! empty($encounter['addenda_json'])) {
                $decoded = json_decode((string) $encounter['addenda_json'], true);
                if (is_array($decoded)) {
                    $existingAddenda = $decoded;
                }
            }
            $nextId = 1;
            foreach ($existingAddenda as $item) {
                $nextId = max($nextId, (int) ($item['id'] ?? 0) + 1);
            }
            $entry = [
                'id'             => $nextId,
                'branch_id'      => $tenant,
                'encounter_id'   => $encounterId,
                'addendum_type'  => $addendumType,
                'note'           => $cleanNote,
                'lab_result_id'  => $labResultId,
                'author_user_id' => $authorUserId,
                'created_at'     => $now,
                'updated_at'     => $now,
            ];
            $existingAddenda[] = $entry;
            $updated = $db->table('patient_charts')
                ->where('branch_id', $tenant)
                ->where('id', $encounterId)
                ->update([
                    'addenda_json' => json_encode($existingAddenda, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'updated_at'   => $now,
                ]);
            if (! $updated) {
                throw new \RuntimeException('Could not save encounter addendum.');
            }
            return $entry;
        });
    }

    public static function parseVisitedAt(string $value): string
    {
        $raw = trim($value);
        $manilaTz = \App\Services\Scheduling\SchedulingClock::timezone();
        $utcTz = new \DateTimeZone('UTC');
        foreach (['Y-m-d\TH:i', 'Y-m-d H:i', 'Y-m-d H:i:s'] as $format) {
            $dt = \DateTimeImmutable::createFromFormat('!' . $format, $raw, $manilaTz);
            if ($dt !== false && $dt->format($format) === $raw) {
                $now = new \DateTimeImmutable('now', $manilaTz);
                if ($dt > $now->modify('+5 minutes')) {
                    throw new \InvalidArgumentException('Visit time cannot be in the future.', 422);
                }
                return $dt->setTimezone($utcTz)->format('Y-m-d H:i:s');
            }
        }
        throw new \InvalidArgumentException('Visit time must be a valid Asia/Manila date/time.', 422);
    }

    private static function normalizeStructuredComplaint(array $data): array
    {
        $category = $data['complaint_category'] ?? null;
        $qualifier = $data['complaint_qualifier'] ?? null;
        $chief = $data['chief_complaint'] ?? null;

        if ($category !== null && trim((string) $category) !== '') {
            $category = trim((string) $category);
            if (!isset(self::COMPLAINT_CATALOG[$category])) {
                throw new \InvalidArgumentException('Invalid chief complaint category.', 422);
            }
            $data['complaint_category'] = $category;
            $label = self::COMPLAINT_CATALOG[$category]['label'];
            $cleanQualifier = $qualifier !== null && trim((string) $qualifier) !== '' ? trim((string) $qualifier) : null;
            $data['complaint_qualifier'] = $cleanQualifier;
            $cleanChief = $chief !== null ? trim((string) $chief) : '';
            if ($category === 'other') {
                if ($cleanChief !== '') {
                    $data['chief_complaint'] = $cleanChief;
                }
            } else {
                $prefix = $cleanQualifier !== null ? "{$label} ({$cleanQualifier})" : $label;
                if ($cleanChief === '' || strcasecmp($cleanChief, $label) === 0 || strcasecmp($cleanChief, $prefix) === 0) {
                    $data['chief_complaint'] = mb_substr($prefix, 0, 255);
                } elseif (!str_starts_with(strtolower($cleanChief), strtolower($label))) {
                    $data['chief_complaint'] = mb_substr($prefix . ' — ' . $cleanChief, 0, 255);
                } else {
                    $data['chief_complaint'] = $cleanChief;
                }
            }
        } elseif ($chief !== null) {
            $data['chief_complaint'] = trim((string) $chief) === '' ? null : trim((string) $chief);
        }

        return $data;
    }

    /**
     * Retrieve complete encounter package: encounter, patient, vitals, treatment, dispensations, addenda, labs.
     *
     * @return array<string, mixed>
     */
    public function getEncounterDetails(int $encounterId): array
    {
        $encounter = $this->encounterModel->scoped()->find($encounterId);
        if ($encounter === null) {
            throw new \InvalidArgumentException("Encounter ID {$encounterId} not found.");
        }

        $patient = $this->personModel->scoped()->find($encounter['person_id']);
        if ($patient === null) {
            throw new \InvalidArgumentException('Encounter patient is unavailable.', 404);
        }
        $vitals = $this->vitalsModel->findByEncounterId($encounterId);
        $treatment = $this->treatmentModel->findByEncounterId($encounterId);
        $dispensations = $this->dispensationModel->getForEncounter($encounterId);

        $tenant = CurrentBranch::id();
        $addenda = [];
        if (! empty($encounter['addenda_json'])) {
            $decodedAddenda = json_decode((string) $encounter['addenda_json'], true);
            if (is_array($decodedAddenda)) {
                $addenda = $decodedAddenda;
            }
        }
        if ($addenda !== []) {
            $authorIds = array_values(array_unique(array_filter(array_map(
                static fn (array $row): int => (int) ($row['author_user_id'] ?? 0),
                $addenda
            ))));
            $authorMap = [];
            if ($authorIds !== []) {
                $authorRows = $this->db->table('user_accounts')
                    ->select('id, username')
                    ->where('branch_id', $tenant)
                    ->whereIn('id', $authorIds)
                    ->get()->getResultArray();
                foreach ($authorRows as $ar) {
                    $authorMap[(int) $ar['id']] = $ar['username'];
                }
            }
            foreach ($addenda as &$aRow) {
                $aRow['encounter_id'] ??= $encounterId;
                $aRow['branch_id'] ??= $tenant;
                $aRow['author_name'] = $authorMap[(int) ($aRow['author_user_id'] ?? 0)] ?? null;
            }
            unset($aRow);
        }
        $labResults = array_map(
            static fn (array $row): array => \App\Services\Crypto\EncryptionService::decryptRowFields(
                $row,
                'clinic_lab_results',
                \App\Models\ClinicLabResultModel::ENCRYPTED_COLUMNS,
                'person_id',
                $tenant
            ),
            $this->db->table('clinic_lab_results l')
                ->select('l.*, u.username AS recorded_by_name')
                ->join('user_accounts u', 'u.id = l.recorded_by_user_id AND u.branch_id = l.branch_id', 'left')
                ->where('l.branch_id', $tenant)->where('l.encounter_id', $encounterId)->where('l.deleted_at', null)
                ->orderBy('l.id', 'DESC')->get()->getResultArray()
        );

        $userIds = array_values(array_unique(array_filter([
            (int) ($encounter['attending_user_id'] ?? 0),
            (int) ($encounter['encoded_by_user_id'] ?? 0),
            (int) ($encounter['review_requested_by_user_id'] ?? 0),
        ])));
        $userMap = [];
        $displayMap = [];
        if ($userIds !== []) {
            $userRows = $this->db->table('user_accounts u')
                ->select('u.id, u.username, p.first_name, p.last_name')
                ->join('university_users p', 'p.id = u.person_id AND p.branch_id = u.branch_id AND p.deleted_at IS NULL', 'left')
                ->where('u.branch_id', $tenant)
                ->whereIn('u.id', $userIds)
                ->get()->getResultArray();
            foreach ($userRows as $uRow) {
                $uid = (int) $uRow['id'];
                $userMap[$uid] = $uRow['username'];
                $fullName = trim(((string) ($uRow['first_name'] ?? '')) . ' ' . ((string) ($uRow['last_name'] ?? '')));
                $displayMap[$uid] = $fullName !== '' ? $fullName : (string) $uRow['username'];
            }
        }
        $visitCount = $this->db->table('patient_charts')
            ->where('branch_id', $tenant)->where('person_id', (int) $encounter['person_id'])
            ->where('deleted_at', null)->countAllResults();

        return [
            'encounter'                => $encounter,
            'patient'                  => $patient,
            'vitals'                   => $vitals,
            'treatment'                => $treatment,
            'dispensations'            => $dispensations,
            'addenda'                  => $addenda,
            'lab_results'              => $labResults,
            'attending_user_name'      => $userMap[(int) ($encounter['attending_user_id'] ?? 0)] ?? null,
            'attending_display_name'   => $displayMap[(int) ($encounter['attending_user_id'] ?? 0)] ?? null,
            'encoder_user_name'        => $userMap[(int) ($encounter['encoded_by_user_id'] ?? 0)] ?? null,
            'encoder_display_name'     => $displayMap[(int) ($encounter['encoded_by_user_id'] ?? 0)] ?? null,
            'review_requested_by_name' => $displayMap[(int) ($encounter['review_requested_by_user_id'] ?? 0)] ?? null,
            'patient_visit_count'      => $visitCount,
        ];
    }
}
