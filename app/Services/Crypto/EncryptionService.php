<?php

declare(strict_types=1);

namespace App\Services\Crypto;

use CodeIgniter\Security\Exceptions\SecurityException;

final class EncryptionService
{
    private ?string $keyHex;
    private int $defaultVersion;

    public function __construct(?string $keyHex = null, int $defaultVersion = 1)
    {
        $this->keyHex = $keyHex;
        $version = env('COUNSELLING_KEY_VERSION', $defaultVersion);
        if ((!is_int($version) && !is_string($version))
            || !preg_match('/^[1-9][0-9]*$/D', (string) $version)
            || filter_var($version, FILTER_VALIDATE_INT) === false) {
            throw new SecurityException('COUNSELLING_KEY_VERSION must be a positive integer.');
        }

        $this->defaultVersion = (int) $version;
        $this->resolveKeyBinary($this->defaultVersion);
    }

    /**
     * Builds a canonical Additional Authenticated Data (AAD) string binding ciphertext to its
     * tenant, table, column, and optional immutable record/subject identifier so cross-tenant
     * or cross-column ciphertext substitution is rejected by AES-GCM tag verification.
     */
    public static function contextAad(int $tenantId, string $table, string $column, ?int $recordId = null): string
    {
        $aad = "synapse:v1|t={$tenantId}|tbl={$table}|col={$column}";
        if ($recordId !== null) {
            $aad .= "|id={$recordId}";
        }

        return $aad;
    }

    /**
     * Encrypts plaintext using AES-256-GCM with CSPRNG nonce, authentication tag, and optional AAD.
     *
     * @return array{
     *     cipher: string,
     *     nonce: string,
     *     tag: string,
     *     key_version: int
     * }
     */
    public function encrypt(string $plaintext, ?int $version = null, string $aad = ''): array
    {
        $keyVersion = $version ?? $this->defaultVersion;
        $rawKey = $this->resolveKeyBinary($keyVersion);

        // 12-byte CSPRNG IV/nonce for GCM mode
        $nonce = random_bytes(12);
        $tag = '';

        $cipher = openssl_encrypt(
            $plaintext,
            'aes-256-gcm',
            $rawKey,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            $aad,
            16
        );

        if ($cipher === false) {
            throw new SecurityException('Encryption failed.');
        }

        return [
            'cipher'      => $cipher,
            'nonce'       => $nonce,
            'tag'         => $tag,
            'key_version' => $keyVersion,
        ];
    }

    /**
     * Decrypts AES-256-GCM ciphertext, verifying authentication tag and AAD.
     *
     * @throws SecurityException If authentication tag fails (tampered, forged, or mismatched AAD).
     */
    public function decrypt(string $cipher, string $nonce, string $tag, int $keyVersion, string $aad = ''): string
    {
        $rawKey = $this->resolveKeyBinary($keyVersion);
        if (strlen($nonce) !== 12 || strlen($tag) !== 16) {
            throw new SecurityException('Decryption failed: invalid nonce or authentication tag length.');
        }

        $plaintext = openssl_decrypt(
            $cipher,
            'aes-256-gcm',
            $rawKey,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            $aad
        );

        if ($plaintext === false) {
            throw new SecurityException('Decryption failed: authenticity tag verification rejected.');
        }

        return $plaintext;
    }

    /**
     * Decrypts with contextual AAD first, falling back to empty AAD only for pre-AAD legacy rows.
     * Ciphertext encrypted under a *different* non-empty AAD is still rejected.
     *
     * @throws SecurityException If neither the expected AAD nor legacy empty AAD authenticates.
     */
    public function decryptWithLegacyFallback(string $cipher, string $nonce, string $tag, int $keyVersion, string $aad): string
    {
        try {
            return $this->decrypt($cipher, $nonce, $tag, $keyVersion, $aad);
        } catch (SecurityException $primaryError) {
            if ($aad === '') {
                throw $primaryError;
            }

            return $this->decrypt($cipher, $nonce, $tag, $keyVersion, '');
        }
    }

    /**
     * Encrypts plaintext into a self-contained ASCII envelope (`v1:<ver>:<b64_nonce>:<b64_tag>:<b64_cipher>`)
     * suitable for single-column TEXT storage with full AES-256-GCM AAD authentication.
     */
    public function encryptEnvelope(string $plaintext, string $aad = '', ?int $version = null): string
    {
        $packed = $this->encrypt($plaintext, $version, $aad);

        return implode(':', [
            'v1',
            (string) $packed['key_version'],
            base64_encode($packed['nonce']),
            base64_encode($packed['tag']),
            base64_encode($packed['cipher']),
        ]);
    }

    /**
     * Decrypts a `v1:` AES-256-GCM envelope produced by `encryptEnvelope()`, enforcing exact AAD match.
     *
     * @throws SecurityException If the envelope is malformed or tag/AAD verification fails.
     */
    public function decryptEnvelope(string $envelope, string $aad = ''): string
    {
        $parts = explode(':', $envelope, 5);
        if (count($parts) !== 5 || $parts[0] !== 'v1' || ! ctype_digit($parts[1])) {
            throw new SecurityException('Decryption failed: malformed ciphertext envelope.');
        }

        $nonce = base64_decode($parts[2], true);
        $tag = base64_decode($parts[3], true);
        $cipher = base64_decode($parts[4], true);
        if (! is_string($nonce) || ! is_string($tag) || ! is_string($cipher)) {
            throw new SecurityException('Decryption failed: invalid base64 envelope payload.');
        }

        return $this->decrypt($cipher, $nonce, $tag, (int) $parts[1], $aad);
    }

    /**
     * True when the value matches the `v1:<ver>:<b64_nonce>:<b64_tag>:<b64_cipher>` envelope format.
     */
    public static function isEnvelope(?string $value): bool
    {
        if ($value === null || ! str_starts_with($value, 'v1:')) {
            return false;
        }
        $parts = explode(':', $value, 5);

        return count($parts) === 5 && $parts[0] === 'v1' && ctype_digit($parts[1]);
    }

    /**
     * Encrypts a nullable free-text column with contextual AAD. Preserves null/empty values and
     * skips values that are already wrapped in `v1:` or legacy `enc:v1:` envelopes.
     */
    public function encryptNullableField(
        ?string $plaintext,
        int $tenantId,
        string $table,
        string $column,
        ?int $subjectId = null
    ): ?string {
        if ($plaintext === null || $plaintext === '') {
            return $plaintext;
        }
        if (self::isEnvelope($plaintext) || str_starts_with($plaintext, 'enc:v1:')) {
            return $plaintext;
        }

        return $this->encryptEnvelope(
            $plaintext,
            self::contextAad($tenantId, $table, $column, $subjectId)
        );
    }

    /**
     * Decrypts a nullable free-text column wrapped in a `v1:` envelope with strict contextual AAD.
     * Legacy unprefixed plaintext and `enc:v1:` (SafetyNarrativeCodec) values pass through unchanged.
     */
    public function decryptNullableField(
        ?string $value,
        int $tenantId,
        string $table,
        string $column,
        ?int $subjectId = null
    ): ?string {
        if ($value === null || $value === '' || ! self::isEnvelope($value)) {
            return $value;
        }

        return $this->decryptEnvelope(
            $value,
            self::contextAad($tenantId, $table, $column, $subjectId)
        );
    }

    /**
     * Encrypts the listed columns on a row array using contextual AAD bound to `$subjectCol`.
     *
     * @param array<string, mixed> $row
     * @param list<string>         $columns
     * @return array<string, mixed>
     */
    public static function encryptRowFields(
        array $row,
        string $table,
        array $columns,
        string $subjectCol = 'person_id',
        ?int $tenantId = null
    ): array {
        $needsCrypto = false;
        foreach ($columns as $col) {
            if (isset($row[$col]) && is_string($row[$col]) && $row[$col] !== ''
                && ! self::isEnvelope($row[$col]) && ! str_starts_with($row[$col], 'enc:v1:')) {
                $needsCrypto = true;
                break;
            }
        }
        if (! $needsCrypto) {
            return $row;
        }

        $tenant = $tenantId ?? (int) ($row['branch_id'] ?? \App\Services\CurrentBranch::id());
        $subjectId = isset($row[$subjectCol]) && (int) $row[$subjectCol] > 0 ? (int) $row[$subjectCol] : null;
        $crypto = new self();
        foreach ($columns as $col) {
            if (isset($row[$col]) && is_string($row[$col])) {
                $row[$col] = $crypto->encryptNullableField($row[$col], $tenant, $table, $col, $subjectId);
            }
        }

        return $row;
    }

    /**
     * Decrypts the listed `v1:`-enveloped columns on a row array using contextual AAD bound to
     * `$subjectCol`. Only initializes the encryption key if at least one column holds a `v1:` envelope.
     *
     * @param array<string, mixed> $row
     * @param list<string>         $columns
     * @return array<string, mixed>
     */
    public static function decryptRowFields(
        array $row,
        string $table,
        array $columns,
        string $subjectCol = 'person_id',
        ?int $tenantId = null
    ): array {
        $needsCrypto = false;
        foreach ($columns as $col) {
            if (isset($row[$col]) && is_string($row[$col]) && self::isEnvelope($row[$col])) {
                $needsCrypto = true;
                break;
            }
        }
        if (! $needsCrypto) {
            return $row;
        }

        $tenant = $tenantId ?? (int) ($row['branch_id'] ?? \App\Services\CurrentBranch::id());
        $subjectId = isset($row[$subjectCol]) && (int) $row[$subjectCol] > 0 ? (int) $row[$subjectCol] : null;
        $crypto = new self();
        foreach ($columns as $col) {
            if (isset($row[$col]) && is_string($row[$col]) && self::isEnvelope($row[$col])) {
                $row[$col] = $crypto->decryptNullableField($row[$col], $tenant, $table, $col, $subjectId);
            }
        }

        return $row;
    }

    private function resolveKeyBinary(int $version): string
    {
        if ($version < 1) {
            throw new SecurityException('Counseling key version must be a positive integer.');
        }

        $envKeyName = ($version > 1) ? "COUNSELLING_KEY_V{$version}" : 'COUNSELLING_KEY';
        // An explicitly supplied key is for version 1 only, never a fallback for other versions.
        $hex = $version === 1 && $this->keyHex !== null ? $this->keyHex : env($envKeyName);
        if (!is_string($hex) || !preg_match('/^[a-fA-F0-9]{64}$/D', $hex)) {
            throw new SecurityException("{$envKeyName} must contain exactly 64 hexadecimal characters.");
        }

        return hex2bin($hex);
    }
}
