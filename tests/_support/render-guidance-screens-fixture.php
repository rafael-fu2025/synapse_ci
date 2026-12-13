<?php

declare(strict_types=1);

// Synthetic, CLI-only view rendering for Guidance web screens; no DB or clinical writes.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$fixture = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);

require dirname(__DIR__, 2) . '/vendor/codeigniter4/framework/system/Test/bootstrap.php';

$origin = (string) ($fixture['origin'] ?? 'http://127.0.0.1');
$screen = (string) ($fixture['screen'] ?? '');
$params = is_array($fixture['params'] ?? null) ? $fixture['params'] : [];
$path = (string) ($fixture['path'] ?? ('/' . $screen));

$app = config('App');
$app->baseURL = rtrim($origin, '/') . '/';
$app->indexPage = '';

$_SERVER['HTTP_HOST'] = parse_url($origin, PHP_URL_HOST) ?: '127.0.0.1';
$_SERVER['REQUEST_METHOD'] = 'GET';

$request = new \CodeIgniter\HTTP\IncomingRequest(
    $app,
    new \CodeIgniter\HTTP\SiteURI($app, $path),
    null,
    new \CodeIgniter\HTTP\UserAgent()
);
\Config\Services::injectMock('request', $request);
\Config\Services::injectMock('uri', $request->getUri());
helper(['url', 'form']);

$role = (string) ($params['role'] ?? match (true) {
    $screen === 'portal/referrals/create' => 'employee',
    str_starts_with($screen, 'portal/') => 'student',
    default => 'guidance_supervisor',
});

$permissions = match ($role) {
    'student', 'employee' => [
        'referrals.create',
        'guidance.assessments.take',
        'guidance.evaluations.submit',
    ],
    'counsellor' => [
        'referrals.create',
        'guidance.cases.read',
        'guidance.cases.write',
        'guidance.cases.transfer',
        'guidance.intake.process',
        'guidance.safety.triage',
        'guidance.clinical.author',
        'guidance.counseling.author',
        'guidance.psychosocial.author',
        'guidance.assessments.assign',
    ],
    default => [
        'referrals.create',
        'guidance.cases.read',
        'guidance.cases.read_any',
        'guidance.cases.write',
        'guidance.cases.transfer',
        'guidance.cases.reassign',
        'guidance.intake.process',
        'guidance.safety.triage',
        'guidance.clinical.author',
        'guidance.clinical.cosign',
        'guidance.counseling.author',
        'guidance.psychosocial.author',
        'guidance.assessments.assign',
        'guidance.evaluations.moderate',
        'guidance.forms.manage',
        'guidance.disclosures.govern',
    ],
};

$actor = [
    'id'          => (int) ($params['user_id'] ?? 7),
    'person_id'   => (int) ($params['person_id'] ?? 101),
    'person_kind' => $role === 'student' ? 'student' : 'employee',
    'branch_id'   => 1,
    'name'        => $role === 'student' ? 'Elena Reyes' : 'Dr. Clara Santos',
    'username'    => $role === 'student' ? 'elena.reyes' : 'clara.santos',
    'email'       => $role === 'student' ? 'elena.reyes@foundationu.edu' : 'clara.santos@foundationu.edu',
    'role'        => $role,
    'identifier'  => $role === 'student' ? '2024-00123' : 'EMP-007',
    'permissions' => $permissions,
    'logged_in'   => true,
];

session()->set([
    'branch_id' => 1,
    'user'      => $actor,
]);

$concernChecklist = [
    'academic_deficiency'         => 'Academic Deficiency',
    'frequent_absences_tardiness' => 'Frequent Absences / Tardiness',
    'behavioral_misconduct'       => 'Behavioral / Misconduct',
    'emotional_distress'          => 'Emotional Distress',
    'family_problems'             => 'Family Problems',
    'financial_difficulty'        => 'Financial Difficulty',
    'peer_relationship_conflict'  => 'Peer / Relationship Conflict',
    'substance_use_suspicion'     => 'Substance Use Suspicion',
    'bullying_harassment'         => 'Bullying / Harassment',
    'grief_loss'                  => 'Grief / Loss',
    'career_indecision'           => 'Career Indecision',
    'others'                      => 'Others',
];

$concernCatalog = [
    'version'   => '1.0.0',
    'form_code' => 'F-OGC-GRE-GGR-005-00',
    'title'     => 'Guidance General Referral Concern Catalog',
    'checklist' => $concernChecklist,
    'items'     => [
        ['code' => 'academic_deficiency', 'label' => 'Academic Deficiency', 'description' => 'Failing grades, missing assessments, or academic probation'],
        ['code' => 'frequent_absences_tardiness', 'label' => 'Frequent Absences / Tardiness', 'description' => 'Habitual absenteeism, unexcused tardiness, or truancy'],
        ['code' => 'behavioral_misconduct', 'label' => 'Behavioral / Misconduct', 'description' => 'Classroom disruption, insubordination, or conduct violations'],
        ['code' => 'emotional_distress', 'label' => 'Emotional Distress', 'description' => 'Visible anxiety, severe stress, persistent sadness, or withdrawal'],
        ['code' => 'family_problems', 'label' => 'Family Problems', 'description' => 'Domestic instability, parental estrangement, or family crises'],
        ['code' => 'financial_difficulty', 'label' => 'Financial Difficulty', 'description' => 'Tuition hardship, lack of living allowance, or financial distress'],
        ['code' => 'peer_relationship_conflict', 'label' => 'Peer / Relationship Conflict', 'description' => 'Interpersonal disputes, roommate issues, or social conflict'],
        ['code' => 'substance_use_suspicion', 'label' => 'Substance Use Suspicion', 'description' => 'Observed substance use indicators or impairment concerns'],
        ['code' => 'bullying_harassment', 'label' => 'Bullying / Harassment', 'description' => 'Reported or witnessed bullying, cyberbullying, or harassment'],
        ['code' => 'grief_loss', 'label' => 'Grief / Loss', 'description' => 'Bereavement or significant personal loss affecting functioning'],
        ['code' => 'career_indecision', 'label' => 'Career Indecision', 'description' => 'Program shifting doubts, career planning, or vocational anxiety'],
        ['code' => 'others', 'label' => 'Others', 'description' => 'Other observable concerns specified below'],
    ],
];

$miCatalog = static function (): array {
    $items = [];
    foreach (\App\Services\Guidance\GuidanceMultipleIntelligenceService::ITEMS as $id => $text) {
        $domainKey = \App\Services\Guidance\GuidanceMultipleIntelligenceService::getDomainKeyForItem($id);
        $items[] = [
            'id'           => $id,
            'item_number'  => $id,
            'text'         => $text,
            'domain_key'   => $domainKey,
            'domain_title' => \App\Services\Guidance\GuidanceMultipleIntelligenceService::DOMAINS[$domainKey]['title'],
        ];
    }
    return [
        'title'        => 'Multiple Intelligences Survey (McKenzie 1999)',
        'author'       => 'Walter McKenzie, 1999',
        'organization' => 'Surf Aquarium Consulting / Office of the Guidance Center',
        'total_items'  => 80,
        'scale'        => array_values(\App\Services\Guidance\GuidanceMultipleIntelligenceService::SCALE),
        'domains'      => array_values(\App\Services\Guidance\GuidanceMultipleIntelligenceService::DOMAINS),
        'items'        => $items,
    ];
};

switch ($screen) {
    case 'portal/referrals/create':
        $canonicalOpen = !empty($params['canonicalFormsOpen']);
        echo view('portal/referrals/create', [
            'title'              => 'Guidance General Referral',
            'pageTitle'          => 'Submit Guidance Referral',
            'catalog'            => $concernCatalog,
            'priorityHints'      => ['routine', 'urgent', 'crisis'],
            'canonicalFormsGate' => ['gate_key' => 'canonical_forms_signoff', 'is_enabled' => $canonicalOpen ? 1 : 0],
            'canonicalFormsOpen' => $canonicalOpen,
            'myReferrals'        => [
                [
                    'id'              => 51,
                    'referral_number' => 'REF-2026-0051',
                    'source_type'     => 'employee_teacher',
                    'priority_hint'   => 'urgent',
                    'status'          => 'draft',
                    'submitted_at'    => null,
                    'created_at'      => '2026-11-12 09:00:00',
                    'first_name'      => 'Mateo',
                    'last_name'       => 'Cruz',
                    'mis_id'          => '2025-00456',
                ],
                [
                    'id'              => 50,
                    'referral_number' => 'REF-2026-0050',
                    'source_type'     => 'employee_teacher',
                    'priority_hint'   => 'routine',
                    'status'          => 'submitted',
                    'submitted_at'    => '2026-11-10 14:30:00',
                    'created_at'      => '2026-11-10 14:25:00',
                    'first_name'      => 'Elena',
                    'last_name'       => 'Reyes',
                    'mis_id'          => '2024-00123',
                ],
            ],
            'user'               => $actor,
            'breadcrumbs'        => [
                ['label' => 'Campus Portal', 'url' => site_url('/portal')],
                ['label' => 'Guidance Referral'],
            ],
        ]);
        break;

    case 'guidance/intake/index':
        echo view('guidance/intake/index', [
            'title'           => 'Guidance Intake & Safety Queue',
            'pageTitle'       => 'Guidance Intake Queue',
            'referrals'       => [
                [
                    'id'                           => 12,
                    'referral_number'              => 'REF-2026-0012',
                    'first_name'                   => 'Mateo',
                    'last_name'                    => 'Cruz',
                    'mis_id'                       => '2025-00456',
                    'kind'                         => 'student',
                    'referrer_name_snapshot'       => 'Prof. Marco Navarro',
                    'referrer_department_snapshot' => 'College of Computer Studies',
                    'source_type'                  => 'employee_teacher',
                    'priority_hint'                => 'crisis',
                    'status'                       => 'submitted',
                    'assigned_counsellor_username' => 'clara.santos',
                    'linked_case_id'               => 10,
                    'submitted_at'                 => '2026-11-13 08:30:00',
                    'created_at'                   => '2026-11-13 08:20:00',
                ],
                [
                    'id'                           => 11,
                    'referral_number'              => 'REF-2026-0011',
                    'first_name'                   => 'Sofia',
                    'last_name'                    => 'Lim',
                    'mis_id'                       => '2024-00789',
                    'kind'                         => 'student',
                    'referrer_name_snapshot'       => 'Sofia Lim',
                    'referrer_department_snapshot' => 'College of Nursing',
                    'source_type'                  => 'self',
                    'priority_hint'                => 'routine',
                    'status'                       => 'received',
                    'assigned_counsellor_username' => null,
                    'linked_case_id'               => null,
                    'submitted_at'                 => '2026-11-12 15:00:00',
                    'created_at'                   => '2026-11-12 15:00:00',
                ],
            ],
            'clinicReferrals' => [
                [
                    'id'                      => 90,
                    'referral_code'           => 'CREF-2026-0090',
                    'first_name'              => 'Mateo',
                    'last_name'               => 'Cruz',
                    'mis_id'                  => '2025-00456',
                    'reason_code'             => 'acute_stress_followup',
                    'priority'                => 'urgent',
                    'issuer_name'             => 'Dr. Jose Alvarez',
                    'bridged_intake_id'       => null,
                    'bridged_referral_number' => null,
                ],
            ],
            'statuses'        => ['draft', 'submitted', 'received', 'triaged', 'accepted', 'declined', 'case_linked', 'withdrawn', 'external_handoff'],
            'priorityHints'   => ['routine', 'urgent', 'crisis'],
            'statusFilter'    => '',
            'priorityFilter'  => '',
            'actor'           => $actor,
            'breadcrumbs'     => [
                ['label' => 'Guidance', 'url' => site_url('/guidance')],
                ['label' => 'Intake Queue'],
            ],
        ]);
        break;

    case 'guidance/intake/view':
        $safetyGateOpen = !isset($params['safetyGateOpen']) || (bool) $params['safetyGateOpen'];
        echo view('guidance/intake/view', [
            'title'              => 'Referral REF-2026-0012',
            'pageTitle'          => 'Intake Referral REF-2026-0012',
            'referral'           => [
                'id'                            => 12,
                'referral_number'               => 'REF-2026-0012',
                'subject_person_id'             => 102,
                'referrer_user_id'              => 99,
                'priority_hint'                 => 'urgent',
                'status'                        => 'received',
                'concern_catalog_version'       => '1.0.0',
                'selections'                    => ['items' => ['emotional_distress', 'academic_deficiency', 'others'], 'other_specify' => 'Missed three consecutive lab sessions'],
                'narrative'                     => 'Student appeared visibly distressed after midterms and requested guidance outreach.',
                'prior_actions'                 => 'Adviser held brief post-class check-in and offered referral.',
                'triage_notes'                  => 'Scheduled same-day safety screening.',
                'referrer_name_snapshot'        => 'Prof. Marco Navarro',
                'referrer_designation_snapshot' => 'Faculty Adviser',
                'referrer_department_snapshot'  => 'College of Computer Studies',
                'assigned_counsellor_user_id'   => 7,
                'linked_case_id'                => null,
                'created_at'                    => '2026-11-13 08:20:00',
                'submitted_at'                  => '2026-11-13 08:30:00',
                'received_at'                   => '2026-11-13 08:45:00',
            ],
            'subjectPerson'      => [
                'id'         => 102,
                'mis_id'     => '2025-00456',
                'first_name' => 'Mateo',
                'last_name'  => 'Cruz',
                'kind'       => 'student',
            ],
            'studentProfile'     => [
                'program'    => 'BS Computer Science',
                'year_level' => 2,
                'department' => 'College of Computer Studies',
            ],
            'counselors'         => [
                ['id' => 7, 'username' => 'clara.santos', 'role' => 'guidance_supervisor', 'first_name' => 'Clara', 'last_name' => 'Santos'],
                ['id' => 8, 'username' => 'noah.garcia', 'role' => 'counsellor', 'first_name' => 'Noah', 'last_name' => 'Garcia'],
            ],
            'existingCases'      => [
                ['id' => 10, 'case_number' => 'GC-2026-0010', 'title' => 'Academic transition support', 'status' => 'active'],
            ],
            'catalogChecklist'   => $concernChecklist,
            'priorityHints'      => ['routine', 'urgent', 'crisis'],
            'riskLevels'         => ['low', 'moderate', 'high', 'imminent_danger'],
            'escalationChannels' => ['campus_security', 'university_clinic_emergency', 'guardian_emergency_contact', 'external_crisis_hotline', 'hospital_transfer'],
            'safetyHistory'      => [
                'assessments' => [
                    [
                        'id'         => 31,
                        'risk_level' => 'moderate',
                        'assessed_at'=> '2026-11-13 09:05:00',
                    ],
                ],
                'events'      => [
                    [
                        'event_type'              => 'safety_assessment',
                        'id'                      => 31,
                        'risk_level'              => 'moderate',
                        'timestamp'               => '2026-11-13 09:05:00',
                        'self_harm_risk'          => 0,
                        'harm_to_others_risk'     => 0,
                        'immediate_actions_taken' => 'Completed structured grounding and protective check-in.',
                        'indicators'              => ['acute academic panic', 'sleep disruption'],
                        'safety_plan'             => 'Daily check-in with dormitory peer mentor and follow-up tomorrow.',
                    ],
                    [
                        'event_type'     => 'safety_escalation',
                        'id'             => 44,
                        'channel'        => 'university_clinic_emergency',
                        'timestamp'      => '2026-11-13 09:15:00',
                        'recipient'      => 'University Physician on Duty',
                        'summary_notes'  => 'Coordinated medical clearance for somatic panic symptoms.',
                        'acknowledged_at'=> null,
                    ],
                ],
            ],
            'safetyDenied'       => false,
            'isQualifiedSafety'  => true,
            'safetyGate'         => ['gate_key' => 'safety_escalation_sop_signoff', 'is_enabled' => $safetyGateOpen ? 1 : 0],
            'safetyGateOpen'     => $safetyGateOpen,
            'canLinkCase'        => true,
            'actor'              => $actor,
            'breadcrumbs'        => [
                ['label' => 'Guidance', 'url' => site_url('/guidance')],
                ['label' => 'Intake Queue', 'url' => site_url('/guidance/intake')],
                ['label' => 'REF-2026-0012'],
            ],
        ]);
        break;

    case 'guidance/episodes/index':
        echo view('guidance/episodes/index', [
            'title'               => 'Guidance Episodes',
            'pageTitle'           => 'Guidance Episodes',
            'status'              => '',
            'episodes'            => [
                [
                    'id'                   => 14,
                    'person_id'            => 102,
                    'first_name'           => 'Mateo',
                    'last_name'            => 'Cruz',
                    'mis_id'               => '2025-00456',
                    'kind'                 => 'student',
                    'counselor_first_name' => 'Clara',
                    'counselor_last_name'  => 'Santos',
                    'counselor_username'   => 'clara.santos',
                    'case_id'              => 10,
                    'case_number'          => 'GC-2026-0010',
                    'case_title'           => 'Academic transition & stress support',
                    'status'               => 'active',
                    'opened_at'            => '2026-11-01 08:30:00',
                ],
            ],
            'qualifiedCounselors' => [
                ['user_id' => 7, 'first_name' => 'Clara', 'last_name' => 'Santos', 'username' => 'clara.santos', 'credential_tier' => 'guidance_supervisor'],
                ['user_id' => 8, 'first_name' => 'Noah', 'last_name' => 'Garcia', 'username' => 'noah.garcia', 'credential_tier' => 'licensed_counselor'],
            ],
            'actor'               => $actor,
            'breadcrumbs'         => [
                ['label' => 'Guidance', 'url' => site_url('/guidance')],
                ['label' => 'Episodes'],
            ],
        ]);
        break;

    case 'guidance/episodes/view':
        echo view('guidance/episodes/view', [
            'title'               => 'Episode #14',
            'pageTitle'           => 'Guidance Episode #14',
            'episode'             => [
                'id'                        => 14,
                'person_id'                 => 102,
                'case_id'                   => 10,
                'primary_counselor_user_id' => 7,
                'status'                    => 'active',
                'opened_at'                 => '2026-11-01 08:30:00',
                'closed_at'                 => null,
            ],
            'person'              => [
                'id'         => 102,
                'mis_id'     => '2025-00456',
                'first_name' => 'Mateo',
                'last_name'  => 'Cruz',
                'kind'       => 'student',
            ],
            'primaryCounselor'    => [
                'id'         => 7,
                'first_name' => 'Clara',
                'last_name'  => 'Santos',
                'username'   => 'clara.santos',
            ],
            'timeline'            => [
                [
                    'kind'      => 'episode_opened',
                    'title'     => 'Care Episode Opened',
                    'status'    => 'active',
                    'detail'    => 'Initial care episode opened from Guidance Intake REF-2026-0012.',
                    'timestamp' => '2026-11-01 08:30:00',
                    'record'    => [],
                ],
                [
                    'kind'      => 'appointment',
                    'title'     => 'Scheduled Guidance Appointment',
                    'status'    => 'confirmed',
                    'detail'    => 'Individual follow-up consultation',
                    'timestamp' => '2026-11-05 10:00:00',
                    'record'    => ['id' => 88],
                ],
                [
                    'kind'      => 'call_slip',
                    'title'     => 'Call Slip CS-2026-0041',
                    'status'    => 'acknowledged',
                    'detail'    => 'Purpose: Counseling · 10:00 AM',
                    'timestamp' => '2026-11-04 09:00:00',
                    'record'    => ['id' => 41],
                ],
                [
                    'kind'      => 'form',
                    'title'     => 'Psychosocial Support Interview (F-OGC-GPS-PIF-008-00)',
                    'status'    => 'finalized',
                    'detail'    => 'Instance PIF-2026-0005',
                    'timestamp' => '2026-11-06 11:30:00',
                    'record'    => ['id' => 5],
                ],
            ],
            'qualifiedCounselors' => [
                ['user_id' => 7, 'first_name' => 'Clara', 'last_name' => 'Santos', 'username' => 'clara.santos', 'credential_tier' => 'guidance_supervisor'],
                ['user_id' => 8, 'first_name' => 'Noah', 'last_name' => 'Garcia', 'username' => 'noah.garcia', 'credential_tier' => 'licensed_counselor'],
            ],
            'actor'               => $actor,
            'breadcrumbs'         => [
                ['label' => 'Guidance', 'url' => site_url('/guidance')],
                ['label' => 'Episodes', 'url' => site_url('/guidance/episodes')],
                ['label' => 'Episode #14'],
            ],
        ]);
        break;

    case 'guidance/call_slips/index':
        $callSlipStatuses = ['pending', 'acknowledged', 'attended', 'missed', 'cancelled'];
        $callSlipStatus = (string) ($params['status'] ?? '');
        if ($callSlipStatus !== '' && !in_array($callSlipStatus, $callSlipStatuses, true)) {
            $callSlipStatus = '';
        }
        echo view('guidance/call_slips/index', [
            'title'            => 'Guidance Call Slips',
            'pageTitle'        => 'Guidance Call Slips',
            'status'           => $callSlipStatus,
            'validStatuses'    => $callSlipStatuses,
            'validPurposes'    => ['personal_counseling', 'career_counseling', 'academic_counseling', 'routine_interview', 'testing_interpretation', 'others'],
            'prefillPerson'    => is_array($params['prefillPerson'] ?? null) ? $params['prefillPerson'] : null,
            'prefillEpisodeId' => (int) ($params['episode_id'] ?? 0) ?: null,
            'callSlips'        => !empty($params['empty']) ? [] : array_values(array_filter([
                [
                    'id'                       => 41,
                    'call_slip_number'         => 'CS-2026-0041',
                    'form_instance_number'     => 'F-OGC-GCS-CS-0041',
                    'episode_id'               => 14,
                    'person_id'                => 102,
                    'first_name'               => 'Mateo',
                    'last_name'                => 'Cruz',
                    'mis_id'                   => '2025-00456',
                    'program'                  => 'BSCS',
                    'year_level'               => '2',
                    'parent_guardian_delivery' => 1,
                    'call_date'                => '2026-11-15',
                    'call_time'                => '09:30:00',
                    'purpose'                  => 'personal_counseling',
                    'attendance_status'        => 'pending',
                ],
                [
                    'id'                       => 40,
                    'call_slip_number'         => 'CS-2026-0040',
                    'form_instance_number'     => 'F-OGC-GCS-CS-0040',
                    'episode_id'               => 14,
                    'person_id'                => 101,
                    'first_name'               => 'Elena',
                    'last_name'                => 'Reyes',
                    'mis_id'                   => '2024-00123',
                    'program'                  => 'BSN',
                    'year_level'               => '3',
                    'parent_guardian_delivery' => 0,
                    'call_date'                => '2026-11-14',
                    'call_time'                => '14:00:00',
                    'purpose'                  => 'follow_up',
                    'attendance_status'        => 'acknowledged',
                    'acknowledged_at'          => '2026-11-13 10:15:00',
                ],
            ], static fn (array $slip): bool => $callSlipStatus === '' || $slip['attendance_status'] === $callSlipStatus)),
            'actor'            => $actor,
            'breadcrumbs'      => [
                ['label' => 'Guidance', 'url' => site_url('/guidance')],
                ['label' => 'Call Slips'],
            ],
        ]);
        break;

    case 'portal/index':
        echo view('portal/index', [
            'title'               => 'My Health Portal',
            'pageTitle'           => 'Student Health Portal',
            'chart'               => [
                'person'          => [
                    'id'         => 101,
                    'first_name' => 'Elena',
                    'last_name'  => 'Reyes',
                    'mis_id'     => '2024-00123',
                    'kind'       => 'student',
                    'email'      => 'elena.reyes@foundationu.edu',
                ],
                'student_profile' => [
                    'program'    => 'BS Nursing',
                    'year_level' => 3,
                    'section'    => 'A',
                    'department' => 'College of Nursing',
                ],
                'health_profile'  => [
                    'blood_type'                     => 'O+',
                    'emergency_contact_name'         => 'Rosa Reyes',
                    'emergency_contact_relationship' => 'Mother',
                    'emergency_contact_phone'        => '+63 917 555 0101',
                ],
                'appointments'    => [],
            ],
            'appointments'        => [
                [
                    'id'            => 88,
                    'unit'          => 'guidance',
                    'starts_at'     => '2026-11-20 09:00:00',
                    'ends_at'       => '2026-11-20 09:45:00',
                    'type'          => 'counseling',
                    'status'        => 'confirmed',
                    'provider_name' => 'Dr. Clara Santos',
                ],
            ],
            'pagination'          => ['page' => 1, 'per_page' => 25, 'total' => 1, 'total_pages' => 1],
            'filters'             => ['service' => 'all', 'status' => 'all', 'sort' => 'upcoming', 'per_page' => 25],
            'activeTickets'       => [],
            'pendingCallSlips'    => [
                [
                    'id'                => 41,
                    'call_slip_number'  => 'CS-2026-0041',
                    'call_date'         => '2026-11-15',
                    'call_time'         => '09:30 AM',
                    'purpose'           => 'counseling',
                    'attendance_status' => 'pending',
                ],
                [
                    'id'                => 40,
                    'call_slip_number'  => 'CS-2026-0040',
                    'call_date'         => '2026-11-14',
                    'call_time'         => '02:00 PM',
                    'purpose'           => 'follow_up',
                    'attendance_status' => 'acknowledged',
                    'acknowledged_at'   => '2026-11-13 10:15:00',
                ],
            ],
            'activeMiAssignments' => [
                ['id' => 10, 'status' => 'in_progress'],
            ],
            'breadcrumbs'         => [
                ['label' => 'Campus Portal', 'url' => site_url('/portal')],
                ['label' => 'Personal Workspace'],
            ],
        ]);
        break;

    case 'guidance/clinical/cosign_queue':
        $queueRows = [
            [
                'id'                         => 77,
                'form_code'                  => 'F-OGC-GPS-PIF-008-00',
                'form_key'                   => 'psychosocial_support_interview',
                'form_title'                 => 'Psychosocial Support Interview Form',
                'instance_number'            => 'PIF-2026-0077',
                'person_id'                  => 102,
                'client_first_name'          => 'Mateo',
                'client_last_name'           => 'Cruz',
                'client_mis_id'              => '2025-00456',
                'case_id'                    => 10,
                'author_first_name'          => 'Liam',
                'author_last_name'           => 'Navarro',
                'author_username'            => 'liam.navarro',
                'created_by_user_id'         => 15,
                'supervisor_first_name'      => 'Clara',
                'supervisor_last_name'       => 'Santos',
                'supervisor_username'        => 'clara.santos',
                'assigned_supervisor_user_id'=> 7,
                'submitted_for_cosign_at'    => '2026-11-13 09:40:00',
                'submission_notes'           => 'Associate requests review of initial screening observations.',
            ],
        ];
        if (!empty($params['mixed'])) {
            $queueRows[] = array_replace($queueRows[0], [
                'id' => 78, 'instance_number' => 'CCF-2026-0078',
                'form_code' => 'F-OGC-GPS-CCF-009-00',
                'form_title' => 'Counseling Contact Form',
                'assigned_supervisor_user_id' => 19,
                'supervisor_first_name' => 'Jordan', 'supervisor_last_name' => 'Lee',
                'submitted_for_cosign_at' => '2026-11-14 11:25:00',
                'submission_notes' => '',
            ]);
        }
        if (!empty($params['long'])) {
            $queueRows[0] = array_replace($queueRows[0], [
                'form_title' => 'Psychosocial Support Interview Form — Extended Associate Clinical Review Submission',
                'instance_number' => 'PIF-2026-' . str_repeat('0123456789', 6),
                'client_first_name' => 'Avery With A Long Given Name',
                'client_last_name' => 'Morgan-With-An-Extended-Family-Name',
                'client_mis_id' => 'SYNTHETIC-' . str_repeat('0123456789', 8),
                'author_first_name' => 'Taylor With An Extended Given Name',
                'author_last_name' => 'Associate-Clinical-Practitioner',
                'supervisor_first_name' => 'Jordan With An Extended Given Name',
                'supervisor_last_name' => 'Assigned-Clinical-Supervisor',
                'submission_notes' => "<script>window.queueInjected = true</script>\n" . str_repeat('Synthetic submission notes for clinical review. ', 20) . str_repeat('UnbrokenNote', 40),
            ]);
        }
        if (!empty($params['fallbacks'])) {
            $queueRows[0] = array_replace($queueRows[0], [
                'client_first_name' => '', 'client_last_name' => '', 'client_mis_id' => '',
                'author_first_name' => '', 'author_last_name' => '', 'author_username' => null,
                'supervisor_first_name' => '', 'supervisor_last_name' => '', 'supervisor_username' => null,
                'instance_number' => null, 'case_id' => null,
                'submitted_for_cosign_at' => null, 'submission_notes' => '',
            ]);
        }
        echo view('guidance/clinical/cosign_queue', [
            'title'               => 'Supervisor Co-Sign Queue',
            'pageTitle'           => 'Supervisor Co-Sign Queue',
            'actor'               => $actor,
            'practitionerProfile' => ['credential_tier' => 'guidance_supervisor'],
            'canCoSign'           => empty($params['readonly']),
            'hasOversight'        => empty($params['assignedOnly']),
            'pendingForms'        => !empty($params['empty']) ? [] : $queueRows,
            'breadcrumbs'         => [
                ['label' => 'Guidance', 'url' => site_url('/guidance')],
                ['label' => 'Co-Sign Queue'],
            ],
        ]);
        break;

    case 'guidance/clinical/form_editor':
        $formKey = (string) ($params['formKey'] ?? 'psychosocial_support_interview');
        $status = (string) ($params['status'] ?? 'pending_cosign');
        $isAssociate = !empty($params['associate']);
        echo view('guidance/clinical/form_editor', [
            'title'                => 'Psychosocial Support Interview Form — PIF-2026-0077',
            'pageTitle'            => 'Psychosocial Support Interview Form',
            'mode'                 => $status === 'finalized' ? 'view' : 'edit',
            'formKey'              => $formKey,
            'definition'           => [
                'form_key'  => $formKey,
                'form_code' => 'F-OGC-GPS-PIF-008-00',
                'title'     => 'Psychosocial Support Interview Form',
            ],
            'defRevision'          => ['version' => '1.0.0'],
            'schema'               => ['fields' => []],
            'instance'             => [
                'id'                          => 77,
                'instance_number'             => 'PIF-2026-0077',
                'status'                      => $status,
                'person_id'                   => 102,
                'case_id'                     => 10,
                'episode_id'                  => 14,
                'created_by_user_id'          => 15,
                'assigned_supervisor_user_id' => 7,
                'current_revision_number'     => 1,
            ],
            'draft'                => [
                'submitted_for_cosign_at' => '2026-11-13 09:40:00',
                'submission_notes'        => 'Please review psychosocial interview follow-up request.',
            ],
            'revision'             => null,
            'attestations'         => [],
            'formData'             => [
                'client_type'                  => 'walk_in',
                'interview_date'               => '2026-11-13',
                'interview_time'               => '09:30',
                'student_name'                 => 'Cruz, Mateo',
                'student_id'                   => '2025-00456',
                'course_year'                  => 'BSCS - Year 2',
                'presenting_concerns'          => 'Transition stress and sleep disruption during midterm week.',
                'concern_severity'             => 'serious',
                'problem_duration'             => 'About two weeks.',
                'perceived_cause'              => 'Increased academic workload and transition to college.',
                'coping_barriers'              => 'Difficulty managing study hours and resting consistently.',
                'prior_coping_attempts'        => 'Tried keeping a daily planner.',
                'desired_help'                 => 'Guidance on workload planning and coping strategies.',
                'hoped_changes'                => 'Better sleep schedule and reduced stress.',
                'privacy_consent_acknowledged' => 1,
            ],
            'person'               => [
                'id'         => 102,
                'first_name' => 'Mateo',
                'last_name'  => 'Cruz',
                'mis_id'     => '2025-00456',
            ],
            'contextIds'           => [
                'person_id'      => 102,
                'case_id'        => 10,
                'episode_id'     => 14,
                'session_id'     => null,
                'appointment_id' => null,
            ],
            'actor'                => $actor,
            'practitionerProfile'  => ['credential_tier' => $isAssociate ? 'counselor_associate' : 'guidance_supervisor'],
            'activeSupervision'    => ['supervisor_user_id' => 7, 'co_sign_required' => 1],
            'canFinalizeDirectly'  => !$isAssociate,
            'isAssignedSupervisor' => !$isAssociate,
            'authorInfo'           => ['first_name' => 'Liam', 'last_name' => 'Navarro', 'username' => 'liam.navarro'],
            'supervisorInfo'       => ['first_name' => 'Clara', 'last_name' => 'Santos', 'username' => 'clara.santos'],
            'attestationStatement' => 'I digitally attest to the clinical accuracy of F-OGC-GPS-PIF-008-00.',
            'breadcrumbs'          => [
                ['label' => 'Guidance', 'url' => site_url('/guidance')],
                ['label' => 'Case #10', 'url' => site_url('/guidance/cases/10')],
                ['label' => 'PIF-2026-0077'],
            ],
        ]);
        break;

    case 'guidance/cases/view':
        $case = [
            'id'                 => 10,
            'person_id'          => 102,
            'branch_id'          => 1,
            'counsellor_user_id' => 7,
            'case_number'        => 'GC-2026-0010',
            'status'             => 'active',
            'title'              => 'Academic transition & stress support',
            'category'           => 'personal',
            'opened_at'          => '2026-11-01 08:30:00',
        ];
        $session = [
            'id'              => 21,
            'session_number'  => 1,
            'session_type'    => 'regular',
            'status'          => 'completed',
            'started_at'      => '2026-11-05 10:00:00',
            'counsellor_name' => 'Dr. Clara Santos',
        ];
        $activeSession = [
            'id'              => 22,
            'session_number'  => 2,
            'session_type'    => 'regular',
            'status'          => 'in_progress',
            'started_at'      => '2026-11-13 10:00:00',
            'counsellor_name' => 'Dr. Clara Santos',
        ];
        echo view('guidance/cases/view', [
            'title'                => $case['title'],
            'case'                 => $case,
            'episode'              => ['id' => 14],
            'package'              => [
                'student'   => ['program' => 'BSCS', 'year_level' => 2, 'department' => 'CCS'],
                'employee'  => null,
                'patient'   => ['id' => 102, 'branch_id' => 1, 'kind' => 'student', 'first_name' => 'Mateo', 'last_name' => 'Cruz', 'mis_id' => '2025-00456'],
                'sessions'  => [$session],
                'followups' => [['id' => 30, 'action_plan' => 'Maintain sleep log and weekly check-in.', 'status' => 'pending', 'due_date' => '2030-11-20']],
            ],
            'activeSession'        => $activeSession,
            'decryptedNote'        => ['text' => 'Session 2 draft observations.', 'version' => 1, 'created_at' => '2026-11-13 10:15:00'],
            'actor'                => $actor,
            'canFinalizeDirectly'  => true,
            'safetyHistory'        => ['assessments' => [['id' => 31, 'risk_level' => 'moderate']]],
            'clinicalHistory'      => [
                'controlled_forms' => [
                    [
                        'id'                          => 77,
                        'internal_key'                => 'psychosocial_support_interview',
                        'canonical_title'             => 'Psychosocial Support Interview Form',
                        'form_code'                   => 'F-OGC-GPS-PIF-008-00',
                        'instance_number'             => 'PIF-2026-0077',
                        'status'                      => 'pending_cosign',
                        'created_by_user_id'          => 15,
                        'assigned_supervisor_user_id' => 7,
                        'updated_at'                  => '2026-11-13 09:40:00',
                    ],
                    [
                        'id'                  => 75,
                        'internal_key'        => 'counseling_contact_sheet',
                        'canonical_title'     => 'Counseling Contact Sheet',
                        'form_code'           => 'F-OGC-GCS-CCF-009-00',
                        'instance_number'     => 'CCF-2026-0075',
                        'status'              => 'finalized',
                        'created_by_user_id'  => 7,
                        'finalized_by_user_id'=> 7,
                        'updated_at'          => '2026-11-05 11:00:00',
                        'attestations'        => [
                            ['signer_user_id' => 7, 'signer_role' => 'licensed_counselor', 'attested_at' => '2026-11-05 11:00:00'],
                        ],
                    ],
                ],
            ],
            'assignments'          => [
                ['counsellor_user_id' => 7, 'assignment_type' => 'primary', 'assigned_at' => '2026-11-01 08:30:00', 'reason' => 'Initial intake assignment'],
            ],
            'transfers'            => [
                [
                    'id'                      => 9,
                    'from_counsellor_user_id' => 8,
                    'to_counsellor_user_id'   => 7,
                    'transfer_type'           => 'consultation',
                    'status'                  => 'pending',
                    'reason'                  => 'Supervisor consultation requested on accommodation letter.',
                ],
            ],
            'counselors'           => [
                ['id' => 7, 'username' => 'clara.santos', 'role' => 'guidance_supervisor', 'first_name' => 'Clara', 'last_name' => 'Santos'],
                ['id' => 8, 'username' => 'noah.garcia', 'role' => 'counsellor', 'first_name' => 'Noah', 'last_name' => 'Garcia'],
            ],
            'userDirectory'        => [
                7  => 'Dr. Clara Santos',
                8  => 'Noah Garcia',
                15 => 'Liam Navarro',
            ],
            'breadcrumbs'          => [
                ['label' => 'Guidance', 'url' => site_url('/guidance')],
                ['label' => 'GC-2026-0010'],
            ],
        ]);
        break;

    case 'portal/assessments/mi_list':
        $miGateEnabled = !empty($params['miGateEnabled']);
        $assignments = [
                [
                    'id'            => 10,
                    'status'        => 'in_progress',
                    'academic_term' => '1st Trimester',
                    'academic_year' => '2026-2027',
                    'assigned_at'   => '2026-11-10 09:00:00',
                    'due_at'        => '2026-11-25 17:00:00',
                    'draft_count'   => 12,
                ],
                [
                    'id'            => 9,
                    'status'        => 'completed',
                    'submission_id' => 55,
                    'academic_term' => '2nd Trimester',
                    'academic_year' => '2025-2026',
                    'assigned_at'   => '2026-02-10 09:00:00',
                    'draft_count'   => 80,
                ],
        ];
        echo view('surveys/portal_index', [
            'title'         => 'Surveys & Assessments',
            'pageTitle'     => 'Surveys & Assessments',
            'baseUrl'      => site_url('/portal/surveys'),
            'items'        => [],
            'filters'      => ['q' => '', 'status' => 'all', 'page' => 1, 'per_page' => 25],
            'counts'       => ['all' => 0, 'available' => 0, 'submitted' => 0, 'closed' => 0],
            'hasProfile'   => true,
            'nowUtc'       => '2026-11-18 00:00:00',
            'pagination'   => ['page' => 1, 'pages' => 1, 'filtered' => 0, 'total' => 0, 'per_page' => 25],
            'miAssignments'=> $assignments,
            'miGateEnabled'=> $miGateEnabled,
            'breadcrumbs'  => [
                ['label' => 'Campus Portal', 'url' => site_url('/portal')],
                ['label' => 'Surveys & Assessments'],
            ],
        ]);
        break;

    case 'portal/assessments/mi_survey':
        $miGateEnabled = !isset($params['miGateEnabled']) || (bool) $params['miGateEnabled'];
        $draft = [1 => 3, 2 => 4, 3 => 2];
        echo view('portal/assessments/mi_survey', [
            'title'              => 'Multiple Intelligences Survey (80 Items)',
            'pageTitle'          => 'Multiple Intelligences Survey',
            'assignment'         => ['id' => 10, 'academic_term' => '1st Trimester', 'academic_year' => '2026-2027'],
            'catalog'            => $miCatalog(),
            'draft'              => $draft,
            'miGateEnabled'      => $miGateEnabled,
            'attestationDefault' => 'I attest that all 80 Multiple Intelligences Survey responses reflect my honest self-inquiry.',
            'draftUrl'           => site_url('/portal/assessments/mi/10/draft'),
            'finalizeUrl'        => site_url('/portal/assessments/mi/10/finalize'),
            'backUrl'            => site_url('/portal/assessments/mi'),
            'breadcrumbs'        => [
                ['label' => 'Campus Portal', 'url' => site_url('/portal')],
                ['label' => 'Multiple Intelligence', 'url' => site_url('/portal/assessments/mi')],
                ['label' => 'Survey #10'],
            ],
        ]);
        break;

    case 'portal/assessments/mi_results':
        $sampleScores = [34, 29, 24, 18, 26, 31, 36, 22];
        $domains = [];
        $idx = 0;
        foreach (\App\Services\Guidance\GuidanceMultipleIntelligenceService::DOMAINS as $domain) {
            $score = $sampleScores[$idx++];
            $domains[] = $domain + [
                'score'      => $score,
                'percentage' => round(($score / 40) * 100, 1),
            ];
        }
        echo view('portal/assessments/mi_results', [
            'title'       => 'Multiple Intelligences Profile Report',
            'pageTitle'   => 'Multiple Intelligences Profile (All 8 Domains)',
            'mode'        => (string) ($params['mode'] ?? 'portal'),
            'results'     => [
                'domains'     => $domains,
                'assignment'  => ['academic_term' => '1st Trimester', 'academic_year' => '2026-2027'],
                'attestation' => ['attested_at' => '2026-11-13 10:00:00', 'snapshot_hash' => hash('sha256', 'mi-fixture-55')],
            ],
            'studentMeta' => [
                'full_name'   => 'Elena Reyes',
                'mis_id'      => '2024-00123',
                'course_year' => 'BS Nursing · Year 3',
            ],
            'pdfUrl'      => site_url('/portal/assessments/mi/results/55/pdf'),
            'backUrl'     => site_url('/portal/assessments/mi'),
            'breadcrumbs' => [
                ['label' => 'Campus Portal', 'url' => site_url('/portal')],
                ['label' => 'Multiple Intelligence', 'url' => site_url('/portal/assessments/mi')],
                ['label' => 'Results #55'],
            ],
        ]);
        break;

    case 'guidance/assessments/mi_index':
        $miGateEnabled = !empty($params['miGateEnabled']);
        echo view('guidance/assessments/mi_index', [
            'title'         => 'Multiple Intelligence Assessments',
            'pageTitle'     => 'Multiple Intelligence (80-Item) Registry',
            'statusFilter'  => '',
            'miGateEnabled' => $miGateEnabled,
            'canAssign'     => true,
            'students'      => [
                ['id' => 101, 'first_name' => 'Elena', 'last_name' => 'Reyes', 'mis_id' => '2024-00123', 'program' => 'BSN', 'year_level' => 3],
                ['id' => 102, 'first_name' => 'Mateo', 'last_name' => 'Cruz', 'mis_id' => '2025-00456', 'program' => 'BSCS', 'year_level' => 2],
            ],
            'assignments'   => [
                [
                    'id'            => 10,
                    'first_name'    => 'Elena',
                    'last_name'     => 'Reyes',
                    'mis_id'        => '2024-00123',
                    'program'       => 'BS Nursing',
                    'academic_term' => '1st Trimester',
                    'academic_year' => '2026-2027',
                    'assigned_at'   => '2026-11-10 09:00:00',
                    'status'        => 'in_progress',
                    'submission_id' => null,
                ],
                [
                    'id'            => 9,
                    'first_name'    => 'Mateo',
                    'last_name'     => 'Cruz',
                    'mis_id'        => '2025-00456',
                    'program'       => 'BSCS',
                    'academic_term' => '1st Trimester',
                    'academic_year' => '2026-2027',
                    'assigned_at'   => '2026-11-01 09:00:00',
                    'completed_at'  => '2026-11-08 16:20:00',
                    'status'        => 'completed',
                    'submission_id' => 55,
                ],
            ],
            'breadcrumbs'   => [
                ['label' => 'Guidance', 'url' => site_url('/guidance')],
                ['label' => 'Multiple Intelligence'],
            ],
        ]);
        break;

    case 'guidance/governance/gates':
        echo view('guidance/governance/gates', [
            'title'          => 'Rollout Activation Gates',
            'pageTitle'      => 'Guidance Rollout Activation Gates',
            'authorityRoles' => ['guidance_head', 'qa_office', 'dpo'],
            'signerNames'    => [7 => 'Dr. Clara Santos', 9 => 'Atty. Marco DPO'],
            'canSignOff'     => true,
            'actor'          => $actor,
            'gates'          => [
                [
                    'gate_key'          => 'canonical_forms_signoff',
                    'title'             => 'Canonical Controlled Forms Sign-Off',
                    'description'       => 'Requires Guidance Head, QA Office, and DPO approval prior to live referral and form issuance.',
                    'is_enabled'        => 1,
                    'approved_at'       => '2026-11-10 14:00:00',
                    'required_signoffs' => ['guidance_head', 'qa_office', 'dpo'],
                    'recorded_signoffs' => [
                        'guidance_head' => ['user_id' => 7, 'signed_at' => '2026-11-09 10:00:00', 'notes' => 'OGC memo #2026-14'],
                        'qa_office'     => ['user_id' => 7, 'signed_at' => '2026-11-10 09:00:00', 'notes' => 'QA-REV-01'],
                        'dpo'           => ['user_id' => 9, 'signed_at' => '2026-11-10 14:00:00', 'notes' => 'DPO-CLR-09'],
                    ],
                ],
                [
                    'gate_key'          => 'mi_reproduction_signoff',
                    'title'             => 'Multiple Intelligences Reproduction & Policy Gate',
                    'description'       => 'Provisional form code pending final QA sign-off and DPO verification.',
                    'is_enabled'        => 0,
                    'required_signoffs' => ['guidance_head', 'qa_office', 'dpo'],
                    'recorded_signoffs' => [
                        'guidance_head' => ['user_id' => 7, 'signed_at' => '2026-11-11 11:00:00', 'notes' => 'Guidance review complete'],
                    ],
                ],
            ],
            'breadcrumbs'    => [
                ['label' => 'Guidance', 'url' => site_url('/guidance')],
                ['label' => 'Activation Gates'],
            ],
        ]);
        break;

    case 'guidance/governance/practitioners':
        echo view('guidance/governance/practitioners', [
            'title'                  => 'Practitioner Credentials & Supervision',
            'pageTitle'              => 'Guidance Practitioner Credentials & Supervision',
            'tiers'                  => ['counselor_associate', 'licensed_counselor', 'guidance_supervisor', 'qualified_assessor'],
            'availableScopes'        => [
                'intake'                    => 'Intake & Referral Processing',
                'counseling'                => 'Counseling Sessions & Notes',
                'psychosocial'              => 'Psychosocial Support Interviews',
                'safety_triage'             => 'Clinical Safety Triage & Escalation',
                'assessment_administration' => 'Assessment Administration',
                'assessment_interpretation' => 'Assessment Interpretation',
                'call_slips'                => 'Call Slips & Appointments',
            ],
            'canManagePractitioners' => true,
            'canReassign'            => true,
            'profiles'               => [
                [
                    'user_id'               => 7,
                    'username'              => 'clara.santos',
                    'user_role'             => 'guidance_supervisor',
                    'first_name'            => 'Clara',
                    'last_name'             => 'Santos',
                    'mis_id'                => 'EMP-007',
                    'credential_tier'       => 'guidance_supervisor',
                    'license_number'        => 'PRC-RGC-00412',
                    'credential_expiry'     => '2028-12-31',
                    'is_active'             => 1,
                    'professional_standing' => 'active',
                    'service_scope'         => ['intake', 'counseling', 'safety_triage'],
                ],
                [
                    'user_id'               => 15,
                    'username'              => 'liam.navarro',
                    'user_role'             => 'counsellor',
                    'first_name'            => 'Liam',
                    'last_name'             => 'Navarro',
                    'mis_id'                => 'EMP-015',
                    'credential_tier'       => 'counselor_associate',
                    'license_number'        => null,
                    'credential_expiry'     => null,
                    'is_active'             => 1,
                    'professional_standing' => 'active',
                    'service_scope'         => ['intake', 'psychosocial'],
                ],
            ],
            'supervisions'           => [
                [
                    'associate_first_name'  => 'Liam',
                    'associate_last_name'   => 'Navarro',
                    'associate_username'    => 'liam.navarro',
                    'supervisor_first_name' => 'Clara',
                    'supervisor_last_name'  => 'Santos',
                    'supervisor_username'   => 'clara.santos',
                    'co_sign_required'      => 1,
                    'starts_at'             => '2026-08-01 08:00:00',
                ],
            ],
            'guidanceUsers'          => [
                ['id' => 7, 'username' => 'clara.santos', 'role' => 'guidance_supervisor', 'first_name' => 'Clara', 'last_name' => 'Santos'],
                ['id' => 15, 'username' => 'liam.navarro', 'role' => 'counsellor', 'first_name' => 'Liam', 'last_name' => 'Navarro'],
            ],
            'actor'                  => $actor,
            'breadcrumbs'            => [
                ['label' => 'Guidance', 'url' => site_url('/guidance')],
                ['label' => 'Practitioners & Supervision'],
            ],
        ]);
        break;

    case 'portal/evaluations/submit':
        $tokenState = (string) ($params['tokenState'] ?? 'valid');
        echo view('portal/evaluations/submit', [
            'title'           => 'Psychosocial Support Evaluation',
            'pageTitle'       => 'Psychosocial Support Evaluation Form',
            'tokenState'      => $tokenState,
            'rawToken'        => $tokenState === 'valid' ? 'eval-token-fixture-1234' : '',
            'evaluationType'  => 'psychosocial_support_evaluation',
            'formCode'        => 'F-OGC-GPS-PEF-008-00',
            'isPsychosocial'  => true,
            'dimensions'      => \App\Controllers\GuidanceEvaluationController::PSYCHOSOCIAL_DIMENSIONS,
            'visitTypes'      => \App\Controllers\GuidanceEvaluationController::VISIT_TYPE_LABELS,
            'ratingScale'     => \App\Controllers\GuidanceEvaluationController::RATING_SCALE,
            'booleanField'    => 'future_visit_willingness',
            'booleanQuestion' => 'Would you still wish to come and visit your guidance personnel in the future?',
            'commentField'    => 'qualitative_comments',
            'submitUrl'       => site_url('/portal/evaluations/submit'),
            'breadcrumbs'     => [
                ['label' => 'Campus Portal', 'url' => site_url('/portal')],
                ['label' => 'Service Evaluation'],
            ],
        ]);
        break;

    case 'guidance/evaluations/dashboard':
        $cohortMet = !empty($params['cohortMet']);
        echo view('guidance/evaluations/dashboard', [
            'title'              => 'Pseudonymous Service Evaluation Aggregates',
            'pageTitle'          => 'Service Evaluation Aggregates',
            'psychosocial'       => $cohortMet
                ? [
                    'cohort_met'              => true,
                    'total_responses'         => 7,
                    'minimum_required'        => 5,
                    'averages'                => [
                        'overall_mean'       => 4.65,
                        'rating_welcoming'   => 4.80,
                        'rating_empathy'     => 4.70,
                        'rating_clarity'     => 4.50,
                        'rating_helpfulness' => 4.60,
                        'rating_environment' => 4.65,
                    ],
                    'boolean_percentage'      => 100.0,
                    'visit_type_distribution' => ['walk_in' => 3, 'called' => 1, 'referred' => 2, 'follow_up' => 1],
                    'comments'                => ['Very welcoming space and clear guidance on next steps.'],
                ]
                : [
                    'cohort_met'       => false,
                    'total_responses'  => 3,
                    'minimum_required' => 5,
                ],
            'counseling'         => [
                'cohort_met'       => false,
                'total_responses'  => 2,
                'minimum_required' => 5,
            ],
            'psychosocialLabels' => \App\Controllers\GuidanceEvaluationController::PSYCHOSOCIAL_DIMENSIONS,
            'counselingLabels'   => \App\Controllers\GuidanceEvaluationController::COUNSELING_DIMENSIONS,
            'visitTypeLabels'    => \App\Controllers\GuidanceEvaluationController::VISIT_TYPE_LABELS,
            'providerUserId'     => 7,
            'providerName'       => 'Dr. Clara Santos',
            'providers'          => [
                ['id' => 7, 'username' => 'clara.santos', 'first_name' => 'Clara', 'last_name' => 'Santos', 'role' => 'guidance_supervisor'],
            ],
            'canViewAnyProvider' => true,
            'canModerate'        => true,
            'filters'            => ['academic_term' => '', 'academic_year' => ''],
            'cohortGateEnabled'  => true,
            'breadcrumbs'        => [
                ['label' => 'Guidance', 'url' => site_url('/guidance')],
                ['label' => 'Evaluation Aggregates'],
            ],
        ]);
        break;

    case 'guidance/evaluations/moderate':
        echo view('guidance/evaluations/moderate', [
            'title'           => 'Moderate Evaluation Comments',
            'pageTitle'       => 'Qualitative Comment Moderation Queue',
            'pendingComments' => [
                [
                    'id'             => 201,
                    'form_code'      => 'F-OGC-GPS-PEF-008-00',
                    'submitted_date' => '2026-11-12',
                    'academic_term'  => '1st Trimester',
                    'academic_year'  => '2026-2027',
                    'comment_text'   => 'Thank you for creating a calm, confidential space during finals.',
                ],
            ],
            'breadcrumbs'     => [
                ['label' => 'Guidance', 'url' => site_url('/guidance')],
                ['label' => 'Evaluation Aggregates', 'url' => site_url('/guidance/evaluations/dashboard')],
                ['label' => 'Comment Moderation'],
            ],
        ]);
        break;

    case 'guidance/verify':
        $found = !isset($params['found']) || (bool) $params['found'];
        echo view('guidance/verify', [
            'title'        => 'Document Verification',
            'found'        => $found,
            'code'         => 'OGC-VERIFY-2026-9911',
            'verification' => $found ? [
                'verification_code' => 'OGC-VERIFY-2026-9911',
                'form_code'         => 'F-OGC-GCS-CS-007-00',
                'revision'          => '01',
                'issued_at'         => '2026-11-13 10:30:00',
                'status'            => 'active',
                'pdf_sha256'        => hash('sha256', 'fixture-pdf-doc'),
            ] : null,
        ]);
        break;

    default:
        fwrite(STDERR, "Unknown screen: {$screen}\n");
        exit(2);
}
