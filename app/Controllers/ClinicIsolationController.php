<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\Reporting\ExportPdf;
use App\Services\Access\InternRecordGuard;
use App\Services\AuthenticatedUser;
use App\Services\Clinic\ClinicCertificateService;
use App\Services\Clinic\IsolationTrackingService;
use App\Services\CurrentBranch;
use App\Services\Database\SchemaCapabilities;
use Config\Database;
use Throwable;

final class ClinicIsolationController extends BaseController
{
    private function authorize(bool $write = false, ?string $permission = null): array
    {
        $actor = (new AuthenticatedUser())->current();
        if ($actor === null) {
            throw new \RuntimeException('Sign in required.', 401);
        }
        $role = $actor['role'] ?? '';
        $perms = $actor['permissions'] ?? [];
        if ($role === 'superadmin') {
            return $actor;
        }
        if (! in_array($role, ['clinic_admin', 'clinic_physician', 'clinic_staff', 'clinic_intern'], true)) {
            throw new \RuntimeException('Clinic workstation access required.', 403);
        }
        $needed = $permission ?? ($write ? 'clinic.isolation.write' : 'clinic.isolation.read');
        if (! in_array($needed, $perms, true)) {
            throw new \RuntimeException('Missing permission: ' . $needed, 403);
        }

        return $actor;
    }

    private function preservedReturnUrl(): string
    {
        $params = [];
        $month = trim((string) ($this->request->getPost('return_month') ?? ''));
        if ($month !== '' && preg_match('/\A\d{4}-\d{2}\z/D', $month)) {
            $params['month'] = $month;
        }
        $condition = trim((string) ($this->request->getPost('return_condition') ?? ''));
        if ($condition !== '' && $condition !== 'all' && isset(IsolationTrackingService::CONDITIONS[$condition])) {
            $params['condition'] = $condition;
        }
        $status = trim((string) ($this->request->getPost('return_status') ?? ''));
        if ($status !== '' && $status !== 'all' && in_array($status, ['active_isolation', 'awaiting_clearance', 'hospitalized', 'cleared', 'archived'], true)) {
            $params['status'] = $status;
        }
        $q = trim((string) ($this->request->getPost('return_q') ?? ''));
        if ($q !== '') {
            $params['q'] = mb_substr($q, 0, 120);
        }
        $page = filter_var($this->request->getPost('return_page') ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2]]);
        if ($page !== false) {
            $params['page'] = $page;
        }

        return $params === [] ? '/clinic/isolation' : '/clinic/isolation?' . http_build_query($params);
    }

    /**
     * Optional prefill payload when navigating from Clinic Encounters (`?log=1&person_id=...&encounter_id=...`).
     *
     * @param array<string, mixed> $actor
     * @return array<string, mixed>|null
     */
    private function resolvePrefill(array $actor, bool $canWrite): ?array
    {
        if (! $canWrite || $this->request->getGet('log') !== '1') {
            return null;
        }
        $personId = filter_var($this->request->getGet('person_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($personId === false) {
            return null;
        }
        $selfId = InternRecordGuard::selfPersonId($actor);
        if ($selfId !== null && $selfId === $personId) {
            return null;
        }
        $db = Database::connect();
        $tenantId = CurrentBranch::id();
        $person = $db->table('university_users')
            ->select('id, first_name, last_name, mis_id, kind')
            ->where('branch_id', $tenantId)
            ->where('id', $personId)
            ->where('deleted_at', null)
            ->get(1)
            ->getRowArray();
        if (! is_array($person)) {
            return null;
        }

        $encounterId = null;
        $rawEncId = filter_var($this->request->getGet('encounter_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($rawEncId !== false) {
            $encBuilder = $db->table('patient_charts')
                ->select('id')
                ->where('branch_id', $tenantId)
                ->where('id', $rawEncId)
                ->where('person_id', $personId)
                ->where('deleted_at', null);
            if (SchemaCapabilities::fieldExists($db, 'chart_type', 'patient_charts')) {
                $encBuilder->where('chart_type', 'clinic_encounter');
            }
            if ($encBuilder->get(1)->getRowArray() !== null) {
                $encounterId = $rawEncId;
            }
        }

        return [
            'person'       => $person,
            'encounter_id' => $encounterId,
        ];
    }

    public function index()
    {
        try {
            $actor = $this->authorize(false);
            $role = (string) ($actor['role'] ?? '');
            $perms = is_array($actor['permissions'] ?? null) ? $actor['permissions'] : [];
            $canWrite = $role === 'superadmin' || in_array('clinic.isolation.write', $perms, true);
            $canArchive = $role === 'superadmin' || in_array('archive.manage', $perms, true);
            $canManageAnnouncements = $role === 'superadmin'
                || ($role === 'clinic_admin' && in_array('clinic.announcements.manage', $perms, true));

            $service = new IsolationTrackingService();
            $data = $service->listing($this->request->getGet(), null, $actor);
            $viewData = $data + [
                'title'                  => 'Communicable Disease & Isolation Calendar',
                'pageTitle'              => 'Isolation & Outbreak Monitoring',
                'canWrite'               => $canWrite,
                'canArchive'             => $canArchive,
                'canManageAnnouncements' => $canManageAnnouncements,
                'prefillCase'            => $this->resolvePrefill($actor, $canWrite),
                'reopenModal'            => (string) (session()->getFlashdata('iso_reopen_modal') ?? ''),
                'conditions'             => IsolationTrackingService::CONDITIONS,
                'defaultDays'            => IsolationTrackingService::DEFAULT_ISOLATION_DAYS,
                'breadcrumbs'            => [
                    ['label' => 'Clinic', 'url' => site_url('/clinic')],
                    ['label' => 'Isolation & Outbreaks', 'url' => ''],
                ],
            ];
            if ($this->request->getGet('fragment') === '1') {
                return $this->response->setContentType('text/html')->setBody(view('clinic/isolation/_body', $viewData));
            }

            return view('clinic/isolation/index', $viewData);
        } catch (Throwable $e) {
            $status = in_array($e->getCode(), [401, 403], true) ? $e->getCode() : 500;
            $message = $status === 500 ? 'Unable to load isolation calendar.' : $e->getMessage();
            if (\App\Services\ErrorPageRenderer::wantsHtml($this->request)) {
                return \App\Services\ErrorPageRenderer::htmlResponse($this->response, $status, $message);
            }

            return $this->response->setStatusCode($status)->setBody(esc($message));
        }
    }

    public function store()
    {
        $returnUrl = $this->preservedReturnUrl();
        try {
            $actor = $this->authorize(true);
            $service = new IsolationTrackingService();
            $service->logCase($this->request->getPost(), (int) $actor['id'], (string) ($actor['role'] ?? 'clinic_staff'));

            return redirect()->to($returnUrl)->with('success', 'Communicable isolation case logged.');
        } catch (Throwable $e) {
            $message = in_array($e->getCode(), [403, 404, 409, 422], true) || $e instanceof \InvalidArgumentException
                ? $e->getMessage() : 'Could not log isolation case.';

            return redirect()->to($returnUrl)
                ->withInput()
                ->with('iso_reopen_modal', 'log')
                ->with('error', $message);
        }
    }

    public function clear(int $id)
    {
        $returnUrl = $this->preservedReturnUrl();
        try {
            $actor = $this->authorize(true);
            $status = (string) ($this->request->getPost('clearance_status') ?? 'cleared');
            $notes = $this->request->getPost('notes');
            (new IsolationTrackingService())->clearCase(
                $id,
                (int) $actor['id'],
                $status,
                is_string($notes) ? $notes : null,
                (string) ($actor['role'] ?? 'clinic_staff')
            );

            return redirect()->to($returnUrl)->with('success', 'Isolation case status updated.');
        } catch (Throwable $e) {
            $message = in_array($e->getCode(), [403, 404, 409, 422], true) || $e instanceof \InvalidArgumentException
                ? $e->getMessage() : 'Could not update isolation case.';

            return redirect()->to($returnUrl)->with('error', $message);
        }
    }

    public function extend(int $id)
    {
        $returnUrl = $this->preservedReturnUrl();
        try {
            $actor = $this->authorize(true);
            $days = filter_var($this->request->getPost('isolation_days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 90]]);
            if ($days === false) {
                throw new \InvalidArgumentException('Isolation duration must be between 1 and 90 days.', 422);
            }
            $notes = $this->request->getPost('notes');
            (new IsolationTrackingService())->extendCase(
                $id,
                (int) $actor['id'],
                $days,
                is_string($notes) ? $notes : null,
                (string) ($actor['role'] ?? 'clinic_staff')
            );

            return redirect()->to($returnUrl)->with('success', 'Isolation window updated.');
        } catch (Throwable $e) {
            $message = in_array($e->getCode(), [403, 404, 409, 422], true) || $e instanceof \InvalidArgumentException
                ? $e->getMessage() : 'Could not extend isolation window.';

            return redirect()->to($returnUrl)->with('error', $message);
        }
    }

    public function certificate(int $id)
    {
        $certService = new ClinicCertificateService();
        try {
            $actor = $this->authorize(false, 'clinic.isolation.read');
            $signer = (string) ($actor['name'] ?? $actor['username'] ?? 'University Clinic');
            if ($this->request->getGet('format') === 'print') {
                $data = $certService->buildIsolationClearanceCertificateData($id, $signer);

                return $this->response
                    ->setHeader('Cache-Control', 'private, no-store')
                    ->setBody(view('clinic/certificates/print', $data + [
                        'fallbackFromPdf' => $this->request->getGet('fallback') === '1',
                        'backUrl'         => site_url('/clinic/isolation'),
                    ]));
            }
            $compiled = $certService->compileIsolationClearanceCertificate($id, $signer);

            return ExportPdf::response($this->response, $compiled['pdf'], $compiled['filename']);
        } catch (Throwable $e) {
            $status = in_array($e->getCode(), [403, 404, 409, 422], true) ? $e->getCode() : 503;
            if ($status === 503) {
                \App\Services\Logging\SafeExceptionLogger::log($e, 'clinic.isolation.certificate', [
                    'case_id' => $id,
                ]);
            }
            $message = $status === 503
                ? 'Unable to compile PDF clearance right now. Use the print-friendly clearance slip instead.'
                : $e->getMessage();
            if (\App\Services\ErrorPageRenderer::wantsHtml($this->request)) {
                $options = $status === 503 ? [
                    'heading'        => 'PDF clearance temporarily unavailable',
                    'primaryHref'    => site_url('/clinic/isolation/' . $id . '/certificate?format=print&fallback=1'),
                    'primaryLabel'   => 'Open Print-Friendly Clearance',
                    'secondaryHref'  => site_url('/clinic/isolation'),
                    'secondaryLabel' => 'Back to Isolation Calendar',
                ] : [
                    'primaryHref'  => site_url('/clinic/isolation'),
                    'primaryLabel' => 'Back to Isolation Calendar',
                ];

                return \App\Services\ErrorPageRenderer::htmlResponse($this->response, $status, $message, $options);
            }

            return $this->response->setStatusCode($status)->setBody(esc($message));
        }
    }

    private function wantsJson(): bool
    {
        return $this->request->isAJAX()
            || str_contains(strtolower($this->request->getHeaderLine('Accept')), 'application/json');
    }

    /**
     * Reversibly archive a cleared isolation case.
     */
    public function archive(int $id)
    {
        $reason = trim((string) ($this->request->getPost('reason') ?? ''));
        if ($reason === '') {
            $reason = 'Archived from isolation register';
        }
        try {
            $this->authorize(true, 'archive.manage');
            (new \App\Services\Archive\ArchiveService())->archive('clinic_isolation', $id, $reason);
            $message = 'Isolation case archived reversibly.';
            if ($this->wantsJson()) {
                if ($this->request->getHeaderLine('X-Synapse-Feedback') !== 'toast') {
                    session()->setFlashdata('success', $message);
                }

                return $this->response->setStatusCode(200)
                    ->setHeader('Cache-Control', 'private, no-store')
                    ->setJSON([
                        'success' => true,
                        'message' => $message,
                        'csrf'    => ['name' => csrf_token(), 'hash' => csrf_hash()],
                    ]);
            }

            return redirect()->back()->with('success', $message);
        } catch (Throwable $e) {
            $status = in_array($e->getCode(), [401, 403, 404, 409, 422], true)
                ? (int) $e->getCode()
                : ($e instanceof \InvalidArgumentException ? 422 : 500);
            $message = $status < 500 ? $e->getMessage() : 'Could not archive isolation case.';
            if ($this->wantsJson()) {
                return $this->response->setStatusCode($status)
                    ->setHeader('Cache-Control', 'private, no-store')
                    ->setJSON([
                        'success' => false,
                        'message' => $message,
                        'csrf'    => ['name' => csrf_token(), 'hash' => csrf_hash()],
                    ]);
            }

            return redirect()->back()->with('error', $message);
        }
    }

    /**
     * Restore an archived isolation case.
     */
    public function restore(int $id)
    {
        $reason = trim((string) ($this->request->getPost('reason') ?? ''));
        if ($reason === '') {
            $reason = 'Restored from isolation archive';
        }
        try {
            $this->authorize(true, 'archive.manage');
            (new \App\Services\Archive\ArchiveService())->restore('clinic_isolation', $id, $reason);
            $message = 'Isolation case restored from archive.';
            if ($this->wantsJson()) {
                if ($this->request->getHeaderLine('X-Synapse-Feedback') !== 'toast') {
                    session()->setFlashdata('success', $message);
                }

                return $this->response->setStatusCode(200)
                    ->setHeader('Cache-Control', 'private, no-store')
                    ->setJSON([
                        'success' => true,
                        'message' => $message,
                        'csrf'    => ['name' => csrf_token(), 'hash' => csrf_hash()],
                    ]);
            }

            return redirect()->back()->with('success', $message);
        } catch (Throwable $e) {
            $status = in_array($e->getCode(), [401, 403, 404, 409, 422], true)
                ? (int) $e->getCode()
                : ($e instanceof \InvalidArgumentException ? 422 : 500);
            $message = $status < 500 ? $e->getMessage() : 'Could not restore isolation case.';
            if ($this->wantsJson()) {
                return $this->response->setStatusCode($status)
                    ->setHeader('Cache-Control', 'private, no-store')
                    ->setJSON([
                        'success' => false,
                        'message' => $message,
                        'csrf'    => ['name' => csrf_token(), 'hash' => csrf_hash()],
                    ]);
            }

            return redirect()->back()->with('error', $message);
        }
    }
}
