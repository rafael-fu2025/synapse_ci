<?php

declare(strict_types=1);

namespace App\Database\Seeds;

use CodeIgniter\Database\Seeder;

/**
 * Fresh-install bootstrap seeder. Runs role/permission seeding and controlled
 * OGC Guidance form manifest seeding idempotently.
 */
final class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(PermissionsAndRolesSeeder::class);
        $this->call(GuidanceFormDefinitionsSeeder::class);
    }
}
