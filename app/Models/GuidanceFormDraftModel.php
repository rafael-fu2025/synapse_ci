<?php

declare(strict_types=1);

namespace App\Models;

final class GuidanceFormDraftModel extends BranchModel
{
    protected $table = 'guidance_form_drafts';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;

    protected $allowedFields = [
        'branch_id',
        'form_instance_id',
        'version',
        'draft_cipher',
        'draft_nonce',
        'draft_tag',
        'draft_key_version',
        'draft_schema_version',
        'updated_by_user_id',
    ];

    protected $useTimestamps = true;
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';

    public function usesEmbeddedInstanceDrafts(): bool
    {
        return \App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'draft_cipher', 'guidance_form_instances')
            && ! \App\Services\Database\SchemaCapabilities::tableExists($this->db, 'guidance_form_drafts');
    }

    /** @return array<string, mixed>|null */
    public function findByInstance(int $tenantId, int $instanceId): ?array
    {
        if ($this->usesEmbeddedInstanceDrafts()) {
            $row = $this->db->table('guidance_form_instances')
                ->select('id, branch_id, draft_version, draft_cipher, draft_nonce, draft_tag, draft_key_version, draft_schema_version, draft_updated_by_user_id, draft_updated_at, created_at')
                ->where('branch_id', $tenantId)
                ->where('id', $instanceId)
                ->where('draft_cipher IS NOT NULL', null, false)
                ->get()
                ->getRowArray();
            if (! is_array($row)) {
                return null;
            }
            return [
                'id'                   => (int) $row['id'],
                'branch_id'            => (int) $row['branch_id'],
                'form_instance_id'     => (int) $row['id'],
                'version'              => (int) ($row['draft_version'] ?? 1),
                'draft_cipher'         => $row['draft_cipher'],
                'draft_nonce'          => $row['draft_nonce'],
                'draft_tag'            => $row['draft_tag'],
                'draft_key_version'    => (int) $row['draft_key_version'],
                'draft_schema_version' => (string) ($row['draft_schema_version'] ?? '1.0.0'),
                'updated_by_user_id'   => (int) $row['draft_updated_by_user_id'],
                'created_at'           => $row['created_at'],
                'updated_at'           => $row['draft_updated_at'],
            ];
        }

        return $this->scoped($tenantId)->where('form_instance_id', $instanceId)->first();
    }

    /** @param array<string, mixed> $data */
    public function upsertForInstance(int $tenantId, int $instanceId, array $data): int
    {
        if ($this->usesEmbeddedInstanceDrafts()) {
            $existing = $this->findByInstance($tenantId, $instanceId);
            $version = $existing !== null ? ((int) $existing['version'] + 1) : (int) ($data['version'] ?? 1);
            $this->db->table('guidance_form_instances')
                ->where('branch_id', $tenantId)
                ->where('id', $instanceId)
                ->update([
                    'draft_version'            => $version,
                    'draft_cipher'             => $data['draft_cipher'],
                    'draft_nonce'              => $data['draft_nonce'],
                    'draft_tag'                => $data['draft_tag'],
                    'draft_key_version'        => $data['draft_key_version'],
                    'draft_schema_version'     => $data['draft_schema_version'] ?? '1.0.0',
                    'draft_updated_by_user_id' => $data['updated_by_user_id'],
                    'draft_updated_at'         => date('Y-m-d H:i:s'),
                ]);
            return $instanceId;
        }

        $existing = $this->scoped($tenantId)->where('form_instance_id', $instanceId)->first();
        if ($existing !== null) {
            $this->update((int) $existing['id'], [
                'version'              => (int) $existing['version'] + 1,
                'draft_cipher'         => $data['draft_cipher'],
                'draft_nonce'          => $data['draft_nonce'],
                'draft_tag'            => $data['draft_tag'],
                'draft_key_version'    => $data['draft_key_version'],
                'draft_schema_version' => $data['draft_schema_version'] ?? '1.0.0',
                'updated_by_user_id'   => $data['updated_by_user_id'],
            ]);
            return (int) $existing['id'];
        }

        return (int) $this->insert([
            'branch_id'            => $tenantId,
            'form_instance_id'     => $instanceId,
            'version'              => (int) ($data['version'] ?? 1),
            'draft_cipher'         => $data['draft_cipher'],
            'draft_nonce'          => $data['draft_nonce'],
            'draft_tag'            => $data['draft_tag'],
            'draft_key_version'    => $data['draft_key_version'],
            'draft_schema_version' => $data['draft_schema_version'] ?? '1.0.0',
            'updated_by_user_id'   => $data['updated_by_user_id'],
        ]);
    }

    public function clearForInstance(int $tenantId, int $instanceId): void
    {
        if ($this->usesEmbeddedInstanceDrafts()) {
            $this->db->table('guidance_form_instances')
                ->where('branch_id', $tenantId)
                ->where('id', $instanceId)
                ->update([
                    'draft_version'            => null,
                    'draft_cipher'             => null,
                    'draft_nonce'              => null,
                    'draft_tag'                => null,
                    'draft_key_version'        => null,
                    'draft_schema_version'     => null,
                    'draft_updated_by_user_id' => null,
                    'draft_updated_at'         => null,
                ]);
            return;
        }

        $this->where('form_instance_id', $instanceId)->delete();
    }
}

