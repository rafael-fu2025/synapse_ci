<?php

declare(strict_types=1);

namespace App\Services\Guidance;

use App\Services\Crypto\EncryptionService;
use App\Services\Logging\SafeExceptionLogger;
use Throwable;

/**
 * Transparent AES-256-GCM envelope codec for TEXT columns storing confidential safety narratives
 * (guidance_safety_assessments.immediate_actions_taken, guidance_safety_escalations.summary_notes).
 *
 * Legacy plaintext rows without the envelope prefix remain readable for backward compatibility.
 */
final class SafetyNarrativeCodec
{
    public const PREFIX = 'enc:v1:';

    public static function encrypt(
        EncryptionService $crypto,
        string $plaintext,
        int $tenantId,
        string $table,
        string $column,
        int $contextId
    ): string {
        $aad = EncryptionService::contextAad($tenantId, $table, $column, $contextId);
        $enc = $crypto->encrypt($plaintext, null, $aad);

        return self::PREFIX . base64_encode(json_encode([
            'c' => base64_encode($enc['cipher']),
            'n' => base64_encode($enc['nonce']),
            't' => base64_encode($enc['tag']),
            'v' => (int) $enc['key_version'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @return array{text: string, decryption_failed: bool}
     */
    public static function decrypt(
        EncryptionService $crypto,
        ?string $stored,
        int $tenantId,
        string $table,
        string $column,
        int $contextId
    ): array {
        if ($stored === null || $stored === '') {
            return ['text' => '', 'decryption_failed' => false];
        }
        if (!str_starts_with($stored, self::PREFIX)) {
            return ['text' => $stored, 'decryption_failed' => false];
        }

        try {
            $raw = base64_decode(substr($stored, strlen(self::PREFIX)), true);
            $decoded = is_string($raw) ? json_decode($raw, true, 512, JSON_THROW_ON_ERROR) : null;
            if (!is_array($decoded) || !isset($decoded['c'], $decoded['n'], $decoded['t'], $decoded['v'])) {
                return ['text' => '', 'decryption_failed' => true];
            }
            $aad = EncryptionService::contextAad($tenantId, $table, $column, $contextId);
            $plaintext = $crypto->decryptWithLegacyFallback(
                base64_decode((string) $decoded['c'], true) ?: '',
                base64_decode((string) $decoded['n'], true) ?: '',
                base64_decode((string) $decoded['t'], true) ?: '',
                (int) $decoded['v'],
                $aad
            );
            return ['text' => $plaintext, 'decryption_failed' => false];
        } catch (Throwable $e) {
            SafeExceptionLogger::log($e, 'guidance.safety.decrypt_narrative', [
                'table'      => $table,
                'column'     => $column,
                'context_id' => $contextId,
            ], 'error');
            return ['text' => '', 'decryption_failed' => true];
        }
    }
}
