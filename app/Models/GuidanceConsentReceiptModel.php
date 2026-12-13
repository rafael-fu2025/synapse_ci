<?php

declare(strict_types=1);

namespace App\Models;

final class GuidanceConsentReceiptModel extends BranchModel
{
    protected $table = 'guidance_form_instances';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;

    protected $allowedFields = [
        'branch_id',
        'record_kind',
        'person_id',
        'created_by_user_id',
        'user_id',
        'privacy_notice_id',
        'collection_basis',
        'consent_given',
        'statement_hash',
        'recorded_at',
        'status',
        'created_at',
        'updated_at',
    ];

    protected $useTimestamps = false;

    protected $beforeInsert = ['injectBranchId', 'mapConsentWriteFields'];
    protected $afterFind    = ['hydrateConsentAliases'];

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function mapConsentWriteFields(array $data): array
    {
        if (! isset($data['data']) || ! is_array($data['data'])) {
            return $data;
        }
        if (array_key_exists('user_id', $data['data'])) {
            $data['data']['created_by_user_id'] ??= $data['data']['user_id'];
            unset($data['data']['user_id']);
        }
        $now = date('Y-m-d H:i:s');
        $data['data']['record_kind'] ??= 'consent_receipt';
        $data['data']['status'] ??= 'finalized';
        $data['data']['created_at'] ??= $data['data']['recorded_at'] ?? $now;
        $data['data']['updated_at'] ??= $data['data']['recorded_at'] ?? $now;

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function hydrateConsentAliases(array $data): array
    {
        if (! isset($data['data']) || ! is_array($data['data'])) {
            return $data;
        }
        $hydrate = static function (array $row): array {
            if (! array_key_exists('user_id', $row) && array_key_exists('created_by_user_id', $row)) {
                $row['user_id'] = $row['created_by_user_id'];
            }

            return $row;
        };
        if ($data['singleton'] ?? false) {
            $data['data'] = $hydrate($data['data']);
        } else {
            foreach ($data['data'] as $idx => $row) {
                if (is_array($row)) {
                    $data['data'][$idx] = $hydrate($row);
                }
            }
        }

        return $data;
    }

    public function scoped(?int $branchId = null): static
    {
        parent::scoped($branchId);
        if (\App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'record_kind', $this->table)) {
            $this->where($this->table . '.record_kind', 'consent_receipt');
        }

        return $this;
    }
}
