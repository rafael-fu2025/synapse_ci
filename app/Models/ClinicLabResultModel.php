<?php

declare(strict_types=1);

namespace App\Models;

final class ClinicLabResultModel extends BranchModel
{
    protected $table = 'clinic_lab_results';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = true;

    protected $allowedFields = [
        'branch_id',
        'person_id',
        'encounter_id',
        'school_year',
        'context_type',
        'test_name',
        'result_status',
        'result_summary',
        'clinical_notes',
        'requested_at',
        'submitted_at',
        'recorded_by_user_id',
        'attachment_disk_path',
        'attachment_original_name',
        'attachment_mime',
        'attachment_size_bytes',
        'attachment_sha256',
    ];

    protected $useTimestamps = true;
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';
    protected $deletedField = 'deleted_at';

    public const ENCRYPTED_COLUMNS = ['result_summary', 'clinical_notes'];

    protected $beforeInsert = ['injectBranchId', 'encryptFields'];
    protected $beforeUpdate = ['applyBranchScope', 'encryptFields'];
    protected $afterFind    = ['decryptFields'];

    protected function encryptFields(array $eventData): array
    {
        if (! isset($eventData['data']) || ! is_array($eventData['data'])) {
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
            'clinic_lab_results',
            self::ENCRYPTED_COLUMNS,
            'person_id',
            $tenantId
        );
        foreach (self::ENCRYPTED_COLUMNS as $col) {
            if (array_key_exists($col, $eventData['data'])) {
                $eventData['data'][$col] = $encrypted[$col];
            }
        }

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
                'clinic_lab_results',
                self::ENCRYPTED_COLUMNS,
                'person_id'
            );
        } else {
            foreach ($eventData['data'] as $idx => $row) {
                if (is_array($row)) {
                    $eventData['data'][$idx] = \App\Services\Crypto\EncryptionService::decryptRowFields(
                        $row,
                        'clinic_lab_results',
                        self::ENCRYPTED_COLUMNS,
                        'person_id'
                    );
                }
            }
        }

        return $eventData;
    }
}

