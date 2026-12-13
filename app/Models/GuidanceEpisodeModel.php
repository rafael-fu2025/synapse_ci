<?php

declare(strict_types=1);

namespace App\Models;

/**
 * Facade over guidance episode fields consolidated onto `counselling_cases`.
 */
final class GuidanceEpisodeModel extends BranchModel
{
    protected $table = 'counselling_cases';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = true;

    protected $allowedFields = [
        'branch_id',
        'person_id',
        'intake_referral_id',
        'counsellor_user_id',
        'case_number',
        'title',
        'category',
        'status',
        'opened_at',
        'closed_at',
        'closure_reason',
        'closure_notes_cipher',
    ];

    protected $useTimestamps = true;
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';
    protected $deletedField = 'deleted_at';

    protected $afterFind = ['hydrateEpisodeAliases'];

    public function where($key, $value = null, ?bool $escape = null)
    {
        $mapKey = function (string $col): string {
            return match ($col) {
                'primary_counselor_user_id' => 'counsellor_user_id',
                $this->table . '.primary_counselor_user_id' => $this->table . '.counsellor_user_id',
                'case_id' => 'id',
                $this->table . '.case_id' => $this->table . '.id',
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

    public function insert($row = null, bool $returnID = true)
    {
        if (is_array($row)) {
            if (array_key_exists('primary_counselor_user_id', $row)) {
                $row['counsellor_user_id'] = $row['primary_counselor_user_id'];
                unset($row['primary_counselor_user_id']);
            }
            $linkedCaseId = isset($row['case_id']) && $row['case_id'] !== null ? (int) $row['case_id'] : null;
            unset($row['case_id']);

            if ($linkedCaseId !== null && $linkedCaseId > 0) {
                $update = array_filter([
                    'intake_referral_id'   => $row['intake_referral_id'] ?? null,
                    'closure_reason'       => $row['closure_reason'] ?? null,
                    'closure_notes_cipher' => $row['closure_notes_cipher'] ?? null,
                ], static fn ($v): bool => $v !== null);
                if ($update !== []) {
                    $this->scoped(isset($row['branch_id']) ? (int) $row['branch_id'] : null)->update($linkedCaseId, $update);
                }

                return $returnID ? $linkedCaseId : true;
            }

            $row['case_number'] ??= 'EP-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
            $row['title'] ??= 'Guidance Episode';
            $row['category'] ??= 'personal';
        }

        return parent::insert($row, $returnID);
    }

    public function update($id = null, $row = null): bool
    {
        if (is_array($row)) {
            if (array_key_exists('primary_counselor_user_id', $row)) {
                $row['counsellor_user_id'] = $row['primary_counselor_user_id'];
                unset($row['primary_counselor_user_id']);
            }
            unset($row['case_id']);
        }

        return parent::update($id, $row);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function hydrateEpisodeAliases(array $data): array
    {
        if (! isset($data['data']) || ! is_array($data['data'])) {
            return $data;
        }
        $hydrate = static function (array $row): array {
            if (array_key_exists('counsellor_user_id', $row) && ! array_key_exists('primary_counselor_user_id', $row)) {
                $row['primary_counselor_user_id'] = $row['counsellor_user_id'];
            }
            if (array_key_exists('id', $row) && ! array_key_exists('case_id', $row)) {
                $row['case_id'] = $row['id'];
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

    /**
     * Get episodes for a person.
     *
     * @param int $personId
     * @param int|null $tenantId
     * @return array<int, array<string, mixed>>
     */
    public function getByPersonId(int $personId, ?int $tenantId = null): array
    {
        return $this->scoped($tenantId)
            ->where('person_id', $personId)
            ->orderBy('opened_at', 'DESC')
            ->findAll();
    }

    /**
     * Get the active or open episode for a person.
     *
     * @param int $personId
     * @param int|null $tenantId
     * @return array<string, mixed>|null
     */
    public function findActiveByPersonId(int $personId, ?int $tenantId = null): ?array
    {
        return $this->scoped($tenantId)
            ->where('person_id', $personId)
            ->whereIn('status', ['open', 'active'])
            ->orderBy('opened_at', 'DESC')
            ->first();
    }

    /**
     * Get episodes assigned to a counselor.
     *
     * @param int $counselorUserId
     * @param string|null $status
     * @param int|null $tenantId
     * @return array<int, array<string, mixed>>
     */
    public function getByCounselor(int $counselorUserId, ?string $status = null, ?int $tenantId = null): array
    {
        $builder = $this->scoped($tenantId)
            ->where('counsellor_user_id', $counselorUserId);

        if ($status !== null) {
            $builder->where('status', $status);
        }

        return $builder->orderBy('opened_at', 'DESC')->findAll();
    }
}
