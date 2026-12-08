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
 * The enum is widened from whatever the live column actually contains rather than
 * from a hard-coded list, because other migrations have appended types since the
 * Teams notification schema was written (`team_chat_mentioned`, `student_referral`).
 * Only `notification_team_shape` is rebuilt: the workflow, chat, student-referral and
 * engagement constraints all key off types this migration does not touch, and a
 * `team_task_triage` row satisfies each of them unchanged.
 *
 * Forward-only and restartable. Existing notification and read history is preserved;
 * the enum is only widened, never narrowed. Every preflight runs before the first
 * implicitly committed DDL statement.
 */
final class AddTeamTaskTriageNotification extends Migration
{
    private const NEW_TYPE = 'team_task_triage';

    private const EVENT_TYPES = ['team_event_added', 'team_event_removed', 'team_event_updated', 'team_event_cancelled'];
    private const TASK_TYPES = ['team_task_assigned', 'team_task_unassigned', 'team_task_updated', 'team_task_status'];
    private const COMMENT_TYPE = 'team_task_commented';

    /** Types this migration must find already present, or the schema is not what we expect. */
    private const REQUIRED_TYPES = [
        'appointment_confirmed', 'referral_received', 'announcement_published', 'survey_published',
        'team_event_added', 'team_event_removed', 'team_event_updated', 'team_event_cancelled',
        'team_task_assigned', 'team_task_unassigned', 'team_task_updated', 'team_task_status',
        'team_task_commented', 'workflow_alert', 'team_chat_mentioned', 'student_referral',
    ];

    private function sql(string $sql, array $binds = [])
    {
        $sql = preg_replace_callback('/\{([a-z_]+)\}/',
            fn ($m) => $this->db->protectIdentifiers($this->db->prefixTable($m[1])), $sql);
        $result = $this->db->query($sql, $binds);
        if ($result === false) { throw new RuntimeException('Team task triage migration failed.'); }
        return $result;
    }

    private function shape(): string
    {
        $events = $this->quoted(self::EVENT_TYPES);
        $tasks = $this->quoted([...self::TASK_TYPES, self::NEW_TYPE]);
        $comment = $this->db->escape(self::COMMENT_TYPE);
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

    /** @param list<string> $values */
    private function quoted(array $values): string
    {
        return implode(',', array_map(fn (string $value): string => $this->db->escape($value), $values));
    }

    /** @return list<string> */
    private function enumValues(string $columnType): array
    {
        if (preg_match('/^enum\((.*)\)$/is', trim($columnType), $match) !== 1) {
            throw new RuntimeException('notifications.type is not an enum column.');
        }
        $values = [];
        if (preg_match_all("/'((?:[^']|'')*)'/", $match[1], $found) === 0) {
            throw new RuntimeException('Could not read notifications.type enum values.');
        }
        foreach ($found[1] as $value) {
            $values[] = str_replace("''", "'", $value);
        }
        return $values;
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

        $current = $this->enumValues((string) $column['COLUMN_TYPE']);
        $missing = array_diff(self::REQUIRED_TYPES, $current);
        if ($missing !== []) {
            throw new RuntimeException('Incompatible notification types; missing: ' . implode(', ', $missing));
        }
        $alreadyPresent = in_array(self::NEW_TYPE, $current, true);

        $newShape = $this->shape();
        // Existing rows must satisfy the widened shape, or the CHECK rebuild would fail.
        if ($this->sql('SELECT 1 FROM {notifications} WHERE NOT (' . $newShape . ') LIMIT 1')->getRowArray() !== null) {
            throw new RuntimeException('Existing notifications violate the widened team shape; repair before retrying.');
        }

        $checkName = $this->db->protectIdentifiers($this->db->prefixTable('notification_team_shape'));
        $checkExists = $this->sql("SELECT 1 FROM information_schema.CHECK_CONSTRAINTS c
            JOIN information_schema.TABLE_CONSTRAINTS t ON t.CONSTRAINT_SCHEMA=c.CONSTRAINT_SCHEMA AND t.CONSTRAINT_NAME=c.CONSTRAINT_NAME
            WHERE t.CONSTRAINT_SCHEMA=DATABASE() AND t.TABLE_NAME=? AND t.CONSTRAINT_NAME=? AND t.CONSTRAINT_TYPE='CHECK' LIMIT 1",
            [$this->db->prefixTable('notifications'), $this->db->prefixTable('notification_team_shape')])->getRowArray() !== null;

        // MariaDB 10.4 rejects DROP CHECK (and will not combine a constraint drop with an
        // ADD CONSTRAINT in one ALTER), so each step is its own statement. Each is atomic,
        // and the enum widening must land before the rebuilt CHECK references the new type.
        if (!$alreadyPresent) {
            $values = $this->quoted([...$current, self::NEW_TYPE]);
            $this->sql('ALTER TABLE {notifications} MODIFY type enum(' . $values . ') NOT NULL');
        }
        // The task branch changes, so the constraint is rebuilt unconditionally when present.
        // Comparing normalised CHECK_CLAUSE text across MariaDB/MySQL renderings is brittle.
        if ($checkExists) {
            $this->sql('ALTER TABLE {notifications} DROP CONSTRAINT ' . $checkName);
        }
        $this->sql('ALTER TABLE {notifications} ADD CONSTRAINT ' . $checkName . ' CHECK (' . $newShape . ')');

        $this->db->resetDataCache();
    }

    public function down(): void
    {
        throw new RuntimeException('Team task triage notifications are forward-only; preserve deliveries and read state.');
    }
}
