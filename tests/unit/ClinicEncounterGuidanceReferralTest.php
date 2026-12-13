<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Clinic\EncounterService;
use App\Services\CurrentBranch;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Database;
use Config\Services;
use Tests\Support\FreshDatabaseTestCase;

final class ClinicEncounterGuidanceReferralTest extends FreshDatabaseTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $migrate = true;
    protected $refresh = false;
    protected $namespace = 'App';
    protected $seed = 'App\Database\Seeds\PermissionsAndRolesSeeder';

    private string $suffix;
    private array $superadminUser;
    private array $guidanceCounselor;
    private array $studentPerson;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = Database::connect();
        $this->suffix = bin2hex(random_bytes(4));
        CurrentBranch::set(1);

        $this->superadminUser = $this->createActor('sa_ref', 'superadmin');
        $this->guidanceCounselor = $this->createActor('gc_ref', 'counsellor');
        $this->studentPerson = $this->createStudent('stu_ref');
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        Services::resetSingle('security');
        service('superglobals')->setCookieArray([]);
        CurrentBranch::reset();
        parent::tearDown();
    }

    public function testSuperadminCompletingClinicEncounterWithGuidanceDispositionCreatesIncomingGuidanceReferral(): void
    {
        $encounter = (new EncounterService(db: $this->db))->startEncounter(
            (int) $this->studentPerson['id'],
            (int) $this->superadminUser['id'],
            null,
            null,
            'Recurring stress headaches'
        );
        $encounterId = (int) ($encounter['encounter']['id'] ?? 0);
        self::assertGreaterThan(0, $encounterId);

        // Stepper view renders Guidance referral handoff controls for Super Admin
        $stepper = $this->withSession($this->sessionFor($this->superadminUser))
            ->get("clinic/encounters/{$encounterId}");
        $stepper->assertStatus(200);
        self::assertStringContainsString('data-guidance-referral-panel', (string) $stepper->getBody());
        $stepper->assertSee('Guidance Referral Handoff');

        // Missing referral summary fails validation with 422 BEFORE sealing encounter
        $invalid = $this->postAs($this->superadminUser, "clinic/encounters/{$encounterId}/complete", [
            'chief_complaint'      => 'Recurring stress headaches',
            'disposition'          => 'referred_to_guidance',
            'disposition_notes'    => 'Patient reports sleep trouble.',
            'referral_reason_code' => 'anxiety_stress',
            'referral_priority'    => 'urgent',
            'referral_summary'     => '   ',
        ]);
        $this->assertSame(422, $invalid->response()->getStatusCode());
        $stillOpen = $this->db->table('patient_charts')->where('id', $encounterId)->get()->getRowArray();
        self::assertSame('in_progress', $stillOpen['status']);
        self::assertSame(0, $this->db->table('referrals')->where('source_encounter_id', $encounterId)->countAllResults());

        // Valid completion seals encounter AND submits linked Guidance referral
        $summaryText = 'Student experiencing severe exam stress; requesting counseling intake (' . $this->suffix . ').';
        $completed = $this->postAs($this->superadminUser, "clinic/encounters/{$encounterId}/complete", [
            'chief_complaint'      => 'Recurring stress headaches',
            'disposition'          => 'referred_to_guidance',
            'disposition_notes'    => 'Advised hydration and counseling follow-up.',
            'referral_reason_code' => 'anxiety_stress',
            'referral_priority'    => 'urgent',
            'referral_summary'     => $summaryText,
        ]);
        $completed->assertStatus(200);
        $json = json_decode((string) $completed->getJSON(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue((bool) ($json['success'] ?? false));
        self::assertStringContainsString('REF-', (string) ($json['message'] ?? ''));

        $encRow = $this->db->table('patient_charts')->where('id', $encounterId)->get()->getRowArray();
        self::assertSame('referred', $encRow['status']);
        self::assertSame('referred_to_guidance', $encRow['disposition']);

        $refRow = $this->db->table('referrals')
            ->where('branch_id', 1)
            ->where('source_encounter_id', $encounterId)
            ->where('target_module', 'guidance')
            ->get()
            ->getRowArray();
        self::assertNotNull($refRow);
        self::assertSame('clinic', $refRow['source_module']);
        self::assertSame('guidance', $refRow['target_module']);
        self::assertSame((int) $this->studentPerson['id'], (int) $refRow['patient_person_id']);
        self::assertSame('submitted', $refRow['status']);
        self::assertSame('urgent', $refRow['priority']);
        self::assertSame('anxiety_stress', $refRow['reason_code']);
        self::assertSame($summaryText, $refRow['reason_description']);

        $referralCode = (string) $refRow['referral_code'];

        // Appears in Guidance -> Clinic-Guidance Referrals (?tab=incoming) for both Counselor & Superadmin
        foreach ([$this->guidanceCounselor, $this->superadminUser] as $viewer) {
            $guidanceIncoming = $this->withSession($this->sessionFor($viewer))
                ->get('guidance/referrals?tab=incoming');
            $guidanceIncoming->assertStatus(200);
            $guidanceIncoming->assertSee($referralCode);
            $guidanceIncoming->assertSee($this->studentPerson['last_name']);
        }

        // Also appears in Guidance -> Intake Queue incoming Clinic referrals
        $intakePage = $this->withSession($this->sessionFor($this->guidanceCounselor))
            ->get('guidance/intake');
        $intakePage->assertStatus(200);
        $intakePage->assertSee($referralCode);
    }

    public function testCompletingEncounterSkipsDuplicateIfReferralAlreadyLinkedAndIgnoresDischarged(): void
    {
        $encSvc = new EncounterService(db: $this->db);

        // Case 1: Encounter with pre-existing referral -> completes without duplicating
        $enc1 = $encSvc->startEncounter((int) $this->studentPerson['id'], (int) $this->superadminUser['id'], null, null, 'Exam anxiety');
        $enc1Id = (int) $enc1['encounter']['id'];
        $refSvc = new \App\Services\Referrals\ReferralService(db: $this->db);
        $freshSa = (new \App\Services\AuthenticatedUser())->forIdentity((int) $this->superadminUser['id'], 1);
        $refSvc->createReferral([
            'workstation'         => 'clinic',
            'issuer_user_id'      => (int) $this->superadminUser['id'],
            'patient_person_id'   => (int) $this->studentPerson['id'],
            'source_encounter_id' => $enc1Id,
            'priority'            => 'routine',
            'reason_code'         => 'anxiety_stress',
            'reason_description'  => 'Pre-created referral from top button.',
        ], $freshSa);

        $complete1 = $this->postAs($this->superadminUser, "clinic/encounters/{$enc1Id}/complete", [
            'chief_complaint'   => 'Exam anxiety',
            'disposition'       => 'referred_to_guidance',
            'disposition_notes' => 'Follow up with counselor.',
        ]);
        $complete1->assertStatus(200);
        self::assertSame(1, $this->db->table('referrals')->where('source_encounter_id', $enc1Id)->countAllResults());

        // Case 2: Discharged encounter -> creates zero referrals
        $enc2 = $encSvc->startEncounter((int) $this->studentPerson['id'], (int) $this->superadminUser['id'], null, null, 'Minor scrape');
        $enc2Id = (int) $enc2['encounter']['id'];
        $complete2 = $this->postAs($this->superadminUser, "clinic/encounters/{$enc2Id}/complete", [
            'chief_complaint'   => 'Minor scrape',
            'disposition'       => 'discharged',
            'disposition_notes' => 'Cleaned and dressed.',
        ]);
        $complete2->assertStatus(200);
        self::assertSame(0, $this->db->table('referrals')->where('source_encounter_id', $enc2Id)->countAllResults());
    }

    private function createStudent(string $prefix): array
    {
        $tag = $prefix . '_' . $this->suffix;
        $now = gmdate('Y-m-d H:i:s');
        $this->db->table('university_users')->insert([
            'branch_id'  => 1,
            'kind'       => 'student',
            'mis_id'     => 'MIS-' . strtoupper($tag),
            'first_name' => 'Stu',
            'last_name'  => 'Last_' . $tag,
            'email'      => $tag . '@test.local',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $id = (int) $this->db->insertID();
        return ['id' => $id, 'last_name' => 'Last_' . $tag];
    }

    private function createActor(string $prefix, string $role): array
    {
        $tag = $prefix . '_' . $this->suffix;
        $now = gmdate('Y-m-d H:i:s');
        $this->db->table('university_users')->insert([
            'branch_id'  => 1,
            'kind'       => 'employee',
            'mis_id'     => 'MIS-' . strtoupper($tag),
            'first_name' => ucfirst($prefix),
            'last_name'  => 'Staff_' . $this->suffix,
            'email'      => $tag . '@test.local',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $personId = (int) $this->db->insertID();

        $this->db->table('user_accounts')->insert([
            'branch_id'     => 1,
            'person_id'     => $personId,
            'username'      => $tag,
            'email'         => $tag . '@test.local',
            'password_hash' => password_hash('SecretPass123!', PASSWORD_BCRYPT),
            'role'          => $role,
            'status'        => 'active',
            'auth_version'  => 1,
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);
        $userId = (int) $this->db->insertID();

        return [
            'id'           => $userId,
            'branch_id'    => 1,
            'person_id'    => $personId,
            'username'     => $tag,
            'role'         => $role,
            'auth_version' => 1,
        ];
    }

    private function sessionFor(array $user): array
    {
        $perms = array_column(
            $this->db->table('role_permissions rp')
                ->select('p.code')
                ->join('permissions p', 'p.id = rp.permission_id')
                ->where('rp.role', $user['role'])
                ->get()
                ->getResultArray(),
            'code'
        );

        return [
            'user' => [
                'id'          => $user['id'],
                'branch_id'   => 1,
                'person_id'   => $user['person_id'],
                'username'    => $user['username'],
                'role'        => $user['role'],
                'permissions' => $perms,
                'logged_in'   => true,
            ],
            'branch_id' => 1,
            '_auth'     => [
                'started_at'   => time(),
                'last_seen_at' => time(),
                'version'      => (int) $user['auth_version'],
                'session_id'   => session_id(),
            ],
        ];
    }

    private function postAs(array $user, string $uri, array $params = [])
    {
        $security = Services::security();
        $hash = $security->generateHash();
        $cookie = config('Cookie')->prefix . config('Security')->cookieName;
        service('superglobals')->setCookie($cookie, $hash);
        Services::resetSingle('security');
        $params[config('Security')->tokenName] = $hash;

        return $this->withSession($this->sessionFor($user))
            ->withHeaders([
                'Accept'           => 'application/json',
                'X-Requested-With' => 'XMLHttpRequest',
                'X-CSRF-TOKEN'     => $hash,
            ])
            ->post($uri, $params);
    }
}
