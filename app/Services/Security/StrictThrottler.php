<?php

declare(strict_types=1);

namespace App\Services\Security;

use CodeIgniter\Cache\CacheInterface;
use CodeIgniter\Cache\Handlers\DummyHandler;
use CodeIgniter\Throttle\ThrottlerInterface;
use RuntimeException;

/**
 * Fail-closed wrapper around CodeIgniter's Throttler.
 *
 * CodeIgniter's CacheFactory silently falls back to DummyHandler when the primary
 * cache backend (e.g. Redis) fails to initialize, which would make Throttler::check()
 * always return true (fail-open). In production (or when explicitly enforced), this
 * wrapper rejects requests with a 503 RuntimeException instead of disabling rate limits.
 */
final class StrictThrottler implements ThrottlerInterface
{
    private bool $failClosedOnDummy;

    public function __construct(
        private ?ThrottlerInterface $inner = null,
        private ?CacheInterface $cache = null,
        ?bool $failClosedOnDummy = null
    ) {
        $this->failClosedOnDummy = $failClosedOnDummy ?? (defined('ENVIRONMENT') && ENVIRONMENT === 'production');
    }

    public function check(string $key, int $capacity, int $seconds, int $cost = 1): bool
    {
        if ($this->failClosedOnDummy) {
            $cache = $this->cache ?? service('cache');
            if ($cache instanceof DummyHandler) {
                throw new RuntimeException('Rate limiter store is unavailable.', 503);
            }
        }

        $throttler = $this->inner ?? service('throttler');

        return $throttler->check($key, $capacity, $seconds, $cost);
    }

    public function getTokenTime(): int
    {
        $throttler = $this->inner ?? service('throttler');

        return $throttler->getTokenTime();
    }
}
