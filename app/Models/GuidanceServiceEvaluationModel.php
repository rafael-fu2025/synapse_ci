<?php

declare(strict_types=1);

namespace App\Models;

final class GuidanceServiceEvaluationModel extends BranchModel
{
    protected $table            = 'guidance_service_evaluations';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;

    protected $allowedFields = [
        'branch_id',
        'record_kind',
        'evaluation_type',
        'form_code',
        'provider_user_id',
        'academic_term',
        'academic_year',
        'visit_type',
        'ratings_json',
        'boolean_response',
        'comments_cipher',
        'comment_moderation_status',
        'moderated_by_user_id',
        'moderated_at',
        'submitted_date',
    ];

    protected $useTimestamps = true;
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    protected $beforeInsert = ['injectBranchId', 'injectResponseKind'];
    protected $afterFind    = ['stripTokenFieldsFromResponse'];

    private const TOKEN_ONLY_FIELDS = [
        'episode_id',
        'session_id',
        'appointment_id',
        'person_id',
        'eligibility_hmac',
        'token_hash',
        'encrypted_token',
        'token_status',
        'issued_at',
        'email_sent_at',
        'redeemed_at',
        'expires_at',
    ];

    /**
     * Strip token-lifecycle columns from pseudonymous evaluation response rows (PRV-01 unlinkability).
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function stripTokenFieldsFromResponse(array $data): array
    {
        if (! isset($data['data']) || ! is_array($data['data'])) {
            return $data;
        }
        $strip = static function (array $row): array {
            if (($row['record_kind'] ?? 'evaluation') === 'evaluation') {
                foreach (self::TOKEN_ONLY_FIELDS as $field) {
                    unset($row[$field]);
                }
            }

            return $row;
        };
        if ($data['singleton'] ?? false) {
            $data['data'] = $strip($data['data']);
        } else {
            foreach ($data['data'] as $idx => $row) {
                if (is_array($row)) {
                    $data['data'][$idx] = $strip($row);
                }
            }
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function injectResponseKind(array $data): array
    {
        if (isset($data['data']) && is_array($data['data']) && ! isset($data['data']['record_kind'])) {
            if (\App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'record_kind', $this->table)) {
                $data['data']['record_kind'] = 'evaluation';
            }
        }

        return $data;
    }

    public function scoped(?int $branchId = null): static
    {
        parent::scoped($branchId);
        if (\App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'record_kind', $this->table)) {
            $this->where($this->table . '.record_kind', 'evaluation');
        }

        return $this;
    }

    /**
     * Retrieve evaluations for a provider and evaluation type with optional filters.
     *
     * @param int $providerUserId
     * @param string $evaluationType
     * @param array<string, mixed> $filters
     * @param int|null $tenantId
     * @return array<int, array<string, mixed>>
     */
    public function getForProvider(
        int $providerUserId,
        string $evaluationType,
        array $filters = [],
        ?int $tenantId = null
    ): array {
        $builder = $this->scoped($tenantId)
            ->where('provider_user_id', $providerUserId)
            ->where('evaluation_type', $evaluationType);

        if (!empty($filters['academic_term']) && is_string($filters['academic_term'])) {
            $builder->where('academic_term', $filters['academic_term']);
        }
        if (!empty($filters['academic_year']) && is_string($filters['academic_year'])) {
            $builder->where('academic_year', $filters['academic_year']);
        }
        if (!empty($filters['visit_type']) && is_string($filters['visit_type'])) {
            $builder->where('visit_type', $filters['visit_type']);
        }
        if (!empty($filters['date_from']) && is_string($filters['date_from'])) {
            $builder->where('submitted_date >=', $filters['date_from']);
        }
        if (!empty($filters['date_to']) && is_string($filters['date_to'])) {
            $builder->where('submitted_date <=', $filters['date_to']);
        }

        return $builder->orderBy('id', 'ASC')->findAll();
    }
}

