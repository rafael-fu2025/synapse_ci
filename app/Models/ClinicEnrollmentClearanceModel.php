<?php

declare(strict_types=1);

namespace App\Models;

final class ClinicEnrollmentClearanceModel extends BranchModel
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
        'school_year',
        'semester',
        'applicant_category',
        'labs_json',
        'clearance_status',
        'remarks',
        'cleared_by_user_id',
        'cleared_at',
    ];

    protected $useTimestamps = true;
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';
    protected $deletedField = 'deleted_at';
}

