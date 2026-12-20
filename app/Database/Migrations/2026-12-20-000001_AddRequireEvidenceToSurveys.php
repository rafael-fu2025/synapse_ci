<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Adds a per-survey `require_evidence` flag on `surveys` so authors can choose
 * whether completion proof (screenshot or PDF) is optional or required for
 * external-link Guidance surveys.
 */
final class AddRequireEvidenceToSurveys extends Migration
{
    public function up(): void
    {
        if (! $this->db->tableExists('surveys')) {
            return;
        }
        if ($this->db->fieldExists('require_evidence', 'surveys')) {
            return;
        }

        $isMySql = $this->db->DBDriver === 'MySQLi';
        $this->forge->addColumn('surveys', [
            'require_evidence' => $isMySql
                ? ['type' => 'TINYINT', 'constraint' => 1, 'unsigned' => true, 'null' => false, 'default' => 0]
                : ['type' => 'INTEGER', 'null' => false, 'default' => 0],
        ]);
    }

    public function down(): void
    {
        if (! $this->db->tableExists('surveys')) {
            return;
        }
        if ($this->db->fieldExists('require_evidence', 'surveys')) {
            $this->forge->dropColumn('surveys', 'require_evidence');
        }
    }
}
