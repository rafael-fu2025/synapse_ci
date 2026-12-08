<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

/**
 * Adds `team_task_triage` so an unassigned task can alert workstation managers.
 *
 * Before this, a task created with no assignee notified nobody at all and never
 * appeared in anyone's "My tasks", so unassigned work was effectively orphaned.
 *
 * Forward-only and restartable: existing notification and read history is preserved.
 * The enum is only widened, and the team shape CHECK is rebuilt to admit the new type
 * under the same task branch that already covers the other task notifications.
 */
final class AddTeamTaskTriageNotification extends Migration
{
    private const OLD_TASK_TYPES = "'team_task_assigned','team_task_unassigned','team_task_updated','team_task_status'";
    private const NEW_TASK_TYPES = self::OLD_TASK_TYPES . ",'team_task_triage'";
    private const EVENT_TYPES = "'team_event_added','team_event_removed','team_event_updated','team_event_cancelled'";
    private const COMMENT_TYPE = "'team_task_commented'";
    private const BASE_TYPES = "'appointment_confirmed','referral_received','announcement_published','survey_published'";
    private const WORKFLOW_TYPE = "'workflow_alert'";

    private function sql(string $sql, array $binds = [])
    {
        $sql = preg_replace_callback('/\{([a-z_]+)\}/',
            fn ($m) => $this->db->protectIdentifiers($this->db->prefixTable($m[1])), $sql);
        $result = $this->db->query($sql, $binds);
        if ($result === false) { throw new RuntimeException('Team task triage migration failed.'); }
        return $result;
    }

    private function normalized(string $sql): string
    {
        $parts = preg_split("/('(?:''|[^'])*')/", $sql, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($parts as $index => &$part) {
            if ($index % 2 === 0) {
                $part = preg_replace('/\bnot\b/i', '!', $part);
                $part = preg_replace('/\boctet_length\b/i', 'length', $part);
                $part = preg_replace('/[\s`()]+/', '', strtolower($part));
            }
        }
        unset($part);
        return implode('', $parts);
    }

    private function shape(string $tasks): string
    {
        $events = self::EVENT_TYPES;
        $comment = self::COMMENT_TYPE;
        $types = $events . ',' . $tasks . ',' . $comment;
        return "((type NOT IN ({$types}) AND team_unit IS NULL AND team_event_id IS NULL
                AND team_task_id IS NULL AND team_version IS NULL AND team_comment_id IS NULL)
            OR (type IN ({$types}) AND recipient_user_id IS NOT NULL AND recipient_user_id>0
                AND recipient_person_id IS NULL AND appointment_id IS NULL AND appointment_version IS NULL
                AND referral_id IS NULL AND announcement_id IS NULL AND survey_id IS NULL
                AND team_unit IN ('clinic','guidance','facilities') AND team_version IS NOT NULL AND team_version>0
                AND ((type IN ({$events}) AND team_event_id IS NOT NULL AND team_event_id>0
                        AND team_task_id IS NULL AND team_comment_id IS NULL)
                    OR (type IN ({$tasks}) AND team_task_id IS NOT NULL AND team_task_id>0
                        AND team_event_id IS NULL AND team_comment_id IS NULL)
                    OR (type={$comment} AND team_task_id IS NOT NULL AND team_task_id>0
                        AND team_comment_id IS NOT NULL AND team_comment_id>0 AND team_event_id IS NULL)))) IS TRUE";
    }

    public function up(): void
    {
        if ($this->db->DBDriver !== 'MySQLi') {
            throw new RuntimeException('Team task triage notifications require MySQL/MariaDB with InnoDB.');
        }
        foreach (['notifications', 'team_tasks'] as $table) {
            $meta = $this->sql('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?',
                [$this->db->prefixTable($table)])->getRowArray();
            if (strtoupper($meta['ENGINE'] ?? '') !== 'INNODB') {
                throw new RuntimeException('Missing InnoDB prerequisite: ' . $table);
            }
        }

        $column = $this->sql('SELECT COLUMN_TYPE, IS_NULLABLE FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?',
            [$this->db->prefixTable('notifications'), 'type'])->getRowArray();
        if ($column === null || ($column['IS_NULLABLE'] ?? '') !== 'NO') {
            throw new RuntimeException('Missing notifications.type prerequisite.');
        }

        $before = 'enum(' . self::BASE_TYPES . ',' . self::EVENT_TYPES . ',' . self::OLD_TASK_TYPES . ','
            . self::COMMENT_TYPE . ',' . self::WORKFLOW_TYPE . ')';
        $after = 'enum(' . self::BASE_TYPES . ',' . self::EVENT_TYPES . ',' . self::NEW_TASK_TYPES . ','
            . self::COMMENT_TYPE . ',' . self::WORKFLOW_TYPE . ')';
        $current = strtolower((string) $column['COLUMN_TYPE']);
        if (!in_array($current, [strtolower($before), strtolower($after)], true)) {
            throw new RuntimeException('Incompatible notification types; expected the Teams + workflow set.');
        }

        // Every preflight runs before the first implicitly committed DDL statement.
        $newShape = $this->shape(self::NEW_TASK_TYPES);
        if ($this->sql('SELECT 1 FROM {notifications} WHERE NOT (' . $newShape . ') LIMIT 1')->getRowArray() !== null) {
            throw new RuntimeException('Existing notifications violate the widened team shape; repair before retrying.');
        }

        $check = $this->sql("SELECT c.CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS c
            JOIN information_schema.TABLE_CONSTRAINTS t ON t.CONSTRAINT_SCHEMA=c.CONSTRAINT_SCHEMA AND t.CONSTRAINT_NAME=c.CONSTRAINT_NAME
            WHERE t.CONSTRAINT_SCHEMA=DATABASE() AND t.TABLE_NAME=? AND t.CONSTRAINT_NAME=? AND t.CONSTRAINT_TYPE='CHECK'",
            [$this->db->prefixTable('notifications'), $this->db->prefixTable('notification_team_shape')])->getRowArray();
        $checkName = $this->db->protectIdentifiers($this->db->prefixTable('notification_team_shape'));

        $alter = [];
        if ($current !== strtolower($after)) { $alter[] = 'MODIFY type ' . $after . ' NOT NULL'; }
        if ($check === null) {
            $alter[] = 'ADD CONSTRAINT ' . $checkName . ' CHECK (' . $newShape . ')';
        } elseif ($this->normalized((string) $check['CHECK_CLAUSE']) !== $this->normalized($newShape)) {
            $alter[] = 'DROP CHECK ' . $checkName;
            $alter[] = 'ADD CONSTRAINT ' . $checkName . ' CHECK (' . $newShape . ')';
        }
        if ($alter !== []) {
            $this->sql('ALTER TABLE {notifications} ' . implode(', ', $alter));
        }
        $this->db->resetDataCache();
    }

    public function down(): void
    {
        throw new RuntimeException('Team task triage notifications are forward-only; preserve deliveries and read state.');
    }
}
