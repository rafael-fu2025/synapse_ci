<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\AuthenticatedUser;
use App\Services\Branding\ProfileCardLogoService;
use App\Services\PortalContext;
use CodeIgniter\HTTP\ResponseInterface;
use RuntimeException;
use Throwable;

/**
 * Superadmin-only management and authenticated web serving for the dynamic
 * yearly student/employee portal profile card logo.
 */
final class AdminProfileCardLogoController extends BaseController
{
    private ProfileCardLogoService $logos;

    public function __construct(?ProfileCardLogoService $logos = null)
    {
        $this->logos = $logos ?? new ProfileCardLogoService();
    }

    /**
     * Superadmin management page with live light/dark profile card preview.
     */
    public function index()
    {
        $actor = $this->requireSuperadmin();
        if ($actor instanceof ResponseInterface) {
            return $actor;
        }

        $tenantId = max(1, (int) ($actor['tenant_id'] ?? 1));
        $meta = $this->logos->currentMetadata($tenantId);

        $this->response->setHeader('Cache-Control', 'private, no-store');

        return view('admin/branding/profile_card', [
            'title'       => 'Profile Card Logo',
            'pageTitle'   => 'Portal Profile Card Logo',
            'branding'    => $meta,
            'breadcrumbs' => [
                ['label' => 'Appearance', 'url' => site_url('/admin/carousel')],
                ['label' => 'Profile Card Logo', 'url' => ''],
            ],
        ]);
    }

    /**
     * Upload a replacement yearly logo (SVG, PNG, WebP, or JPEG) or update its label.
     */
    public function upload()
    {
        $actor = $this->requireSuperadmin();
        if ($actor instanceof ResponseInterface) {
            return $actor;
        }

        $file = $this->request->getFile('logo_file');
        $rawLabel = $this->request->getPost('school_year_label');
        $label = is_string($rawLabel) ? $rawLabel : null;
        $hasFile = $file !== null && $file->getError() !== UPLOAD_ERR_NO_FILE;

        try {
            if ($hasFile) {
                $this->logos->upload($file, $label, $actor);
                return $this->redirectOutcome(true, 'Portal profile card logo updated across web and mobile.');
            }

            if ($this->request->getPost('update_label_only') === '1') {
                $this->logos->updateLabel($label, $actor);
                return $this->redirectOutcome(true, 'School year label updated.');
            }

            return $this->redirectOutcome(false, 'Choose an SVG, PNG, WebP, or JPEG logo file to upload.');
        } catch (RuntimeException $e) {
            return $this->redirectOutcome(false, $e->getMessage());
        } catch (Throwable $e) {
            log_message('error', 'ProfileCardLogo upload error: {message}', ['message' => $e->getMessage()]);
            return $this->redirectOutcome(false, 'Unable to save the profile card logo. Please try again.');
        }
    }

    /**
     * Revert the tenant's profile card logo back to the built-in Levin7 default SVG.
     */
    public function reset()
    {
        $actor = $this->requireSuperadmin();
        if ($actor instanceof ResponseInterface) {
            return $actor;
        }

        try {
            $this->logos->resetToDefault($actor);
            return $this->redirectOutcome(true, 'Portal profile card logo reset to the built-in default.');
        } catch (RuntimeException $e) {
            return $this->redirectOutcome(false, $e->getMessage());
        } catch (Throwable $e) {
            log_message('error', 'ProfileCardLogo reset error: {message}', ['message' => $e->getMessage()]);
            return $this->redirectOutcome(false, 'Unable to reset the profile card logo. Please try again.');
        }
    }

    /**
     * Serve the active profile card logo bytes for the signed-in user's tenant.
     */
    public function show(): ResponseInterface
    {
        $user = (new AuthenticatedUser())->current();
        if ($user === null) {
            return $this->response
                ->setStatusCode(401)
                ->setHeader('Content-Type', 'text/plain; charset=UTF-8')
                ->setHeader('X-Content-Type-Options', 'nosniff')
                ->setHeader('Cache-Control', 'private, no-store')
                ->setBody('Authentication required.');
        }

        $tenantId = max(1, (int) ($user['tenant_id'] ?? 1));

        try {
            $asset = $this->logos->readBytes($tenantId);
        } catch (Throwable) {
            return $this->response
                ->setStatusCode(503)
                ->setHeader('Content-Type', 'text/plain; charset=UTF-8')
                ->setHeader('X-Content-Type-Options', 'nosniff')
                ->setHeader('Cache-Control', 'private, no-store')
                ->setBody('Logo unavailable.');
        }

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
    }

    /** @return array<string, mixed>|ResponseInterface */
    private function requireSuperadmin(): array|ResponseInterface
    {
        $actor = (new AuthenticatedUser())->current();
        if ($actor === null) {
            return AuthenticatedUser::denied($this->request, false, 'Please sign in to continue.', '/auth/login');
        }
        if (!PortalContext::isRolePermitted((string) ($actor['role'] ?? ''), 'main')
            || !ProfileCardLogoService::canManage($actor)) {
            return AuthenticatedUser::denied(
                $this->request,
                true,
                'Only a superadmin may manage the portal profile card logo.',
                '/'
            );
        }
        return $actor;
    }

    private function redirectOutcome(bool $success, string $message): ResponseInterface
    {
        return redirect()
            ->to('/admin/branding/profile-card')
            ->with($success ? 'success' : 'error', $message);
    }
}
