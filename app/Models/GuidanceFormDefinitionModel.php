<?php

declare(strict_types=1);

namespace App\Models;

final class GuidanceFormDefinitionModel extends BranchModel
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
        'notice_version',
        'notice_content',
        'notice_content_hash',
        'effectivity_date',
        'revision_number',
        'schema_version',
        'renderer_version',
        'schema_json',
        'schema_hash',
        'approval_state',
    ];

    protected $useTimestamps = true;
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';
}

