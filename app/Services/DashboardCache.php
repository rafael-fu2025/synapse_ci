<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\Logging\SafeExceptionLogger;
use App\Services\Scheduling\SchedulingClock;
use Closure;
use Throwable;

/**
 * Short-lived read-through cache for the page dashboards' aggregated datasets.
 *
 * Every key is namespaced by tenant, Manila business date, and an optional
 * per-group generation counter so a cached payload can never cross a tenant
 * boundary, spill into the next day's figures, or survive a group invalidation.
 * Callers append a permission discriminator to the scope whenever the dataset
 * depends on who is asking (the guidance dashboard scopes its case counts to
 * the counsellor unless the actor holds oversight).
 *
 * Concurrent cache misses serialize behind an exclusive file lock (double-check
 * after lock acquisition) to prevent thundering-herd DB stampedes when a TTL
 * expires or a group is invalidated.
 *
 * The live queue-count endpoint is deliberately never cached: it backs the
 * polling board and must reflect the queue in real time.
 */
final class DashboardCache
{
    public const TTL = 60;

    private const PREFIX = 'dashboard.';
    private const GEN_PREFIX = 'dashboard.gen.';
    private const GEN_TTL = 86400;

    private static ?bool $enabled = null;

    /**
     * @param Closure(): mixed $producer
     */
    public static function remember(string $scope, int $ttl, Closure $producer): mixed
    {
        if (! self::enabled()) {
            return $producer();
        }

        $key = self::key($scope);
        $hit = self::read($key, $scope);
        if ($hit['found']) {
            return $hit['value'];
        }

        // Stampede protection: acquire a per-key exclusive lock and re-check the cache
        // before running the expensive dashboard queries.
        $lock = self::acquireLock($key, $scope);
        try {
            if ($lock !== null) {
                $recheck = self::read($key, $scope);
                if ($recheck['found']) {
                    return $recheck['value'];
                }
            }

            $value = $producer();

            try {
                cache()->save($key, ['value' => $value], $ttl);
            } catch (Throwable $e) {
                // Neither must a write failure; the dashboard already has its answer.
                SafeExceptionLogger::log($e, 'dashboard.cache.write', [
                    'scope' => $scope,
                    'ttl'   => $ttl,
                ], 'warning');
            }

            return $value;
        } finally {
            self::releaseLock($lock);
        }
    }

    /** Explicit invalidation hook for a single exact dashboard scope. */
    public static function forget(string $scope): void
    {
        if (! self::enabled()) {
            return;
        }
        try {
            cache()->delete(self::key($scope));
        } catch (Throwable $e) {
            // Invalidation is best-effort; the entry expires on its own TTL.
            SafeExceptionLogger::log($e, 'dashboard.cache.forget', [
                'scope' => $scope,
            ], 'warning');
        }
    }

    /**
     * Invalidate every cached scope belonging to a dashboard group (e.g. `clinic`, `guidance`,
     * `admin`, `facilities`) across all date-range and per-actor variants by advancing the
     * group's generation counter for the current tenant and Manila business day.
     */
    public static function forgetGroup(string $group): void
    {
        if (! self::enabled()) {
            return;
        }

        $normalized = self::normalizeGroup($group);
        if ($normalized === '') {
            return;
        }

        $genKey = self::generationKey($normalized);
        try {
            $current = cache()->get($genKey);
            $next = (is_int($current) || (is_string($current) && ctype_digit($current)))
                ? ((int) $current + 1)
                : 1;
            cache()->save($genKey, $next, self::GEN_TTL);
        } catch (Throwable $e) {
            SafeExceptionLogger::log($e, 'dashboard.cache.forget_group', [
                'group' => $normalized,
            ], 'warning');
        }
    }

    /** Invalidate Clinic and Admin dashboard metrics after a Clinic write. */
    public static function forgetClinic(): void
    {
        self::forgetGroup('clinic');
        self::forgetGroup('admin');
    }

    /** Invalidate Guidance and Admin dashboard metrics after a Guidance write. */
    public static function forgetGuidance(): void
    {
        self::forgetGroup('guidance');
        self::forgetGroup('admin');
    }

    /** Invalidate Facilities and Admin dashboard metrics after a Facilities write. */
    public static function forgetFacilities(): void
    {
        self::forget('facilities.dashboard');
        self::forgetGroup('facilities');
        self::forgetGroup('admin');
    }

    /** Invalidate Admin dashboard metrics. */
    public static function forgetAdmin(): void
    {
        self::forgetGroup('admin');
    }

    /**
     * The composed cache key, exposed so its namespacing can be asserted
     * without a live store.
     *
     * The separator is a dot because CI4's cache handlers reject the reserved
     * characters declared in Config\Cache ($reservedCharacters).
     */
    public static function key(string $scope): string
    {
        $tenantId = CurrentTenant::id();
        $today = SchedulingClock::today();
        $gen = self::groupGeneration(self::scopeGroup($scope));
        $genSegment = $gen > 0 ? 'g' . $gen . '.' : '';

        return self::PREFIX . $tenantId . '.' . $today . '.' . $genSegment . $scope;
    }

    /**
     * Override the enabled state; null restores the environment default.
     *
     * The persistent file cache outlives a single PHPUnit process, so serving
     * it during tests would hand one fixture's payload to the next test's
     * differently seeded database.
     */
    public static function enable(?bool $enabled = true): void
    {
        self::$enabled = $enabled;
    }

    /** Exposed for tests to verify lock path hygiene without touching internals. */
    public static function lockPath(string $cacheKey): string
    {
        return rtrim(WRITEPATH, '/\\') . DIRECTORY_SEPARATOR . 'cache'
            . DIRECTORY_SEPARATOR . 'locks'
            . DIRECTORY_SEPARATOR . sha1($cacheKey) . '.lock';
    }

    private static function enabled(): bool
    {
        if (self::$enabled !== null) {
            return self::$enabled;
        }

        return ! (defined('ENVIRONMENT') && ENVIRONMENT === 'testing');
    }

    /**
     * @return array{found: bool, value: mixed}
     */
    private static function read(string $key, string $scope): array
    {
        try {
            $cached = cache()->get($key);
            if (is_array($cached) && array_key_exists('value', $cached)) {
                return ['found' => true, 'value' => $cached['value']];
            }
        } catch (Throwable $e) {
            // A cache read failure must never take a dashboard down — but it silently doubles the
            // dashboard's query load, so it must stay visible (CWE-390).
            SafeExceptionLogger::log($e, 'dashboard.cache.read', [
                'scope' => $scope,
            ], 'warning');
        }

        return ['found' => false, 'value' => null];
    }

    /**
     * @return resource|null
     */
    private static function acquireLock(string $cacheKey, string $scope)
    {
        try {
            $path = self::lockPath($cacheKey);
            $dir = dirname($path);
            if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
                return null;
            }
            $handle = @fopen($path, 'c');
            if ($handle === false) {
                return null;
            }
            if (! @flock($handle, LOCK_EX)) {
                @fclose($handle);

                return null;
            }

            return $handle;
        } catch (Throwable $e) {
            SafeExceptionLogger::log($e, 'dashboard.cache.lock', [
                'scope' => $scope,
            ], 'warning');

            return null;
        }
    }

    /**
     * @param resource|null $handle
     */
    private static function releaseLock($handle): void
    {
        if (is_resource($handle)) {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
    }

    private static function scopeGroup(string $scope): string
    {
        $dot = strpos($scope, '.');
        $raw = $dot === false ? $scope : substr($scope, 0, $dot);

        return self::normalizeGroup($raw);
    }

    private static function normalizeGroup(string $group): string
    {
        return preg_replace('/[^a-zA-Z0-9_-]/', '', strtolower(trim($group))) ?? '';
    }

    private static function generationKey(string $group): string
    {
        return self::GEN_PREFIX . CurrentTenant::id() . '.' . SchedulingClock::today() . '.' . $group;
    }

    private static function groupGeneration(string $group): int
    {
        if ($group === '' || ! self::enabled()) {
            return 0;
        }

        try {
            $val = cache()->get(self::generationKey($group));
            if (is_int($val) && $val > 0) {
                return $val;
            }
            if (is_string($val) && ctype_digit($val) && (int) $val > 0) {
                return (int) $val;
            }
        } catch (Throwable $e) {
            SafeExceptionLogger::log($e, 'dashboard.cache.gen_read', [
                'group' => $group,
            ], 'warning');
        }

        return 0;
    }
}
