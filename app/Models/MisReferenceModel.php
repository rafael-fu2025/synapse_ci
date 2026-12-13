<?php

declare(strict_types=1);

namespace App\Models;

final class MisReferenceModel extends BranchModel
{
    protected $table = 'mis_references';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;

    protected $allowedFields = [
        'branch_id',
        'kind',
        'code',
        'name',
        'department_code',
        'synced_at',
    ];

    protected $useTimestamps = false;
}
