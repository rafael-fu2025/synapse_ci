<?php

declare(strict_types=1);

namespace App\Models;

final class UnitModel extends BranchModel
{
    protected $table = 'units';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;

    protected $allowedFields = [
        'branch_id',
        'code',
        'name',
        'is_active',
    ];

    protected $useTimestamps = true;
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';

    public function findByCode(string $code): ?array
    {
        return $this->scoped()->where('code', strtolower(trim($code)))->first();
    }
}
