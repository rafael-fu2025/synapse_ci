<?php

declare(strict_types=1);

namespace App\Models;

final class GuidanceEvaluationTokenModel extends BranchModel
{
    protected $table            = 'guidance_service_evaluations';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;

    protected $allowedFields = [
        'branch_id',
        'record_kind',
        'episode_id',
        'session_id',
        'appointment_id',
        'person_id',
        'evaluation_type',
        'provider_user_id',
        'eligibility_hmac',
        'token_hash',
        'encrypted_token',
        'token_status',
        'status',
        'issued_at',
        'email_sent_at',
        'redeemed_at',
        'expires_at',
    ];

    protected $useTimestamps = true;
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    protected $beforeInsert = ['injectBranchId', 'mapTokenWriteFields'];
    protected $beforeUpdate = ['applyBranchScope', 'mapTokenWriteFields'];
    protected $afterFind    = ['hydrateTokenAliases'];

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function mapTokenWriteFields(array $data): array
    {
        if (! isset($data['data']) || ! is_array($data['data'])) {
            return $data;
        }
        if (array_key_exists('status', $data['data'])) {
            $data['data']['token_status'] ??= $data['data']['status'];
            unset($data['data']['status']);
        }
        $data['data']['record_kind'] ??= 'token';

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function hydrateTokenAliases(array $data): array
    {
        if (! isset($data['data']) || ! is_array($data['data'])) {
            return $data;
        }
        $hydrate = static function (array $row): array {
            if (! array_key_exists('status', $row) && array_key_exists('token_status', $row)) {
                $row['status'] = $row['token_status'];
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
            $this->where($this->table . '.record_kind', 'token');
        }

        return $this;
    }

    /**
     * Find an evaluation token record by its SHA-256 token hash.
     *
     * @param string $tokenHash
     * @param int|null $tenantId
     * @return array<string, mixed>|null
     */
    public function findByTokenHash(string $tokenHash, ?int $tenantId = null): ?array
    {
        return $this->scoped($tenantId)
            ->where('token_hash', $tokenHash)
            ->first();
    }

    /**
     * Find an evaluation token record by its deterministic eligibility HMAC.
     *
     * @param string $eligibilityHmac
     * @param int|null $tenantId
     * @return array<string, mixed>|null
     */
    public function findByEligibilityHmac(string $eligibilityHmac, ?int $tenantId = null): ?array
    {
        return $this->scoped($tenantId)
            ->where('eligibility_hmac', $eligibilityHmac)
            ->first();
    }
}
