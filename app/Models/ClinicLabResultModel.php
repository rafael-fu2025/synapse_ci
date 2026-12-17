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
}

