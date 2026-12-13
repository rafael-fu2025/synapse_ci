<?php

declare(strict_types=1);

namespace App\Models;

final class GuidanceCaseTransferModel extends BranchModel
{
    protected $table = 'guidance_case_assignments';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;

    protected $allowedFields = [
        'branch_id',
        'assignment_scope',
        'case_id',
        'counsellor_user_id',
        'assigned_by_user_id',
        'assignment_type',
        'from_counsellor_user_id',
        'to_counsellor_user_id',
        'transfer_type',
        'reason',
        'status',
        'requested_at',
        'responded_at',
        'response_notes',
        'assigned_at',
        'created_at',
    ];

    protected $useTimestamps = true;
    protected $createdField = 'created_at';
    protected $updatedField = '';

    protected $beforeInsert = ['injectBranchId', 'mapTransferWriteFields'];
    protected $beforeUpdate = ['applyBranchScope', 'mapTransferWriteFields'];
    protected $afterFind    = ['hydrateTransferAliases'];

    public function where($key, $value = null, ?bool $escape = null)
    {
        $mapKey = function (string $col): string {
            return match ($col) {
                'to_counsellor_user_id' => 'counsellor_user_id',
                $this->table . '.to_counsellor_user_id' => $this->table . '.counsellor_user_id',
                default => $col,
            };
        };
        if (is_string($key)) {
            $key = $mapKey($key);
        } elseif (is_array($key)) {
            $mapped = [];
            foreach ($key as $k => $v) {
                $mapped[is_string($k) ? $mapKey($k) : $k] = $v;
            }
            $key = $mapped;
        }

        return parent::where($key, $value, $escape);
    }

    public function scoped(?int $branchId = null): static
    {
        parent::scoped($branchId);
        $this->where($this->table . '.transfer_type IS NOT NULL', null, false);

        return $this;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function mapTransferWriteFields(array $data): array
    {
        if (! isset($data['data']) || ! is_array($data['data'])) {
            return $data;
        }
        $row = $data['data'];
        if (array_key_exists('to_counsellor_user_id', $row)) {
            $row['counsellor_user_id'] = $row['to_counsellor_user_id'];
            unset($row['to_counsellor_user_id']);
        }
        if (isset($row['from_counsellor_user_id']) && ! isset($row['assigned_by_user_id'])) {
            $row['assigned_by_user_id'] = $row['from_counsellor_user_id'];
        }
        $row['assignment_scope'] ??= 'case';
        $row['assignment_type'] ??= 'transfer';
        $data['data'] = $row;

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function hydrateTransferAliases(array $data): array
    {
        if (! isset($data['data']) || ! is_array($data['data'])) {
            return $data;
        }
        $hydrate = static function (array $row): array {
            if (! array_key_exists('to_counsellor_user_id', $row) && array_key_exists('counsellor_user_id', $row)) {
                $row['to_counsellor_user_id'] = $row['counsellor_user_id'];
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
}

