<?php

declare(strict_types=1);

namespace App\Filters;

use App\Services\ErrorPageRenderer;
use App\Services\Logging\SafeExceptionLogger;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Throttle\ThrottlerInterface;
use Throwable;

/**
 * Rate-limits public, unauthenticated document verification lookups (`GET guidance/verify/:code`)
 * to prevent code enumeration and scraping (SEC-08 / Phase 0.4).
 */
final class VerifyThrottleFilter implements FilterInterface
{
    public const DEFAULT_CAPACITY = 30;
    public const DEFAULT_WINDOW_SECONDS = 60;

    public function __construct(
        private ?ThrottlerInterface $throttler = null,
        private int $capacity = self::DEFAULT_CAPACITY,
        private int $windowSeconds = self::DEFAULT_WINDOW_SECONDS
    ) {
    }

    public function before(RequestInterface $request, $arguments = null)
    {
        if (! $request instanceof IncomingRequest) {
            return null;
        }

        $key = self::bucketKey($request->getIPAddress());

        try {
            $throttler = $this->throttler ?? service('strictThrottler');
            $allowed = $throttler->check($key, $this->capacity, $this->windowSeconds);
            if ($allowed) {
                return null;
            }
            $retryAfter = max(1, (int) $throttler->getTokenTime());
        } catch (Throwable $e) {
            SafeExceptionLogger::log($e, 'guidance.verify.throttle', [], 'error');

            return $this->failure(
                $request,
                503,
                'Document verification is temporarily unavailable. Please try again shortly.',
                60
            );
        }

        return $this->failure(
            $request,
            429,
            'Too many document verification requests. Please wait before trying again.',
            $retryAfter
        );
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
    }

    /**
     * Canonical hashed bucket key per client IP (normalizes IPv4-mapped IPv6 addresses and
     * never stores raw IPs in cache keys).
     */
    public static function bucketKey(string $clientIp): string
    {
        $packed = @inet_pton(trim($clientIp));
        if ($packed === false) {
            $material = 'invalid';
        } else {
            if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\x00", 10) . "\xff\xff") {
                $packed = substr($packed, 12);
            }
            $material = $packed;
        }

        return 'verify_doc_' . hash('sha256', "synapse.verify.ip\x00" . $material);
    }

    private function failure(IncomingRequest $request, int $status, string $message, int $retryAfter): ResponseInterface
    {
        $response = service('response')
            ->setStatusCode($status)
            ->setHeader('Cache-Control', 'private, no-store')
            ->setHeader('Retry-After', (string) max(1, $retryAfter));

        if ($request->isAJAX()
            || strtolower($request->getHeaderLine('HX-Request')) === 'true'
            || str_contains(strtolower($request->getHeaderLine('Accept')), 'application/json')
            || str_contains(strtolower($request->getHeaderLine('Content-Type')), 'application/json')
            || $request->is('json')) {
            return $response->setJSON([
                'status'  => 'error',
                'message' => $message,
            ]);
        }

        return ErrorPageRenderer::htmlResponse($response, $status, $message, [
            'title'       => $status === 429 ? 'Too many verification requests' : 'Verification unavailable',
            'heading'     => $status === 429 ? 'Too many verification requests' : 'Verification unavailable',
            'retryAfter'  => max(1, $retryAfter),
        ]);
    }
}
