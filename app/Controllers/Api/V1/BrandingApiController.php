<?php

declare(strict_types=1);

namespace App\Controllers\Api\V1;

use App\Services\Branding\ProfileCardLogoService;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Database;

/**
 * Tenant-scoped branding assets for the authenticated mobile client.
 * Tenant identity always comes from the revalidated bearer identity.
 */
final class BrandingApiController extends ApiV1Controller
{
    public function profileCardLogoMeta(): ResponseInterface
    {
        return $this->run(function (): ResponseInterface {
            $identity = $this->identity();
            $tenantId = max(1, (int) ($identity['branch_id'] ?? 1));
            $service = new ProfileCardLogoService(Database::connect());

            return $this->ok(['data' => $service->mobilePayload($tenantId)]);
        });
    }

    public function profileCardLogo(): ResponseInterface
    {
        return $this->run(function (): ResponseInterface {
            $identity = $this->identity();
            $tenantId = max(1, (int) ($identity['branch_id'] ?? 1));
            $asset = (new ProfileCardLogoService(Database::connect()))->readBytes($tenantId);

            $response = $this->response
                ->setStatusCode(200)
                ->setHeader('Content-Type', $asset['mime_type'])
                ->setHeader('Content-Length', (string) strlen($asset['bytes']))
                ->setHeader('X-Content-Type-Options', 'nosniff')
                ->setHeader('Cache-Control', 'private, no-store');

            if ($asset['mime_type'] === 'image/svg+xml') {
                $response->setHeader('Content-Security-Policy', "default-src 'none'; style-src 'none'; sandbox");
            }

            return $response->setBody($asset['bytes']);
        });
    }
}
