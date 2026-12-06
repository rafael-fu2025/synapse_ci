<?php

declare(strict_types=1);

namespace App\Filters;

use App\Config\RouteAccessPolicy;
use App\Services\ErrorPageRenderer;
use App\Services\Http\ProblemDetailsResponder;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\Exceptions\BadRequestException;
use CodeIgniter\HTTP\Exceptions\RedirectException;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Router\Router;

/**
 * Fail-closed route authorization gate.
 *
 * A route is reachable only when it either
 *   (a) attaches an authenticating route filter (auth / api_auth / portal_access), or
 *   (b) is explicitly listed in {@see RouteAccessPolicy::PUBLIC_ROUTES}.
 *
 * The decision reads the router's resolved filter list for the matched route, so it does not depend
 * on filter execution order and works for pattern routes.
 *
 * Net effect: a newly added route that forgets its filter group is unreachable instead of wide open.
 */
final class DenyByDefaultAuthFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        if (! $request instanceof IncomingRequest) {
            // CLI/queue/test-harness requests never traverse the HTTP router.
            return null;
        }

        $method = strtoupper($request->getMethod());
        if ($method === 'OPTIONS') {
            // CORS preflight carries no credentials and must reach the CORS filter.
            return null;
        }

        $path = trim($request->getUri()->getRoutePath(), '/');

        if ($this->hasAuthenticatingFilter($request)) {
            return null;
        }

        if (RouteAccessPolicy::isPublic($method, $path)) {
            return null;
        }

        log_message(
            'critical',
            'Deny-by-default: route {method} {path} has no authenticating filter and is not in RouteAccessPolicy::PUBLIC_ROUTES.',
            ['method' => $method, 'path' => $path]
        );

        $message = 'This route is not authorized for public access.';
        $response = service('response');

        if (ErrorPageRenderer::wantsHtml($request)) {
            return ErrorPageRenderer::htmlResponse(
                $response->setStatusCode(403)->setHeader('Cache-Control', 'private, no-store'),
                403,
                $message
            );
        }

        // RFC 9457 envelope; the legacy `error.code` / `error.message` keys are preserved by
        // ProblemDetailsResponder so existing clients keep parsing this response.
        return ProblemDetailsResponder::respond(
            $response,
            403,
            'route_not_authorized',
            'Route not authorized',
            $message
        );
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
    }

    /**
     * Whether the matched route attached at least one authenticating filter.
     *
     * Reads the router's resolved filter list for the matched route rather than the Filters service
     * state, so the decision is independent of filter execution order and works for pattern routes
     * such as `clinic/patients/(:num)`.
     */
    private function hasAuthenticatingFilter(IncomingRequest $request): bool
    {
        /** @var Router $router */
        $router = service('router');
        $filters = $router->getFilters();

        if ($filters === [] && $router->getMatchedRoute() === null) {
            // Standalone Filters::run() invocations (e.g. direct route/filter test harnesses)
            // bypass CodeIgniter::handleRequest(), leaving the shared router unhandled. Resolve
            // against the loaded RouteCollection for this request and fail closed on any miss.
            $routes = service('routes');
            $routes->loadRoutes();
            $localRouter = new Router($routes, $request);
            try {
                $localRouter->handle($request->getUri()->getRoutePath());
                $filters = $localRouter->getFilters();
            } catch (PageNotFoundException | RedirectException | BadRequestException) {
                return false;
            }
        }

        foreach ($filters as $filter) {
            if (! is_string($filter)) {
                continue;
            }
            $name = trim(explode(':', $filter, 2)[0]);
            if (in_array($name, RouteAccessPolicy::AUTHENTICATING_ALIASES, true)) {
                return true;
            }
            if (in_array($name, RouteAccessPolicy::AUTHENTICATING_FILTERS, true)) {
                return true;
            }
        }

        return false;
    }
}
