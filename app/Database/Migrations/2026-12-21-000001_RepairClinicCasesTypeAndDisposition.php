<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class RepairClinicCasesTypeAndDisposition extends Migration
{
    public function up()
    {
        if ($this->db->tableExists('clinic_cases') && $this->db->fieldExists('case_type', 'clinic_cases')) {
            $casesTable = $this->db->protectIdentifiers($this->db->prefixTable('clinic_cases'));
            $clauses = [];
            if ($this->db->fieldExists('school_year', 'clinic_cases')) {
                $clauses[] = 'school_year IS NOT NULL';
            }
            if ($this->db->fieldExists('applicant_category', 'clinic_cases')) {
                $clauses[] = 'applicant_category IS NOT NULL';
            }
            if ($this->db->fieldExists('labs_json', 'clinic_cases')) {
                $clauses[] = 'labs_json IS NOT NULL';
            }
            if ($clauses !== [] && $this->db->fieldExists('isolation_start_date', 'clinic_cases')) {
                $this->db->query(sprintf(
                    "UPDATE %s SET case_type = 'enrollment_clearance' WHERE case_type = 'isolation' AND isolation_start_date IS NULL AND (%s)",
                    $casesTable,
                    implode(' OR ', $clauses)
                ));
            }
        }

        if (
            $this->db->DBDriver === 'MySQLi'
            && $this->db->tableExists('patient_charts')
            && $this->db->fieldExists('disposition', 'patient_charts')
        ) {
            $chartsTable = $this->db->protectIdentifiers($this->db->prefixTable('patient_charts'));
            $col = $this->db->query("SHOW COLUMNS FROM {$chartsTable} LIKE 'disposition'")->getRowArray();
            $type = strtolower((string) ($col['Type'] ?? ''));
            if ($type !== '' && ! str_contains($type, "'sent_home_isolation'")) {
                $this->db->query(sprintf(
                    "ALTER TABLE %s MODIFY COLUMN `disposition` ENUM('discharged','admitted','referred_to_guidance','sent_home','sent_home_isolation','referred_to_hospital') NULL",
                    $chartsTable
                ));
            }
        }
    }

    public function down()
    {
        if (
            $this->db->DBDriver === 'MySQLi'
            && $this->db->tableExists('patient_charts')
            && $this->db->fieldExists('disposition', 'patient_charts')
        ) {
            $inUse = $this->db->table('patient_charts')
                ->where('disposition', 'sent_home_isolation')
                ->countAllResults();
            if ($inUse === 0) {
                $chartsTable = $this->db->protectIdentifiers($this->db->prefixTable('patient_charts'));
                $this->db->query(sprintf(
                    "ALTER TABLE %s MODIFY COLUMN `disposition` ENUM('discharged','admitted','referred_to_guidance','sent_home','referred_to_hospital') NULL",
                    $chartsTable
                ));
            }
        }
    }
}
