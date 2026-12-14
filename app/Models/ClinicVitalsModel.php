<?php

declare(strict_types=1);

namespace App\Models;

final class ClinicVitalsModel extends BranchModel
{
    protected $table = 'patient_charts';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = true;

    protected $allowedFields = [
        'branch_id',
        'bp_systolic',
        'bp_diastolic',
        'pulse_bpm',
        'temp_c',
        'spo2_pct',
        'weight_kg',
        'height_cm',
        'bmi',
        'vitals_recorded_by_user_id',
        'vitals_recorded_at',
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
        if (($row['bp_systolic'] ?? null) === null && ($row['bp_diastolic'] ?? null) === null
            && ($row['pulse_bpm'] ?? null) === null && ($row['temp_c'] ?? null) === null
            && ($row['spo2_pct'] ?? null) === null && ($row['weight_kg'] ?? null) === null
            && ($row['height_cm'] ?? null) === null) {
            return null;
        }
        $row['encounter_id'] = isset($row['id']) ? (int) $row['id'] : $encounterId;
        $row['recorded_by_user_id'] = $row['vitals_recorded_by_user_id'] ?? null;
        $row['recorded_at'] = $row['vitals_recorded_at'] ?? null;
        return $row;
    }

    public function insert($row = null, bool $returnID = true)
    {
        if (is_array($row) && isset($row['encounter_id'])) {
            $encId = (int) $row['encounter_id'];
            $mapped = $this->mapVitalsInput($row);
            if ($mapped !== []) {
                $this->scoped()->update($encId, $mapped);
            }
            return $returnID ? $encId : true;
        }
        return parent::insert($row, $returnID);
    }

    public function update($id = null, $row = null): bool
    {
        if (is_array($row)) {
            $row = $this->mapVitalsInput($row);
        }
        return parent::update($id, $row);
    }

    private function mapVitalsInput(array $row): array
    {
        unset($row['encounter_id']);
        if (array_key_exists('recorded_by_user_id', $row)) {
            $row['vitals_recorded_by_user_id'] = $row['recorded_by_user_id'];
            unset($row['recorded_by_user_id']);
        }
        if (array_key_exists('recorded_at', $row)) {
            $row['vitals_recorded_at'] = $row['recorded_at'];
            unset($row['recorded_at']);
        }
        return $row;
    }
}
