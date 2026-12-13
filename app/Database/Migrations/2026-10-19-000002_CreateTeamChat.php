<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class CreateTeamChat extends Migration
{
    public function up(): void
    {
        $id = ['type' => 'BIGINT', 'unsigned' => true];
        $tenant = ['type' => 'INT', 'unsigned' => true];
        $unit = ['type' => 'VARCHAR', 'constraint' => 16];
        $isSqlite = $this->db->DBDriver === 'SQLite3';
        $scopeCol = $isSqlite ? 'branch_id' : 'tenant_id';
        $branchTable = $isSqlite ? 'branches' : 'tenants';
        $userTable = $isSqlite ? 'user_accounts' : 'users';
        $attributes = $this->db->DBDriver === 'MySQLi' ? ['ENGINE' => 'InnoDB'] : [];
        $this->forge->addField([
            'id' => $id + ['auto_increment' => true],
            $scopeCol => $tenant,
            'unit' => $unit,
            'sender_user_id' => $id,
            'client_nonce' => ['type' => 'VARCHAR', 'constraint' => 36],
            'body' => ['type' => 'TEXT'],
            'task_id' => $id + ['null' => true],
            'created_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey([$scopeCol, 'unit', 'sender_user_id', 'client_nonce'], 'team_chat_nonce');
        $this->forge->addKey([$scopeCol, 'unit', 'id'], false, false, 'team_chat_page');
        $this->forge->addForeignKey($scopeCol, $branchTable, 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('sender_user_id', $userTable, 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey([$scopeCol, 'unit', 'task_id'], 'team_tasks', [$scopeCol, 'unit', 'id'],
            'RESTRICT', 'RESTRICT');
        $this->forge->createTable('team_chat_messages', false, $attributes);

        $this->forge->addField([
            $scopeCol => $tenant,
            'unit' => $unit,
            'user_id' => $id,
            'last_read_message_id' => $id + ['default' => 0],
        ]);
        $this->forge->addPrimaryKey([$scopeCol, 'unit', 'user_id']);
        $this->forge->addForeignKey($scopeCol, $branchTable, 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('user_id', $userTable, 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('team_chat_reads', false, $attributes);
    }

    public function down(): void
    {
        $this->forge->dropTable('team_chat_reads', true);
        $this->forge->dropTable('team_chat_messages', true);
    }
}
