<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

/**
 * Forward-only, restartable DDL adding the 'declined' lifecycle state to referrals.status
 * so Guidance Intake declines sync back to Clinic without exposing clinical decline rationales.
 */
final class AddDeclinedStatusToReferrals extends Migration
{
    public function up(): void
    {
        if ($this->db->DBDriver !== 'MySQLi') {
            return;
        }

        $table = $this->db->prefixTable('referrals');
        $col = $this->db->query(
            'SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, CHARACTER_SET_NAME, COLLATION_NAME
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, 'status']
        )->getRowArray();

        if ($col === null) {
            return;
        }

        $enum = (string) ($col['COLUMN_TYPE'] ?? '');
        if (!str_starts_with(strtolower($enum), 'enum(') || str_contains($enum, "'declined'")) {
            return;
        }

        $default = $col['COLUMN_DEFAULT'] ?? 'submitted';
        if (is_string($default) && str_starts_with($default, "'")) {
            $default = str_replace("''", "'", substr($default, 1, -1));
        }

        $charset = !empty($col['CHARACTER_SET_NAME']) ? ' CHARACTER SET ' . $col['CHARACTER_SET_NAME'] : '';
        $collate = !empty($col['COLLATION_NAME']) ? ' COLLATE ' . $col['COLLATION_NAME'] : '';
        $protectedTable = $this->db->protectIdentifiers($table);
        $newEnum = substr($enum, 0, -1) . ",'declined')";

        $ok = $this->db->query(
            "ALTER TABLE {$protectedTable} MODIFY COLUMN `status` {$newEnum}{$charset}{$collate} NOT NULL DEFAULT "
            . $this->db->escape((string) $default)
        );
        if ($ok === false) {
            throw new RuntimeException('Failed to add declined status to referrals table.');
        }

        $this->db->resetDataCache();
    }

    public function down(): void
    {
        // Forward-only: never rewrite or drop declined referral history.
    }
}
