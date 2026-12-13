<?php

declare(strict_types=1);

namespace App\Models;

final class AvailabilityExceptionModel extends BranchModel
{
    protected $table = 'provider_availability';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;

    protected $allowedFields = [
        'branch_id',
        'entry_type',
        'provider_user_id',
        'staff_assignment_id',
        'exception_date',
        'is_unavailable',
        'custom_start_time',
        'custom_end_time',
        'reason',
        'is_active',
    ];

    protected $useTimestamps = true;
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';

    public function insert($row = null, bool $returnID = true)
    {
        if (is_array($row)) {
            $row['entry_type'] = 'exception';
            $row['is_active'] ??= 1;
        }
        return parent::insert($row, $returnID);
    }

    public static function snapshotToken(array $row): string
    {
        $values = [];
        foreach (['id', 'branch_id', 'staff_assignment_id', 'exception_date', 'is_unavailable', 'custom_start_time', 'custom_end_time', 'reason', 'updated_at'] as $key) {
            $values[$key] = (string) ($row[$key] ?? '');
        }
        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    }

    public function forUnit(string $unit): array
    {
        $b = $this->scoped()->select('provider_availability.*, CONCAT_WS(\' \', p.first_name, p.last_name) AS provider_name')
            ->join('unit_staff s', 's.id = provider_availability.staff_assignment_id AND s.branch_id = provider_availability.branch_id')
            ->join('university_users p', 'p.id = s.person_id AND p.branch_id = s.branch_id')
            ->where('s.unit', $unit);
        if (\App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'entry_type', 'provider_availability')) {
            $b->where('provider_availability.entry_type', 'exception');
        }
        return $b->orderBy('exception_date', 'DESC')->orderBy('provider_availability.id', 'DESC')->findAll();
    }

    /** The identifier is a department staff assignment ID, never a legacy user ID. */
    public function findException(int $assignmentId, string $date): ?array
    {
        $b = $this->scoped()
            ->where('staff_assignment_id', $assignmentId)
            ->where('exception_date', $date);
        if (\App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'entry_type', 'provider_availability')) {
            $b->where('entry_type', 'exception');
        }
        return $b->first();
    }
}
