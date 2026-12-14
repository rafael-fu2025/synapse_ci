<?php

declare(strict_types=1);

namespace App\Models;

final class ClinicTreatmentModel extends BranchModel
{
    protected $table = 'patient_charts';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = true;

    protected $allowedFields = [
        'branch_id',
        'diagnosis',
        'treatment_plan',
        'services_rendered',
    ];

    protected $useTimestamps = true;
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';
    protected $deletedField = 'deleted_at';

    public function findByEncounterId(int $encounterId): ?array
    {
        $row = $this->scoped()->where('id', $encounterId)->first();
        if ($row === null) {
            return null;
        }
        if (($row['diagnosis'] ?? null) === null && ($row['treatment_plan'] ?? null) === null
            && ($row['services_rendered'] ?? null) === null) {
            return null;
        }
        $row['encounter_id'] = isset($row['id']) ? (int) $row['id'] : $encounterId;
        return $row;
    }

    public function insert($row = null, bool $returnID = true)
    {
        if (is_array($row) && isset($row['encounter_id'])) {
            $encId = (int) $row['encounter_id'];
            unset($row['encounter_id']);
            if ($row !== []) {
                $this->scoped()->update($encId, $row);
            }
            return $returnID ? $encId : true;
        }
        return parent::insert($row, $returnID);
    }

    public function update($id = null, $row = null): bool
    {
        if (is_array($row)) {
            unset($row['encounter_id']);
        }
        return parent::update($id, $row);
    }
}
