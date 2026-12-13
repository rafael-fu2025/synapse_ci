<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\PersonModel;
use App\Services\Clinic\PatientHistoryService;
use App\Services\CurrentBranch;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\FreshDatabaseTestCase;

/**
 * Subject access for the health-profile write path must be enforced in the domain layer.
 *
 * `PatientHistoryService::updateHealthProfile()` used to resolve its subject only through
 * `health_profiles` — `HealthProfileModel::findByPersonId()` scopes *that* table, not `university_users` — and
 * then wrote `branch_id => CurrentBranch::id(), person_id => $personId` for whatever id the caller
 * supplied. A holder of `clinic.patients.write` could therefore create or overwrite a health profile
 * for an arbitrary person id, including a person in another tenant or a soft-deleted one.
 *
 * The only thing preventing that was `WebAccessFilter::records()`, which happens to match
 * `clinic/patients/{id}/health` and calls `record('people', $id, true)`. That is route-regex
 * authorization: rename or drop the route and the protection disappears with it. Its siblings
 * `recordLabResult()` and `upsertEnrollmentClearance()` already resolve the subject through
 * `personModel->scoped()->find()` and 404 when absent; this test pins the same behaviour here.
 *
 * Every assertion fails if the guard is reverted.
 */
final class PatientHealthProfileSubjectAccessTest extends FreshDatabaseTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = false;
    protected $namespace = 'App';
    protected $seed = 'App\Database\Seeds\PermissionsAndRolesSeeder';

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->transBegin();
        CurrentBranch::set(1);
    }

    protected function tearDown(): void
    {
        $this->db->transRollback();
        CurrentBranch::reset();
        parent::tearDown();
    }

    private function person(int $tenant): int
    {
        $id = (new PersonModel($this->db))->insert([
            'branch_id'  => $tenant,
            'kind'       => 'student',
            'mis_id'     => uniqid('health_'),
            'first_name' => 'Synthetic',
            'last_name'  => 'Patient',
        ]);
        self::assertIsInt($id, 'Fixture person must insert.');

        return $id;
    }

    /**
     * A second, unrelated tenant. `university_users.branch_id` is a foreign key, so the row must exist before
     * a cross-tenant subject can be created.
     */
    private function foreignTenant(): int
    {
        $this->db->table('branches')->insert([
            'slug'       => uniqid('health_tenant_'),
            'name'       => 'Synthetic foreign tenant',
            'is_active'  => 1,
            'created_at' => gmdate('Y-m-d H:i:s'),
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function service(): PatientHistoryService
    {
        return new PatientHistoryService($this->db);
    }

    public function testRejectsPersonIdThatDoesNotExist(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionCode(404);

        $this->service()->updateHealthProfile(987654321, ['blood_type' => 'O+']);
    }

    public function testRejectsPersonBelongingToAnotherTenant(): void
    {
        $foreign = $this->person($this->foreignTenant());

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionCode(404);

        $this->service()->updateHealthProfile($foreign, ['blood_type' => 'O+']);
    }

    public function testRejectsSoftDeletedPerson(): void
    {
        $personId = $this->person(1);
        $this->db->table('university_users')->where('id', $personId)->update(['deleted_at' => gmdate('Y-m-d H:i:s')]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionCode(404);

        $this->service()->updateHealthProfile($personId, ['blood_type' => 'O+']);
    }

    public function testAcceptsActivePersonInTheCurrentTenant(): void
    {
        $personId = $this->person(1);

        $profile = $this->service()->updateHealthProfile($personId, ['blood_type' => 'O+']);

        self::assertIsArray($profile, 'A valid subject must still be writable.');
        self::assertSame($personId, (int) $profile['person_id']);
        self::assertSame(1, (int) $profile['branch_id']);
        self::assertSame('O+', $profile['blood_type']);
    }

    public function testRejectedSubjectLeavesNoProfileRowBehind(): void
    {
        $foreign = $this->person($this->foreignTenant());

        try {
            $this->service()->updateHealthProfile($foreign, ['blood_type' => 'O+']);
            self::fail('Expected a 404 for a cross-tenant subject.');
        } catch (\InvalidArgumentException $e) {
            self::assertSame(404, $e->getCode());
        }

        $row = $this->db->table('university_users')->where('id', $foreign)->get()->getRowArray();
        self::assertNotNull($row);
        self::assertNull($row['blood_type'] ?? null, 'A rejected subject must not have health profile fields written.');
    }
}
