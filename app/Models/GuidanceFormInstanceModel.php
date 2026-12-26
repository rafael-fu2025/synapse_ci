<?php

declare(strict_types=1);

namespace App\Models;

final class GuidanceFormInstanceModel extends BranchModel
{
    protected $table = 'guidance_form_instances';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;

    protected $allowedFields = [
        'branch_id',
        'record_kind',
        'form_definition_id',
        'definition_revision_id',
        'person_id',
        'case_id',
        'episode_id',
        'session_id',
        'referral_id',
        'appointment_id',
        'intake_id',
        'instance_number',
        'status',
        'privacy_notice_id',
        'retention_policy_id',
        'retention_due_at',
        'created_by_user_id',
        'finalized_by_user_id',
        'finalized_at',
        'assigned_supervisor_user_id',
        'submitted_for_cosign_at',
        'submission_notes',
        'supervisor_notes',
        'draft_version',
        'draft_cipher',
        'draft_nonce',
        'draft_tag',
        'draft_key_version',
        'draft_schema_version',
        'draft_updated_by_user_id',
        'draft_updated_at',
    ];

    protected $useTimestamps = true;
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';

    public const ENCRYPTED_COLUMNS = ['void_reason', 'submission_notes', 'supervisor_notes'];

    protected $beforeInsert = ['injectBranchId', 'injectInstanceKind', 'encryptFields'];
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
            'guidance_form_instances',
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
                'guidance_form_instances',
                self::ENCRYPTED_COLUMNS,
                'person_id'
            );
        } else {
            foreach ($eventData['data'] as $idx => $row) {
                if (is_array($row)) {
                    $eventData['data'][$idx] = \App\Services\Crypto\EncryptionService::decryptRowFields(
                        $row,
                        'guidance_form_instances',
                        self::ENCRYPTED_COLUMNS,
                        'person_id'
                    );
                }
            }
        }

        return $eventData;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function injectInstanceKind(array $data): array
    {
        if (isset($data['data']) && is_array($data['data']) && ! isset($data['data']['record_kind'])) {
            if (\App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'record_kind', $this->table)) {
                $data['data']['record_kind'] = 'instance';
            }
        }

        return $data;
    }

    public function scoped(?int $branchId = null): static
    {
        parent::scoped($branchId);
        if (\App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'record_kind', $this->table)) {
            $this->where($this->table . '.record_kind', 'instance');
        }

        return $this;
    }
}

