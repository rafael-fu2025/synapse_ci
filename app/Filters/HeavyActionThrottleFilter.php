<?php

declare(strict_types=1);

namespace App\Filters;

use App\Services\Api\ApiContext;
use App\Services\ErrorPageRenderer;
use App\Services\Logging\SafeExceptionLogger;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Throttle\ThrottlerInterface;
use Throwable;

/**
 * Per-user rate limiter for CPU-heavy authenticated endpoints (PDF compilation, bulk exports, MIS sync).
 *
 * Buckets by authenticated user ID (falling back to normalized client IP only when no user ID is
 * present) so students/staff sharing a campus Wi-Fi NAT IP never starve one another.
 */
final class HeavyActionThrottleFilter implements FilterInterface
{
    public const DEFAULT_CAPACITY = 10;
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

        $capacity = $this->capacity;
        $windowSeconds = $this->windowSeconds;
        $scope = 'default';

        if (is_array($arguments) && $arguments !== []) {
            $first = trim((string) ($arguments[0] ?? ''));
            if ($first !== '' && preg_match('/^[a-z0-9_-]{1,32}$/i', $first) === 1) {
                $scope = strtolower($first);
            }
            if (isset($arguments[1]) && is_numeric($arguments[1]) && (int) $arguments[1] > 0) {
                $capacity = (int) $arguments[1];
            }
            if (isset($arguments[2]) && is_numeric($arguments[2]) && (int) $arguments[2] > 0) {
                $windowSeconds = (int) $arguments[2];
            }
        }

        $key = self::bucketKey($scope, $this->resolveUserId(), $request->getIPAddress());

        try {
            $throttler = $this->throttler ?? service('strictThrottler');
            $allowed = $throttler->check($key, $capacity, $windowSeconds);
            if ($allowed) {
                return null;
            }
            $retryAfter = max(1, (int) $throttler->getTokenTime());
        } catch (Throwable $e) {
            SafeExceptionLogger::log($e, 'heavy_action.throttle', ['scope' => $scope], 'error');

            return $this->failure(
                $request,
                503,
                'This operation is temporarily unavailable. Please try again shortly.',
                60
            );
        }

        return $this->failure(
            $request,
            429,
            'Too many report or export requests. Please wait before trying again.',
            $retryAfter
        );
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
    }

    public static function bucketKey(string $scope, ?int $userId, string $clientIp): string
    {
        $cleanScope = preg_replace('/[^a-z0-9_-]/', '', strtolower($scope)) ?: 'default';
        if ($userId !== null && $userId > 0) {
            return 'heavy_' . $cleanScope . '_u_' . $userId;
        }

        $packed = @inet_pton(trim($clientIp));
        if ($packed === false) {
            $material = 'invalid';
        } else {
            if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\x00", 10) . "\xff\xff") {
                $packed = substr($packed, 12);
            }
            $material = $packed;
        }

        return 'heavy_' . $cleanScope . '_ip_' . hash('sha256', "synapse.heavy.ip\x00" . $material);
    }

    private function resolveUserId(): ?int
    {
        if (ApiContext::hasIdentity()) {
            $apiIdentity = ApiContext::identity();
            if (isset($apiIdentity['id']) && (int) $apiIdentity['id'] > 0) {
                return (int) $apiIdentity['id'];
            }
        }

        try {
            $sessionUser = session()->get('user');
            if (is_array($sessionUser) && isset($sessionUser['id']) && (int) $sessionUser['id'] > 0) {
                return (int) $sessionUser['id'];
            }
            $sessionUserId = session()->get('user_id');
            if (is_numeric($sessionUserId) && (int) $sessionUserId > 0) {
                return (int) $sessionUserId;
            }
        } catch (Throwable $e) {
            SafeExceptionLogger::log($e, 'heavy_action.session_read', [], 'warning');
            return null;
        }

        return null;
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
            'title'      => $status === 429 ? 'Too many requests' : 'Operation unavailable',
            'heading'    => $status === 429 ? 'Too many requests' : 'Operation unavailable',
            'retryAfter' => max(1, $retryAfter),
        ]);
    }
}
