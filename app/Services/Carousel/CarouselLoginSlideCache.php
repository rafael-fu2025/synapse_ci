<?php

declare(strict_types=1);

namespace App\Services\Carousel;

use App\Services\Logging\SafeExceptionLogger;
use CodeIgniter\Cache\CacheInterface;
use Throwable;

/**
 * Best-effort per-tenant cache for public login carousel slides.
 *
 * Isolates public login and mobile carousel reads from MariaDB under unauthenticated
 * request floods while failing soft if the cache backend throws.
 */
final class CarouselLoginSlideCache
{
    public static function key(int $tenantId): string
    {
        return 'carousel_login_slides_' . max(1, $tenantId);
    }

    /**
     * @return array<int, array<string, mixed>>|null
     */
    public static function get(int $tenantId, ?CacheInterface $cache = null): ?array
    {
        try {
            $cached = ($cache ?? service('cache'))->get(self::key($tenantId));

            return is_array($cached) && $cached !== [] ? $cached : null;
        } catch (Throwable $error) {
            SafeExceptionLogger::log($error, 'carousel.cache_read', [
                'branch_id' => $tenantId,
            ], 'warning');

            return null;
        }
    }

    /**
     * @param array<int, array<string, mixed>> $slides
     */
    public static function put(int $tenantId, array $slides, int $ttl, ?CacheInterface $cache = null): void
    {
        if ($ttl < 1 || $slides === []) {
            return;
        }

        try {
            ($cache ?? service('cache'))->save(self::key($tenantId), $slides, $ttl);
        } catch (Throwable $error) {
            SafeExceptionLogger::log($error, 'carousel.cache_write', [
                'branch_id' => $tenantId,
            ], 'warning');
        }
    }

    public static function invalidate(int $tenantId, ?CacheInterface $cache = null): void
    {
        if ($tenantId < 1) {
            return;
        }

        try {
            ($cache ?? service('cache'))->delete(self::key($tenantId));
        } catch (Throwable $error) {
            SafeExceptionLogger::log($error, 'carousel.cache_invalidate', [
                'branch_id' => $tenantId,
            ], 'warning');
        }
    }
}
