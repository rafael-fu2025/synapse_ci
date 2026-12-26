<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Clinic\PatientHistoryService;
use App\Services\CurrentBranch;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use InvalidArgumentException;

final class PatientHealthProfileValidationTest extends CIUnitTestCase
{
    private BaseConnection $conn;

    protected function setUp(): void
    {
        parent::setUp();
        $this->conn = Database::connect([
            'DBDriver' => 'SQLite3',
            'database' => ':memory:',
            'DBDebug'  => true,
        ], false);
        $this->conn->query('CREATE TABLE university_users (
            id INTEGER PRIMARY KEY,
            branch_id INTEGER NOT NULL DEFAULT 1,
            kind TEXT NULL,
            blood_type TEXT NULL,
            allergies TEXT NULL,
            chronic_conditions TEXT NULL,
            medical_history_notes TEXT NULL,
            surgical_history TEXT NULL,
            immunization_notes TEXT NULL,
            family_history TEXT NULL,
            deleted_at TEXT NULL,
            updated_at TEXT NULL
        )');
        $this->conn->table('university_users')->insert([
            'id' => 17, 'branch_id' => 1, 'kind' => 'student',
        ]);
        CurrentBranch::set(1);
    }

    protected function tearDown(): void
    {
        CurrentBranch::reset();
        $this->conn->close();
        parent::tearDown();
    }

    public function testInvalidBloodTypeThrows422(): void
    {
        $service = new PatientHistoryService(db: $this->conn);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(422);

        $service->updateHealthProfile(17, ['blood_type' => 'INVALID_TYPE_XYZ']);
    }

    public function testOverlongHealthTextThrows422(): void
    {
        $service = new PatientHistoryService(db: $this->conn);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(422);

        $service->updateHealthProfile(17, [
            'blood_type' => 'O+',
            'allergies'  => str_repeat('A', 2001),
        ]);
    }

    public function testValidBloodTypeAndNotesPersistAndNormalize(): void
    {
        $service = new PatientHistoryService(db: $this->conn);
        $row = $service->updateHealthProfile(17, [
            'blood_type' => 'ab-',
            'allergies'  => 'Penicillin',
        ]);

        self::assertSame('AB-', $row['blood_type']);
        self::assertSame('Penicillin', $row['allergies']);
    }
}
