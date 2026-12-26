<?php

declare(strict_types=1);

namespace App\Models;

use App\Libraries\LikePattern;

final class PersonModel extends BranchModel
{
    protected $table = 'university_users';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = true;

    protected $allowedFields = [
        'branch_id',
        'kind',
        'mis_id',
        'first_name',
        'middle_name',
        'last_name',
        'email',
        'phone',
        'gender',
        'date_of_birth',
        'address',
        'mis_synced_at',
        'mis_payload_hash',
        'program',
        'year_level',
        'section',
        'department',
        'enrollment_type',
        'is_graduating',
        'position',
        'employment_status',
        'is_teaching',
        'blood_type',
        'allergies',
        'chronic_conditions',
        'medical_history_notes',
        'surgical_history',
        'immunization_notes',
        'family_history',
    ];

    protected $useTimestamps = true;
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';
    protected $deletedField = 'deleted_at';

    protected $beforeUpdate = ['applyBranchScope', 'encryptHealthFields'];
    protected $afterFind    = ['populateDerivedEmail', 'decryptHealthFields'];

    protected function encryptHealthFields(array $eventData): array
    {
        if (! isset($eventData['data']) || ! is_array($eventData['data'])) {
            return $eventData;
        }
        $personId = ! empty($eventData['id'])
            ? (is_array($eventData['id']) ? (int) ($eventData['id'][0] ?? 0) : (int) $eventData['id'])
            : (isset($eventData['data']['id']) ? (int) $eventData['data']['id'] : 0);
        if ($personId <= 0) {
            return $eventData;
        }
        $data = $eventData['data'];
        $tenantId = isset($data['branch_id']) ? (int) $data['branch_id'] : \App\Services\CurrentBranch::id();
        $data['branch_id'] = $tenantId;
        $data['id'] = $personId;
        $encrypted = \App\Services\Crypto\EncryptionService::encryptRowFields(
            $data,
            'university_users',
            HealthProfileModel::ENCRYPTED_COLUMNS,
            'id',
            $tenantId
        );
        foreach (HealthProfileModel::ENCRYPTED_COLUMNS as $col) {
            if (array_key_exists($col, $eventData['data'])) {
                $eventData['data'][$col] = $encrypted[$col];
            }
        }

        return $eventData;
    }

    protected function decryptHealthFields(array $eventData): array
    {
        if (empty($eventData['data']) || ! is_array($eventData['data'])) {
            return $eventData;
        }
        if (! empty($eventData['singleton'])) {
            $eventData['data'] = \App\Services\Crypto\EncryptionService::decryptRowFields(
                $eventData['data'],
                'university_users',
                HealthProfileModel::ENCRYPTED_COLUMNS,
                'id'
            );
        } else {
            foreach ($eventData['data'] as $idx => $row) {
                if (is_array($row)) {
                    $eventData['data'][$idx] = \App\Services\Crypto\EncryptionService::decryptRowFields(
                        $row,
                        'university_users',
                        HealthProfileModel::ENCRYPTED_COLUMNS,
                        'id'
                    );
                }
            }
        }

        return $eventData;
    }

    /**
     * Finds a person by their MIS ID and kind within the active tenant.
     */
    public function findByMisId(string $misId, string $kind): ?array
    {
        return $this->scoped()
            ->where('kind', $kind)
            ->where('mis_id', trim($misId))
            ->first();
    }

    /**
     * Search people by name or ID (local database lookup).
     *
     * @return array<int, array<string, mixed>>
     */
    public function search(string $term, int $limit = 20): array
    {
        $term = trim($term);
        if ($term === '') {
            return [];
        }

        $builder = $this->scoped();
        LikePattern::applyGroup($builder->builder(), ['first_name', 'last_name', 'mis_id'], $term);

        return $builder
            ->orderBy('last_name', 'ASC')
            ->orderBy('first_name', 'ASC')
            ->findAll($limit);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function populateDerivedEmail(array $data): array
    {
        if (empty($data['data'])) {
            return $data;
        }

        if (!empty($data['singleton'])) {
            if (empty($data['data']['email']) && !empty($data['data']['first_name']) && !empty($data['data']['last_name'])) {
                $data['data']['email'] = \App\Services\UniversityEmail::derive(
                    (string) $data['data']['first_name'],
                    (string) $data['data']['last_name']
                );
            }
        } elseif (is_array($data['data'])) {
            foreach ($data['data'] as &$row) {
                if (is_array($row) && empty($row['email']) && !empty($row['first_name']) && !empty($row['last_name'])) {
                    $row['email'] = \App\Services\UniversityEmail::derive(
                        (string) $row['first_name'],
                        (string) $row['last_name']
                    );
                }
            }
            unset($row);
        }

        return $data;
    }
}
