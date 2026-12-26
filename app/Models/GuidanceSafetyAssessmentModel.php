<?php

declare(strict_types=1);

namespace App\Models;

final class GuidanceSafetyAssessmentModel extends BranchModel
{
    protected $table = 'guidance_safety_assessments';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;

    protected $allowedFields = [
        'branch_id',
        'intake_referral_id',
        'case_id',
        'person_id',
        'assessor_user_id',
        'risk_level',
        'self_harm_risk',
        'harm_to_others_risk',
        'indicators_cipher',
        'indicators_nonce',
        'indicators_tag',
        'indicators_key_version',
        'immediate_actions_taken',
        'safety_plan_cipher',
        'safety_plan_nonce',
        'safety_plan_tag',
        'safety_plan_key_version',
        'assessed_at',
        'escalated_by_user_id',
        'escalation_channel',
        'escalation_recipient',
        'escalation_summary_notes',
        'escalation_acknowledged_at',
        'escalation_acknowledged_by',
        'escalated_at',
        'escalations_json',
    ];

    protected $useTimestamps = false;

    public const ENCRYPTED_COLUMNS = ['immediate_actions_taken', 'escalation_summary_notes'];

    protected $beforeInsert = ['injectBranchId', 'encryptFields'];
    protected $beforeUpdate = ['applyBranchScope', 'encryptFields'];
    protected $afterFind    = ['decryptFields'];

    protected function encryptFields(array $eventData): array
    {
        if (! isset($eventData['data']) || ! is_array($eventData['data'])) {
            return $eventData;
        }
        $data = $eventData['data'];
        $tenantId = isset($data['branch_id']) ? (int) $data['branch_id'] : \App\Services\CurrentBranch::id();
        $personId = isset($data['person_id']) ? (int) $data['person_id'] : null;
        if (($personId === null || $personId <= 0) && ! empty($eventData['id'])) {
            $rowId = is_array($eventData['id']) ? (int) ($eventData['id'][0] ?? 0) : (int) $eventData['id'];
            if ($rowId > 0) {
                $existing = $this->db->table($this->table)->select('person_id')
                    ->where('branch_id', $tenantId)->where('id', $rowId)->get()->getRowArray();
                $personId = isset($existing['person_id']) && (int) $existing['person_id'] > 0 ? (int) $existing['person_id'] : null;
            }
        }
        $data['branch_id'] = $tenantId;
        if ($personId !== null) {
            $data['person_id'] = $personId;
        }
        $encrypted = \App\Services\Crypto\EncryptionService::encryptRowFields(
            $data,
            'guidance_safety_assessments',
            self::ENCRYPTED_COLUMNS,
            'person_id',
            $tenantId
        );
        foreach (self::ENCRYPTED_COLUMNS as $col) {
            if (array_key_exists($col, $eventData['data'])) {
                $eventData['data'][$col] = $encrypted[$col];
            }
        }

        return $eventData;
    }

    protected function decryptFields(array $eventData): array
    {
        if (empty($eventData['data']) || ! is_array($eventData['data'])) {
            return $eventData;
        }
        if (! empty($eventData['singleton'])) {
            $eventData['data'] = \App\Services\Crypto\EncryptionService::decryptRowFields(
                $eventData['data'],
                'guidance_safety_assessments',
                self::ENCRYPTED_COLUMNS,
                'person_id'
            );
        } else {
            foreach ($eventData['data'] as $idx => $row) {
                if (is_array($row)) {
                    $eventData['data'][$idx] = \App\Services\Crypto\EncryptionService::decryptRowFields(
                        $row,
                        'guidance_safety_assessments',
                        self::ENCRYPTED_COLUMNS,
                        'person_id'
                    );
                }
            }
        }

        return $eventData;
    }

    /**
     * Get safety assessments for a person.
     *
     * @param int $personId
     * @param int|null $tenantId
     * @return array<int, array<string, mixed>>
     */
    public function getByPersonId(int $personId, ?int $tenantId = null): array
    {
        return $this->scoped($tenantId)
            ->where('person_id', $personId)
            ->orderBy('assessed_at', 'DESC')
            ->findAll();
    }
}

