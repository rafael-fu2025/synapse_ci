<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\GuidanceAppointmentModel;
use App\Services\CurrentBranch;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;

final class GuidanceAppointmentUnifiedTableTest extends CIUnitTestCase
{
    protected $db = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->db = Database::connect([
            'DSN'         => '',
            'hostname'    => '',
            'username'    => '',
            'password'    => '',
            'database'    => ':memory:',
            'DBDriver'    => 'SQLite3',
            'DBPrefix'    => '',
            'pConnect'    => false,
            'DBDebug'     => true,
            'charset'     => 'utf8',
            'DBCollat'    => 'utf8_general_ci',
            'swapPre'     => '',
            'encrypt'     => false,
            'compress'    => false,
            'strictOn'    => false,
            'failover'    => [],
            'port'        => 0,
            'foreignKeys' => true,
            'busyTimeout' => 1000,
            'dateFormat'  => ['date' => 'Y-m-d', 'datetime' => 'Y-m-d H:i:s', 'time' => 'H:i:s'],
        ], false);
        $this->db->initialize();
        CurrentBranch::set(1);

        // Consolidated schema: NO guidance_appointments table exists.
        $this->db->query("CREATE TABLE appointments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            branch_id INTEGER NOT NULL DEFAULT 1,
            unit TEXT NOT NULL,
            person_id INTEGER NOT NULL,
            provider_user_id INTEGER NULL,
            starts_at TEXT NOT NULL,
            ends_at TEXT NOT NULL,
            local_date TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'scheduled',
            type TEXT NOT NULL DEFAULT 'routine',
            reason TEXT NULL,
            episode_id INTEGER NULL,
            appointment_number TEXT NULL,
            purpose TEXT NULL,
            purpose_other TEXT NULL,
            form_instance_id INTEGER NULL,
            queue_ticket_id INTEGER NULL,
            notes_cipher TEXT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            deleted_at TEXT NULL
        )");
    }

    protected function tearDown(): void
    {
        try {
            $this->db?->close();
            $this->db = null;
            CurrentBranch::reset();
        } finally {
            parent::tearDown();
        }
    }

    public function testGuidanceAppointmentModelCrudAndAliasesUseUnifiedAppointmentsTable(): void
    {
        $model = new GuidanceAppointmentModel($this->db);

        // Seed a Clinic appointment to ensure unit='guidance' scoping excludes it.
        $this->db->table('appointments')->insert([
            'branch_id'        => 1,
            'unit'             => 'clinic',
            'person_id'        => 17,
            'provider_user_id' => 4,
            'starts_at'        => '2026-12-28 08:00:00',
            'ends_at'          => '2026-12-28 08:30:00',
            'local_date'       => '2026-12-28',
            'status'           => 'confirmed',
            'type'             => 'routine',
            'created_at'       => '2026-12-26 00:00:00',
            'updated_at'       => '2026-12-26 00:00:00',
        ]);

        $id = (int) $model->insert([
            'branch_id'          => 1,
            'person_id'          => 17,
            'counselor_user_id'  => 8,
            'appointment_number' => 'APT-20261228-0001',
            'scheduled_date'     => '2026-12-28',
            'scheduled_time'     => '09:30:00',
            'purpose'            => 'personal_social',
            'status'             => 'scheduled',
        ]);
        $this->assertGreaterThan(0, $id);

        $row = $model->scoped(1)->find($id);
        $this->assertNotNull($row);
        $this->assertSame('guidance', $row['unit']);
        $this->assertSame(8, (int) $row['counselor_user_id']);
        $this->assertSame('2026-12-28', $row['scheduled_date']);
        $this->assertSame('09:30:00', $row['scheduled_time']);
        $this->assertSame('counseling', $row['purpose']);
        $this->assertSame('APT-20261228-0001', $row['appointment_number']);

        // Clinic row must NOT be visible through GuidanceAppointmentModel::scoped().
        $all = $model->scoped(1)->findAll();
        $this->assertCount(1, $all);

        $this->assertTrue($model->update($id, ['status' => 'confirmed']));
        $updated = $model->scoped(1)->find($id);
        $this->assertSame('confirmed', $updated['status']);
    }
}
