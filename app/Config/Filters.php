<?php

namespace Config;

use CodeIgniter\Config\Filters as BaseFilters;
use CodeIgniter\Filters\Cors;
use CodeIgniter\Filters\CSRF;
use CodeIgniter\Filters\DebugToolbar;
use CodeIgniter\Filters\ForceHTTPS;
use CodeIgniter\Filters\Honeypot;
use CodeIgniter\Filters\InvalidChars;
use CodeIgniter\Filters\PageCache;
use CodeIgniter\Filters\PerformanceMetrics;
use CodeIgniter\Filters\SecureHeaders;

class Filters extends BaseFilters
{
    /**
     * Configures aliases for Filter classes to
     * make reading things nicer and simpler.
     *
     * @var array<string, class-string|list<class-string>>
     *
     * [filter_name => classname]
     * or [filter_name => [classname1, classname2, ...]]
     */
    public array $aliases = [
        'audit_maintenance' => \App\Filters\AuditMaintenanceFilter::class,
        'request_context' => \App\Filters\RequestContextFilter::class,
        'csrf'          => CSRF::class,
        'login_throttle' => \App\Filters\LoginThrottleFilter::class,
        'verify_throttle' => \App\Filters\VerifyThrottleFilter::class,
        'heavy_throttle' => \App\Filters\HeavyActionThrottleFilter::class,
        'web_secureheaders' => \App\Filters\WebSecurityHeaders::class,
                'web_csrf'      => \App\Filters\WebCsrfFilter::class,
                'web_access'    => \App\Filters\WebAccessFilter::class,
        'appointment_csrf' => \App\Filters\AppointmentCsrfFilter::class,
                'inventory_csrf' => \App\Filters\AppointmentCsrfFilter::class,
        'auth'          => \App\Filters\AuthFilter::class,
        'portal_access' => \App\Filters\PortalAccessFilter::class,
        'portal_host' => \App\Filters\PortalHostFilter::class,
        'api_auth' => \App\Filters\ApiAuthFilter::class,
        'deny_by_default' => \App\Filters\DenyByDefaultAuthFilter::class,
        'toolbar'       => \App\Filters\BmgPrivateToolbar::class,
        'honeypot'      => Honeypot::class,
        'invalidchars'  => InvalidChars::class,
        'secureheaders' => SecureHeaders::class,
        'cors'          => Cors::class,
        'forcehttps'    => ForceHTTPS::class,
        'pagecache'     => PageCache::class,
        'performance'   => PerformanceMetrics::class,
    ];

    /**
     * List of special required filters.
     *
     * The filters listed here are special. They are applied before and after
     * other kinds of filters, and always applied even if a route does not exist.
     *
     * Filters set by default provide framework functionality. If removed,
     * those functions will no longer work.
     *
     * @see https://codeigniter.com/user_guide/incoming/filters.html#provided-filters
     *
     * @var array{before: list<string>, after: list<string>}
     */
    public array $required = [
        'before' => [
            'request_context', // Clear process-static request state before every route, including public/404 paths
            'audit_maintenance',
            'forcehttps', // Force Global Secure Requests
            'pagecache',  // Web Page Caching
        ],
        'after' => [
            'pagecache',   // Web Page Caching
            'performance', // Performance Metrics
            'toolbar',     // Debug Toolbar
            'web_secureheaders', // Also protects early rejections and 404 responses
            'request_context', // Clear process-static state at the final application boundary
        ],
    ];

    /**
     * List of filter aliases that are always
     * applied before and after every request.
     *
     * @var array{
     *     before: array<string, array{except: list<string>|string}>|list<string>,
     *     after: array<string, array{except: list<string>|string}>|list<string>
     * }
     */
    public array $globals = [
        'before' => [
            // Fail-closed route authorization. Inspects the matched route's authenticating
            // filters before controller dispatch; routes without one must be listed in RouteAccessPolicy.
            'deny_by_default',
            // 'honeypot',
            // 'csrf',
            // 'invalidchars',
        ],
        'after' => [
            // 'honeypot',
            // 'secureheaders',
        ],
    ];

    /**
     * List of filter aliases that works on a
     * particular HTTP method (GET, POST, etc.).
     *
     * Example:
     * 'POST' => ['foo', 'bar']
     *
     * If you use this, you should disable auto-routing because auto-routing
     * permits any HTTP method to access a controller. Accessing the controller
     * with a method you don't expect could bypass the filter.
     *
     * @var array<string, list<string>>
     */
    public array $methods = [];

    /**
     * List of filter aliases that should run on any
     * before or after URI patterns.
     *
     * Example:
     * 'isLoggedIn' => ['before' => ['account/*', 'profiles/*']]
     *
     * @var array<string, array<string, list<string>>>
     */
    public array $filters = [];
}
