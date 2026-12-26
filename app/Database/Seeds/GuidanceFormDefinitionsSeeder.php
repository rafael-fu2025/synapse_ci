<?php

declare(strict_types=1);

namespace App\Database\Seeds;

use App\Services\Guidance\GuidanceFormDefinitionService;
use CodeIgniter\Database\Seeder;

/**
 * Idempotently synchronizes controlled OGC Guidance form definitions from
 * docs/guidance/forms/manifest.json for every active branch.
 */
final class GuidanceFormDefinitionsSeeder extends Seeder
{
    public function run(): void
    {
        if (! $this->db->tableExists('branches') || ! $this->db->tableExists('guidance_form_definitions')) {
            return;
        }

        $branches = $this->db->table('branches')
            ->select('id')
            ->where('is_active', 1)
            ->where('deleted_at', null)
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        $service = new GuidanceFormDefinitionService();
        foreach ($branches as $branch) {
            $service->syncManifestToDatabase((int) $branch['id']);
        }
    }
}
