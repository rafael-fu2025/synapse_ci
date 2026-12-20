<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Filters\WebCsrfFilter;
use App\Services\Directory\MisSyncService;
use App\Services\Directory\MisPeopleSyncService;
use App\Services\Realtime\Channel;
use App\Services\Realtime\Publisher;
use Config\Realtime;
use RuntimeException;
use Throwable;

final class MisSyncController extends BaseController
{
    public function index()
    {
        if (strtoupper($this->request->getMethod()) !== 'GET') { return $this->methodNotAllowed('GET'); }
        return $this->respond(function () {
            $status = (new MisSyncService())->status();
            if (str_contains(strtolower($this->request->getHeaderLine('Accept')), 'json')) {
                return $this->response->setJSON(['catalogs' => $status['catalogs'],
                    'lastSync' => $status['lastSync'] === null ? null : ['occurred_at' => $status['lastSync']['occurred_at']]]);
            }
            return view('admin/mis_sync', $status + [
                'title'        => 'MIS Reference Synchronization',
                'peopleStatus' => (new MisPeopleSyncService())->status(),
                'breadcrumbs'  => [
                    ['label' => 'Administration', 'url' => ''],
                    ['label' => 'MIS Synchronization', 'url' => ''],
                ],
            ]);
        });
    }

    public function peopleStatus()
    {
        if (strtoupper($this->request->getMethod()) !== 'GET') { return $this->methodNotAllowed('GET'); }
        return $this->respond(fn () => $this->response->setJSON((new MisPeopleSyncService())->status()), true);
    }

    public function people()
    {
        return $this->runSync(true);
    }

    public function sync()
    {
        return $this->runSync(false);
    }

    private function runSync(bool $people)
    {
        if (strtoupper($this->request->getMethod()) !== 'POST') { return $this->methodNotAllowed('POST'); }
        // Reuses the request-scoped verification marker when the parent web_csrf filter already ran.
        if (($denied = (new WebCsrfFilter())->before($this->request)) !== null) { return $denied; }
        return $this->respond(function () use ($people) {
            if ($people && function_exists('set_time_limit')) {
                @set_time_limit(300);
            }
            $progressId = $this->request->getPost('progress_id');
            if ($progressId !== null && $progressId !== ''
                && (!is_string($progressId) || preg_match('/\A[A-Za-z0-9_-]{16,64}\z/D', $progressId) !== 1)) {
                return $this->response->setStatusCode(400)->setJSON(['success' => false,
                    'message' => 'Invalid synchronization progress ID.',
                    'csrf' => ['name' => csrf_token(), 'hash' => csrf_hash()]]);
            }
            $service = $people ? new MisPeopleSyncService() : new MisSyncService();
            $action = $people ? 'people' : 'references';
            $progress = null;
            if (is_string($progressId) && $progressId !== '') {
                $actor = $service->actor();
                $channel = Channel::user($actor['branch_id'], $actor['id']);
                // Isolate transport settings and failure state to this synchronization request.
                try {
                    $config = clone config(Realtime::class);
                    $config->publishTimeout = min($config->publishTimeout, 0.25);
                    $publisher = new Publisher($config);
                    $failed = false;
                    $progress = static function (array $stage) use ($publisher, $channel, $progressId, $action, &$failed): void {
                        if ($failed) { return; }
                        try {
                            $failed = !$publisher->publish($channel, 'mis.sync.progress', ['progress_id' => $progressId,
                                'action' => $action, 'percent' => $stage['percent'], 'message' => $stage['message']]);
                        } catch (Throwable $error) {
                            \App\Services\Logging\SafeExceptionLogger::log($error, 'mis.sync.progress_publish', [
                                'action' => $action,
                            ], 'warning');
                            $failed = true;
                        }
                    };
                } catch (Throwable $error) {
                    // Realtime availability must not prevent an authorized synchronization.
                    \App\Services\Logging\SafeExceptionLogger::log($error, 'mis.sync.realtime_setup', [
                        'action' => $action,
                    ], 'warning');
                }
            }
            if ($this->json() && session_status() === PHP_SESSION_ACTIVE) {
                // Release the session lock before the potentially multi-minute MIS HTTP sync so
                // concurrent tabs and progress polling remain responsive.
                @session_write_close();
            }
            $result = $service->sync($progress);
            $message = $people ? 'MIS people directory synchronized. No accounts, roles or clinical records were changed.' : 'MIS reference catalogs synchronized.';
            if ($this->json()) {
                return $this->response->setJSON(['success' => true, 'message' => $message,
                    'result' => $result, 'csrf' => ['name' => csrf_token(), 'hash' => csrf_hash()]]);
            }
            session()->setFlashdata('success', $message);
            return redirect()->to(site_url('admin/mis-sync'))->setHeader('Cache-Control', 'private, no-store');
        }, $people);
    }

    private function methodNotAllowed(string $method)
    {
        if (\App\Services\ErrorPageRenderer::wantsHtml($this->request)) {
            return \App\Services\ErrorPageRenderer::htmlResponse(
                $this->response->setHeader('Allow', $method),
                405,
                'Method not allowed.'
            );
        }
        return $this->response->setStatusCode(405)->setHeader('Allow', $method)
            ->setHeader('Cache-Control', 'private, no-store')->setBody('Method not allowed.');
    }

    private function json(): bool
    {
        return $this->request->isAJAX() || str_contains(strtolower($this->request->getHeaderLine('Accept')), 'json');
    }

    private function respond(callable $operation, bool $people = false)
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        try { return $operation(); }
        catch (Throwable $error) {
            $status = $error instanceof RuntimeException && in_array($error->getCode(), [401, 403, 503], true)
                ? $error->getCode() : 503;
            $label = $people ? 'MIS people directory synchronization' : 'MIS reference synchronization';
            $rollback = $people ? 'No people were changed.' : 'No synchronization was committed.';
            $message = match ($status) {
                401 => 'Please sign in to continue.',
                403 => $label . ' is not permitted. Reload or sign in again.',
                default => $label . ' is unavailable or incomplete. ' . $rollback,
            };
            // Never log the exception: upstream errors can contain API keys or raw payloads.
            $this->response->setStatusCode($status);
            if ($this->json()) {
                return $this->response->setJSON(['success' => false, 'message' => $message,
                    'csrf' => ['name' => csrf_token(), 'hash' => csrf_hash()]]);
            }
            if (\App\Services\ErrorPageRenderer::wantsHtml($this->request)) {
                return \App\Services\ErrorPageRenderer::htmlResponse($this->response, $status, $message);
            }
            return $this->response->setContentType('text/plain')->setBody($message);
        }
    }
}
