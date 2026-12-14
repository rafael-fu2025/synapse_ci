<?php

declare(strict_types=1);

namespace App\Models;

/**
 * Facade over health profile columns consolidated directly on `university_users`.
 */
final class HealthProfileModel extends BranchModel
{
    protected $table = 'university_users';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = true;

    protected $allowedFields = [
        'branch_id',
        'blood_type',
        'allergies',
        'chronic_conditions',
        'medical_history_notes',
        'surgical_history',
        'immunization_notes',
        'family_history',
        'emergency_contact_name',
        'emergency_contact_phone',
        'emergency_contact_relationship',
    ];

    protected $useTimestamps = true;
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';
    protected $deletedField = 'deleted_at';

    public function where($key, $value = null, ?bool $escape = null)
    {
        if (is_string($key)) {
            if ($key === 'person_id') {
                $key = 'id';
            } elseif ($key === $this->table . '.person_id') {
                $key = $this->table . '.id';
            }
        } elseif (is_array($key)) {
            $mapped = [];
            foreach ($key as $k => $v) {
                if ($k === 'person_id') {
                    $k = 'id';
                } elseif ($k === $this->table . '.person_id') {
                    $k = $this->table . '.id';
                }
                $mapped[$k] = $v;
            }
            $key = $mapped;
        }

        return parent::where($key, $value, $escape);
    }

    public function findByPersonId(int $personId): ?array
    {
        $row = $this->scoped()->where('id', $personId)->first();
        if ($row === null) {
            return null;
        }
        $hasHealth = ($row['blood_type'] ?? null) !== null || ($row['allergies'] ?? null) !== null
            || ($row['chronic_conditions'] ?? null) !== null || ($row['medical_history_notes'] ?? null) !== null
            || ($row['surgical_history'] ?? null) !== null || ($row['immunization_notes'] ?? null) !== null
            || ($row['family_history'] ?? null) !== null || ($row['emergency_contact_name'] ?? null) !== null
            || ($row['emergency_contact_phone'] ?? null) !== null || ($row['emergency_contact_relationship'] ?? null) !== null;
        if (! $hasHealth) {
            return null;
        }
        $row['person_id'] = isset($row['id']) ? (int) $row['id'] : $personId;
        return $row;
    }

    public function insert($row = null, bool $returnID = true)
    {
        if (is_array($row) && isset($row['person_id'])) {
            $personId = (int) $row['person_id'];
            unset($row['person_id']);
            if ($row !== []) {
                $this->scoped()->update($personId, $row);
            }
            return $returnID ? $personId : true;
        }
        return parent::insert($row, $returnID);
    }

    public function update($id = null, $row = null): bool
    {
        if (is_array($row)) {
            unset($row['person_id']);
        }
        return parent::update($id, $row);
    }
}
