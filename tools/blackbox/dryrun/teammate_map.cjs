'use strict';

/**
 * Exact 1-to-1 bijection between defense-sheet.json internal IDs
 * and the revised module-based Black Box Testing IDs (Sections A-I, 71 cases).
 */
const DEFENSE_TO_TEAMMATE = Object.freeze({
  // A. Web Access, Authentication, Session & Privacy (5)
  'PUB-02': 'AU-001',
  'PUB-03': 'AU-002',
  'PUB-04': 'AU-003',
  'SH-01':  'AU-004',
  'SH-02':  'AU-005',

  // B. Personal Portal & Self-Service (Students & Employees) (10)
  'SH-03':  'PT-001',
  'SH-04':  'PT-002',
  'STU-01': 'PT-003',
  'STU-02': 'PT-004',
  'STU-03': 'PT-005',
  'STU-04': 'PT-006',
  'STU-05': 'PT-007',
  'STU-06': 'PT-008',
  'EMP-01': 'PT-009',
  'EMP-02': 'PT-010',

  // C. Clinic Operations, Pharmacy & Extensions (14)
  'CLI-01': 'CL-001',
  'CLI-02': 'CL-002',
  'CLI-03': 'CL-003',
  'CLI-04': 'CL-004',
  'CLS-01': 'CL-005',
  'CLS-02': 'CL-006',
  'CLS-03': 'CL-007',
  'CLS-04': 'CL-008',
  'CLS-05': 'CL-009',
  'CLS-06': 'CL-010',
  'CLS-07': 'CL-011',
  'CLS-08': 'CL-012',
  'CLP-01': 'CL-013',
  'CLA-01': 'CL-014',

  // D. Guidance & Counseling, OGC Forms & Assessments (17)
  'PUB-05': 'GD-001',
  'GDI-01': 'GD-002',
  'GDI-02': 'GD-003',
  'GDI-03': 'GD-004',
  'GDI-04': 'GD-005',
  'CNS-01': 'GD-006',
  'CNS-02': 'GD-007',
  'CNS-03': 'GD-008',
  'CNS-04': 'GD-009',
  'CNS-05': 'GD-010',
  'CNS-08': 'GD-011',
  'CNS-09': 'GD-012',
  'GDS-01': 'GD-013',
  'GDS-02': 'GD-014',
  'GDS-03': 'GD-015',
  'GDS-04': 'GD-016',
  'GDS-05': 'GD-017',

  // E. Interdepartmental & Employee Referrals (6)
  'CLS-09': 'RF-001',
  'CLS-10': 'RF-002',
  'TW-04':  'RF-003',
  'TW-05':  'RF-004',
  'CNS-10': 'RF-005',
  'TW-06':  'RF-006',

  // F. Team Collaboration Workspace (3)
  'TW-01':  'TW-001',
  'TW-02':  'TW-002',
  'TW-03':  'TW-003',

  // G. Administration, Archive Governance & Intern Management (7)
  'CLA-02': 'AD-001',
  'CLA-03': 'AD-002',
  'CLA-04': 'AD-003',
  'GDA-01': 'AD-004',
  'GDA-02': 'AD-005',
  'ADM-02': 'AD-006',
  'ADM-03': 'AD-007',

  // H. Reporting, Audit Trail & AI Insights (7)
  'RPT-01': 'RP-001',
  'RPT-02': 'RP-002',
  'AUD-01': 'RP-003',
  'AUD-02': 'RP-004',
  'ADM-04': 'RP-005',
  'AI-01':  'RP-006',
  'AI-02':  'RP-007',

  // I. Mobile Application & Real-Time Notifications (2)
  'SH-05':  'MB-001',
  'STU-09': 'MB-002',
});

const TEAMMATE_TO_DEFENSE = Object.freeze(
  Object.fromEntries(Object.entries(DEFENSE_TO_TEAMMATE).map(([k, v]) => [v, k]))
);

function toTeammateId(defenseId) {
  return DEFENSE_TO_TEAMMATE[defenseId] || defenseId;
}

function toDefenseId(id) {
  return TEAMMATE_TO_DEFENSE[id] || id;
}

module.exports = {
  DEFENSE_TO_TEAMMATE,
  TEAMMATE_TO_DEFENSE,
  toTeammateId,
  toDefenseId,
};
