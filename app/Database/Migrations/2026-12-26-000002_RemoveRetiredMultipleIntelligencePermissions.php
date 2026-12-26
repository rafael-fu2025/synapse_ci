<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class RemoveRetiredMultipleIntelligencePermissions extends Migration
{
    private const RETIRED_CODES = [
        'guidance.assessments.take',
        'guidance.assessments.view',
    ];

    public function up(): void
    {
        if (!$this->db->tableExists('permissions')) {
            return;
        }

        $rows = $this->db->table('permissions')
            ->select('id')
            ->whereIn('code', self::RETIRED_CODES)
            ->get()
            ->getResultArray();

        $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        if ($ids !== [] && $this->db->tableExists('role_permissions')) {
            $this->db->table('role_permissions')
                ->whereIn('permission_id', $ids)
                ->delete();
        }

        $this->db->table('permissions')
            ->whereIn('code', self::RETIRED_CODES)
            ->delete();
    }

    public function down(): void
    {
        if (!$this->db->tableExists('permissions')) {
            return;
        }

        $definitions = [
            ['code' => 'guidance.assessments.take', 'name' => 'Take assigned guidance assessments', 'module' => 'guidance'],
            ['code' => 'guidance.assessments.view', 'name' => 'View guidance assessment results', 'module' => 'guidance'],
        ];

        $permIds = [];
        foreach ($definitions as $def) {
            $existing = $this->db->table('permissions')->where('code', $def['code'])->get()->getRowArray();
            if ($existing === null) {
                $this->db->table('permissions')->insert($def);
                $permIds[$def['code']] = (int) $this->db->insertID();
            } else {
                $permIds[$def['code']] = (int) $existing['id'];
            }
        }

        if (!$this->db->tableExists('role_permissions')) {
            return;
        }

        foreach (['guidance_admin', 'guidance_supervisor', 'counsellor', 'student', 'employee'] as $role) {
            foreach ($permIds as $pid) {
                $exists = $this->db->table('role_permissions')
                    ->where('role', $role)
                    ->where('permission_id', $pid)
                    ->countAllResults();
                if ($exists === 0) {
                    $this->db->table('role_permissions')->insert([
                        'role'          => $role,
                        'permission_id' => $pid,
                    ]);
                }
            }
        }
    }
}
