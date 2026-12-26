<?php

declare(strict_types=1);

namespace App\Services\Referrals;

use App\Libraries\LikePattern;
use App\Libraries\TablePage;
use App\Models\PersonModel;
use App\Services\Clinic\EncounterService;
use App\Services\NotificationService;
use App\Services\NotificationInvalidation;
use App\Services\WorkflowNotifications;
use App\Models\ReferralModel;
use App\Services\AuthenticatedUser;
use App\Services\CurrentBranch;
use App\Services\Email\TransactionalEmailService;
use App\Services\Guidance\GuidanceCaseService;
use App\Services\Logging\SafeExceptionLogger;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use InvalidArgumentException;
use RuntimeException;

final class ReferralService
{
    /** Referral lifecycle vocabulary for list filtering (never the medicine vocabulary). */
    public const LIST_STATUSES = ['all', 'submitted', 'acknowledged', 'under_review', 'converted_to_case', 'declined', 'closed'];
    /** Receiving units a referral can be directed to. */
    public const LIST_UNITS = ['all', 'clinic', 'guidance'];
    /** How each referral status is worded, shared by the list badge and the filter control. */
    public const LIST_STATUS_LABELS = [
        'submitted' => 'Submitted',
        'acknowledged' => 'Acknowledged',
        'under_review' => 'Under review',
        'converted_to_case' => 'Case linked',
        'declined' => 'Declined',
        'closed' => 'Closed',
    ];
    /** How each receiving unit is worded in the filter control. */
    public const LIST_UNIT_LABELS = [
        'clinic' => 'University Clinic',
        'guidance' => 'Guidance & Counseling',
    ];

    private ReferralModel $referralModel;
    private PersonModel $personModel;
    private GuidanceCaseService $caseService;
    private BaseConnection $db;
    /** @var list<array{branch_id: int, referral_id: int, target_module: string, referral_code: string}> */
    private array $pendingEmails = [];
    private bool $workflowRecorded = false;

    public function __construct(
        ?ReferralModel $referralModel = null,
        ?PersonModel $personModel = null,
        ?GuidanceCaseService $caseService = null,
        ?BaseConnection $db = null
    ) {
        $models = array_filter([$referralModel, $personModel]);
        $this->db = $db ?? ($models !== [] ? reset($models)->db : Database::connect());
        foreach ($models as $model) {
            if ($model->db !== $this->db) {
                throw new InvalidArgumentException('Referral models must share their transaction connection.');
            }
        }
        $this->referralModel = $referralModel ?? new ReferralModel($this->db);
        $this->personModel = $personModel ?? new PersonModel($this->db);
        $this->caseService = $caseService ?? new GuidanceCaseService(db: $this->db);
    }

    public static function positiveId(mixed $value): int
    {
        if ((!is_int($value) && !is_string($value))
            || !preg_match('/^[1-9][0-9]*$/D', (string) $value)
            || filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            throw new RuntimeException('A positive integer ID is required.', 422);
        }
        return (int) $value;
    }

    public static function ownModule(array $actor): ?string
    {
        return match ($actor['role'] ?? null) {
            'clinic_admin', 'clinic_physician', 'clinic_staff', 'clinic_intern' => 'clinic',
            'guidance_admin', 'guidance_supervisor', 'counsellor', 'guidance_intern' => 'guidance',
            default => throw new RuntimeException('Referral staff role required.', 403),
        };
    }

    /** Refresh explicit identities as well: caller-provided roles/grants are never authority. */
    public function authorize(array $actor, string $permission, ?string $module = null): array
    {
        $id = self::positiveId($actor['id'] ?? null);
        $tenant = self::positiveId($actor['branch_id'] ?? null);
        if ($tenant !== CurrentBranch::id()) {
            throw new RuntimeException('Referral tenant forbidden.', 403);
        }
        $fresh = (new AuthenticatedUser())->forIdentity($id, $tenant);
        if ($fresh === null) {
            throw new RuntimeException('Active referral staff identity required.', 403);
        }
        $own = self::ownModule($fresh);
        if (!in_array($permission, $fresh['permissions'], true) || ($module !== null && $own !== $module)) {
            throw new RuntimeException('Referral permission or department forbidden.', 403);
        }
        return $fresh;
    }

    private function actor(int $userId, ?array $context, string $permission, ?string $module = null): array
    {
        self::positiveId($userId);
        if ($context === null || self::positiveId($context['id'] ?? null) !== $userId) {
            throw new RuntimeException('Referral actor impersonation forbidden.', 403);
        }

        return $this->authorize($context, $permission, $module);
    }

    public function context(array $actor, ?string $requestedUnit = null): string
    {
        $fresh = $this->authorize($actor, 'referrals.read');
        $own = self::ownModule($fresh);
        if ($requestedUnit !== null && !in_array($requestedUnit, ['clinic', 'guidance'], true)) {
            throw new RuntimeException('Invalid referral workstation.', 422);
        }
        if ($own !== null) {
            if ($requestedUnit !== null && $requestedUnit !== $own) {
                throw new RuntimeException('Referral workstation forbidden.', 403);
            }
            return $own;
        }
        if ($requestedUnit === null) {
            throw new RuntimeException('Select an explicit clinic or guidance workstation.', 422);
        }
        return $requestedUnit;
    }

    public function reasonOptions(string $target): array
    {
        return match ($target) {
            'guidance' => [
                'anxiety_stress' => 'Stress support', 'academic_distress' => 'Academic support',
                'grief_trauma' => 'Grief or difficult experience support', 'behavioral_concern' => 'Behavioral support',
                'personal_support' => 'Personal support', 'career_guidance' => 'Career guidance',
                'family_support' => 'Family support', 'other' => 'Other support',
            ],
            'clinic' => [
                'medical_assessment' => 'Medical assessment', 'medical_followup' => 'Medical follow-up',
                'physical_symptoms' => 'Physical symptoms', 'health_advice' => 'Health advice', 'other' => 'Other health concern',
            ],
            default => throw new RuntimeException('Invalid referral destination.', 422),
        };
    }

    public function createReferral(array $data, array $actor): array
    {
        $issuer = self::positiveId($data['issuer_user_id'] ?? null);
        $fresh = $this->actor($issuer, $actor, 'referrals.create');
        $source = self::ownModule($fresh);
        $workstation = $data['workstation'] ?? null;
        if ($workstation !== null && (!is_string($workstation) || !in_array($workstation, ['clinic', 'guidance'], true))) {
            throw new RuntimeException('Invalid referral workstation.', 422);
        }
        if ($source === null) {
            if ($workstation === null) {
                throw new RuntimeException('Select an explicit referral workstation.', 422);
            }
            $source = $workstation;
        } elseif ($workstation !== null && $workstation !== $source) {
            throw new RuntimeException('Referral workstation forbidden.', 403);
        }
        $target = $source === 'clinic' ? 'guidance' : 'clinic';
        foreach (['source_module' => $source, 'target_module' => $target] as $field => $expected) {
            if (array_key_exists($field, $data) && $data[$field] !== $expected) {
                throw new RuntimeException('Forged referral routing.', is_string($data[$field]) && $field === 'source_module' ? 403 : 422);
            }
        }
        $key = $data['request_key'] ?? null;
        if (array_key_exists('request_key', $data) && (!is_string($key) || !preg_match('/^[a-fA-F0-9]{64}$/D', $key))) {
            throw new RuntimeException('Request key must be 64 hexadecimal characters.', 422);
        }
        $key = $key === null ? null : strtolower($key);
        $patient = self::positiveId($data['patient_person_id'] ?? null);
        $encounter = $data['source_encounter_id'] ?? null;
        if ($encounter !== null && $encounter !== '') {
            $encounter = self::positiveId($encounter);
            if ($source !== 'clinic') {
                throw new RuntimeException('Only clinic referrals may reference an encounter.', 422);
            }
        } else {
            $encounter = null;
        }
        $reason = $data['reason_code'] ?? null;
        $description = $data['reason_description'] ?? null;
        $priority = $data['priority'] ?? 'routine';
        if (!is_string($reason) || !array_key_exists($reason, $this->reasonOptions($target))
            || !is_string($description) || trim($description) === '' || mb_strlen(trim($description)) > 2000
            || !in_array($priority, ['routine', 'urgent', 'crisis'], true)) {
            throw new RuntimeException('Invalid referral reason or priority.', 422);
        }

        if ($encounter !== null) {
            $this->authorize($fresh, 'clinic.encounters.read', 'clinic');
        }
        $description = trim($description);
        return $this->transaction(function (array &$notifications) use ($actor, $issuer, $source, $target, $patient, $encounter, $reason, $description, $priority, $key): array {
            // The mutex may have waited while the issuer's role or grants changed.
            $fresh = $this->actor($issuer, $actor, 'referrals.create', $source);
            if ($encounter !== null) {
                $this->authorize($fresh, 'clinic.encounters.read', 'clinic');
            }
            $payload = [
                'patient_person_id' => $patient, 'source_module' => $source, 'target_module' => $target,
                'source_encounter_id' => $encounter, 'reason_code' => $reason,
                'reason_description' => $description, 'priority' => $priority,
            ];
            if ($key !== null) {
                $db = $this->db;
                $table = $db->protectIdentifiers($db->prefixTable('referrals'));
                $existing = $db->query("SELECT * FROM {$table} WHERE branch_id = ? AND issuer_user_id = ? AND request_key = ? FOR UPDATE",
                    [CurrentBranch::id(), $issuer, $key])->getRowArray();
                if ($existing !== null) {
                    foreach ($payload as $field => $value) {
                        if (($value === null && $existing[$field] !== null)
                            || ($value !== null && (string) $value !== (string) $existing[$field])) {
                            throw new RuntimeException('Request key already used for a different referral.', 409);
                        }
                    }
                    return $this->visibleReferral($existing, $fresh);
                }
            }
            return $this->persistReferralInActiveTransaction(
                $fresh,
                $issuer,
                $source,
                $target,
                $patient,
                $encounter,
                $reason,
                $description,
                $priority,
                $key,
                $notifications,
                $this->pendingEmails
            );
        });
    }

    /**
     * Create a referral inside an already-open caller transaction (e.g. atomic clinic encounter completion).
     * Caller MUST publish $notifications and call flushPendingEmailsList($pendingEmails) only after commit.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $actor
     * @param array<int, list<int>> $notifications
     * @param list<array{branch_id: int, referral_id: int, target_module: string, referral_code: string}> $pendingEmails
     * @return array<string, mixed>
     */
    public function createReferralWithinTransaction(array $data, array $actor, array &$notifications, array &$pendingEmails): array
    {
        if ($this->db->transDepth < 1 || !$this->db->transStatus()) {
            throw new RuntimeException('Atomic referral creation requires an active transaction.', 409);
        }

        $issuer = self::positiveId($data['issuer_user_id'] ?? null);
        $fresh = $this->actor($issuer, $actor, 'referrals.create');
        $source = $this->context($fresh, isset($data['workstation']) && is_string($data['workstation']) ? $data['workstation'] : null);
        $target = $source === 'clinic' ? 'guidance' : 'clinic';
        if (isset($data['source_module']) && $data['source_module'] !== $source) {
            throw new RuntimeException('Referral source department mismatch.', 403);
        }
        if (isset($data['target_module']) && $data['target_module'] !== $target) {
            throw new RuntimeException('Referral target department mismatch.', 422);
        }
        $key = $data['request_key'] ?? null;
        if (array_key_exists('request_key', $data) && (!is_string($key) || !preg_match('/^[a-fA-F0-9]{64}$/D', $key))) {
            throw new RuntimeException('Request key must be 64 hexadecimal characters.', 422);
        }
        $key = $key === null ? null : strtolower($key);
        $patient = self::positiveId($data['patient_person_id'] ?? null);
        $encounter = $data['source_encounter_id'] ?? null;
        if ($encounter !== null && $encounter !== '') {
            $encounter = self::positiveId($encounter);
            if ($source !== 'clinic') {
                throw new RuntimeException('Only clinic referrals may reference an encounter.', 422);
            }
        } else {
            $encounter = null;
        }
        $reason = $data['reason_code'] ?? null;
        $description = $data['reason_description'] ?? null;
        $priority = $data['priority'] ?? 'routine';
        if (!is_string($reason) || !array_key_exists($reason, $this->reasonOptions($target))
            || !is_string($description) || trim($description) === '' || mb_strlen(trim($description)) > 2000
            || !in_array($priority, ['routine', 'urgent', 'crisis'], true)) {
            throw new RuntimeException('Invalid referral reason or priority.', 422);
        }

        $description = trim($description);
        $this->referralModel->lockTenant();

        $fresh = $this->actor($issuer, $actor, 'referrals.create', $source);
        if ($encounter !== null) {
            $this->authorize($fresh, 'clinic.encounters.read', 'clinic');
        }
        $payload = [
            'patient_person_id' => $patient, 'source_module' => $source, 'target_module' => $target,
            'source_encounter_id' => $encounter, 'reason_code' => $reason,
            'reason_description' => $description, 'priority' => $priority,
        ];
        if ($key !== null) {
            $db = $this->db;
            $table = $db->protectIdentifiers($db->prefixTable('referrals'));
            $existing = $db->query("SELECT * FROM {$table} WHERE branch_id = ? AND issuer_user_id = ? AND request_key = ? FOR UPDATE",
                [CurrentBranch::id(), $issuer, $key])->getRowArray();
            if ($existing !== null) {
                $existing = \App\Services\Crypto\EncryptionService::decryptRowFields(
                    $existing,
                    'referrals',
                    \App\Models\ReferralModel::ENCRYPTED_COLUMNS,
                    'patient_person_id',
                    CurrentBranch::id()
                );
                foreach ($payload as $field => $value) {
                    if (($value === null && $existing[$field] !== null)
                        || ($value !== null && (string) $value !== (string) $existing[$field])) {
                        throw new RuntimeException('Request key already used for a different referral.', 409);
                    }
                }
                return $this->visibleReferral($existing, $fresh);
            }
        }

        return $this->persistReferralInActiveTransaction(
            $fresh,
            $issuer,
            $source,
            $target,
            $patient,
            $encounter,
            $reason,
            $description,
            $priority,
            $key,
            $notifications,
            $pendingEmails
        );
    }

    /**
     * @param array<string, mixed> $fresh
     * @param array<int, list<int>> $notifications
     * @param list<array{branch_id: int, referral_id: int, target_module: string, referral_code: string}> $pendingEmails
     * @return array<string, mixed>
     */
    private function persistReferralInActiveTransaction(
        array $fresh,
        int $issuer,
        string $source,
        string $target,
        int $patient,
        ?int $encounter,
        string $reason,
        string $description,
        string $priority,
        ?string $key,
        array &$notifications,
        array &$pendingEmails
    ): array {
        $this->patient($patient);
        if ($encounter !== null && $this->db->table('patient_charts')
            ->where('id', $encounter)->where('branch_id', CurrentBranch::id())
            ->where('person_id', $patient)->where('deleted_at', null)->get()->getRowArray() === null) {
            throw new RuntimeException('Source encounter not found for this patient.', 422);
        }
        $id = $this->referralModel->insert([
            'branch_id' => CurrentBranch::id(),
            'referral_code' => $this->referralModel->nextReferralCode(),
            'patient_person_id' => $patient,
            'source_module' => $source,
            'target_module' => $target,
            'source_encounter_id' => $encounter,
            'issuer_user_id' => $issuer,
            'priority' => $priority,
            'reason_code' => trim($reason),
            'reason_description' => trim($description),
            'status' => 'submitted',
            'request_key' => $key,
        ]);
        if ($id === false) {
            throw new RuntimeException('Referral could not be created.', 422);
        }
        $referral = $this->record((int) $id);
        $notifications[(int) $referral['branch_id']] = (new NotificationService())->notifyReferral($referral);
        $pendingEmails[] = [
            'branch_id'     => (int) $referral['branch_id'],
            'referral_id'   => (int) $referral['id'],
            'target_module' => (string) $referral['target_module'],
            'referral_code' => (string) ($referral['referral_code'] ?? ''),
        ];
        return $this->visibleReferral($referral, $fresh);
    }

    /**
     * Synchronize lifecycle updates from a bridged guidance_intake_referrals row back to its
     * parent Clinic -> Guidance referrals row inside the caller's active transaction.
     * Deliberately carries status transitions only — never confidential decline or triage prose.
     */
    public function syncFromBridgedIntake(int $clinicReferralId, string $intakeAction, array $actor, ?int $linkedCaseId = null): bool
    {
        if ($clinicReferralId < 1 || $this->db->transDepth < 1 || !$this->db->transStatus()) {
            return false;
        }
        if (!\App\Services\Database\SchemaCapabilities::tableExists($this->db, 'referrals')) {
            return false;
        }

        $tenantId = (int) ($actor['branch_id'] ?? CurrentBranch::id());
        $actorId = (int) ($actor['id'] ?? 0);
        $table = $this->db->protectIdentifiers($this->db->prefixTable('referrals'));
        $lock = $this->db->DBDriver === 'MySQLi' ? ' FOR UPDATE' : '';
        $ref = $this->db->query(
            "SELECT * FROM {$table} WHERE branch_id = ? AND id = ?{$lock}",
            [$tenantId, $clinicReferralId]
        )->getRowArray();

        if ($ref === null || ($ref['target_module'] ?? '') !== 'guidance') {
            return false;
        }

        $current = (string) ($ref['status'] ?? '');
        $now = date('Y-m-d H:i:s');
        $changes = [];
        $eventKind = null;
        $occurrence = null;

        if ($intakeAction === 'receive') {
            if ($current !== 'submitted') return false;
            $changes = ['status' => 'acknowledged', 'acknowledged_at' => $now];
            $eventKind = 'referral_acknowledged';
            $occurrence = 'acknowledged';
        } elseif (in_array($intakeAction, ['triage', 'accept'], true)) {
            if (!in_array($current, ['submitted', 'acknowledged'], true)) return false;
            $changes = ['status' => 'under_review'];
            if (empty($ref['acknowledged_at'])) $changes['acknowledged_at'] = $now;
            $eventKind = 'referral_reviewed';
            $occurrence = 'under_review';
        } elseif ($intakeAction === 'link_case' && $linkedCaseId !== null && $linkedCaseId > 0) {
            if (in_array($current, ['closed', 'declined'], true)) return false;
            if ($current === 'converted_to_case' && (int) ($ref['target_case_id'] ?? 0) === $linkedCaseId) return false;
            $changes = ['status' => 'converted_to_case', 'target_case_id' => $linkedCaseId];
            if (empty($ref['acknowledged_at'])) $changes['acknowledged_at'] = $now;
            $eventKind = 'referral_handoff';
            $occurrence = 'case_' . $linkedCaseId;
        } elseif ($intakeAction === 'decline') {
            if (in_array($current, ['closed', 'declined'], true)) return false;
            $changes = ['status' => 'declined', 'closed_at' => $now];
            if (empty($ref['acknowledged_at'])) $changes['acknowledged_at'] = $now;
            $eventKind = 'referral_declined';
            $occurrence = 'declined';
        } elseif (in_array($intakeAction, ['close', 'external_handoff'], true)) {
            if (in_array($current, ['closed', 'declined'], true)) return false;
            $changes = ['status' => 'closed', 'closed_at' => $now];
            if (empty($ref['acknowledged_at'])) $changes['acknowledged_at'] = $now;
            $eventKind = 'referral_closed';
            $occurrence = 'closed';
        } else {
            return false;
        }

        if ($actorId > 0) {
            $changes['assigned_user_id'] = $actorId;
        }
        $changes['updated_at'] = $now;

        $ok = $this->db->table('referrals')
            ->where('branch_id', $tenantId)
            ->where('id', $clinicReferralId)
            ->where('status', $current)
            ->update($changes);

        if (!$ok || $this->db->affectedRows() !== 1) {
            return false;
        }

        if ($eventKind !== null && $occurrence !== null && WorkflowNotifications::available($this->db)) {
            $notifyUnit = ($ref['source_module'] ?? '') === 'employee'
                ? (string) $ref['target_module']
                : (string) $ref['source_module'];
            WorkflowNotifications::record(
                $this->db,
                $eventKind,
                $notifyUnit,
                $clinicReferralId,
                $occurrence,
                $actorId > 0 ? $actorId : null
            );
        }

        return true;
    }

    public function acknowledge(int $referralId, int $userId, ?array $actor = null): array
    {
        return $this->mutate($referralId, $userId, $actor, 'referrals.acknowledge', ['submitted'], [
            'status' => 'acknowledged', 'assigned_user_id' => $userId, 'acknowledged_at' => date('Y-m-d H:i:s'),
        ]);
    }

    public function review(int $referralId, int $userId, ?array $actor = null): array
    {
        return $this->mutate($referralId, $userId, $actor, 'referrals.review', ['acknowledged'], [
            'status' => 'under_review', 'assigned_user_id' => $userId,
        ]);
    }

    public function convertToCase(
        int $referralId,
        int $counsellorUserId,
        string $caseTitle,
        string $category,
        array $actor
    ): array {
        $ref = $this->record($referralId);
        $fresh = $this->actor($counsellorUserId, $actor, 'referrals.review', 'guidance');
        if ($ref['target_module'] !== 'guidance') {
            throw new RuntimeException('Only incoming guidance referrals can become cases.', 403);
        }
        $result = $this->handoff($referralId, ['mode' => 'create', 'title' => $caseTitle, 'category' => $category], $fresh);
        $case = $this->targetRecord($result['referral'], $result['target_id'], $fresh);
        return ['referral' => $result['referral'], 'case' => ['case' => $case]];
    }

    /** Target identity is mandatory; nullable signature preserves existing call compatibility. */
    public function close(int $referralId, ?array $actor = null, bool $decline = false): array
    {
        $status = $decline ? 'declined' : 'closed';
        return $this->mutate($referralId, $actor !== null ? self::positiveId($actor['id'] ?? null) : null,
            $actor, 'referrals.close', ['acknowledged', 'under_review', 'converted_to_case'], [
                'status' => $status, 'closed_at' => date('Y-m-d H:i:s'),
            ]);
    }

    /** Counts ignore search; pagination.total is the selected tab count, filtered includes q/kind. */
    public function listing(string $unit, string $tab, array $query, array $actor): array
    {
        $this->context($actor, $unit);
        $fresh = $this->authorize($actor, 'referrals.read', $unit);
        if (!in_array($tab, ['incoming', 'sent', 'history'], true)) {
            throw new RuntimeException('Invalid referral tab.', 422);
        }
        $page = TablePage::fromQuery($query, self::LIST_STATUSES, 'referral');
        $targetUnit = self::listUnit($query);
        $counts = [];
        foreach (['incoming', 'sent', 'history'] as $name) {
            $counts[$name] = $this->listBuilder($unit, $name, $fresh)->countAllResults();
        }
        $builder = $this->listBuilder($unit, $tab, $fresh);
        if ($page->kind !== 'all') {
            $builder->where('p.kind', $page->kind);
        }
        if ($page->status !== 'all') {
            $builder->where('r.status', $page->status);
        }
        if ($targetUnit !== 'all') {
            $builder->where('r.target_module', $targetUnit);
        }
        if ($page->q !== '') {
            LikePattern::applyGroup($builder, [
                'r.referral_code', 'p.first_name', 'p.last_name', 'p.mis_id',
                'u.username', 'ip.first_name', 'ip.last_name',
            ], $page->q);
        }
        $filtered = (clone $builder)->countAllResults();
        $pagination = $page->metadata($counts[$tab], $filtered);
        $rows = $builder->select("r.*, p.first_name, p.last_name, p.mis_id, p.kind, COALESCE(NULLIF(TRIM(CONCAT(ip.first_name, ' ', ip.last_name)), ''), u.username) AS issuer_name", false)
            ->orderBy('r.created_at', 'DESC')->orderBy('r.id', 'DESC')
            ->limit($page->perPage, ($pagination['page'] - 1) * $page->perPage)->get()->getResultArray();
        $rows = array_map(fn (array $row): array => $this->visibleReferral($row, $fresh), $rows);
        return ['referrals' => $rows, 'pagination' => $pagination, 'counts' => $counts,
            'filters' => ['unit' => $unit, 'tab' => $tab, 'q' => $page->q, 'kind' => $page->kind,
                'status' => $page->status, 'target_unit' => $targetUnit, 'per_page' => $page->perPage,
                'status_options' => self::LIST_STATUSES, 'unit_options' => self::LIST_UNITS]];
    }

    /**
     * The case-facing name is "unit"; the app's own vocabulary for the same column is
     * "target_module". Both select the unit a referral is directed to.
     */
    private static function listUnit(array $query): string
    {
        foreach (['unit', 'target_module'] as $key) {
            if (!array_key_exists($key, $query)) {
                continue;
            }
            $value = $query[$key];
            if (!is_string($value)) {
                throw new InvalidArgumentException('Invalid referral unit.', 422);
            }
            $value = strtolower(trim($value));
            if ($value === '') {
                return 'all';
            }
            if (!in_array($value, self::LIST_UNITS, true)) {
                throw new InvalidArgumentException('Invalid referral unit.', 422);
            }
            return $value;
        }
        return 'all';
    }

    /** Clinical identifiers are capabilities, not part of the shared referral summary. */
    private function visibleReferral(array $ref, array $actor): array
    {
        $ref = \App\Services\Crypto\EncryptionService::decryptRowFields(
            $ref,
            'referrals',
            \App\Models\ReferralModel::ENCRYPTED_COLUMNS,
            'patient_person_id',
            isset($ref['branch_id']) ? (int) $ref['branch_id'] : CurrentBranch::id()
        );
        $clinic = $ref['target_module'] === 'clinic';
        $targetField = $clinic ? 'target_encounter_id' : 'target_case_id';
        $targetId = $ref[$targetField] ?? null;
        $ref['has_target'] = !empty($targetId) || $ref['status'] === 'converted_to_case';
        $ref['can_open_target'] = !empty($targetId)
            && $this->canReadClinicalId($ref, (int) $targetId, $ref['target_module'], $actor);
        $ref['target_encounter_id'] = $clinic && $ref['can_open_target'] ? $targetId : null;
        $ref['target_case_id'] = !$clinic && $ref['can_open_target'] ? $targetId : null;
        if (!empty($ref['source_encounter_id'])
            && !$this->canReadClinicalId($ref, (int) $ref['source_encounter_id'], 'clinic', $actor)) {
            $ref['source_encounter_id'] = null;
        }
        return $ref;
    }

    private function canReadClinicalId(array $ref, int $id, string $module, array $actor): bool
    {
        if (self::ownModule($actor) !== $module
            || !in_array($module === 'clinic' ? 'clinic.encounters.read' : 'guidance.cases.read', $actor['permissions'], true)) {
            return false;
        }
        $builder = $this->db->table($module === 'clinic' ? 'patient_charts' : 'counselling_cases')
            ->select('id')->where('branch_id', CurrentBranch::id())->where('person_id', $ref['patient_person_id'])
            ->where('id', $id)->where('deleted_at', null);
        if ($module === 'guidance' && !in_array('guidance.cases.read_any', $actor['permissions'], true)) {
            $builder->where('counsellor_user_id', $actor['id']);
        }
        return $builder->get()->getRowArray() !== null;
    }

    private function listBuilder(string $unit, string $tab, ?array $actor = null): \CodeIgniter\Database\BaseBuilder
    {
        $builder = $this->db->table('referrals r')->where('r.branch_id', CurrentBranch::id())
            ->join('university_users p', 'p.id = r.patient_person_id AND p.branch_id = r.branch_id AND p.deleted_at IS NULL')
            ->join('user_accounts u', 'u.id = r.issuer_user_id AND u.branch_id = r.branch_id')
            ->join('university_users ip', 'ip.id = u.person_id AND ip.branch_id = r.branch_id AND ip.deleted_at IS NULL', 'left');
        if (\App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'referral_scope', 'referrals')) {
            $builder->where('r.referral_scope', 'cross_unit');
        }
        if ($tab === 'history') {
            $builder->whereIn('r.status', ['closed', 'declined', 'withdrawn'])->groupStart()->where('r.source_module', $unit)
                ->orWhere('r.target_module', $unit)->groupEnd();
        } else {
            $builder->where($tab === 'incoming' ? 'r.target_module' : 'r.source_module', $unit)->whereNotIn('r.status', ['closed', 'declined', 'withdrawn']);
        }
        if ($unit === 'guidance' && $actor !== null && !in_array('guidance.cases.read_any', $actor['permissions'] ?? [], true)) {
            $actorId = (int) ($actor['id'] ?? 0);
            $casesTable = $this->db->protectIdentifiers($this->db->prefixTable('counselling_cases'));
            $builder->groupStart()
                ->where('r.issuer_user_id', $actorId)
                ->orWhere('r.assigned_user_id', $actorId)
                ->orWhere("EXISTS (SELECT 1 FROM {$casesTable} cc WHERE cc.id = r.target_case_id AND cc.branch_id = r.branch_id AND cc.counsellor_user_id = {$actorId} AND cc.deleted_at IS NULL)", null, false)
                ->groupEnd();
        }
        return $builder;
    }

    public function handoffOptions(int $id, array $actor): array
    {
        $ref = $this->record($id);
        $fresh = $this->handoffActor($ref, $actor);
        $this->validateLinks($ref);
        $patient = $this->db->table('university_users')->select('id,first_name,last_name,mis_id,kind')
            ->where('branch_id', CurrentBranch::id())->where('id', $ref['patient_person_id'])
            ->where('deleted_at', null)->get()->getRowArray();
        $targets = $this->targetBuilder($ref, $fresh)->orderBy('id', 'DESC')->get()->getResultArray();
        return ['referral' => $this->visibleReferral($ref, $fresh), 'patient' => $patient,
            'encounters' => $ref['target_module'] === 'clinic' ? $targets : [],
            'cases' => $ref['target_module'] === 'guidance' ? $targets : []];
    }

    public function handoff(int $id, array $data, array $actor): array
    {
        return $this->transaction(function () use ($id, $data, $actor): array {
            $ref = $this->record($id, true);
            $fresh = $this->handoffActor($ref, $actor);
            $this->validateLinks($ref);
            $clinic = $ref['target_module'] === 'clinic';
            $field = $clinic ? 'target_encounter_id' : 'target_case_id';
            if (!empty($ref[$field])) {
                $target = $this->targetRecord($ref, (int) $ref[$field], $fresh, true);
                return $this->handoffResult($ref, (int) $target['id'], false, $fresh);
            }
            if ($ref['status'] === 'converted_to_case') {
                throw new RuntimeException('Legacy conversion has no linked target; manual reconciliation required.', 409);
            }
            $mode = $data['mode'] ?? null;
            $allowedModes = $clinic ? ['create', 'link', 'schedule'] : ['create', 'link'];
            if (!in_array($mode, $allowedModes, true)) {
                throw new RuntimeException($clinic ? 'Choose create, link, or schedule.' : 'Choose create or link.', 422);
            }
            if ($clinic && $mode === 'schedule') {
                $schedDate = trim((string) ($data['schedule_date'] ?? ''));
                $schedTime = trim((string) ($data['schedule_time'] ?? ''));
                $schedReason = trim((string) ($data['schedule_reason'] ?? ''));
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $schedDate) || !preg_match('/^\d{1,2}:\d{2}(?::\d{2})?$/', $schedTime)) {
                    throw new RuntimeException('Choose a valid future date and time for the Clinic appointment.', 422);
                }
                $parts = explode(':', $schedTime);
                $paddedTime = sprintf('%02d:%02d:%02d', (int) ($parts[0] ?? 0), (int) ($parts[1] ?? 0), (int) ($parts[2] ?? 0));
                $tz = \App\Services\Scheduling\SchedulingClock::timezone();
                $startDt = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $schedDate . ' ' . $paddedTime, $tz);
                if ($startDt === false || $startDt <= \App\Services\Scheduling\SchedulingClock::now()) {
                    throw new RuntimeException('Clinic appointment must be scheduled in the future (Asia/Manila).', 422);
                }
                $startsAt = $startDt->format('Y-m-d H:i:s');
                $endsAt = $startDt->modify('+30 minutes')->format('Y-m-d H:i:s');
                $nowManila = \App\Services\Scheduling\SchedulingClock::timestamp();
                $tenantId = CurrentBranch::id();
                $staffAssignmentId = \App\Services\Scheduling\AppointmentService::resolveStaffAssignmentId(
                    'clinic',
                    (int) $fresh['id'],
                    $tenantId,
                    true,
                    (int) $fresh['id']
                );
                $reasonText = $schedReason !== ''
                    ? $schedReason
                    : ('Clinic Referral ' . ($ref['referral_code'] ?? '') . ' — Medical Follow-up');
                $this->db->table('appointments')->insert([
                    'branch_id'            => $tenantId,
                    'unit'                 => 'clinic',
                    'person_id'            => (int) $ref['patient_person_id'],
                    'provider_user_id'     => (int) $fresh['id'],
                    'staff_assignment_id'  => $staffAssignmentId,
                    'starts_at'            => $startsAt,
                    'ends_at'              => $endsAt,
                    'local_date'           => $schedDate,
                    'status'               => 'confirmed',
                    'type'                 => 'follow_up',
                    'reason'               => mb_substr($reasonText, 0, 255),
                    'booked_by_user_id'    => (int) $fresh['id'],
                    'confirmed_by_user_id' => (int) $fresh['id'],
                    'confirmed_at'         => $nowManila,
                    'assigned_by_user_id'  => (int) $fresh['id'],
                    'assigned_at'          => $nowManila,
                    'version'              => 1,
                    'created_at'           => gmdate('Y-m-d H:i:s'),
                    'updated_at'           => gmdate('Y-m-d H:i:s'),
                ]);
                $apptId = (int) $this->db->insertID();
                if ($apptId <= 0) {
                    throw new RuntimeException('Unable to schedule Clinic appointment.', 500);
                }
                $confirmedAppt = $this->db->table('appointments')
                    ->where('branch_id', $tenantId)
                    ->where('id', $apptId)
                    ->get()
                    ->getRowArray();
                if ($confirmedAppt !== null) {
                    (new NotificationService())->notifyConfirmation($confirmedAppt);
                }
                $this->transition($ref, ['acknowledged', 'under_review'], [
                    'status'           => 'under_review',
                    'assigned_user_id' => $fresh['id'],
                ]);
                $notifyUnit = ($ref['source_module'] ?? '') === 'employee'
                    ? (string) $ref['target_module']
                    : (string) $ref['source_module'];
                WorkflowNotifications::record($this->db, 'referral_reviewed', $notifyUnit, $id,
                    'appointment_' . $apptId, (int) $fresh['id']);
                $this->workflowRecorded = true;
                $formattedWhen = \App\Services\Scheduling\SchedulingClock::formatLocalWallClock($startsAt, 'M j, Y g:i A');
                return [
                    'referral'    => $this->visibleReferral($this->record($id), $fresh),
                    'created'     => true,
                    'target_id'   => $apptId,
                    'target_type' => 'appointment',
                    'target_url'  => '/clinic/appointments?date=' . $schedDate,
                    'message'     => 'Confirmed Clinic appointment scheduled for ' . $formattedWhen . ' (student notified).',
                ];
            }
            $created = false;
            if ($mode === 'link') {
                $target = $this->targetRecord($ref, self::positiveId($data['target_id'] ?? null), $fresh, true);
                $targetId = (int) $target['id'];
            } else {
                // Keep new downstream work within this referral transaction.
                $summary = 'Referral ' . $ref['referral_code'] . ' from ' . ucfirst($ref['source_module']) . ': '
                    . mb_substr(trim((string) ($ref['reason_description'] ?? $ref['reason_code'])), 0, 2000);
                if ($clinic) {
                    $package = (new EncounterService(db: $this->db))->startReferralEncounter((int) $ref['patient_person_id'], (int) $fresh['id'],
                        mb_substr($summary, 0, EncounterService::TEXT_LIMITS['chief_complaint']));
                    $targetId = self::positiveId($package['encounter']['id'] ?? null);
                    $created = $package['created'];
                } else {
                    $title = $data['title'] ?? null;
                    $category = $data['category'] ?? null;
                    if (!is_string($title) || trim($title) === '' || mb_strlen(trim($title)) > 255
                        || !in_array($category, ['personal', 'academic', 'career', 'family', 'behavioral', 'crisis'], true)) {
                        throw new RuntimeException('Invalid case title or category.', 422);
                    }
                    $package = $this->caseService->createCase((int) $ref['patient_person_id'], (int) $fresh['id'],
                        trim($title), $category, $summary, $fresh);
                    $targetId = self::positiveId($package['case']['id'] ?? null);
                    $created = true;
                }
                $this->targetRecord($ref, $targetId, $fresh, true);
            }
            $this->transition($ref, ['acknowledged', 'under_review'], [
                $field => $targetId, 'status' => $clinic ? 'under_review' : 'converted_to_case',
                'assigned_user_id' => $fresh['id'],
            ]);
            $notifyUnit = ($ref['source_module'] ?? '') === 'employee'
                ? (string) $ref['target_module']
                : (string) $ref['source_module'];
            WorkflowNotifications::record($this->db, 'referral_handoff', $notifyUnit, $id,
                ($clinic ? 'encounter_' : 'case_') . $targetId, (int) $fresh['id']);
            $this->workflowRecorded = true;
            return $this->handoffResult($this->record($id), $targetId, $created, $fresh);
        });
    }

    private function handoffActor(array $ref, array $actor): array
    {
        $fresh = $this->authorize($actor, 'referrals.read', $ref['target_module']);
        $fresh = $this->authorize($fresh, 'referrals.review', $ref['target_module']);
        $fresh = $this->authorize($fresh, $ref['target_module'] === 'clinic' ? 'clinic.encounters.read' : 'guidance.cases.read', $ref['target_module']);
        $fresh = $this->authorize($fresh, $ref['target_module'] === 'clinic' ? 'clinic.encounters.create' : 'guidance.cases.create', $ref['target_module']);
        if (!in_array($ref['status'], ['acknowledged', 'under_review', 'converted_to_case'], true)) {
            throw new RuntimeException('Referral status does not allow handoff.', 409);
        }
        return $fresh;
    }

    private function targetBuilder(array $ref, array $actor): \CodeIgniter\Database\BaseBuilder
    {
        $clinic = $ref['target_module'] === 'clinic';
        $builder = $this->db->table($clinic ? 'patient_charts' : 'counselling_cases')
            ->select($clinic ? 'id,person_id,status,started_at,attending_user_id' : 'id,person_id,status,case_number,title,category,counsellor_user_id')
            ->where('branch_id', CurrentBranch::id())->where('person_id', $ref['patient_person_id'])
            ->where('deleted_at', null)->whereIn('status', $clinic ? ['in_progress'] : ['open', 'active', 'monitoring']);
        if (!$clinic) {
            $builder->where('counsellor_user_id', $actor['id']);
        }
        return $builder;
    }

    private function targetRecord(array $ref, int $id, array $actor, bool $lock = false): array
    {
        $builder = $this->targetBuilder($ref, $actor)->where('id', $id);
        if ($lock) {
            $row = $this->db->query($builder->getCompiledSelect() . ' FOR UPDATE')->getRowArray();
        } else {
            $row = $builder->get()->getRowArray();
        }
        if ($row === null) {
            throw new RuntimeException('Open accessible target for this patient not found.', 422);
        }
        return $row;
    }

    private function handoffResult(array $ref, int $id, bool $created, array $actor): array
    {
        return ['referral' => $this->visibleReferral($ref, $actor), 'target_id' => $id,
            'target_url' => ($ref['target_module'] === 'clinic' ? '/clinic/encounters/' : '/guidance/cases/') . $id,
            'created' => $created];
    }

    private function mutate(int $id, ?int $userId, ?array $actor, string $permission, array $from, array $changes): array
    {
        return $this->transaction(function () use ($id, $userId, $actor, $permission, $from, $changes): array {
            $this->referralModel->lockTenant();
            $ref = $this->record($id, true);
            if ($userId === null) {
                throw new RuntimeException('Target staff identity required.', 403);
            }
            if ($userId !== null) {
                $fresh = $this->actor($userId, $actor, $permission, $ref['target_module']);
            }
            $this->validateLinks($ref);
            $this->transition($ref, $from, $changes);
            $kind = match ($changes['status']) {
                'acknowledged' => 'referral_acknowledged',
                'under_review' => 'referral_reviewed',
                'closed' => 'referral_closed',
            };
            $notifyUnit = ($ref['source_module'] ?? '') === 'employee'
                ? (string) $ref['target_module']
                : (string) $ref['source_module'];
            WorkflowNotifications::record($this->db, $kind, $notifyUnit, $id,
                $changes['status'], (int) $fresh['id']);
            $this->workflowRecorded = true;
            return $this->visibleReferral($this->record($id), $fresh);
        });
    }

    private function validateLinks(array $ref): void
    {
        $this->patient((int) $ref['patient_person_id']);
        if ($ref['source_encounter_id'] !== null) {
            if ($ref['source_module'] !== 'clinic' || $this->db->table('patient_charts')
                ->where('id', $ref['source_encounter_id'])->where('branch_id', CurrentBranch::id())
                ->where('person_id', $ref['patient_person_id'])->where('deleted_at', null)->get()->getRowArray() === null) {
                throw new RuntimeException('Invalid source encounter relationship.', 422);
            }
        }
    }

    private function patient(int $id): void
    {
        if ($this->personModel->scoped()->find($id) === null) {
            throw new RuntimeException('Patient not found.', 422);
        }
    }

    private function record(int $id, bool $lock = false): array
    {
        self::positiveId($id);
        if ($lock) {
            $db = $this->db;
            $table = $db->protectIdentifiers($db->prefixTable('referrals'));
            $scopeClause = \App\Services\Database\SchemaCapabilities::fieldExists($db, 'referral_scope', 'referrals')
                ? " AND referral_scope = 'cross_unit'"
                : '';
            $ref = $db->query("SELECT * FROM {$table} WHERE branch_id = ? AND id = ?{$scopeClause} FOR UPDATE", [CurrentBranch::id(), $id])->getRowArray();
            if ($ref !== null) {
                $ref = \App\Services\Crypto\EncryptionService::decryptRowFields(
                    $ref,
                    'referrals',
                    \App\Models\ReferralModel::ENCRYPTED_COLUMNS,
                    'patient_person_id',
                    CurrentBranch::id()
                );
            }
        } else {
            $ref = $this->referralModel->scoped()->find($id);
        }
        if ($ref === null) {
            throw new RuntimeException('Referral not found.', 404);
        }
        $validCrossUnit = in_array($ref['source_module'], ['clinic', 'guidance'], true)
            && in_array($ref['target_module'], ['clinic', 'guidance'], true)
            && $ref['source_module'] !== $ref['target_module'];
        $validEmployeeClinic = ($ref['source_module'] ?? '') === 'employee'
            && ($ref['target_module'] ?? '') === 'clinic';
        if (!$validCrossUnit && !$validEmployeeClinic) {
            throw new RuntimeException('Invalid referral module state.', 409);
        }
        return $ref;
    }

    private function transition(array $ref, array $from, array $changes): void
    {
        if (!in_array($ref['status'], $from, true)) {
            throw new RuntimeException('Referral status does not allow this action.', 409);
        }
        // Compare-and-swap serializes competing actions without a driver-specific row lock.
        $db = $this->db;
        $ok = $db->table('referrals')->where('branch_id', CurrentBranch::id())->where('id', $ref['id'])
            ->where('status', $ref['status'])->update($changes + ['updated_at' => date('Y-m-d H:i:s')]);
        if (!$ok || $db->affectedRows() !== 1) {
            throw new RuntimeException('Referral changed; reload before retrying.', 409);
        }
    }

    private function transaction(callable $operation, ?NotificationInvalidation $invalidation = null): array
    {
        $db = $this->db;
        if ($db->transDepth !== 0) {
            throw new RuntimeException('Referral operations require an independent transaction.', 409);
        }
        $db->resetTransStatus();
        if (!$db->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED') || !$db->transBegin()) {
            throw new RuntimeException('Referral transaction could not begin.', 409);
        }
        $notifications = [];
        $this->pendingEmails = [];
        $this->workflowRecorded = false;
        try {
            $this->referralModel->lockTenant();
            $result = $operation($notifications);
            if ($db->transStatus() === false) {
                throw new RuntimeException('Referral transaction failed.', 409);
            }
            if (!$db->transCommit()) {
                throw new RuntimeException('Referral transaction could not commit.', 409);
            }
        } catch (\Throwable $e) {
            $this->pendingEmails = [];
            $this->workflowRecorded = false;
            try {
                $db->transRollback();
            } finally {
                $db->resetTransStatus();
            }
            throw $e;
        }
        // IDs are local to this successful outer commit, never retained for a later operation.
        try {
            if ($notifications !== []) {
                $invalidation ??= new NotificationInvalidation($db);
                foreach ($notifications as $tenant => $ids) $invalidation->publishCommitted((int) $tenant, $ids);
            }
        } catch (\Throwable $error) {
            // Optional realtime setup cannot fail or roll back a committed write.
            SafeExceptionLogger::log($error, 'referral.post_commit_notifications', [
                'tenant_count' => count($notifications),
            ], 'warning');
        }
        $this->flushPendingEmails();
        if ($this->workflowRecorded) {
            $this->workflowRecorded = false;
            WorkflowNotifications::dispatchBestEffort(20, $db);
        }
        return $result;
    }

    /** Enqueue RA 10173-safe incoming-referral emails to receiving unit staff after commit. */
    private function flushPendingEmails(): void
    {
        $pending = $this->pendingEmails;
        $this->pendingEmails = [];
        $this->flushPendingEmailsList($pending);
    }

    /**
     * Public post-commit email flusher for callers using createReferralWithinTransaction().
     *
     * @param list<array{branch_id: int, referral_id: int, target_module: string, referral_code: string}> $pending
     */
    public function flushPendingEmailsList(array $pending): void
    {
        if ($pending === []) {
            return;
        }

        foreach ($pending as $item) {
            try {
                $roles = $item['target_module'] === 'clinic'
                    ? ['clinic_admin', 'clinic_staff', 'clinic_physician']
                    : ['guidance_admin', 'guidance_supervisor', 'counsellor'];

                $recipients = $this->db->table('user_accounts u')
                    ->distinct()
                    ->select('u.id')
                    ->join('branches t', 't.id = u.branch_id')
                    ->join('university_users p', 'p.branch_id = u.branch_id AND p.id = u.person_id')
                    ->join('role_permissions rp', 'rp.role = u.role')
                    ->join('permissions perm', 'perm.id = rp.permission_id')
                    ->where('u.branch_id', $item['branch_id'])
                    ->where('u.status', 'active')
                    ->where('u.deleted_at', null)
                    ->where('t.is_active', 1)
                    ->where('t.deleted_at', null)
                    ->where('p.deleted_at', null)
                    ->where('perm.code', 'referrals.read')
                    ->whereIn('u.role', $roles)
                    ->get()
                    ->getResultArray();

                foreach ($recipients as $recipient) {
                    $userId = (int) ($recipient['id'] ?? 0);
                    if ($userId < 1) {
                        continue;
                    }
                    TransactionalEmailService::enqueue(
                        db: $this->db,
                        tenantId: $item['branch_id'],
                        eventKind: TransactionalEmailService::EVENT_REFERRAL_RECEIVED,
                        subjectId: $item['referral_id'],
                        recipientUserId: $userId,
                        recipientPersonId: null,
                        meta: [
                            'unit'           => $item['target_module'],
                            'reference_code' => $item['referral_code'],
                        ]
                    );
                }
            } catch (\Throwable $error) {
                SafeExceptionLogger::log($error, 'referral.post_commit_email', [
                    'branch_id'   => $item['branch_id'],
                    'referral_id' => $item['referral_id'],
                ], 'warning');
            }
        }
    }
}
