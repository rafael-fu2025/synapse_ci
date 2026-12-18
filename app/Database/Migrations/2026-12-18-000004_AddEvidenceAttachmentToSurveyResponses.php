<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Adds optional completion-evidence attachment metadata columns to `survey_responses`
 * for external-link Guidance surveys (images and PDFs stored outside webroot).
 */
final class AddEvidenceAttachmentToSurveyResponses extends Migration
{
    public function up(): void
    {
        if (! $this->db->tableExists('survey_responses')) {
            return;
        }

        $isMySql = $this->db->DBDriver === 'MySQLi';
        $fields = [
            'attachment_disk_path'     => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true, 'default' => null],
            'attachment_original_name' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true, 'default' => null],
            'attachment_mime'          => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true, 'default' => null],
            'attachment_size_bytes'    => $isMySql
                ? ['type' => 'INT', 'unsigned' => true, 'null' => true, 'default' => null]
                : ['type' => 'INTEGER', 'null' => true, 'default' => null],
            'attachment_sha256'        => ['type' => 'CHAR', 'constraint' => 64, 'null' => true, 'default' => null],
        ];

        $toAdd = [];
        foreach ($fields as $name => $definition) {
            if (! $this->db->fieldExists($name, 'survey_responses')) {
                $toAdd[$name] = $definition;
            }
        }

        if ($toAdd !== []) {
            $this->forge->addColumn('survey_responses', $toAdd);
        }
    }

    public function down(): void
    {
        if (! $this->db->tableExists('survey_responses')) {
            return;
        }

        foreach ([
            'attachment_sha256',
            'attachment_size_bytes',
            'attachment_mime',
            'attachment_original_name',
            'attachment_disk_path',
        ] as $column) {
            if ($this->db->fieldExists($column, 'survey_responses')) {
                $this->forge->dropColumn('survey_responses', $column);
            }
        }
    }
}
