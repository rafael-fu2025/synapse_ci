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

    public static function computeBmi(mixed $weightKg, mixed $heightCm): ?float
    {
        if (!is_numeric($weightKg) || !is_numeric($heightCm)) {
            return null;
        }
        $weight = (float) $weightKg;
        $height = (float) $heightCm;
        if (!is_finite($weight) || !is_finite($height) || $weight <= 0.0 || $height <= 0.0) {
            return null;
        }
        $heightMeters = $height / 100.0;
        $bmi = round($weight / ($heightMeters * $heightMeters), 2);
        if (!is_finite($bmi) || $bmi <= 0.0 || $bmi > 999.99) {
            return null;
        }
        return $bmi;
    }

    public static function bmiCategory(?float $bmi): ?string
    {
        if ($bmi === null || !is_finite($bmi) || $bmi <= 0.0) {
            return null;
        }
        if ($bmi < 18.5) {
            return 'Underweight';
        }
        if ($bmi < 25.0) {
            return 'Normal';
        }
        if ($bmi < 30.0) {
            return 'Overweight';
        }
        return 'Obese';
    }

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
        if (($row['bmi'] ?? null) === null || $row['bmi'] === '') {
            $computed = self::computeBmi($row['weight_kg'] ?? null, $row['height_cm'] ?? null);
            if ($computed !== null) {
                $row['bmi'] = number_format($computed, 2, '.', '');
            }
        }
        $row['encounter_id'] = isset($row['id']) ? (int) $row['id'] : $encounterId;
        $row['recorded_by_user_id'] = $row['vitals_recorded_by_user_id'] ?? null;
        $row['recorded_at'] = $row['vitals_recorded_at'] ?? null;
        return $row;
    }

    public function findLatestForPersonExcluding(int $personId, int $excludeEncounterId): ?array
    {
        if ($personId <= 0) {
            return null;
        }
        $row = $this->scoped()
            ->where('chart_type', 'clinic_encounter')
            ->where('person_id', $personId)
            ->where('id !=', $excludeEncounterId)
            ->groupStart()
                ->where('bp_systolic IS NOT NULL', null, false)
                ->orWhere('bp_diastolic IS NOT NULL', null, false)
                ->orWhere('pulse_bpm IS NOT NULL', null, false)
                ->orWhere('temp_c IS NOT NULL', null, false)
                ->orWhere('spo2_pct IS NOT NULL', null, false)
                ->orWhere('weight_kg IS NOT NULL', null, false)
                ->orWhere('height_cm IS NOT NULL', null, false)
            ->groupEnd()
            ->orderBy('COALESCE(vitals_recorded_at, visited_at, started_at)', 'DESC', false)
            ->orderBy('id', 'DESC')
            ->first();
        if ($row === null) {
            return null;
        }
        if (($row['bmi'] ?? null) === null || $row['bmi'] === '') {
            $computed = self::computeBmi($row['weight_kg'] ?? null, $row['height_cm'] ?? null);
            if ($computed !== null) {
                $row['bmi'] = number_format($computed, 2, '.', '');
            }
        }
        $row['encounter_id'] = isset($row['id']) ? (int) $row['id'] : null;
        $row['recorded_by_user_id'] = $row['vitals_recorded_by_user_id'] ?? null;
        $row['recorded_at'] = $row['vitals_recorded_at'] ?? $row['visited_at'] ?? $row['started_at'] ?? null;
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
