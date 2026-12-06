<?php

declare(strict_types=1);

namespace App\Services\Logging;

use Throwable;

/**
 * Structured, PII-free exception logging (CWE-532 / CWE-209).
 *
 * Logs the exception **class**, origin and a correlation context — never the message, never the
 * stack trace, and never argument values. Traces carry decrypted payloads and SQL text, and
 * messages frequently embed identifiers, so both are omitted deliberately.
 *
 * Metadata is scrubbed: keys that look credential-bearing are dropped entirely, and remaining
 * string values are truncated so a stray payload cannot become a log entry.
 */
final class SafeExceptionLogger
{
    /** Substrings that mark a metadata key as sensitive; such keys are dropped, not masked. */
    private const SENSITIVE_KEY_PATTERNS = [
        'password', 'passwd', 'secret', 'token', 'key', 'authorization', 'cookie',
        'session', 'credential', 'signature', 'salt', 'hash',
        'email', 'phone', 'address', 'name',
        'narrative', 'diagnosis', 'comment', 'notes', 'payload', 'body', 'cipher',
    ];

    private const MAX_VALUE_LENGTH = 120;

    /**
     * Build the log line. Pure, so tests can assert on it without touching the log filesystem.
     *
     * @param array<string, mixed> $meta
     */
    public static function compose(Throwable $exception, string $context, array $meta = []): string
    {
        $line = sprintf(
            '%s failed: %s at %s:%d',
            $context,
            $exception::class,
            $exception->getFile(),
            $exception->getLine()
        );

        $scrubbed = self::scrub($meta);
        if ($scrubbed !== []) {
            $line .= ' meta=' . json_encode($scrubbed, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        return $line;
    }

    /**
     * @param array<string, mixed> $meta
     */
    public static function log(Throwable $exception, string $context, array $meta = [], string $level = 'error'): void
    {
        log_message($level, self::compose($exception, $context, $meta));
    }

    /**
     * @param array<string, mixed> $meta
     * @return array<string, scalar|null>
     */
    public static function scrub(array $meta): array
    {
        $safe = [];

        foreach ($meta as $key => $value) {
            if (! is_string($key) && ! is_int($key)) {
                continue;
            }

            $keyName = strtolower((string) $key);
            if (self::isSensitiveKey($keyName)) {
                continue;
            }

            if (is_bool($value) || is_int($value) || is_float($value) || $value === null) {
                $safe[(string) $key] = $value;
                continue;
            }

            if (is_string($value)) {
                $safe[(string) $key] = mb_strlen($value) > self::MAX_VALUE_LENGTH
                    ? mb_substr($value, 0, self::MAX_VALUE_LENGTH) . '…'
                    : $value;
                continue;
            }

            // Arrays/objects are summarised by shape only, never by content.
            $safe[(string) $key] = '[' . get_debug_type($value) . ']';
        }

        return $safe;
    }

    private static function isSensitiveKey(string $key): bool
    {
        foreach (self::SENSITIVE_KEY_PATTERNS as $pattern) {
            if (str_contains($key, $pattern)) {
                return true;
            }
        }

        return false;
    }
}
