<?php

declare(strict_types=1);

namespace App\Models;

final class GuidanceDocumentIssuanceModel extends BranchModel
{
    protected $table = 'guidance_form_instances';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;

    protected $allowedFields = [
        'branch_id',
        'record_kind',
        'parent_instance_id',
        'form_instance_id',
        'form_revision_id',
        'verification_code',
        'pdf_sha256',
        'renderer_version',
        'issued_by_user_id',
        'issued_at',
        'status',
        'void_reason',
        'voided_by_user_id',
        'voided_at',
        'created_at',
        'updated_at',
    ];

    protected $useTimestamps = false;

    public const ENCRYPTED_COLUMNS = ['void_reason'];

    protected $beforeInsert = ['injectBranchId', 'mapIssuanceWriteFields', 'encryptFields'];
    protected $beforeUpdate = ['applyBranchScope', 'mapIssuanceWriteFields', 'encryptFields'];
    protected $afterFind    = ['hydrateIssuanceAliases', 'decryptFields'];

    protected function encryptFields(array $eventData): array
    {
        if (! isset($eventData['data']) || ! is_array($eventData['data']) || empty($eventData['data']['void_reason'])) {
            return $eventData;
        }
        $data = $eventData['data'];
        $tenantId = isset($data['branch_id']) ? (int) $data['branch_id'] : \App\Services\CurrentBranch::id();
        $personId = isset($data['person_id']) ? (int) $data['person_id'] : null;
        if (($personId === null || $personId <= 0) && ! empty($eventData['id'])) {
            $rowId = is_array($eventData['id']) ? (int) ($eventData['id'][0] ?? 0) : (int) $eventData['id'];
            if ($rowId > 0) {
                $existing = $this->db->table($this->table)->select('person_id')
                    ->where('branch_id', $tenantId)->where('id', $rowId)->get()->getRowArray();
                $personId = isset($existing['person_id']) && (int) $existing['person_id'] > 0 ? (int) $existing['person_id'] : null;
            }
        }
        $data['branch_id'] = $tenantId;
        if ($personId !== null) {
            $data['person_id'] = $personId;
        }
        $encrypted = \App\Services\Crypto\EncryptionService::encryptRowFields(
            $data,
            'guidance_form_instances',
            self::ENCRYPTED_COLUMNS,
            'person_id',
            $tenantId
        );
        $eventData['data']['void_reason'] = $encrypted['void_reason'];

        return $eventData;
    }

    protected function decryptFields(array $eventData): array
    {
        if (empty($eventData['data']) || ! is_array($eventData['data'])) {
            return $eventData;
        }
        if (! empty($eventData['singleton'])) {
            $eventData['data'] = \App\Services\Crypto\EncryptionService::decryptRowFields(
                $eventData['data'],
                'guidance_form_instances',
                self::ENCRYPTED_COLUMNS,
                'person_id'
            );
        } else {
            foreach ($eventData['data'] as $idx => $row) {
                if (is_array($row)) {
                    $eventData['data'][$idx] = \App\Services\Crypto\EncryptionService::decryptRowFields(
                        $row,
                        'guidance_form_instances',
                        self::ENCRYPTED_COLUMNS,
                        'person_id'
                    );
                }
            }
        }

        return $eventData;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function mapIssuanceWriteFields(array $data): array
    {
        if (! isset($data['data']) || ! is_array($data['data'])) {
            return $data;
        }
        if (array_key_exists('form_instance_id', $data['data'])) {
            $data['data']['parent_instance_id'] ??= $data['data']['form_instance_id'];
            unset($data['data']['form_instance_id']);
        }
        $now = date('Y-m-d H:i:s');
        $data['data']['record_kind'] ??= 'document_issuance';
        $data['data']['created_at'] ??= $data['data']['issued_at'] ?? $now;
        $data['data']['updated_at'] ??= $now;

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function hydrateIssuanceAliases(array $data): array
    {
        if (! isset($data['data']) || ! is_array($data['data'])) {
            return $data;
        }
        $hydrate = static function (array $row): array {
            if (! array_key_exists('form_instance_id', $row) && array_key_exists('parent_instance_id', $row)) {
                $row['form_instance_id'] = $row['parent_instance_id'];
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
            $this->where($this->table . '.record_kind', 'document_issuance');
        }

        return $this;
    }
}
