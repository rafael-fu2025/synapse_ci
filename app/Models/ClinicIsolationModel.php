<?php

declare(strict_types=1);

namespace App\Models;

final class ClinicIsolationModel extends BranchModel
{
    protected $table = 'clinic_cases';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = true;

    protected $allowedFields = [
        'branch_id',
        'case_type',
        'person_id',
        'encounter_id',
        'condition_code',
        'condition_code_cipher',
        'condition_code_hmac',
        'condition_other',
        'condition_other_cipher',
        'isolation_start_date',
        'isolation_days',
        'isolation_end_date',
        'clearance_status',
        'cleared_at',
        'cleared_by_user_id',
        'notes',
        'notes_cipher',
        'reported_by_user_id',
    ];

    protected $useTimestamps = true;
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';
    protected $deletedField = 'deleted_at';
}

