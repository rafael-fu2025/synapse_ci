<?php

declare(strict_types=1);

namespace App\Filters;

use App\Services\ErrorPageRenderer;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/** Required before routing, including device requests, during a ledger cutover. */
final class AuditMaintenanceFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        if (is_file(WRITEPATH . 'audit-maintenance.flag')) {
            $message = 'Synapse is temporarily unavailable for audit maintenance. Please retry shortly.';
            $response = service('response')->setHeader('Retry-After', '60');
            if ($request instanceof IncomingRequest && ErrorPageRenderer::wantsHtml($request)) {
                return ErrorPageRenderer::htmlResponse($response, 503, $message, ['retryAfter' => 60]);
            }
            return $response->setStatusCode(503)->setHeader('Cache-Control', 'private, no-store')
                ->setJSON(['success' => false, 'message' => $message]);
        }
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null) {}
}
