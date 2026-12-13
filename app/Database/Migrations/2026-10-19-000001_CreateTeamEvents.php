<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Additive, portable schema: no changes to users or scheduling tables. */
final class CreateTeamEvents extends Migration
{
    public function up(): void
    {
        $id = ['type' => 'BIGINT', 'unsigned' => true];
        $tenant = ['type' => 'INT', 'unsigned' => true];
        $unit = ['type' => 'VARCHAR', 'constraint' => 16];
        $time = ['type' => 'DATETIME'];
        $isSqlite = $this->db->DBDriver === 'SQLite3';
        $scopeCol = $isSqlite ? 'branch_id' : 'tenant_id';
        $branchTable = $isSqlite ? 'branches' : 'tenants';
        $userTable = $isSqlite ? 'user_accounts' : 'users';
        $attributes = $this->db->DBDriver === 'MySQLi' ? ['ENGINE' => 'InnoDB'] : [];
        $this->forge->addField([
            'id' => $id + ['auto_increment' => true],
            $scopeCol => $tenant,
            'unit' => $unit,
            'title' => ['type' => 'VARCHAR', 'constraint' => 160],
            'description' => ['type' => 'TEXT'],
            'location' => ['type' => 'VARCHAR', 'constraint' => 160],
            'starts_at' => $time,
            'ends_at' => $time,
            'created_by_user_id' => $id,
            'status' => ['type' => 'VARCHAR', 'constraint' => 16, 'default' => 'scheduled'],
            'version' => ['type' => 'INT', 'unsigned' => true, 'default' => 1],
            'created_at' => $time,
            'updated_at' => $time,
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey([$scopeCol, 'unit', 'id'], 'team_event_scope');
        $this->forge->addKey([$scopeCol, 'unit', 'status', 'starts_at'], false, false, 'team_event_start');
        $this->forge->addKey([$scopeCol, 'unit', 'ends_at'], false, false, 'team_event_end');
        $this->forge->addForeignKey($scopeCol, $branchTable, 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('created_by_user_id', $userTable, 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('team_events', false, $attributes);

        $this->forge->addField([
            $scopeCol => $tenant,
            'unit' => $unit,
            'event_id' => $id,
            'user_id' => $id,
        ]);
        $this->forge->addPrimaryKey([$scopeCol, 'unit', 'event_id', 'user_id']);
        $this->forge->addKey([$scopeCol, 'unit', 'user_id', 'event_id'], false, false, 'team_event_attendee');
        $this->forge->addForeignKey([$scopeCol, 'unit', 'event_id'], 'team_events', [$scopeCol, 'unit', 'id'],
            'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('user_id', $userTable, 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('team_event_participants', false, $attributes);
    }

    public function down(): void
    {
        $this->forge->dropTable('team_event_participants', true);
        $this->forge->dropTable('team_events', true);
    }
}
