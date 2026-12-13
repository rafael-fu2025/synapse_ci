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

    protected $beforeInsert = ['injectBranchId', 'injectInstanceKind'];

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

