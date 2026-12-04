<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class CreatePortalCardBrandingTable extends Migration
{
    public function up(): void
    {
        if ($this->db->tableExists('portal_card_branding')) {
            return;
        }

        $isMySql = $this->db->DBDriver === 'MySQLi';
        $pkField = $isMySql
            ? ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true]
            : ['type' => 'INTEGER', 'auto_increment' => true];
        $attributes = $isMySql ? ['ENGINE' => 'InnoDB'] : [];

        $this->forge->addField([
            'id' => $pkField,
            'tenant_id' => [
                'type'     => 'INT',
                'unsigned' => true,
                'null'     => false,
                'default'  => 1,
            ],
            'asset_file' => [
                'type'       => 'VARCHAR',
                'constraint' => 120,
                'null'       => true,
                'comment'    => 'Managed filename inside tenant private store; NULL uses built-in default.',
            ],
            'mime_type' => [
                'type'       => 'VARCHAR',
                'constraint' => 32,
                'null'       => true,
            ],
            'width' => [
                'type'     => 'INT',
                'unsigned' => true,
                'null'     => true,
            ],
            'height' => [
                'type'     => 'INT',
                'unsigned' => true,
                'null'     => true,
            ],
            'content_hash' => [
                'type'       => 'VARCHAR',
                'constraint' => 64,
                'null'       => true,
            ],
            'school_year_label' => [
                'type'       => 'VARCHAR',
                'constraint' => 64,
                'null'       => true,
                'comment'    => 'Optional academic year or campaign label (e.g. AY 2026-2027).',
            ],
            'updated_by_user_id' => [
                'type'     => 'BIGINT',
                'unsigned' => true,
                'null'     => true,
            ],
            'created_at' => [
                'type' => 'DATETIME',
                'null' => false,
            ],
            'updated_at' => [
                'type' => 'DATETIME',
                'null' => false,
            ],
        ]);

        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('tenant_id', 'uq_portal_card_branding_tenant');

        if ($isMySql) {
            $this->forge->addForeignKey('tenant_id', 'tenants', 'id', 'RESTRICT', 'RESTRICT', 'fk_portal_card_branding_tenant');
            $this->forge->addForeignKey('updated_by_user_id', 'users', 'id', 'SET NULL', 'RESTRICT', 'fk_portal_card_branding_user');
        }

        $this->forge->createTable('portal_card_branding', true, $attributes);
    }

    public function down(): void
    {
        $this->forge->dropTable('portal_card_branding', true);
    }
}
