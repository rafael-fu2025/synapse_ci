<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Libraries\TablePage;
use App\Services\AuthenticatedUser;
use App\Services\DashboardCache;
use App\Services\Facilities\BmgRotationService;
use App\Services\Facilities\BmgService;
use App\Services\Scheduling\SchedulingClock;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class FacilitiesController extends BaseController
{
    private BmgRotationService $rotation;
    private BmgService $batches;

    public function __construct()
    {
        $this->rotation = new BmgRotationService();
        $this->batches = new BmgService();
    }

    public function dashboard()
    {
        return $this->respond(function () {
            $actor = $this->rotation->authorizeRead();
            $tenantId = (int) $actor['tenant_id'];
            $db = \Config\Database::connect();

            $metrics = DashboardCache::remember('facilities.dashboard', DashboardCache::TTL, function () use ($tenantId, $db): array {
                $overview = $this->rotation->overview();
                $stats = $this->rotation->statistics();

                $totalBatches = $db->table('bmg_batches')
                    ->where('tenant_id', $tenantId)->countAllResults();
                $activeBatches = $db->table('bmg_batches')
                    ->where('tenant_id', $tenantId)->whereIn('status', ['processing', 'awaiting_output', 'curing'])->countAllResults();

                $totalWeightRow = $db->table('bmg_batches')
                    ->where('tenant_id', $tenantId)->where('status', 'released')
                    ->selectSum('total_input_weight_kg', 'total_kg')->get()->getRowArray();

                // One bounded range read, bucketed on the Manila business day in PHP:
                // created_at is stored as a UTC instant, so the Manila day is a UTC range.
                $ranges = SchedulingClock::businessDayRanges(7);
                $days = array_map(static fn (string $businessDay): string => date('M j', strtotime($businessDay)), array_keys($ranges));
                $batchRuns = array_fill(0, count($ranges), 0);
                foreach ($db->table('bmg_batches')
                    ->where('tenant_id', $tenantId)
                    ->where('created_at >=', $ranges[array_key_first($ranges)][0])
                    ->where('created_at <', $ranges[array_key_last($ranges)][1])
                    ->select('created_at')->get()->getResultArray() as $batchRow) {
                    $bucket = SchedulingClock::businessDayIndex((string) $batchRow['created_at'], $ranges);
                    if ($bucket !== null) {
                        $batchRuns[$bucket]++;
                    }
                }

                return [
                    'totalUnits'       => $stats['total'],
                    'activeUnits'      => $stats['active'],
                    'maintenanceUnits' => $stats['maintenance'],
                    'boundDevices'     => $stats['bound'],
                    'totalBatches'     => $totalBatches,
                    'activeBatches'    => $activeBatches,
                    'totalTreatedKg'   => (float) ($totalWeightRow['total_kg'] ?? 0),
                    'units'            => $overview,
                    'chartDays'        => $days,
                    'chartSeries'      => $batchRuns,
                ];
            });

            return view('facilities/dashboard', $this->access() + $metrics + [
                'title'       => 'Facilities Dashboard',
                'pageTitle'   => 'Facilities & BMG Dashboard',
                'user'        => $actor,
                'breadcrumbs' => [
                    ['label' => 'Facilities', 'url' => site_url('/facilities/dashboard')],
                    ['label' => 'Dashboard', 'url' => ''],
                ],
            ]);
        });
    }

    public function index()
    {
        return $this->respond(function () {
            $archived = $this->request->getGet('view') === 'archived';
            $listing = $this->rotation->listing($this->request->getGet(), $archived);
            return view('facilities/index', $this->access() + $listing + [
                'title' => 'Drum Rotation',
                'pageTitle' => 'Drum Rotation', 'archivedView' => $archived,
                'openCreate' => !$archived && $this->request->getGet('create') === '1',
            ]);
        });
    }

    public function unitView(int $id)
    {
        return $this->respond(function () use ($id) {
            $query = $this->request->getGet();
            return view('facilities/unit_detail', $this->rotation->unitPage($id, $query)
                + $this->batches->batchOverviewPage($id, $query) + $this->access()
                + ['title' => 'Drum Operations', 'pageTitle' => 'Drum Operations']);
        });
    }

    public function storeUnit()
    {
        return $this->respond(function () {
            $result = $this->rotation->saveUnit(null, $this->input(['unit_code', 'name', 'status', 'drum_capacity_kg']));
            return $this->success('Drum created. Automated operation remains disabled.', (int) $result['unit']['id'], 'list');
        });
    }

    public function updateUnit(int $id)
    {
        return $this->respond(function () use ($id) {
            $this->rotation->saveUnit($id, $this->input(['unit_code', 'name', 'status', 'drum_capacity_kg', 'expected_version']));
            return $this->success('Drum settings saved. Availability does not confirm physical motor state.', $id);
        });
    }

    public function archiveUnit(int $id)
    {
        return $this->respond(function () use ($id) {
            $this->rotation->archiveUnit($id, $this->input(['expected_version', 'retirement_confirmed']));
            return $this->success('Drum archived. History is retained, controller credentials revoked and saved schedule intent disabled. This does not confirm a physical motor stop.', 0, 'none');
        });
    }

    public function restoreUnit(int $id)
    {
        return $this->respond(function () use ($id) {
            $this->rotation->restoreUnit($id, $this->input(['expected_version']));
            return $this->success('Drum restored offline. Review its setup and register a controller again before operation.', $id, 'list');
        });
    }

    public function saveSchedule(int $id)
    {
        return $this->respond(function () use ($id) {
            $data = $this->input(['times', 'rotations', 'pwm', 'enabled', 'expected_version']);
            if (isset($data['times']) && !is_array($data['times'])) { throw new InvalidArgumentException('Schedule times must be a list.'); }
            $data['times'] = array_values(array_filter($data['times'] ?? [], static fn ($time): bool => $time !== ''));
            $data['enabled'] ??= false;
            if (($data['pwm'] ?? null) === '') { $data['pwm'] = null; }
            $this->rotation->saveSchedule($id, $data);
            return $this->success('Schedule saved. Controller application must be confirmed separately.', $id);
        });
    }

    public function registerDevice(int $id)
    {
        return $this->respond(function () use ($id) {
            $input = $this->input(['chip_mac', 'device_id', 'expected_version']);
            if ($this->json() && (!isset($input['device_id']) || $input['device_id'] === '') && is_string($input['chip_mac'] ?? null)) {
                $bound = $this->rotation->unit($id)['device'] ?? null;
                if (is_array($bound) && isset($bound['id'], $bound['chip_mac'])
                    && strtolower((string) $bound['chip_mac']) === strtolower(trim($input['chip_mac']))) {
                    $input['device_id'] = (int) $bound['id'];
                }
            }
            $token = $this->rotation->registerDevice($id, $input);
            DashboardCache::forget('facilities.dashboard');
            // Never redirect or flash credentials: this no-store response is their only disclosure.
            $this->response->setHeader('Referrer-Policy', 'no-referrer')
                ->setHeader('X-Robots-Tag', 'noindex, nofollow')
                ->setHeader('Pragma', 'no-cache');
            if ($this->json()) {
                return $this->response->setJSON([
                    'success' => true,
                    'device_id' => $token['device_id'],
                    'unit_id' => $token['unit_id'],
                    'chip_mac' => strtolower(trim((string) ($input['chip_mac'] ?? ''))),
                    'token' => $token['token'],
                    'schedule_version' => $token['schedule_version'],
                    'csrf' => ['name' => csrf_token(), 'hash' => csrf_hash()],
                ]);
            }
            return view('facilities/device_token', ['tokenResult' => $token, 'title' => 'Controller Credential']);
        });
    }

    public function revokeDevice(int $id)
    {
        return $this->respond(function () use ($id) {
            $result = $this->rotation->revokeDevice($id, $this->request->getPost('expected_version'));
            return $this->success('Controller credential revoked. This is not proof that its motor has stopped.', (int) ($result['unit_id'] ?? 0));
        });
    }

    public function command(int $id)
    {
        return $this->respond(function () use ($id) {
            $result = $this->rotation->command($id, $this->input(['command', 'rotations', 'expected_version']));
            return $this->success('Command #' . $result['command_id'] . ' queued; motor execution is not yet confirmed.', $id);
        });
    }

    public function startBatch(int $id)
    {
        return $this->respond(function () use ($id) {
            $this->batches->createBatch($id, $this->request->getPost('input_weight_kg'), $this->optionalText('notes'));
            return $this->success('Batch started. Recording a batch does not start the motor.', $id);
        });
    }

    public function releaseBatch(int $id)
    {
        return $this->respond(function () use ($id) {
            $batch = $this->batches->releaseBatch($id, $this->request->getPost('output_weight_kg'), 'unclassified', $this->optionalText('release_notes'));
            return $this->success('Batch completed. This records bookkeeping only, not compost certification or a motor stop.', (int) $batch['unit_id']);
        });
    }

    public function cancelBatch(int $id)
    {
        return $this->respond(function () use ($id) {
            $batch = $this->batches->cancelBatch($id, $this->optionalText('reason') ?? '');
            return $this->success('Batch cancelled. Check the controller separately before working on the drum.', (int) $batch['unit_id']);
        });
    }

    private function access(): array
    {
        $actor = (new AuthenticatedUser())->current();
        $permissions = $actor['permissions'] ?? [];
        return [
            'canManage' => in_array('facilities.manage', $permissions, true),
            'canCancelBatch' => in_array('facilities.manage', $permissions, true) && (($actor['role'] ?? '') !== 'bmg_intern'),
            'canConfigure' => in_array('facilities.configure', $permissions, true) && in_array('facilities.manage', $permissions, true),
            'canUsb' => array_diff(['facilities.read', 'facilities.manage', 'facilities.configure'], $permissions) === [],
                        'canHardware' => in_array('facilities.hardware.manage', $permissions, true),
            'hardwareEnabled' => in_array(env('BMG_HARDWARE_ENABLED', false), [true, 'true'], true),
        ];
    }

    private function input(array $keys): array
    {
        $post = $this->request->getPost();
        return array_intersect_key(is_array($post) ? $post : [], array_flip($keys));
    }

    private function optionalText(string $key): ?string
    {
        $value = $this->request->getPost($key);
        if ($value !== null && !is_string($value)) { throw new InvalidArgumentException('Invalid ' . $key . '.'); }
        return $value;
    }

    private function success(string $message, int $unit, string $scope = 'unit')
    {
        DashboardCache::forget('facilities.dashboard');
        $listOwner = $scope === 'list' && $this->request->getHeaderLine('X-Synapse-Refresh-Owner') === 'facilities.list';
        $target = site_url($listOwner || $unit < 1 ? '/facilities' : '/facilities/unit/' . $unit);
        if ($scope === 'unit' && $unit > 0) { $target = $this->unitHistoryTarget($unit, $target); }
        if ($this->json()) {
            $payload = ['success' => true, 'message' => $message, 'redirect' => $target,
                'csrf' => ['name' => csrf_token(), 'hash' => csrf_hash()]];
            $refresh = $this->successRefresh($unit, $scope, $target);
            if ($refresh !== null) { $payload['refresh'] = $refresh; }
            return $this->response->setJSON($payload);
        }
        return redirect()->to($target)->with('success', $message)->setHeader('Cache-Control', 'private, no-store');
    }

    /**
     * A refresh hint may retain this unit's read cursors, never its authority or
     * a foreign destination. Invalid hints must not turn a committed write into an error.
     */
    private function unitHistoryTarget(int $unit, string $target): string
    {
        if ($this->request->getHeaderLine('X-Synapse-Refresh-Owner') !== 'facilities.unit.' . $unit) {
            return $target;
        }
        $hint = $this->request->getHeaderLine('X-Synapse-Refresh-Url');
        if ($hint === '' || strlen($hint) > 4096 || preg_match('/[\x00-\x20\x7F]/', $hint)) { return $target; }
        $source = parse_url($hint);
        $expected = parse_url($target);
        if (!is_array($source) || !is_array($expected) || isset($source['user']) || isset($source['pass'])
            || isset($source['fragment'])
            || strtolower($source['scheme'] ?? '') !== strtolower($expected['scheme'] ?? '')
            || strtolower($source['host'] ?? '') !== strtolower($expected['host'] ?? '')
            || ($source['port'] ?? (strtolower($source['scheme'] ?? '') === 'https' ? 443 : 80))
                !== ($expected['port'] ?? (strtolower($expected['scheme'] ?? '') === 'https' ? 443 : 80))
            || ($source['path'] ?? '') !== ($expected['path'] ?? '')) {
            return $target;
        }
        parse_str($source['query'] ?? '', $query);
        $query = array_intersect_key($query, array_flip([
            'commands_page', 'commands_per_page', 'runs_page', 'runs_per_page', 'batches_page', 'batches_per_page',
        ]));
        if ($query === []) { return $target; }
        $cursors = [];
        try {
            foreach (['commands' => 20, 'runs' => 20, 'batches' => 50] as $kind => $default) {
                $page = TablePage::forList($query, $kind . '_page', $kind . '_per_page', $default);
                $cursors[$kind . '_page'] = $page->page;
                $cursors[$kind . '_per_page'] = $page->perPage;
            }
        } catch (InvalidArgumentException) {
            return $target;
        }
        return $target . '?' . http_build_query($cursors, '', '&', PHP_QUERY_RFC3986);
    }

    private function successRefresh(int $unit, string $scope, string $target): ?array
    {
        if ($scope === 'list') {
            $owner = 'facilities.list';
            if (!config(\Config\RefreshRegions::class)->enables($owner)) { return null; }
            return $this->request->getHeaderLine('X-Synapse-Refresh-Owner') === $owner
                ? $this->refreshRegions($owner, ['stats', 'units'])
                : ($unit > 0 ? $this->refreshNavigation($target) : null);
        }
        if ($scope !== 'unit' || $unit < 1) { return null; }

        $owner = 'facilities.unit.' . $unit;
        if (!config(\Config\RefreshRegions::class)->enables($owner)) { return null; }
        return $this->refreshRegions($owner, ['unit'], $target);
    }

    private function respond(callable $operation)
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        try { return $operation(); }
        catch (Throwable $error) {
            $status = $error instanceof InvalidArgumentException ? 422
                : ($error instanceof RuntimeException && in_array($error->getCode(), [401, 403, 404, 409, 422], true) ? $error->getCode() : 503);
            if ($status === 503) { log_message('error', 'BMG operation failed: {exception}', ['exception' => $error]); }
            $message = $status === 503 ? 'Drum operations are temporarily unavailable. Please retry or contact support.' : $error->getMessage();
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

    private function json(): bool
    {
        return $this->request->isAJAX() || str_contains(strtolower($this->request->getHeaderLine('Accept')), 'json');
    }
}
