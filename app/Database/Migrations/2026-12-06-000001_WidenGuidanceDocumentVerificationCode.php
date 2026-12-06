<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Widens `guidance_document_issuances.verification_code` from VARCHAR(32) to VARCHAR(64).
 *
 * The public verification code was generated as `SYN-DOC-` + 4 random bytes (8 hex characters),
 * i.e. 32 bits of entropy, on an unauthenticated endpoint with no rate limiting. Raising it to
 * 16 random bytes (32 hex characters) needs 40 characters including the prefix, which does not fit
 * the original VARCHAR(32) column.
 *
 * `down()` is intentionally a no-op: narrowing the column back to 32 would truncate codes that were
 * already issued at the higher entropy, destroying the ability to verify live documents. The column
 * staying wide is harmless, and re-running `up()` is idempotent.
 */
final class WidenGuidanceDocumentVerificationCode extends Migration
{
    private const TABLE = 'guidance_document_issuances';

    public function up(): void
    {
        if (! $this->db->tableExists(self::TABLE)) {
            return;
        }
        if (! $this->db->fieldExists('verification_code', self::TABLE)) {
            return;
        }

        $this->forge->modifyColumn(self::TABLE, [
            'verification_code' => [
                'type'       => 'VARCHAR',
                'constraint' => 64,
                'null'       => false,
            ],
        ]);
    }

    public function down(): void
    {
        // Forward-only by design: see the class docblock. Narrowing would truncate issued codes.
    }
}
