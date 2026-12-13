<?php

declare(strict_types=1);

namespace App\Models;

final class GuidanceFormDefinitionRevisionModel extends BranchModel
{
    protected $table = 'guidance_form_definitions';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;

    protected $allowedFields = [
        'branch_id',
        'internal_key',
        'form_code',
        'canonical_title',
        'owner',
        'is_active',
        'definition_kind',
        'revision_number',
        'schema_version',
        'renderer_version',
        'schema_json',
        'schema_hash',
        'effectivity_date',
        'approval_state',
    ];

    protected $useTimestamps = true;
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';

    protected $afterFind = ['hydrateDefinitionId'];

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function hydrateDefinitionId(array $data): array
    {
        if (! isset($data['data']) || ! is_array($data['data'])) {
            return $data;
        }
        $hydrate = static function (array $row): array {
            if (! array_key_exists('form_definition_id', $row) && array_key_exists('id', $row)) {
                $row['form_definition_id'] = $row['id'];
            }

            return $row;
        };
        if ($data['singleton'] ?? false) {
            $data['data'] = $hydrate($data['data']);
        } else {
            foreach ($data['data'] as $idx => $row) {
                if (is_array($row)) {
                    $data['data'][$idx] = $hydrate($row);
                }
            }
        }

        return $data;
    }
}
