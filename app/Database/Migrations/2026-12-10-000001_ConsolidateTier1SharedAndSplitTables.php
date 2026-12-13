<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use App\Services\Audit\AuditService;
use App\Services\CurrentTenant;
use CodeIgniter\Database\Migration;
use RuntimeException;

/**
 * Tier 1 Schema Consolidation (110 -> 104 active application tables, preserving 1NF/3NF):
 * 1. Unify 4 student audience targeting tables into 2 shared tables with nullable composite FKs + CHECK:
 *    - announcement_target_year_levels + survey_target_year_levels -> engagement_target_year_levels
 *    - announcement_target_categories + survey_target_categories -> engagement_target_categories
 * 2. Fold strict 1:1 portal_card_branding into tenants (card_logo_* columns).
 * 3. Merge team_task_activity into team_task_comments (entry_type = 'comment' | 'activity').
 * 4. Drop already-retired guidance_document_jobs table (official PDFs compile on demand via issueDocument).
 * 5. Fold ai_storage_audit into the hash-chained audit_events ledger and drop ai_storage_audit.
 */
final class ConsolidateTier1SharedAndSplitTables extends Migration
{
    public function up(): void
    {
        if ($this->db->DBDriver !== 'MySQLi') {
            return;
        }

        $this->unifyEngagementAudienceTargets();
        $this->foldPortalCardBrandingIntoTenants();
        $this->mergeTeamTaskActivityIntoComments();
        $this->dropRetiredGuidanceDocumentJobs();
        $this->foldAiStorageAuditIntoAuditEvents();

        $this->db->resetDataCache();
    }

    public function down(): void
    {
        throw new RuntimeException('Tier 1 schema consolidation is forward-only.');
    }

    private function unifyEngagementAudienceTargets(): void
    {
        $hasAnnouncements = $this->db->tableExists('announcements');
        $hasSurveys = $this->db->tableExists('surveys');
        if (! $hasAnnouncements || ! $hasSurveys) {
            return;
        }

        $this->ensureUniqueKey('announcements', 'uq_ann_tenant_id', ['tenant_id', 'id']);
        $this->ensureUniqueKey('surveys', 'uq_srv_tenant_id', ['tenant_id', 'id']);

        if (! $this->db->tableExists('engagement_target_year_levels')) {
            $fkAnn = $this->db->protectIdentifiers($this->constraintName('fk_etyl_announcement'));
            $fkSrv = $this->db->protectIdentifiers($this->constraintName('fk_etyl_survey'));
            $chk = $this->db->protectIdentifiers($this->constraintName('chk_etyl_single_parent'));
            $this->sql(
                "CREATE TABLE {engagement_target_year_levels} (
                    id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                    tenant_id INT(10) UNSIGNED NOT NULL,
                    announcement_id BIGINT(20) UNSIGNED NULL,
                    survey_id BIGINT(20) UNSIGNED NULL,
                    year_level TINYINT(3) UNSIGNED NOT NULL,
                    PRIMARY KEY (id),
                    UNIQUE KEY uq_etyl_ann_yr (tenant_id, announcement_id, year_level),
                    UNIQUE KEY uq_etyl_srv_yr (tenant_id, survey_id, year_level),
                    KEY idx_etyl_ann (tenant_id, announcement_id),
                    KEY idx_etyl_srv (tenant_id, survey_id),
                    CONSTRAINT {$fkAnn}
                        FOREIGN KEY (tenant_id, announcement_id) REFERENCES {announcements}(tenant_id, id)
                        ON DELETE CASCADE ON UPDATE RESTRICT,
                    CONSTRAINT {$fkSrv}
                        FOREIGN KEY (tenant_id, survey_id) REFERENCES {surveys}(tenant_id, id)
                        ON DELETE CASCADE ON UPDATE RESTRICT,
                    CONSTRAINT {$chk}
                        CHECK ((announcement_id IS NOT NULL) <> (survey_id IS NOT NULL))
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
        }

        if (! $this->db->tableExists('engagement_target_categories')) {
            $fkAnn = $this->db->protectIdentifiers($this->constraintName('fk_etc_announcement'));
            $fkSrv = $this->db->protectIdentifiers($this->constraintName('fk_etc_survey'));
            $chk = $this->db->protectIdentifiers($this->constraintName('chk_etc_single_parent'));
            $this->sql(
                "CREATE TABLE {engagement_target_categories} (
                    id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                    tenant_id INT(10) UNSIGNED NOT NULL,
                    announcement_id BIGINT(20) UNSIGNED NULL,
                    survey_id BIGINT(20) UNSIGNED NULL,
                    student_category VARCHAR(32) NOT NULL,
                    PRIMARY KEY (id),
                    UNIQUE KEY uq_etc_ann_cat (tenant_id, announcement_id, student_category),
                    UNIQUE KEY uq_etc_srv_cat (tenant_id, survey_id, student_category),
                    KEY idx_etc_ann (tenant_id, announcement_id),
                    KEY idx_etc_srv (tenant_id, survey_id),
                    CONSTRAINT {$fkAnn}
                        FOREIGN KEY (tenant_id, announcement_id) REFERENCES {announcements}(tenant_id, id)
                        ON DELETE CASCADE ON UPDATE RESTRICT,
                    CONSTRAINT {$fkSrv}
                        FOREIGN KEY (tenant_id, survey_id) REFERENCES {surveys}(tenant_id, id)
                        ON DELETE CASCADE ON UPDATE RESTRICT,
                    CONSTRAINT {$chk}
                        CHECK ((announcement_id IS NOT NULL) <> (survey_id IS NOT NULL))
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
        }

        if ($this->db->tableExists('announcement_target_year_levels')) {
            $this->sql(
                'INSERT IGNORE INTO {engagement_target_year_levels} (tenant_id, announcement_id, survey_id, year_level)
                 SELECT tenant_id, announcement_id, NULL, year_level FROM {announcement_target_year_levels}'
            );
            $this->sql('DROP TABLE IF EXISTS {announcement_target_year_levels}');
        }

        if ($this->db->tableExists('survey_target_year_levels')) {
            $this->sql(
                'INSERT IGNORE INTO {engagement_target_year_levels} (tenant_id, announcement_id, survey_id, year_level)
                 SELECT tenant_id, NULL, survey_id, year_level FROM {survey_target_year_levels}'
            );
            $this->sql('DROP TABLE IF EXISTS {survey_target_year_levels}');
        }

        if ($this->db->tableExists('announcement_target_categories')) {
            $this->sql(
                'INSERT IGNORE INTO {engagement_target_categories} (tenant_id, announcement_id, survey_id, student_category)
                 SELECT tenant_id, announcement_id, NULL, student_category FROM {announcement_target_categories}'
            );
            $this->sql('DROP TABLE IF EXISTS {announcement_target_categories}');
        }

        if ($this->db->tableExists('survey_target_categories')) {
            $this->sql(
                'INSERT IGNORE INTO {engagement_target_categories} (tenant_id, announcement_id, survey_id, student_category)
                 SELECT tenant_id, NULL, survey_id, student_category FROM {survey_target_categories}'
            );
            $this->sql('DROP TABLE IF EXISTS {survey_target_categories}');
        }
    }

    private function foldPortalCardBrandingIntoTenants(): void
    {
        if (! $this->db->tableExists('tenants')) {
            return;
        }

        $columns = [
            'card_logo_asset_file'         => 'VARCHAR(120) NULL',
            'card_logo_mime_type'          => 'VARCHAR(32) NULL',
            'card_logo_width'              => 'INT(10) UNSIGNED NULL',
            'card_logo_height'             => 'INT(10) UNSIGNED NULL',
            'card_logo_content_hash'       => 'VARCHAR(64) NULL',
            'card_logo_school_year_label'  => 'VARCHAR(64) NULL',
            'card_logo_updated_by_user_id' => 'BIGINT(20) UNSIGNED NULL',
            'card_logo_updated_at'         => 'DATETIME NULL',
        ];

        foreach ($columns as $col => $definition) {
            if (! $this->db->fieldExists($col, 'tenants')) {
                $this->sql("ALTER TABLE {tenants} ADD COLUMN `{$col}` {$definition}");
            }
        }

        $fkName = $this->constraintName('fk_tenants_card_logo_user');
        if ($this->db->tableExists('users') && ! $this->constraintExists('tenants', $fkName)) {
            $this->sql(
                'ALTER TABLE {tenants} ADD CONSTRAINT ' . $this->db->protectIdentifiers($fkName) .
                ' FOREIGN KEY (card_logo_updated_by_user_id) REFERENCES {users}(id) ON DELETE SET NULL ON UPDATE RESTRICT'
            );
        }

        if ($this->db->tableExists('portal_card_branding')) {
            $this->sql(
                'UPDATE {tenants} t
                 INNER JOIN {portal_card_branding} b ON b.tenant_id = t.id
                 SET t.card_logo_asset_file = b.asset_file,
                     t.card_logo_mime_type = b.mime_type,
                     t.card_logo_width = b.width,
                     t.card_logo_height = b.height,
                     t.card_logo_content_hash = b.content_hash,
                     t.card_logo_school_year_label = b.school_year_label,
                     t.card_logo_updated_by_user_id = b.updated_by_user_id,
                     t.card_logo_updated_at = b.updated_at'
            );
            $this->sql('DROP TABLE IF EXISTS {portal_card_branding}');
        }
    }

    private function mergeTeamTaskActivityIntoComments(): void
    {
        if (! $this->db->tableExists('team_task_comments')) {
            return;
        }

        if (! $this->db->fieldExists('entry_type', 'team_task_comments')) {
            $this->sql("ALTER TABLE {team_task_comments} ADD COLUMN `entry_type` ENUM('comment','activity') NOT NULL DEFAULT 'comment' AFTER `actor_user_id`");
        }
        $this->sql('ALTER TABLE {team_task_comments} MODIFY COLUMN `body` TEXT NULL');

        if (! $this->db->fieldExists('event', 'team_task_comments')) {
            $this->sql('ALTER TABLE {team_task_comments} ADD COLUMN `event` VARCHAR(24) NULL AFTER `body`');
        }
        if (! $this->db->fieldExists('old_status', 'team_task_comments')) {
            $this->sql('ALTER TABLE {team_task_comments} ADD COLUMN `old_status` VARCHAR(16) NULL AFTER `event`');
        }
        if (! $this->db->fieldExists('new_status', 'team_task_comments')) {
            $this->sql('ALTER TABLE {team_task_comments} ADD COLUMN `new_status` VARCHAR(16) NULL AFTER `old_status`');
        }

        $idxName = $this->constraintName('idx_ttc_entry_page');
        if (! $this->hasIndexName('team_task_comments', $idxName)) {
            $this->sql(
                'ALTER TABLE {team_task_comments} ADD INDEX ' . $this->db->protectIdentifiers($idxName) .
                ' (tenant_id, unit, task_id, entry_type, id)'
            );
        }

        if ($this->db->tableExists('team_task_activity')) {
            $this->sql(
                "INSERT INTO {team_task_comments}
                    (tenant_id, unit, task_id, actor_user_id, entry_type, body, event, old_status, new_status, created_at)
                 SELECT tenant_id, unit, task_id, actor_user_id, 'activity', NULL, event, old_status, new_status, created_at
                 FROM {team_task_activity}
                 ORDER BY id ASC"
            );
            $this->sql('DROP TABLE IF EXISTS {team_task_activity}');
        }
    }

    private function dropRetiredGuidanceDocumentJobs(): void
    {
        if (! $this->db->tableExists('guidance_document_jobs')) {
            return;
        }

        $activeCount = (int) $this->db->table('guidance_document_jobs')
            ->whereIn('status', ['queued', 'processing'])
            ->countAllResults();
        if ($activeCount > 0) {
            throw new RuntimeException('Cannot drop guidance_document_jobs while queued/processing rows exist.');
        }

        $this->sql('DROP TABLE IF EXISTS {guidance_document_jobs}');
    }

    private function foldAiStorageAuditIntoAuditEvents(): void
    {
        if (! $this->db->tableExists('ai_storage_audit')) {
            return;
        }

        if ($this->db->tableExists('audit_events')) {
            $rows = $this->db->table('ai_storage_audit')->orderBy('id', 'ASC')->get()->getResultArray();
            if ($rows !== []) {
                $audit = new AuditService(null, $this->db);
                $prevTenant = CurrentTenant::id();
                try {
                    foreach ($rows as $row) {
                        CurrentTenant::set((int) $row['tenant_id']);
                        $audit->log(
                            'ai.storage.' . (string) $row['action'],
                            'ai_' . (string) $row['entity_type'],
                            (string) $row['entity_id'],
                            (string) $row['action'],
                            [
                                'unit'                => (string) $row['unit'],
                                'generation'          => (int) $row['generation'],
                                'migrated_created_at' => (string) $row['created_at'],
                            ],
                            (int) $row['actor_id'],
                            null,
                            '127.0.0.1'
                        );
                    }
                } finally {
                    CurrentTenant::set($prevTenant);
                }
            }
        }

        $this->sql('DROP TABLE IF EXISTS {ai_storage_audit}');
    }

    private function sql(string $sql, array $binds = []): void
    {
        $resolved = preg_replace_callback(
            '/\{([a-zA-Z0-9_]+)\}/',
            fn (array $m): string => $this->db->protectIdentifiers($this->db->prefixTable($m[1])),
            $sql
        );
        if ($this->db->query((string) $resolved, $binds) === false) {
            $err = $this->db->error();
            throw new RuntimeException('Tier 1 consolidation SQL failed: ' . ($err['message'] ?? 'unknown error'));
        }
    }

    private function constraintName(string $base): string
    {
        $prefix = $this->db->getPrefix();
        $name = $prefix !== '' ? $prefix . $base : $base;
        return substr($name, 0, 64);
    }

    /** @param list<string> $columns */
    private function ensureUniqueKey(string $table, string $keyName, array $columns): void
    {
        $prefixed = $this->db->prefixTable($table);
        $expected = implode(',', $columns);
        $rows = $this->db->query(
            'SELECT INDEX_NAME, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR \',\') AS cols
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND NON_UNIQUE = 0
             GROUP BY INDEX_NAME',
            [$prefixed]
        )->getResultArray();
        foreach ($rows as $row) {
            if (($row['cols'] ?? '') === $expected) {
                return;
            }
        }
        $quotedCols = implode(', ', array_map(fn (string $c): string => $this->db->protectIdentifiers($c), $columns));
        $this->sql(
            'ALTER TABLE {' . $table . '} ADD UNIQUE KEY ' . $this->db->protectIdentifiers($this->constraintName($keyName)) .
            " ({$quotedCols})"
        );
    }

    private function constraintExists(string $table, string $constraintName): bool
    {
        $row = $this->db->query(
            'SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? LIMIT 1',
            [$this->db->prefixTable($table), $constraintName]
        )->getRowArray();
        return $row !== null;
    }

    private function hasIndexName(string $table, string $indexName): bool
    {
        $row = $this->db->query(
            'SELECT 1 FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1',
            [$this->db->prefixTable($table), $indexName]
        )->getRowArray();
        return $row !== null;
    }
}
