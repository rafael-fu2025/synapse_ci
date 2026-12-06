<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Creates the MariaDB-backed asynchronous job queue (`background_jobs`) and dead-letter
 * queue (`background_jobs_failed`) for off-request fanout, email delivery, and retries
 * (Phase 2 / PERF-01).
 */
final class CreateBackgroundJobsQueue extends Migration
{
    public function up(): void
    {
        if (! $this->db->tableExists('background_jobs')) {
            $this->forge->addField([
                'id' => [
                    'type'           => 'BIGINT',
                    'unsigned'       => true,
                    'auto_increment' => true,
                ],
                'tenant_id' => [
                    'type'     => 'INT',
                    'unsigned' => true,
                    'null'     => false,
                ],
                'queue' => [
                    'type'       => 'VARCHAR',
                    'constraint' => 64,
                    'default'    => 'default',
                    'null'       => false,
                ],
                'job_class' => [
                    'type'       => 'VARCHAR',
                    'constraint' => 191,
                    'null'       => false,
                ],
                'payload_json' => [
                    'type' => 'LONGTEXT',
                    'null' => false,
                ],
                'idempotency_key' => [
                    'type'       => 'VARCHAR',
                    'constraint' => 128,
                    'null'       => true,
                ],
                'status' => [
                    'type'       => 'VARCHAR',
                    'constraint' => 24,
                    'default'    => 'queued',
                    'null'       => false,
                ],
                'attempts' => [
                    'type'     => 'INT',
                    'unsigned' => true,
                    'default'  => 0,
                    'null'     => false,
                ],
                'max_attempts' => [
                    'type'     => 'INT',
                    'unsigned' => true,
                    'default'  => 3,
                    'null'     => false,
                ],
                'available_at' => [
                    'type' => 'DATETIME',
                    'null' => false,
                ],
                'reserved_at' => [
                    'type' => 'DATETIME',
                    'null' => true,
                ],
                'completed_at' => [
                    'type' => 'DATETIME',
                    'null' => true,
                ],
                'last_error' => [
                    'type'       => 'VARCHAR',
                    'constraint' => 512,
                    'null'       => true,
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
            $this->forge->addKey(['queue', 'status', 'available_at', 'id'], false, false, 'idx_bgj_claim');
            $this->forge->addKey(['tenant_id', 'status'], false, false, 'idx_bgj_tenant_status');
            $this->forge->addUniqueKey(['tenant_id', 'idempotency_key'], 'uq_bgj_tenant_idem');
            $this->forge->createTable('background_jobs', true);
        }

        if (! $this->db->tableExists('background_jobs_failed')) {
            $this->forge->addField([
                'id' => [
                    'type'           => 'BIGINT',
                    'unsigned'       => true,
                    'auto_increment' => true,
                ],
                'tenant_id' => [
                    'type'     => 'INT',
                    'unsigned' => true,
                    'null'     => false,
                ],
                'source_job_id' => [
                    'type'     => 'BIGINT',
                    'unsigned' => true,
                    'null'     => true,
                ],
                'queue' => [
                    'type'       => 'VARCHAR',
                    'constraint' => 64,
                    'null'       => false,
                ],
                'job_class' => [
                    'type'       => 'VARCHAR',
                    'constraint' => 191,
                    'null'       => false,
                ],
                'payload_json' => [
                    'type' => 'LONGTEXT',
                    'null' => false,
                ],
                'attempts' => [
                    'type'     => 'INT',
                    'unsigned' => true,
                    'default'  => 1,
                    'null'     => false,
                ],
                'error_class' => [
                    'type'       => 'VARCHAR',
                    'constraint' => 191,
                    'null'       => false,
                ],
                'error_summary' => [
                    'type'       => 'VARCHAR',
                    'constraint' => 512,
                    'null'       => false,
                ],
                'failed_at' => [
                    'type' => 'DATETIME',
                    'null' => false,
                ],
            ]);
            $this->forge->addPrimaryKey('id');
            $this->forge->addKey(['tenant_id', 'failed_at'], false, false, 'idx_bgjf_tenant_failed');
            $this->forge->createTable('background_jobs_failed', true);
        }

        $this->db->resetDataCache();
    }

    public function down(): void
    {
        $this->forge->dropTable('background_jobs_failed', true);
        $this->forge->dropTable('background_jobs', true);
        $this->db->resetDataCache();
    }
}
