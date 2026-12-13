<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

final class RoleModel extends Model
{
    protected $table = 'roles';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;

    protected $allowedFields = [
        'role_name',
        'description',
        'is_active',
    ];

    protected $useTimestamps = true;
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';

    public function findByName(string $roleName): ?array
    {
        return $this->where('role_name', trim($roleName))->first();
    }
}
