<?php

declare(strict_types=1);

namespace App\Config;

/**
 * Fail-closed route authorization policy.
 *
 * Every HTTP route must either
 *   (a) carry an explicit authenticating route filter (auth / api_auth / portal_access), or
 *   (b) be listed here as an intentionally public endpoint.
 *
 * Anything else is denied with 403 by App\Filters\DenyByDefaultAuthFilter, so a newly added route
 * that forgets its filter group is unreachable rather than wide open.
 */
final class RouteAccessPolicy
{
    /**
     * Filters that establish an authenticated principal for the request.
     *
     * @var list<class-string>
     */
    public const AUTHENTICATING_FILTERS = [
        \App\Filters\AuthFilter::class,
        \App\Filters\ApiAuthFilter::class,
        \App\Filters\PortalAccessFilter::class,
    ];

    /**
     * Route filter aliases that establish an authenticated principal.
     *
     * Matched against the alias portion of a route filter entry (text before the first ':').
     *
     * @var list<string>
     */
    public const AUTHENTICATING_ALIASES = [
        'auth',
        'api_auth',
        'portal_access',
    ];

    /**
     * Intentionally unauthenticated routes, matched against the normalized route path.
     *
     * Each entry is a regex anchored at both ends. A request whose method does not match is NOT
     * allowed by that entry.
     *
     * @var list<array{method: string, path: string, reason: string}>
     */
    public const PUBLIC_ROUTES = [
        // --- Browser sign-in / sign-out surface -------------------------------------------
        [
            'method' => 'GET',
            'path'   => 'auth/login',
            'reason' => 'Login form.',
        ],
        [
            'method' => 'POST',
            'path'   => 'auth/login',
            'reason' => 'Login submission; protected by web_csrf + login_throttle.',
        ],
        [
            'method' => 'POST',
            'path'   => 'auth/logout',
            'reason' => 'Logout; protected by web_csrf.',
        ],
        [
            'method' => 'GET',
            'path'   => 'auth/logout/confirm',
            'reason' => 'Logout confirmation page.',
        ],
        [
            'method' => 'GET',
            'path'   => 'auth/logout',
            'reason' => 'Deliberate 405 "use the confirmation page" response.',
        ],
        [
            'method' => 'GET',
            'path'   => 'privacy-policy',
            'reason' => 'Statutory privacy notice.',
        ],

        // --- Public, non-PII, rate-limited document verification ---------------------------
        [
            'method' => 'GET',
            'path'   => 'guidance/verify/.+',
            'reason' => 'Public verification code lookup; discloses no PII and uses 128-bit codes.',
        ],

        // --- Managed login carousel artwork (served from the private store) ----------------
        [
            'method' => 'GET',
            'path'   => 'uploads/carousel/[^/]+/[^/]+',
            'reason' => 'Login carousel artwork published by CarouselAssetController.',
        ],

        // --- ESP32-S3 hardware API (X-Device-Token + throttling enforced in-controller) ---
        [
            'method' => 'GET',
            'path'   => 'api/v1/devices/bmg/schedule',
            'reason' => 'Device API; authenticates X-Device-Token and throttles inside BmgDeviceApiController.',
        ],
        [
            'method' => 'POST',
            'path'   => 'api/v1/devices/bmg/heartbeat',
            'reason' => 'Device API; authenticates X-Device-Token and throttles inside BmgDeviceApiController.',
        ],
        [
            'method' => 'POST',
            'path'   => 'api/v1/devices/bmg/runs',
            'reason' => 'Device API; authenticates X-Device-Token and throttles inside BmgDeviceApiController.',
        ],
        [
            'method' => 'GET',
            'path'   => 'api/v1/devices/bmg/commands',
            'reason' => 'Device API; authenticates X-Device-Token and throttles inside BmgDeviceApiController.',
        ],
        [
            'method' => 'POST',
            'path'   => 'api/v1/devices/bmg/commands/ack',
            'reason' => 'Device API; authenticates X-Device-Token and throttles inside BmgDeviceApiController.',
        ],

        // --- Mobile API sign-in surface ----------------------------------------------------
        [
            'method' => 'POST',
            'path'   => 'api/v1/auth/login',
            'reason' => 'Mobile bearer token issuance.',
        ],
        [
            'method' => 'POST',
            'path'   => 'api/v1/auth/refresh',
            'reason' => 'Mobile refresh-token rotation.',
        ],
        [
            'method' => 'GET',
            'path'   => 'api/v1/auth/carousel',
            'reason' => 'Login carousel metadata for the mobile sign-in screen.',
        ],
        [
            'method' => 'GET',
            'path'   => 'api/v1/auth/carousel/realtime',
            'reason' => 'Login carousel realtime grant for the mobile sign-in screen.',
        ],
    ];

    /**
     * Whether a method/path pair is intentionally public.
     */
    public static function isPublic(string $method, string $path): bool
    {
        $method = strtoupper($method);
        $path   = trim($path, '/');

        foreach (self::PUBLIC_ROUTES as $route) {
            if ($route['method'] !== $method) {
                continue;
            }
            if (preg_match('~\A' . $route['path'] . '\z~D', $path) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Human-readable reason for a public route, or null when the route is not public.
     */
    public static function publicReason(string $method, string $path): ?string
    {
        $method = strtoupper($method);
        $path   = trim($path, '/');

        foreach (self::PUBLIC_ROUTES as $route) {
            if ($route['method'] !== $method) {
                continue;
            }
            if (preg_match('~\A' . $route['path'] . '\z~D', $path) === 1) {
                return $route['reason'];
            }
        }

        return null;
    }
}
