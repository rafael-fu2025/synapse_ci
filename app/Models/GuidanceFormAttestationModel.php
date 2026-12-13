<?php

declare(strict_types=1);

namespace App\Models;

final class GuidanceFormAttestationModel extends BranchModel
{
    protected $table = 'guidance_form_revisions';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;

    protected $allowedFields = [
        'branch_id',
        'form_instance_id',
        'signer_user_id',
        'signer_person_id',
        'signer_role',
        'signer_auth_version',
        'credential_snapshot',
        'attestation_statement_hash',
        'snapshot_hash',
        'attested_at',
        'attestation_method',
        'attestation_ip',
        'attestation_user_agent',
        'attestations_json',
    ];

    protected $useTimestamps = false;

    protected $afterFind = ['hydrateAttestationAliases'];

    public function where($key, $value = null, ?bool $escape = null)
    {
        $mapKey = function (string $col): string {
            return match ($col) {
                'form_revision_id' => 'id',
                $this->table . '.form_revision_id' => $this->table . '.id',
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

    /**
     * Store an attestation onto its owning guidance_form_revisions row (and append to attestations_json).
     *
     * @param array<string, mixed>|object|null $row
     * @return bool|int|string
     */
    public function insert($row = null, bool $returnID = true)
    {
        if (! is_array($row)) {
            return parent::insert($row, $returnID);
        }

        $revisionId = (int) ($row['form_revision_id'] ?? 0);
        if ($revisionId <= 0) {
            return false;
        }

        $branchId = (int) ($row['branch_id'] ?? \App\Services\CurrentBranch::id());
        $existing = $this->db->table($this->table)
            ->select('id, attestations_json')
            ->where('id', $revisionId)
            ->where('branch_id', $branchId)
            ->get()->getRowArray();

        $entries = [];
        if (is_array($existing) && ! empty($existing['attestations_json'])) {
            $decoded = json_decode((string) $existing['attestations_json'], true);
            if (is_array($decoded)) {
                $entries = $decoded;
            }
        }

        $entry = [
            'form_instance_id'           => isset($row['form_instance_id']) ? (int) $row['form_instance_id'] : null,
            'form_revision_id'           => $revisionId,
            'signer_user_id'             => isset($row['signer_user_id']) ? (int) $row['signer_user_id'] : null,
            'signer_person_id'           => isset($row['signer_person_id']) ? (int) $row['signer_person_id'] : null,
            'signer_role'                => $row['signer_role'] ?? null,
            'signer_auth_version'        => isset($row['signer_auth_version']) ? (int) $row['signer_auth_version'] : 1,
            'credential_snapshot'        => $row['credential_snapshot'] ?? null,
            'attestation_statement_hash' => $row['attestation_statement_hash'] ?? null,
            'snapshot_hash'              => $row['snapshot_hash'] ?? null,
            'attested_at'                => $row['attested_at'] ?? date('Y-m-d H:i:s'),
            'attestation_method'         => $row['attestation_method'] ?? 'password_reauth',
            'ip_address'                 => $row['ip_address'] ?? $row['attestation_ip'] ?? null,
            'user_agent'                 => $row['user_agent'] ?? $row['attestation_user_agent'] ?? null,
        ];
        $entries[] = $entry;

        $ok = $this->db->table($this->table)
            ->where('id', $revisionId)
            ->where('branch_id', $branchId)
            ->update([
                'signer_user_id'             => $entry['signer_user_id'],
                'signer_person_id'           => $entry['signer_person_id'],
                'signer_role'                => $entry['signer_role'],
                'signer_auth_version'        => $entry['signer_auth_version'],
                'credential_snapshot'        => $entry['credential_snapshot'],
                'attestation_statement_hash' => $entry['attestation_statement_hash'],
                'attested_at'                => $entry['attested_at'],
                'attestation_method'         => $entry['attestation_method'],
                'attestation_ip'             => $entry['ip_address'],
                'attestation_user_agent'     => $entry['user_agent'],
                'attestations_json'          => json_encode($entries, JSON_UNESCAPED_SLASHES),
            ]);

        if (! $ok) {
            return false;
        }

        return $returnID ? $revisionId : true;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function hydrateAttestationAliases(array $data): array
    {
        if (! isset($data['data']) || ! is_array($data['data'])) {
            return $data;
        }
        $hydrate = static function (array $row): array {
            $row['form_revision_id'] ??= $row['id'] ?? null;
            $row['ip_address'] ??= $row['attestation_ip'] ?? null;
            $row['user_agent'] ??= $row['attestation_user_agent'] ?? null;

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
        if (\App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'attested_at', $this->table)) {
            $this->where($this->table . '.attested_at IS NOT NULL', null, false);
        }

        return $this;
    }
}
