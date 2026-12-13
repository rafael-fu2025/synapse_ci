<?php

declare(strict_types=1);

namespace App\Models;

final class GuidanceFormRevisionModel extends BranchModel
{
    protected $table = 'guidance_form_revisions';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;

    protected $allowedFields = [
        'branch_id',
        'form_instance_id',
        'revision_number',
        'revision_type',
        'supersedes_revision_id',
        'snapshot_hash',
        'snapshot_cipher',
        'snapshot_nonce',
        'snapshot_tag',
        'snapshot_key_version',
        'schema_version',
        'definition_revision_id',
        'created_by_user_id',
        'signer_user_id',
        'signer_person_id',
        'signer_role',
        'signer_auth_version',
        'credential_snapshot',
        'attestation_statement_hash',
        'attested_at',
        'attestation_method',
        'attestation_ip',
        'attestation_user_agent',
        'attestations_json',
    ];

    protected $useTimestamps = true;
    protected $createdField = 'created_at';
    protected $updatedField = '';
}

