<?php

declare(strict_types=1);

namespace App\Models;

final class GuidanceIntakeReferralModel extends BranchModel
{
    protected $table = 'referrals';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;

    protected $allowedFields = [
        'branch_id',
        'referral_scope',
        'referral_code',
        'patient_person_id',
        'source_module',
        'target_module',
        'source_type',
        'clinic_referral_id',
        'issuer_user_id',
        'referrer_person_id',
        'referrer_name_snapshot',
        'referrer_designation_snapshot',
        'referrer_department_snapshot',
        'referrer_contact_snapshot',
        'priority',
        'status',
        'concern_catalog_version',
        'selections_cipher',
        'selections_nonce',
        'selections_tag',
        'selections_key_version',
        'narrative_cipher',
        'narrative_nonce',
        'narrative_tag',
        'narrative_key_version',
        'prior_actions_cipher',
        'prior_actions_nonce',
        'prior_actions_tag',
        'prior_actions_key_version',
        'assigned_user_id',
        'target_case_id',
        'triage_notes',
        'decline_reason',
        'external_facility',
        'submitted_at',
        'received_at',
        'triaged_at',
        'responded_at',
        'closed_at',
        'created_at',
        'updated_at',
        // Legacy input aliases remapped in beforeInsert/beforeUpdate
        'referral_number',
        'subject_person_id',
        'referrer_user_id',
        'assigned_counsellor_user_id',
        'linked_case_id',
        'priority_hint',
    ];

    protected $useTimestamps = true;
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';

    protected $beforeInsert = ['injectBranchId', 'mapIntakeWriteFields'];
    protected $beforeUpdate = ['applyBranchScope', 'mapIntakeWriteFields'];
    protected $afterFind    = ['hydrateIntakeAliases'];

    private const ALIAS_MAP = [
        'referral_number'             => 'referral_code',
        'subject_person_id'           => 'patient_person_id',
        'referrer_user_id'            => 'issuer_user_id',
        'assigned_counsellor_user_id' => 'assigned_user_id',
        'linked_case_id'              => 'target_case_id',
        'priority_hint'               => 'priority',
    ];

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function mapIntakeWriteFields(array $data): array
    {
        if (! isset($data['data']) || ! is_array($data['data'])) {
            return $data;
        }
        foreach (self::ALIAS_MAP as $legacy => $canonical) {
            if (array_key_exists($legacy, $data['data'])) {
                if (! array_key_exists($canonical, $data['data'])) {
                    $data['data'][$canonical] = $data['data'][$legacy];
                }
                unset($data['data'][$legacy]);
            }
        }
        $data['data']['referral_scope'] ??= 'guidance_intake';
        $data['data']['source_module'] ??= 'guidance';
        $data['data']['target_module'] ??= 'guidance';

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function hydrateIntakeAliases(array $data): array
    {
        if (! isset($data['data']) || ! is_array($data['data'])) {
            return $data;
        }
        if ($data['singleton'] ?? false) {
            $data['data'] = self::hydrateRow($data['data']);
        } else {
            foreach ($data['data'] as $idx => $row) {
                if (is_array($row)) {
                    $data['data'][$idx] = self::hydrateRow($row);
                }
            }
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function hydrateRow(array $row): array
    {
        foreach (self::ALIAS_MAP as $legacy => $canonical) {
            if (! array_key_exists($legacy, $row) && array_key_exists($canonical, $row)) {
                $row[$legacy] = $row[$canonical];
            }
        }

        return $row;
    }

    public function scoped(?int $branchId = null): static
    {
        parent::scoped($branchId);
        if (\App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'referral_scope', $this->table)) {
            $this->where($this->table . '.referral_scope', 'guidance_intake');
        }

        return $this;
    }

    /**
     * Find an intake referral by referral number within branch scope.
     *
     * @param string $referralNumber
     * @param int|null $tenantId
     * @return array<string, mixed>|null
     */
    public function findByReferralNumber(string $referralNumber, ?int $tenantId = null): ?array
    {
        return $this->scoped($tenantId)
            ->where('referral_code', $referralNumber)
            ->first();
    }
}
