<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Database\Seeds\DatabaseSeeder;
use App\Database\Seeds\GuidanceFormDefinitionsSeeder;
use App\Models\GuidanceFormDefinitionModel;
use App\Models\GuidanceFormDefinitionRevisionModel;
use App\Services\CurrentBranch;
use App\Services\Guidance\GuidanceFormDefinitionService;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;

final class GuidanceFormDefinitionsSeederTest extends CIUnitTestCase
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

        $this->db->query('CREATE TABLE branches (id INTEGER PRIMARY KEY, is_active INTEGER DEFAULT 1, deleted_at TEXT NULL)');
        $this->db->query("CREATE TABLE guidance_form_definitions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            branch_id INTEGER NOT NULL,
            internal_key TEXT NOT NULL,
            form_code TEXT NOT NULL,
            canonical_title TEXT NOT NULL,
            owner TEXT NULL,
            is_active INTEGER NOT NULL DEFAULT 1,
            revision_number TEXT NULL,
            schema_version TEXT NULL,
            renderer_version TEXT NULL,
            schema_json TEXT NULL,
            schema_hash TEXT NULL,
            effectivity_date TEXT NULL,
            approval_state TEXT NULL,
            created_at TEXT NULL,
            updated_at TEXT NULL
        )");
        $this->db->table('branches')->insert(['id' => 1, 'is_active' => 1]);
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

    public function testSeedersExistAndSeedManifestDefinitionsIdempotently(): void
    {
        $this->assertTrue(class_exists(GuidanceFormDefinitionsSeeder::class));
        $this->assertTrue(class_exists(DatabaseSeeder::class));

        $defModel = new GuidanceFormDefinitionModel($this->db);
        $revModel = new GuidanceFormDefinitionRevisionModel($this->db);
        $service = new GuidanceFormDefinitionService($defModel, $revModel);

        $first = $service->syncManifestToDatabase(1);
        $this->assertSame(8, $first['definitions']);
        $this->assertSame(8, $this->db->table('guidance_form_definitions')->where('branch_id', 1)->countAllResults());

        $second = $service->syncManifestToDatabase(1);
        $this->assertSame(0, $second['definitions']);
        $this->assertSame(8, $this->db->table('guidance_form_definitions')->where('branch_id', 1)->countAllResults());
    }
}
