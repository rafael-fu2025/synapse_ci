<?php

declare(strict_types=1);

namespace App\Models;

/**
 * Facade over employee profile columns consolidated directly on `university_users`.
 */
final class EmployeeProfileModel extends BranchModel
{
    protected $table = 'university_users';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = true;

    protected $allowedFields = [
        'branch_id',
        'department',
        'position',
        'employment_status',
        'is_teaching',
    ];

    protected $useTimestamps = true;
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';
    protected $deletedField = 'deleted_at';

    public function findByPersonId(int $personId): ?array
    {
        $row = $this->scoped()->where('id', $personId)->first();
        if ($row === null) {
            return null;
        }
        if (($row['position'] ?? null) === null && ($row['employment_status'] ?? null) === null
            && ($row['is_teaching'] ?? null) === null && ($row['kind'] ?? null) !== 'employee') {
            return null;
        }
        $row['person_id'] = (int) $row['id'];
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
