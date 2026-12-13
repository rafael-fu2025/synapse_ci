<?php

declare(strict_types=1);

namespace App\Models;

final class GuidanceSupervisionAssignmentModel extends BranchModel
{
    protected $table = 'guidance_case_assignments';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;

    protected $allowedFields = [
        'branch_id',
        'assignment_scope',
        'counsellor_user_id',
        'associate_user_id',
        'supervisor_user_id',
        'status',
        'co_sign_required',
        'starts_at',
        'ends_at',
        'created_at',
    ];

    protected $useTimestamps = true;
    protected $createdField = 'created_at';
    protected $updatedField = '';

    protected $beforeInsert = ['injectBranchId', 'mapSupervisionWriteFields'];
    protected $beforeUpdate = ['applyBranchScope', 'mapSupervisionWriteFields'];
    protected $afterFind    = ['hydrateSupervisionAliases'];

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function mapSupervisionWriteFields(array $data): array
    {
        if (! isset($data['data']) || ! is_array($data['data'])) {
            return $data;
        }
        if (array_key_exists('associate_user_id', $data['data'])) {
            $data['data']['counsellor_user_id'] ??= $data['data']['associate_user_id'];
            unset($data['data']['associate_user_id']);
        }
        $data['data']['assignment_scope'] ??= 'supervision';

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function hydrateSupervisionAliases(array $data): array
    {
        if (! isset($data['data']) || ! is_array($data['data'])) {
            return $data;
        }
        $hydrate = static function (array $row): array {
            if (! array_key_exists('associate_user_id', $row) && array_key_exists('counsellor_user_id', $row)) {
                $row['associate_user_id'] = $row['counsellor_user_id'];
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

    public function where($key, $value = null, ?bool $escape = null)
    {
        $mapKey = function (string $col): string {
            return match ($col) {
                'associate_user_id' => 'counsellor_user_id',
                $this->table . '.associate_user_id' => $this->table . '.counsellor_user_id',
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
        if (\App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'assignment_scope', $this->table)) {
            $this->where($this->table . '.assignment_scope', 'supervision');
        }

        return $this;
    }
}
