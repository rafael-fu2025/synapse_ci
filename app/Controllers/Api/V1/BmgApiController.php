<?php

declare(strict_types=1);

namespace App\Controllers\Api\V1;

use App\Services\DashboardCache;
use App\Services\Facilities\BmgRotationService;
use App\Services\Facilities\BmgService;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Database;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Bearer-authenticated mobile field operations API for BMG Facilities.
 * Reuses BmgRotationService and BmgService for RBAC, tenant isolation,
 * optimistic locking, and audit logging.
 */
final class BmgApiController extends ApiV1Controller
{
    private const ONLINE_THRESHOLD_SECONDS = 120;
    private const ACTIVE_BATCH_STATUSES = ['processing', 'awaiting_output', 'curing'];

    public function index(): ResponseInterface
    {
        return $this->run(function (): ResponseInterface {
            $identity = $this->identity();
            $rotation = BmgRotationService::forBearer($identity);
            $units = $rotation->overview();
            $stats = $rotation->statistics();
            $tenantId = (int) ($identity['tenant_id'] ?? 0);
            $now = $this->manilaNow();

            $activeBatchesByUnit = [];
            if ($units !== [] && $tenantId > 0) {
                $unitIds = array_map(static fn (array $item): int => (int) $item['unit']['id'], $units);
                $rows = Database::connect()->table('bmg_batches')
                    ->where('tenant_id', $tenantId)
                    ->whereIn('unit_id', $unitIds)
                    ->whereIn('status', self::ACTIVE_BATCH_STATUSES)
                    ->orderBy('started_at', 'DESC')
                    ->orderBy('id', 'DESC')
                    ->get()
                    ->getResultArray();
                foreach ($rows as $row) {
                    $uid = (int) $row['unit_id'];
                    if (!isset($activeBatchesByUnit[$uid])) {
                        $activeBatchesByUnit[$uid] = $this->presentBatch($row);
                    }
                }
            }

            $onlineCount = 0;
            $presented = [];
            foreach ($units as $item) {
                $uid = (int) $item['unit']['id'];
                $device = $this->presentDevice($item['device'], $now);
                if ($device !== null && $device['is_online']) {
                    $onlineCount++;
                }
                $presented[] = [
                    'unit' => $this->presentUnit($item['unit']),
                    'schedule' => $item['schedule'],
                    'device' => $device,
                    'active_batch' => $activeBatchesByUnit[$uid] ?? null,
                    'hardware_enabled' => (bool) $item['hardware_enabled'],
                ];
            }

            return $this->ok([
                'data' => $presented,
                'meta' => [
                    'stats' => [
                        'total' => (int) ($stats['total'] ?? 0),
                        'active' => (int) ($stats['active'] ?? 0),
                        'maintenance' => (int) ($stats['maintenance'] ?? 0),
                        'bound' => (int) ($stats['bound'] ?? 0),
                        'online' => $onlineCount,
                        'active_batches' => count($activeBatchesByUnit),
                    ],
                    'access' => $this->access($identity),
                    'server_time' => $now->format('Y-m-d H:i:s'),
                ],
            ]);
        });
    }

    public function show(int $id): ResponseInterface
    {
        return $this->run(function () use ($id): ResponseInterface {
            $identity = $this->identity();
            $rotation = BmgRotationService::forBearer($identity);
            $batches = BmgService::forBearer($identity);

            $detail = $rotation->unit($id);
            $batchData = $batches->batchOverview($id);
            $now = $this->manilaNow();

            return $this->ok([
                'data' => [
                    'unit' => $this->presentUnit($detail['unit']),
                    'schedule' => $detail['schedule'],
                    'device' => $this->presentDevice($detail['device'], $now),
                    'hardware_enabled' => (bool) $detail['hardware_enabled'],
                    'active_batch' => $batchData['activeBatch'] !== null ? $this->presentBatch($batchData['activeBatch']) : null,
                    'past_batches' => array_map([$this, 'presentBatch'], array_slice($batchData['pastBatches'], 0, 15)),
                    'commands' => array_map([$this, 'presentCommand'], array_slice($detail['commands'], 0, 15)),
                    'runs' => array_map([$this, 'presentRun'], array_slice($detail['runs'], 0, 15)),
                ],
                'meta' => [
                    'access' => $this->access($identity),
                    'server_time' => $now->format('Y-m-d H:i:s'),
                ],
            ]);
        });
    }

    public function command(int $id): ResponseInterface
    {
        return $this->run(function () use ($id): ResponseInterface {
            $identity = $this->identity();
            $body = $this->jsonBody();
            $payload = array_intersect_key($body, array_flip(['command', 'rotations', 'expected_version']));
            if (($payload['command'] ?? null) === 'stop') {
                unset($payload['rotations']);
            }
            $result = BmgRotationService::forBearer($identity)->command($id, $payload);
            DashboardCache::forget('facilities.dashboard');

            return $this->ok([
                'data' => $result,
                'message' => 'Command #' . $result['command_id'] . ' queued; motor execution is not yet confirmed.',
            ], 201);
        });
    }

    public function saveSchedule(int $id): ResponseInterface
    {
        return $this->run(function () use ($id): ResponseInterface {
            $identity = $this->identity();
            $body = $this->jsonBody();
            $payload = array_intersect_key($body, array_flip(['enabled', 'times', 'rotations', 'pwm', 'expected_version']));
            if (isset($payload['times']) && !is_array($payload['times'])) {
                throw new InvalidArgumentException('times must be a list of HH:MM values.');
            }
            $payload['times'] = array_values(array_filter(
                $payload['times'] ?? [],
                static fn ($time): bool => is_string($time) && trim($time) !== ''
            ));
            $payload['enabled'] ??= false;
            if (($payload['pwm'] ?? null) === '') {
                $payload['pwm'] = null;
            }
            $detail = BmgRotationService::forBearer($identity)->saveSchedule($id, $payload);
            DashboardCache::forget('facilities.dashboard');

            return $this->ok([
                'data' => [
                    'schedule' => $detail['schedule'],
                ],
                'message' => 'Schedule saved. Controller application must be confirmed separately.',
            ]);
        });
    }

    public function startBatch(int $id): ResponseInterface
    {
        return $this->run(function () use ($id): ResponseInterface {
            $identity = $this->identity();
            $body = $this->jsonBody();
            $weight = $this->normalizeWeight($body['input_weight_kg'] ?? null);
            $notes = isset($body['notes']) && is_string($body['notes']) ? $body['notes'] : null;
            $batch = BmgService::forBearer($identity)->createBatch($id, $weight, $notes);
            DashboardCache::forget('facilities.dashboard');

            return $this->ok([
                'data' => $this->presentBatch($batch),
                'message' => 'Batch started. Recording a batch does not start the motor.',
            ], 201);
        });
    }

    public function releaseBatch(int $batchId): ResponseInterface
    {
        return $this->run(function () use ($batchId): ResponseInterface {
            $identity = $this->identity();
            $body = $this->jsonBody();
            $rawOutput = $body['output_weight_kg'] ?? null;
            $output = ($rawOutput === null || (is_string($rawOutput) && trim($rawOutput) === ''))
                ? null
                : $this->normalizeWeight($rawOutput);
            $notes = isset($body['notes']) && is_string($body['notes']) ? $body['notes'] : null;
            $batch = BmgService::forBearer($identity)->releaseBatch($batchId, $output, 'unclassified', $notes);
            DashboardCache::forget('facilities.dashboard');

            return $this->ok([
                'data' => $this->presentBatch($batch),
                'message' => 'Batch completed. This records bookkeeping only, not compost certification or a motor stop.',
            ]);
        });
    }

    public function cancelBatch(int $batchId): ResponseInterface
    {
        return $this->run(function () use ($batchId): ResponseInterface {
            $identity = $this->identity();
            $body = $this->jsonBody();
            $reason = isset($body['reason']) && is_string($body['reason']) ? $body['reason'] : '';
            $batch = BmgService::forBearer($identity)->cancelBatch($batchId, $reason);
            DashboardCache::forget('facilities.dashboard');

            return $this->ok([
                'data' => $this->presentBatch($batch),
                'message' => 'Batch cancelled. Check the controller separately before working on the drum.',
            ]);
        });
    }

    private function access(array $identity): array
    {
        $permissions = is_array($identity['permissions'] ?? null) ? $identity['permissions'] : [];
        $role = (string) ($identity['role'] ?? '');
        $canManage = in_array('facilities.manage', $permissions, true);

        return [
            'can_manage' => $canManage,
            'can_cancel_batch' => $canManage && $role !== 'bmg_intern',
            'can_configure' => $canManage && in_array('facilities.configure', $permissions, true),
            'can_hardware' => in_array('facilities.hardware.manage', $permissions, true),
            'hardware_enabled' => in_array(env('BMG_HARDWARE_ENABLED', false), [true, 'true'], true),
        ];
    }

    private function normalizeWeight(mixed $value): mixed
    {
        if (is_float($value)) {
            return number_format($value, 2, '.', '');
        }
        return $value;
    }

    private function manilaNow(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
    }

    private function presentUnit(array $unit): array
    {
        return [
            'id' => (int) $unit['id'],
            'unit_code' => (string) $unit['unit_code'],
            'name' => (string) $unit['name'],
            'status' => (string) $unit['status'],
            'drum_capacity_kg' => (string) $unit['drum_capacity_kg'],
            'updated_at' => $unit['updated_at'] ?? null,
        ];
    }

    private function presentDevice(?array $device, DateTimeImmutable $now): ?array
    {
        if ($device === null) {
            return null;
        }
        $lastSeen = $device['last_seen_at'] ?? null;
        $secondsAgo = null;
        $isOnline = false;
        if (is_string($lastSeen) && $lastSeen !== '') {
            $parsed = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $lastSeen, new DateTimeZone('Asia/Manila'));
            if ($parsed !== false) {
                $secondsAgo = max(0, $now->getTimestamp() - $parsed->getTimestamp());
                $isOnline = $secondsAgo <= self::ONLINE_THRESHOLD_SECONDS;
            }
        }
        return [
            'id' => (int) $device['id'],
            'chip_mac' => (string) $device['chip_mac'],
            'firmware_version' => $device['firmware_version'] ?? null,
            'status' => (string) $device['status'],
            'last_seen_at' => $lastSeen,
            'seconds_since_seen' => $secondsAgo,
            'is_online' => $isOnline,
            'rtc_valid' => $device['rtc_valid'] ?? null,
            'applied_schedule_version' => $device['applied_schedule_version'] ?? null,
        ];
    }

    private function presentBatch(array $batch): array
    {
        $outputWeight = $batch['output_weight_kg'] ?? $batch['total_output_weight_kg'] ?? null;
        return [
            'id' => (int) $batch['id'],
            'unit_id' => (int) $batch['unit_id'],
            'batch_code' => (string) $batch['batch_code'],
            'status' => (string) $batch['status'],
            'total_input_weight_kg' => (string) $batch['total_input_weight_kg'],
            'total_output_weight_kg' => $outputWeight !== null ? (string) $outputWeight : null,
            'notes' => $batch['notes'] ?? null,
            'started_at' => $batch['started_at'] ?? null,
            'released_at' => $batch['completed_at'] ?? $batch['released_at'] ?? null,
        ];
    }

    private function presentCommand(array $cmd): array
    {
        return [
            'id' => (int) $cmd['id'],
            'command' => (string) $cmd['command'],
            'rotations' => isset($cmd['rotations']) ? (int) $cmd['rotations'] : null,
            'status' => (string) ($cmd['status'] ?? 'pending'),
            'error_message' => $cmd['ack_message'] ?? $cmd['error_message'] ?? null,
            'created_at' => $cmd['created_at'] ?? null,
            'expires_at' => $cmd['expires_at'] ?? null,
            'acknowledged_at' => $cmd['acknowledged_at'] ?? null,
        ];
    }

    private function presentRun(array $run): array
    {
        $rotations = $run['rotations'] ?? $run['rotations_completed'] ?? null;
        return [
            'id' => (int) $run['id'],
            'trigger_type' => (string) ($run['motor_state'] ?? $run['trigger_type'] ?? 'reported'),
            'status' => (string) ($run['status'] ?? $run['motor_state'] ?? 'completed'),
            'rotations_completed' => $rotations !== null ? (int) $rotations : null,
            'occurred_at' => $run['occurred_at'] ?? $run['created_at'] ?? null,
            'error_message' => $run['error_message'] ?? null,
        ];
    }
}
