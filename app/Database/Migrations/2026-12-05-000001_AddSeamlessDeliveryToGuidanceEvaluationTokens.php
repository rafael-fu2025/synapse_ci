<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Adds seamless post-service evaluation delivery columns to `guidance_evaluation_tokens`:
 * - appointment_id (nullable FK to appointments)
 * - person_id (nullable FK to people, used solely for portal lookup of pending invites)
 * - encrypted_token (AES-encrypted raw token while status='issued'; wiped to NULL on redemption)
 * - email_sent_at (timestamp when Gmail SMTP evaluation invitation was dispatched)
 *
 * `guidance_service_evaluations` remains strictly unlinkable (zero person/appointment/token identifiers).
 */
final class AddSeamlessDeliveryToGuidanceEvaluationTokens extends Migration
{
    public function up(): void
    {
        if (! $this->db->tableExists('guidance_evaluation_tokens')) {
            return;
        }

        $fields = [];
        if (! $this->db->fieldExists('appointment_id', 'guidance_evaluation_tokens')) {
            $fields['appointment_id'] = [
                'type'     => 'BIGINT',
                'unsigned' => true,
                'null'     => true,
                'after'    => 'session_id',
            ];
        }
        if (! $this->db->fieldExists('person_id', 'guidance_evaluation_tokens')) {
            $fields['person_id'] = [
                'type'     => 'BIGINT',
                'unsigned' => true,
                'null'     => true,
                'after'    => 'appointment_id',
            ];
        }
        if (! $this->db->fieldExists('encrypted_token', 'guidance_evaluation_tokens')) {
            $fields['encrypted_token'] = [
                'type' => 'TEXT',
                'null' => true,
                'after' => 'token_hash',
            ];
        }
        if (! $this->db->fieldExists('email_sent_at', 'guidance_evaluation_tokens')) {
            $fields['email_sent_at'] = [
                'type' => 'DATETIME',
                'null' => true,
                'after' => 'issued_at',
            ];
        }

        if ($fields !== []) {
            $this->forge->addColumn('guidance_evaluation_tokens', $fields);
            $this->db->resetDataCache();
        }

        $driver = strtolower((string) $this->db->DBDriver);
        $table = $this->db->prefixTable('guidance_evaluation_tokens');

        if ($driver === 'mysqli') {
            $this->ensureIndex($table, 'idx_gevt_person_status', '(`tenant_id`, `person_id`, `status`)');
            $this->ensureIndex($table, 'idx_gevt_appointment', '(`tenant_id`, `appointment_id`)');
            $this->ensureCompositeFk(
                $table,
                'fk_gevt_appointment',
                '(`tenant_id`, `appointment_id`)',
                $this->db->prefixTable('appointments'),
                '(`tenant_id`, `id`)'
            );
            $this->ensureCompositeFk(
                $table,
                'fk_gevt_person',
                '(`tenant_id`, `person_id`)',
                $this->db->prefixTable('people'),
                '(`tenant_id`, `id`)'
            );
        } else {
            $this->db->query("CREATE INDEX IF NOT EXISTS idx_gevt_person_status ON {$table} (tenant_id, person_id, status)");
            $this->db->query("CREATE INDEX IF NOT EXISTS idx_gevt_appointment ON {$table} (tenant_id, appointment_id)");
        }
    }

    public function down(): void
    {
        if (! $this->db->tableExists('guidance_evaluation_tokens')) {
            return;
        }

        $driver = strtolower((string) $this->db->DBDriver);
        $table = $this->db->prefixTable('guidance_evaluation_tokens');
        if ($driver === 'mysqli') {
            foreach (['fk_gevt_appointment', 'fk_gevt_person'] as $fk) {
                if ($this->constraintExists($table, $fk)) {
                    $this->db->query("ALTER TABLE {$table} DROP FOREIGN KEY `{$fk}`");
                }
            }
            foreach (['idx_gevt_person_status', 'idx_gevt_appointment'] as $idx) {
                if ($this->indexExists($table, $idx)) {
                    $this->db->query("ALTER TABLE {$table} DROP INDEX `{$idx}`");
                }
            }
        }

        $drop = array_values(array_filter(
            ['appointment_id', 'person_id', 'encrypted_token', 'email_sent_at'],
            fn (string $col): bool => $this->db->fieldExists($col, 'guidance_evaluation_tokens')
        ));
        if ($drop !== []) {
            $this->forge->dropColumn('guidance_evaluation_tokens', $drop);
        }
    }

    private function indexExists(string $table, string $indexName): bool
    {
        $row = $this->db->query(
            'SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1',
            [$table, $indexName]
        )->getRowArray();
        return $row !== null;
    }

    private function constraintExists(string $table, string $constraintName): bool
    {
        $row = $this->db->query(
            'SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? LIMIT 1',
            [$table, $constraintName]
        )->getRowArray();
        return $row !== null;
    }

    private function ensureIndex(string $table, string $indexName, string $colsSql): void
    {
        if (! $this->indexExists($table, $indexName)) {
            $this->db->query("ALTER TABLE {$table} ADD INDEX `{$indexName}` {$colsSql}");
        }
    }

    private function ensureCompositeFk(
        string $table,
        string $fkName,
        string $colsSql,
        string $refTable,
        string $refColsSql
    ): void {
        if (! $this->constraintExists($table, $fkName)) {
            $this->db->query(
                "ALTER TABLE {$table} ADD CONSTRAINT `{$fkName}` FOREIGN KEY {$colsSql} REFERENCES {$refTable} {$refColsSql} ON DELETE RESTRICT ON UPDATE CASCADE"
            );
        }
    }
}
