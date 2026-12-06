<?php

declare(strict_types=1);

namespace App\Services\Http;

use CodeIgniter\HTTP\ResponseInterface;

/**
 * RFC 9457 (Problem Details for HTTP APIs) responder.
 *
 * Emits one canonical error envelope — `type`, `title`, `status`, `detail`, `instance` — while also
 * carrying the legacy keys the existing web and mobile clients already parse (`error.code`,
 * `error.message`, `success`, `message`). That dual emission is what makes a single schema adoptable
 * without a coordinated client release; the legacy keys can be dropped once no client reads them.
 *
 * `detail` must always be a sanitised, client-safe string. Never pass a raw exception message,
 * driver text, or anything derived from decrypted clinical payloads (CWE-209).
 */
final class ProblemDetailsResponder
{
    /**
     * RFC 9457 §3.1.1 problem type URI prefix. Uses a URN (consistent with `instance`) rather than
     * an `https://` URL so error envelopes never imply a live external docs endpoint or trip
     * strict URL-leakage redaction guards on AI/security endpoints.
     */
    public const TYPE_BASE = 'urn:synapse:problem:';

    /**
     * Build the problem-details payload.
     *
     * @param array<string, mixed> $extensions Additional safe fields (e.g. `errors` for validation).
     * @return array<string, mixed>
     */
    public static function payload(
        int $status,
        string $code,
        string $title,
        string $detail,
        ?string $instance = null,
        array $extensions = []
    ): array {
        $instance ??= 'urn:synapse:request:' . bin2hex(random_bytes(8));

        return array_merge([
            // RFC 9457 canonical fields
            'type'     => self::TYPE_BASE . $code,
            'title'    => $title,
            'status'   => $status,
            'detail'   => $detail,
            'instance' => $instance,

            // Legacy compatibility keys, removed once no client reads them.
            'error'   => ['code' => $code, 'message' => $detail],
            'success' => false,
            'message' => $detail,
        ], $extensions);
    }

    /**
     * Attach the problem-details payload to a response with the correct status and headers.
     *
     * @param array<string, mixed> $extensions
     */
    public static function respond(
        ResponseInterface $response,
        int $status,
        string $code,
        string $title,
        string $detail,
        ?string $instance = null,
        array $extensions = []
    ): ResponseInterface {
        return $response
            ->setStatusCode($status)
            ->setHeader('Cache-Control', 'private, no-store')
            ->setJSON(self::payload($status, $code, $title, $detail, $instance, $extensions))
            // Must come after setJSON(), which overwrites Content-Type with application/json.
            ->setHeader('Content-Type', 'application/problem+json');
    }

    /**
     * Canonical exception-to-status mapping, so endpoints stop disagreeing about the same failure.
     *
     * `InvalidArgumentException` was previously 400 in some endpoints and 422 in others; unexpected
     * failures were 500 in some and 503 in others.
     */
    public static function statusFor(\Throwable $exception): int
    {
        $code = (int) $exception->getCode();

        if ($code >= 400 && $code <= 599) {
            return $code;
        }

        return match (true) {
            $exception instanceof \InvalidArgumentException => 422,
            $exception instanceof \DomainException           => 403,
            default                                          => 500,
        };
    }

    /**
     * Canonical RFC 9457 problem slug for an HTTP status code.
     */
    public static function codeFor(int $status): string
    {
        return match ($status) {
            400     => 'bad_request',
            401     => 'unauthenticated',
            403     => 'forbidden',
            404     => 'not_found',
            405     => 'method_not_allowed',
            409     => 'conflict',
            413     => 'payload_too_large',
            422     => 'validation_failed',
            429     => 'rate_limited',
            503     => 'service_unavailable',
            default => 'server_error',
        };
    }

    /**
     * Human-readable RFC 9457 title for an HTTP status code.
     */
    public static function titleFor(int $status): string
    {
        return match ($status) {
            400     => 'Bad Request',
            401     => 'Unauthorized',
            403     => 'Forbidden',
            404     => 'Not Found',
            405     => 'Method Not Allowed',
            409     => 'Conflict',
            413     => 'Payload Too Large',
            422     => 'Unprocessable Entity',
            429     => 'Too Many Requests',
            503     => 'Service Unavailable',
            default => 'Internal Server Error',
        };
    }
}
