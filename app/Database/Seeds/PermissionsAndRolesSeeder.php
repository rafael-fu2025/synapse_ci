<?php

declare(strict_types=1);

namespace App\Database\Seeds;

use CodeIgniter\Database\Seeder;

final class PermissionsAndRolesSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            // Clinic
            ['code' => 'clinic.queue.read', 'name' => 'View clinic daily queue', 'module' => 'clinic'],
            ['code' => 'clinic.queue.manage', 'name' => 'Call and manage queue tickets', 'module' => 'clinic'],
            ['code' => 'clinic.encounters.read', 'name' => 'View clinic encounters and medical charts', 'module' => 'clinic'],
            ['code' => 'clinic.encounters.create', 'name' => 'Open and record new clinic encounters', 'module' => 'clinic'],
            ['code' => 'clinic.encounters.write', 'name' => 'Update clinical treatments and vitals', 'module' => 'clinic'],
            ['code' => 'clinic.encounters.seal', 'name' => 'Finalize and seal clinical encounters', 'module' => 'clinic'],
            ['code' => 'clinic.encounters.addendum', 'name' => 'Append post-visit lab results and addenda', 'module' => 'clinic'],
            ['code' => 'clinic.patients.read', 'name' => 'View patient registry and student profiles', 'module' => 'clinic'],
            ['code' => 'clinic.patients.write', 'name' => 'Update health profiles and allergies', 'module' => 'clinic'],
            ['code' => 'clinic.appointments.read', 'name' => 'View scheduled clinic appointments', 'module' => 'clinic'],
            ['code' => 'clinic.appointments.write', 'name' => 'Manage clinic appointment bookings', 'module' => 'clinic'],
            ['code' => 'clinic.inventory.read', 'name' => 'View medicine inventory and stock levels', 'module' => 'clinic'],
            ['code' => 'clinic.inventory.write', 'name' => 'Manage medicine batches and dispensing', 'module' => 'clinic'],
            ['code' => 'clinic.isolation.read', 'name' => 'View communicable disease and isolation tracker', 'module' => 'clinic'],
            ['code' => 'clinic.isolation.write', 'name' => 'Log and clear communicable isolation cases', 'module' => 'clinic'],
            ['code' => 'clinic.clearances.read', 'name' => 'View enrollment health exams and lab clearances', 'module' => 'clinic'],
            ['code' => 'clinic.clearances.write', 'name' => 'Manage enrollment health exams and clearances', 'module' => 'clinic'],
            ['code' => 'clinic.reports.export', 'name' => 'Generate periodic Clinic and CHED summary reports', 'module' => 'clinic'],

            // Guidance
            ['code' => 'guidance.queue.read', 'name' => 'View guidance daily queue', 'module' => 'guidance'],
            ['code' => 'guidance.queue.manage', 'name' => 'Manage guidance queue transitions', 'module' => 'guidance'],
            ['code' => 'guidance.cases.read', 'name' => 'View assigned counseling cases', 'module' => 'guidance'],
            ['code' => 'guidance.cases.read_any', 'name' => 'Oversight access to all guidance cases', 'module' => 'guidance'],
            ['code' => 'guidance.cases.create', 'name' => 'Open new counseling cases and sessions', 'module' => 'guidance'],
            ['code' => 'guidance.cases.write', 'name' => 'Write encrypted session notes and plans', 'module' => 'guidance'],
            ['code' => 'guidance.schedule.read', 'name' => 'View counsellor availability and calendar', 'module' => 'guidance'],
            ['code' => 'guidance.schedule.manage', 'name' => 'Configure counsellor availability slots', 'module' => 'guidance'],
            ['code' => 'guidance.intake.process', 'name' => 'Process guidance intakes', 'module' => 'guidance'],
            ['code' => 'guidance.safety.triage', 'name' => 'Triage safety and crisis concerns', 'module' => 'guidance'],
            ['code' => 'guidance.cases.transfer', 'name' => 'Initiate and manage case transfers', 'module' => 'guidance'],
            ['code' => 'guidance.cases.reassign', 'name' => 'Reassign counseling cases', 'module' => 'guidance'],
            ['code' => 'guidance.psychosocial.author', 'name' => 'Author psychosocial assessment notes', 'module' => 'guidance'],
            ['code' => 'guidance.psychosocial.cosign', 'name' => 'Co-sign psychosocial assessment notes', 'module' => 'guidance'],
            ['code' => 'guidance.counseling.author', 'name' => 'Author counseling session notes', 'module' => 'guidance'],
            ['code' => 'guidance.counseling.cosign', 'name' => 'Co-sign counseling session notes', 'module' => 'guidance'],
            ['code' => 'guidance.call_slips.issue', 'name' => 'Issue guidance call slips', 'module' => 'guidance'],
            ['code' => 'guidance.assessments.administer', 'name' => 'Administer guidance assessments', 'module' => 'guidance'],
            ['code' => 'guidance.assessments.interpret', 'name' => 'Interpret psychological and guidance assessments', 'module' => 'guidance'],
            ['code' => 'guidance.assessments.assign', 'name' => 'Assign guidance assessments and surveys', 'module' => 'guidance'],
            ['code' => 'guidance.assessments.take', 'name' => 'Take assigned guidance assessments', 'module' => 'guidance'],
            ['code' => 'guidance.assessments.view', 'name' => 'View guidance assessment results', 'module' => 'guidance'],
            ['code' => 'guidance.evaluations.submit', 'name' => 'Submit pseudonymous service evaluations', 'module' => 'guidance'],
            ['code' => 'guidance.evaluations.view_aggregates', 'name' => 'View threshold-safe aggregate service evaluations', 'module' => 'guidance'],
            ['code' => 'guidance.evaluations.moderate', 'name' => 'Moderate service evaluation qualitative comments', 'module' => 'guidance'],
            ['code' => 'guidance.evaluations.view_aggregate', 'name' => 'View aggregate evaluation summaries', 'module' => 'guidance'],
            ['code' => 'guidance.forms.manage', 'name' => 'Manage guidance form definitions and templates', 'module' => 'guidance'],
            ['code' => 'guidance.documents.print', 'name' => 'Generate and print guidance documents', 'module' => 'guidance'],
            ['code' => 'guidance.disclosures.govern', 'name' => 'Govern confidential records and disclosures', 'module' => 'guidance'],
            ['code' => 'guidance.appointments.manage', 'name' => 'Manage guidance appointments', 'module' => 'guidance'],
            ['code' => 'guidance.intake.manage', 'name' => 'Manage guidance intake and episodes', 'module' => 'guidance'],
            ['code' => 'guidance.clinical.author', 'name' => 'Author clinical controlled forms', 'module' => 'guidance'],
            ['code' => 'guidance.clinical.cosign', 'name' => 'Co-sign clinical controlled forms', 'module' => 'guidance'],

            // Campus content
            ['code' => 'clinic.announcements.manage', 'name' => 'Manage Clinic announcements', 'module' => 'clinic'],
            ['code' => 'guidance.announcements.manage', 'name' => 'Manage Guidance announcements', 'module' => 'guidance'],
            ['code' => 'guidance.surveys.manage', 'name' => 'Manage identified Guidance surveys', 'module' => 'guidance'],
            ['code' => 'guidance.responses.read', 'name' => 'Read confidential survey responses', 'module' => 'guidance'],

            // Referrals
            ['code' => 'referrals.create', 'name' => 'Create inter-module referrals', 'module' => 'referrals'],
            ['code' => 'referrals.read', 'name' => 'View referrals in transit', 'module' => 'referrals'],
            ['code' => 'referrals.acknowledge', 'name' => 'Acknowledge received referrals', 'module' => 'referrals'],
            ['code' => 'referrals.review', 'name' => 'Review and transition referral status', 'module' => 'referrals'],
            ['code' => 'referrals.close', 'name' => 'Close and complete referrals', 'module' => 'referrals'],

            // Facilities
            ['code' => 'facilities.read', 'name' => 'View composting units and batches', 'module' => 'facilities'],
            ['code' => 'facilities.manage', 'name' => 'Manage composting runs and release logs', 'module' => 'facilities'],
            ['code' => 'facilities.configure', 'name' => 'Configure facilities rotation schedules', 'module' => 'facilities'],
            ['code' => 'facilities.hardware.manage', 'name' => 'Commission facilities hardware', 'module' => 'facilities'],

            // Governance
            ['code' => 'rbac.manage', 'name' => 'Manage users and role assignments', 'module' => 'admin'],
            ['code' => 'interns.manage', 'name' => 'Manage student intern placements and supervision', 'module' => 'admin'],
            ['code' => 'audit.read', 'name' => 'View and verify immutable audit chain', 'module' => 'admin'],
            ['code' => 'mis.sync', 'name' => 'Trigger manual MIS directory synchronization', 'module' => 'admin'],
            ['code' => 'archive.read', 'name' => 'View scoped archive center, retention policies, and legal holds', 'module' => 'admin'],
            ['code' => 'archive.manage', 'name' => 'Archive and restore permitted records in scope', 'module' => 'admin'],
            ['code' => 'archive.policies.manage', 'name' => 'Configure institutional archive retention policies', 'module' => 'admin'],
            ['code' => 'archive.legal_hold.manage', 'name' => 'Place and lift archive legal holds', 'module' => 'admin'],
            ['code' => 'reports.read', 'name' => 'View operational reports and analytics', 'module' => 'reports'],
            ['code' => 'reports.export', 'name' => 'Export CSV and data summaries', 'module' => 'reports'],

            // AI catalog entries are never automatically granted to any role.
            ...\App\Services\Ai\AiPermissions::catalog(),

            // Self-service
            ['code' => 'portal.appointments.read', 'name' => 'View own appointments', 'module' => 'portal'],
            ['code' => 'portal.appointments.create', 'name' => 'Book self-service appointments', 'module' => 'portal'],
            ['code' => 'portal.records.read', 'name' => 'View own health summary', 'module' => 'portal'],
        ];

        $permMap = [];
        foreach ($permissions as $perm) {
            $existing = $this->db->table('permissions')->where('code', $perm['code'])->get()->getRowArray();
            if ($existing) {
                $permId = (int) $existing['id'];
            } else {
                $this->db->table('permissions')->insert($perm);
                $permId = (int) $this->db->insertID();
            }
            $permMap[$perm['code']] = $permId;
        }

        // Role permissions catalog
        $rolePermissions = [
            // Hardware access requires deliberate commissioning, and clinical/counseling/referral
            // records are restricted from IT superadmin under RA 10173, RA 9258, and CHED CMO 9 s. 2013.
            'superadmin' => array_values(array_filter(
                array_diff(array_keys($permMap), ['facilities.hardware.manage']),
                static fn (string $code): bool => !str_starts_with($code, 'ai.')
                    && !str_starts_with($code, 'clinic.')
                    && !str_starts_with($code, 'guidance.')
                    && !str_starts_with($code, 'referrals.')
            )),

            'clinic_admin' => [
                'clinic.announcements.manage',
                'clinic.queue.read', 'clinic.queue.manage',
                'clinic.encounters.read', 'clinic.encounters.create', 'clinic.encounters.write',
                'clinic.encounters.seal', 'clinic.encounters.addendum',
                'clinic.patients.read', 'clinic.patients.write',
                'clinic.appointments.read', 'clinic.appointments.write',
                'clinic.inventory.read', 'clinic.inventory.write',
                'clinic.isolation.read', 'clinic.isolation.write',
                'clinic.clearances.read', 'clinic.clearances.write',
                'clinic.reports.export',
                'referrals.create', 'referrals.read', 'referrals.acknowledge', 'referrals.review', 'referrals.close',
                'reports.read', 'reports.export', 'rbac.manage', 'interns.manage', 'mis.sync',
                'archive.read', 'archive.manage',
            ],

            'clinic_physician' => [
                'clinic.queue.read', 'clinic.queue.manage',
                'clinic.encounters.read', 'clinic.encounters.create', 'clinic.encounters.write',
                'clinic.encounters.seal', 'clinic.encounters.addendum',
                'clinic.patients.read', 'clinic.patients.write',
                'clinic.appointments.read', 'clinic.appointments.write',
                'clinic.inventory.read', 'clinic.inventory.write',
                'clinic.isolation.read', 'clinic.isolation.write',
                'clinic.clearances.read', 'clinic.clearances.write',
                'clinic.reports.export',
                'referrals.create', 'referrals.read', 'referrals.acknowledge', 'referrals.review', 'referrals.close',
                'reports.read',
            ],

            'clinic_staff' => [
                'clinic.queue.read', 'clinic.queue.manage',
                'clinic.encounters.read', 'clinic.encounters.create', 'clinic.encounters.write',
                'clinic.encounters.seal', 'clinic.encounters.addendum',
                'clinic.patients.read', 'clinic.patients.write',
                'clinic.appointments.read', 'clinic.appointments.write',
                'clinic.inventory.read', 'clinic.inventory.write',
                'clinic.isolation.read', 'clinic.isolation.write',
                'clinic.clearances.read', 'clinic.clearances.write',
                'clinic.reports.export',
                'referrals.create', 'referrals.read', 'referrals.acknowledge', 'referrals.review', 'referrals.close',
                'reports.read',
            ],

            'clinic_intern' => [
                'clinic.queue.read', 'clinic.queue.manage',
                'clinic.encounters.read', 'clinic.encounters.create', 'clinic.encounters.write',
                'clinic.patients.read',
                'clinic.appointments.read',
                'clinic.inventory.read',
                'clinic.isolation.read',
                'clinic.clearances.read',
            ],

            'guidance_admin' => [
                'guidance.announcements.manage', 'guidance.surveys.manage', 'guidance.responses.read',
                'guidance.queue.read', 'guidance.queue.manage',
                'guidance.cases.read', 'guidance.cases.read_any', 'guidance.cases.create', 'guidance.cases.write',
                'guidance.schedule.read', 'guidance.schedule.manage',
                'guidance.intake.process', 'guidance.safety.triage', 'guidance.cases.transfer', 'guidance.cases.reassign',
                'guidance.psychosocial.author', 'guidance.psychosocial.cosign', 'guidance.counseling.author', 'guidance.counseling.cosign',
                'guidance.call_slips.issue', 'guidance.assessments.administer', 'guidance.assessments.interpret',
                'guidance.assessments.assign', 'guidance.assessments.take', 'guidance.assessments.view',
                'guidance.evaluations.submit', 'guidance.evaluations.view_aggregates', 'guidance.evaluations.moderate',
                'guidance.evaluations.view_aggregate', 'guidance.forms.manage', 'guidance.documents.print', 'guidance.disclosures.govern',
                'guidance.appointments.manage', 'guidance.intake.manage', 'guidance.clinical.author', 'guidance.clinical.cosign',
                'clinic.patients.read',
                'referrals.create', 'referrals.read', 'referrals.acknowledge', 'referrals.review', 'referrals.close',
                'reports.read', 'reports.export', 'rbac.manage', 'interns.manage', 'mis.sync',
                'archive.read', 'archive.manage', 'archive.legal_hold.manage',
            ],

            'guidance_supervisor' => [
                'guidance.announcements.manage', 'guidance.surveys.manage', 'guidance.responses.read',
                'guidance.queue.read', 'guidance.queue.manage',
                'guidance.cases.read', 'guidance.cases.read_any', 'guidance.cases.create', 'guidance.cases.write',
                'guidance.schedule.read', 'guidance.schedule.manage',
                'guidance.intake.process', 'guidance.safety.triage', 'guidance.cases.transfer', 'guidance.cases.reassign',
                'guidance.psychosocial.author', 'guidance.psychosocial.cosign', 'guidance.counseling.author', 'guidance.counseling.cosign',
                'guidance.call_slips.issue', 'guidance.assessments.administer', 'guidance.assessments.interpret',
                'guidance.assessments.assign', 'guidance.assessments.take', 'guidance.assessments.view',
                'guidance.evaluations.submit', 'guidance.evaluations.view_aggregates', 'guidance.evaluations.moderate',
                'guidance.evaluations.view_aggregate', 'guidance.forms.manage', 'guidance.documents.print', 'guidance.disclosures.govern',
                'guidance.appointments.manage', 'guidance.intake.manage', 'guidance.clinical.author', 'guidance.clinical.cosign',
                'clinic.patients.read',
                'referrals.create', 'referrals.read', 'referrals.acknowledge', 'referrals.review', 'referrals.close',
                'reports.read',
                'archive.read', 'archive.manage',
            ],

            'counsellor' => [
                'guidance.queue.read', 'guidance.queue.manage',
                'guidance.cases.read', 'guidance.cases.create', 'guidance.cases.write',
                'guidance.schedule.read', 'guidance.schedule.manage',
                'guidance.intake.process', 'guidance.safety.triage', 'guidance.cases.transfer',
                'guidance.psychosocial.author', 'guidance.counseling.author',
                'guidance.call_slips.issue', 'guidance.assessments.administer', 'guidance.assessments.interpret',
                'guidance.assessments.assign', 'guidance.assessments.take', 'guidance.assessments.view',
                'guidance.evaluations.submit', 'guidance.evaluations.view_aggregates',
                'guidance.documents.print', 'guidance.appointments.manage', 'guidance.intake.manage', 'guidance.clinical.author',
                'clinic.patients.read',
                'referrals.create', 'referrals.read', 'referrals.acknowledge', 'referrals.review', 'referrals.close',
                'reports.read',
            ],

            'bmg_admin' => [
                'facilities.read', 'facilities.manage', 'facilities.configure',
                'reports.read', 'reports.export', 'interns.manage',
                'archive.read', 'archive.manage',
            ],

            'bmg_intern' => [
                'facilities.read', 'facilities.manage',
            ],

            'guidance_intern' => [
                'guidance.queue.read', 'guidance.queue.manage',
                'guidance.intake.process',
                'guidance.cases.read',
                'guidance.psychosocial.author', 'guidance.clinical.author',
                'guidance.schedule.read',
                'clinic.patients.read',
                'referrals.read',
            ],

            'facilities_op' => [
                'facilities.read', 'facilities.manage',
            ],

            'audit_reader' => [
                'audit.read', 'reports.read', 'reports.export', 'archive.read',
            ],

            'report_viewer' => [
                'reports.read', 'reports.export',
            ],

            'student' => [
                'portal.appointments.read', 'portal.appointments.create', 'portal.records.read',
                'guidance.assessments.take', 'guidance.assessments.view',
                'guidance.evaluations.submit',
            ],

            'employee' => [
                'portal.appointments.read', 'portal.appointments.create', 'portal.records.read',
                'guidance.assessments.take', 'guidance.assessments.view',
                'guidance.evaluations.submit',
            ],
        ];

        // Seed role permissions
        $this->db->table('role_permissions')->emptyTable();
        $batch = [];
        foreach ($rolePermissions as $role => $codes) {
            foreach ($codes as $code) {
                if (isset($permMap[$code])) {
                    $batch[] = [
                        'role'          => $role,
                        'permission_id' => $permMap[$code],
                    ];
                }
            }
        }
        if (!empty($batch)) {
            $this->db->table('role_permissions')->insertBatch($batch);
        }
    }
}
