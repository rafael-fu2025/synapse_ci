<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\TeamAccess;
use App\Services\TeamTaskService;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Throwable;

final class TeamsController extends BaseController
{
    private const STATUSES = ['todo' => 'To do', 'in_progress' => 'In progress', 'blocked' => 'Blocked', 'done' => 'Done'];
    private const PRIORITIES = ['low' => 'Low', 'normal' => 'Normal', 'high' => 'High'];

    private const FILTER_KEYS = ['mine', 'q', 'status', 'priority', 'page', 'archived', 'assignee', 'creator', 'due', 'sort'];

    public function index(string $unit)
    {
        return $this->respond(function () use ($unit) {
            $filters = array_intersect_key($this->request->getGet(), array_flip(self::FILTER_KEYS));
            $service = new TeamTaskService();
            $contextCheck = $service->context($unit);
            $actor = $contextCheck['actor'] ?? [];
            $canViewArchived = TeamAccess::canViewArchived($unit, $actor);
            $canArchive = TeamAccess::canArchive($unit, $actor);
            // Deny rather than silently downgrading: a member who asks for the archive view
            // should be told they cannot see it, not handed the live board instead.
            if (($filters['archived'] ?? '') === '1' && !$canViewArchived) {
                throw new RuntimeException('You cannot view archived team tasks.', 403);
            }
            $archivedMode = ($filters['archived'] ?? '') === '1';
            $mode = $archivedMode ? 'list' : ($this->request->getGet('view') ?? 'board');
            if (!in_array($mode, ['board', 'list'], true)) { throw new RuntimeException('Invalid task view.', 422); }

            $data = $mode === 'board' ? $service->boardColumns($unit, $filters) : $service->listing($unit, $filters);
            $filters += ['mine' => '', 'q' => '', 'status' => '', 'priority' => '', 'archived' => '',
                'assignee' => '', 'creator' => '', 'due' => '', 'sort' => 'newest'];

            $data['memberNames'] = array_column($data['members'], 'name', 'id');
            $assigneeIds = [];
            if ($mode === 'board') {
                foreach ($data['columns'] as &$column) {
                    foreach ($column['tasks'] as &$task) {
                        $task['canEdit'] = $service->canEdit($task, $data['actor']);
                        $task['canEditAuthority'] = $service->canEditAuthority($task, $data['actor']);
                        if (!empty($task['assignee_user_id'])) {
                            $assigneeIds[] = (int) $task['assignee_user_id'];
                        }
                    }
                    unset($task);
                }
                unset($column);
            } else {
                foreach ($data['tasks'] as &$task) {
                    $task['canEdit'] = $service->canEdit($task, $data['actor']);
                    $task['canEditAuthority'] = $service->canEditAuthority($task, $data['actor']);
                    if (!empty($task['assignee_user_id'])) {
                        $assigneeIds[] = (int) $task['assignee_user_id'];
                    }
                }
                unset($task);
            }
            $assigneeIds = array_values(array_unique($assigneeIds));
            $data['memberPhotos'] = (new TeamAccess())->memberPhotos($unit, $data['actor'], $assigneeIds);

            return view('teams/index', $data + $this->shared($unit) + [
                'filters'         => $filters,
                'mode'            => $mode,
                'archivedMode'    => $archivedMode,
                'canArchive'      => $canArchive,
                'canViewArchived' => $canViewArchived,
                'today'           => (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d'),
                'chatUnread'      => (new \App\Services\TeamChatService())->unreadCount($unit),
                'title'           => ucfirst($unit) . ' Teams',
            ]);
        });
    }

    /**
     * CSV export of every task matching the current filters, not just the visible page.
     *
     * Values are neutralised against spreadsheet formula injection: a leading =, +, -,
     * @, tab or CR is prefixed with a single quote so Excel/Sheets treat it as text.
     */
    public function export(string $unit)
    {
        return $this->respond(function () use ($unit) {
            $filters = array_intersect_key($this->request->getGet(), array_flip(self::FILTER_KEYS));
            $service = new TeamTaskService();
            $contextCheck = $service->context($unit);
            if (($filters['archived'] ?? '') === '1' && !TeamAccess::canViewArchived($unit, $contextCheck['actor'] ?? [])) {
                throw new RuntimeException('You cannot export archived team tasks.', 403);
            }
            $result = $service->exportRows($unit, $filters);
            $memberNames = array_column($result['members'], 'name', 'id');

            $handle = fopen('php://temp', 'r+');
            fputcsv($handle, ['ID', 'Title', 'Description', 'Status', 'Priority', 'Assigned to', 'Due date', 'Created by', 'Checklist', 'Created at', 'Updated at']);
            foreach ($result['rows'] as $task) {
                $checklist = is_array($task['checklist']) ? $task['checklist'] : [];
                fputcsv($handle, array_map([self::class, 'csvSafe'], [
                    (string) $task['id'],
                    (string) $task['title'],
                    (string) $task['description'],
                    self::STATUSES[$task['status']] ?? (string) $task['status'],
                    self::PRIORITIES[$task['priority']] ?? (string) $task['priority'],
                    $memberNames[$task['assignee_user_id']] ?? ($task['assignee_user_id'] ? 'Former member' : 'Unassigned'),
                    (string) ($task['due_date'] ?? ''),
                    $memberNames[$task['created_by_user_id']] ?? 'Former member',
                    implode(' | ', array_map(
                        static fn (array $item): string => ($item['done'] ? '[x] ' : '[ ] ') . $item['text'],
                        $checklist
                    )),
                    (string) $task['created_at'],
                    (string) $task['updated_at'],
                ]));
            }
            rewind($handle);
            $csv = (string) stream_get_contents($handle);
            fclose($handle);

            $response = $this->response
                ->setHeader('Content-Type', 'text/csv; charset=utf-8')
                ->setHeader('Content-Disposition', 'attachment; filename="' . $unit . '-team-tasks-' . date('Ymd-His') . '.csv"')
                ->setHeader('X-Content-Type-Options', 'nosniff')
                ->setHeader('X-Export-Count', (string) count($result['rows']))
                ->setHeader('X-Export-Total', (string) $result['total']);
            if ($result['truncated']) {
                $response->setHeader('X-Export-Truncated', 'true');
            }

            return $response->setBody($csv);
        });
    }

    private static function csvSafe(string $value): string
    {
        return $value !== '' && str_contains("=+-@\t\r", $value[0]) ? "'" . $value : $value;
    }

    /**
     * One page of a single board column, used by the per-column "Show more" control.
     * Returns rendered card markup so the board and this endpoint cannot drift apart.
     */
    public function column(string $unit)
    {
        return $this->respond(function () use ($unit) {
            $get = $this->request->getGet();
            $filters = array_intersect_key($get, array_flip(self::FILTER_KEYS));
            $service = new TeamTaskService();
            $context = $service->context($unit);
            if (($filters['archived'] ?? '') === '1' && !TeamAccess::canViewArchived($unit, $context['actor'] ?? [])) {
                throw new RuntimeException('You cannot view archived team tasks.', 403);
            }
            $status = (string) ($get['status'] ?? '');
            $offset = (int) ($get['offset'] ?? 0);
            $page = $service->boardColumnPage($unit, $status, $offset, $filters);

            $memberNames = array_column($context['members'], 'name', 'id');
            $assigneeIds = array_values(array_filter(array_column($page['tasks'], 'assignee_user_id')));
            $memberPhotos = (new \App\Services\TeamAccess())->memberPhotos($unit, $context['actor'], $assigneeIds);
            foreach ($page['tasks'] as &$task) {
                $task['canEdit'] = $service->canEdit($task, $context['actor']);
                $task['canEditAuthority'] = $service->canEditAuthority($task, $context['actor']);
            }
            unset($task);

            $html = '';
            foreach ($page['tasks'] as $task) {
                $html .= view('teams/_task_card', [
                    'task' => $task,
                    'priorities' => self::PRIORITIES,
                    'memberNames' => $memberNames,
                    'memberPhotos' => $memberPhotos,
                    'baseUrl' => site_url($unit . '/teams'),
                    'today' => (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d'),
                    'avatarTone' => self::avatarTone(...),
                    'initialsOf' => self::initialsOf(...),
                    'memberAvatarHtml' => self::memberAvatarHtml($memberPhotos),
                ], ['saveData' => false]);
            }

            return $this->response->setJSON([
                'success' => true,
                'status' => $status,
                'html' => $html,
                'shown' => $page['shown'],
                'total' => $page['total'],
                'offset' => $page['offset'] + $page['shown'],
                'hasMore' => $page['hasMore'],
            ]);
        });
    }

    private static function avatarTone(int|string $seed): string
    {
        $tones = ['maroon', 'emerald', 'sky', 'amber', 'slate'];
        return $tones[abs(crc32((string) $seed)) % count($tones)];
    }

    private static function initialsOf(string $name): string
    {
        $letters = '';
        foreach (preg_split('/\s+/', trim($name)) ?: [] as $part) {
            if ($part === '') { continue; }
            $letters .= mb_strtoupper(mb_substr($part, 0, 1));
            if (mb_strlen($letters) >= 2) { break; }
        }
        return $letters !== '' ? $letters : 'TM';
    }

    private static function memberAvatarHtml(array $memberPhotos): callable
    {
        return static function (?int $userId, string $initials, string $name = '') use ($memberPhotos): string {
            $url = $userId ? ($memberPhotos[$userId] ?? null) : null;
            if ($url !== null && $url !== '') {
                return \App\Services\ProfileAvatar::contentHtml(
                    $url,
                    $initials,
                    $name !== '' ? ['name' => $name] : ['avatar_initials' => $initials]
                );
            }
            return esc($initials);
        };
    }

    public function create(string $unit)
    {
        return $this->respond(function () use ($unit) {
            $service = new TeamTaskService();
            $context = $service->context($unit);
            $status = (string) ($this->request->getGet('status') ?? '');
            $dueDate = (string) ($this->request->getGet('due_date') ?? '');
            $duplicateId = (int) ($this->request->getGet('duplicate') ?? 0);
            $prefill = null;
            if ($duplicateId > 0) {
                try {
                    $source = $service->detail($unit, $duplicateId);
                    $allowedPriorities = $context['allowedPriorities'] ?? array_keys(self::PRIORITIES);
                    $copiedPriority = (string) ($source['priority'] ?? 'normal');
                    if (!in_array($copiedPriority, $allowedPriorities, true)) {
                        $copiedPriority = end($allowedPriorities) ?: 'normal';
                    }
                    $prefill = [
                        'title' => $source['title'],
                        'description' => $source['description'],
                        'priority' => $copiedPriority,
                        'checklist' => $source['checklist'],
                        'status' => 'todo',
                        'assignee_user_id' => null,
                        'due_date' => null,
                    ];
                } catch (Throwable $error) {
                    // A duplicate of a task the actor cannot read simply opens a blank form.
                    $prefill = null;
                }
            }
            return view('teams/form', $context + $this->shared($unit) + [
                'task' => $prefill, 'title' => 'New team task', 'formAction' => site_url($unit . '/teams/store'),
                'cancelUrl' => site_url($unit . '/teams'), 'formModalPage' => true,
                'isEdit' => false,
                'presetStatus' => in_array($status, array_keys(self::STATUSES), true) ? $status : null,
                'presetDueDate' => preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $dueDate) === 1 ? $dueDate : null,
                'canEditAuthority' => true,
                'assignableMembers' => $this->assignableMembers($unit, $context),
            ]);
        });
    }

    public function show(string $unit, int $id)
    {
        return $this->respond(function () use ($unit, $id) {
            $service = new TeamTaskService();
            $context = $service->context($unit);
            try { $task = $service->detailPage($unit, $id, $this->request->getGet()); }
            catch (\InvalidArgumentException $e) { throw new RuntimeException($e->getMessage(), 422, $e); }
            $actor = $context['actor'] ?? [];
            $task['canEditAuthority'] = $service->canEditAuthority($task, $actor);
            $canArchive = TeamAccess::canArchive($unit, $actor);

            $extraIds = array_merge(
                $task['assignee_user_id'] ? [(int) $task['assignee_user_id']] : [],
                array_column($task['comments'] ?? [], 'actor_user_id')
            );
            return view('teams/show', $context + $this->shared($unit) + [
                'task' => $task, 'title' => 'Team task #' . $id,
                'canArchive' => $canArchive,
                'memberNames' => array_column($context['members'], 'name', 'id'),
                'memberPhotos' => (new TeamAccess())->memberPhotos($unit, $context['actor'], $extraIds),
                'cancelUrl' => site_url($unit . '/teams'), 'formModalPage' => true,
                'today' => (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d'),
            ]);
        });
    }

    public function edit(string $unit, int $id)
    {
        return $this->respond(function () use ($unit, $id) {
            $service = new TeamTaskService();
            $context = $service->context($unit);
            $task = $service->detail($unit, $id);
            if (!$task['canEdit']) { throw new RuntimeException('You cannot edit this task.', 403); }
            return view('teams/form', $context + $this->shared($unit) + [
                'task' => $task, 'title' => 'Edit team task #' . $id,
                'formAction' => site_url($unit . '/teams/' . $id . '/update'),
                'cancelUrl' => site_url($unit . '/teams'), 'formModalPage' => true,
                'isEdit' => true,
                'presetStatus' => null,
                'presetDueDate' => null,
                'canEditAuthority' => $service->canEditAuthority($task, $context['actor']),
                'assignableMembers' => $this->assignableMembers($unit, $context),
            ]);
        });
    }

    /**
     * Members the actor may assign to: their own tier or below, never upward.
     * A trainee therefore sees only themselves in the assignee picker.
     *
     * @return list<array{id:int,name:string,role:string,tier:string}>
     */
    private function assignableMembers(string $unit, array $context): array
    {
        $actor = $context['actor'];
        $actorRole = (string) $actor['role'];
        $actorId = (int) $actor['id'];
        return array_values(array_filter(
            $context['members'],
            static fn (array $member): bool => \App\Services\TeamCapabilities::canAssignTo(
                $unit,
                $actorRole,
                $actorId,
                (int) $member['id'],
                (string) $member['role']
            )
        ));
    }

    public function store(string $unit)
    {
        return $this->respond(function () use ($unit) {
            (new TeamTaskService())->create($unit, $this->request->getPost());
            return $this->success('Team task created.', $unit);
        });
    }

    public function update(string $unit, int $id)
    {
        return $this->respond(function () use ($unit, $id) {
            (new TeamTaskService())->update($unit, $id, $this->request->getPost());
            return $this->success('Team task updated.', $unit);
        });
    }

    public function move(string $unit, int $id)
    {
        return $this->respond(function () use ($unit, $id) {
            (new TeamTaskService())->move($unit, $id, $this->request->getPost());
            return $this->success('Task status updated.', $unit);
        });
    }

    public function comment(string $unit, int $id)
    {
        return $this->respond(function () use ($unit, $id) {
            (new TeamTaskService())->comment($unit, $id, $this->request->getPost());
            return $this->success('Comment added.', $unit, $id);
        });
    }

    /**
     * Reversibly archive a completed team task.
     */
    public function archive(string $unit, int $id)
    {
        return $this->respond(function () use ($unit, $id) {
            $actor = (new TeamTaskService())->context($unit)['actor'];
            $this->assertMayArchive($unit, $actor);
            $db = \Config\Database::connect();
            $row = $db->table('team_tasks')
                ->where('tenant_id', (int) $actor['tenant_id'])
                ->where('unit', $unit)
                ->where('id', $id)
                ->get()
                ->getRowArray();
            if ($row === null) {
                throw new RuntimeException('Task not found.', 404);
            }
            $reason = trim((string) ($this->request->getPost('reason') ?? ''));
            if ($reason === '') {
                $reason = 'Archived from ' . $unit . ' team workspace';
            }
            (new \App\Services\Archive\ArchiveService($db))->archive('team_task', $id, $reason);

            return $this->success('Team task archived reversibly.', $unit);
        });
    }

    /**
     * Restore a previously archived team task.
     */
    public function restore(string $unit, int $id)
    {
        return $this->respond(function () use ($unit, $id) {
            $actor = (new TeamTaskService())->context($unit)['actor'];
            $this->assertMayArchive($unit, $actor);
            $db = \Config\Database::connect();
            $row = $db->table('team_tasks')
                ->where('tenant_id', (int) $actor['tenant_id'])
                ->where('unit', $unit)
                ->where('id', $id)
                ->get()
                ->getRowArray();
            if ($row === null) {
                throw new RuntimeException('Task not found.', 404);
            }
            $reason = trim((string) ($this->request->getPost('reason') ?? ''));
            if ($reason === '') {
                $reason = 'Restored from ' . $unit . ' team archive';
            }
            (new \App\Services\Archive\ArchiveService($db))->restore('team_task', $id, $reason);

            return $this->success('Team task restored from archive.', $unit, $id);
        });
    }

    /**
     * Enforces in the controller the same archive scope the view uses to render its
     * buttons. WebAccessFilter and ArchiveService already require `archive.manage`;
     * this makes the team surface self-consistent rather than depending on an external
     * filter regex, and keeps the bearer API from inheriting a weaker path.
     */
    private function assertMayArchive(string $unit, array $actor): void
    {
        if (!TeamAccess::canArchive($unit, $actor)) {
            throw new RuntimeException('You cannot archive or restore team tasks.', 403);
        }
    }

    /** Serve a unit-member avatar photo scoped to the active tenant and team unit. */
    public function memberPhoto(string $unit, int $userId)
    {
        $this->response->setHeader('Cache-Control', 'no-store, private');
        try {
            $access = new \App\Services\TeamAccess();
            $context = $access->context($unit);
            $target = $access->memberPhotoTarget($unit, $context['actor'], $userId);
            if ($target === null) {
                return $this->response->setStatusCode(404)->setBody('Photo unavailable.');
            }
            $photos = new \App\Services\ProfilePhotoService();
            $bytes = $target['person_id'] > 0
                ? @file_get_contents($photos->path($target['tenant_id'], $target['person_id']))
                : false;
            $type = 'image/webp';
            if ($bytes === false) {
                $bytes = \App\Services\ProfileAvatar::svg($target['person']);
                $type = 'image/svg+xml';
            }
            return $this->response->setHeader('Content-Type', $type)
                ->setHeader('Cache-Control', 'private, no-store')
                ->setHeader('X-Content-Type-Options', 'nosniff')
                ->setHeader('Cross-Origin-Resource-Policy', 'same-origin')
                ->setBody($bytes);
        } catch (Throwable $e) {
            $status = $e instanceof RuntimeException && in_array($e->getCode(), [401, 403, 404, 422], true) ? $e->getCode() : 403;
            return $this->response->setStatusCode($status)->setBody('Photo unavailable.');
        }
    }

    private function shared(string $unit): array
    {
        return ['unit' => $unit,
            'baseUrl' => site_url($unit . '/teams'), 'statuses' => self::STATUSES, 'priorities' => self::PRIORITIES];
    }

    private function success(string $message, string $unit, ?int $id = null)
    {
        $redirect = site_url($unit . '/teams' . ($id === null ? '' : '/' . $id));
        if ($this->request->getHeaderLine('X-Synapse-Feedback') !== 'toast') {
            session()->setFlashdata('success', $message);
        }
        if ($this->json()) {
            $payload = ['success' => true, 'message' => $message, 'redirect' => $redirect,
                'csrf' => ['name' => csrf_token(), 'hash' => csrf_hash()]];
            $refresh = $this->refreshRegionsOrNavigate('teams.tasks.' . $unit, ['navigation', 'results'], $redirect, null, 'push');
            if ($refresh !== null) {
                $payload['refresh'] = $refresh;
            }
            return $this->response->setJSON($payload);
        }
        return redirect()->to($redirect)->setHeader('Cache-Control', 'no-store, private');
    }

    private function json(): bool
    {
        return $this->request->isAJAX() || str_contains(strtolower($this->request->getHeaderLine('Accept')), 'json');
    }

    private function respond(callable $operation)
    {
        $this->response->setHeader('Cache-Control', 'no-store, private');
        try { return $operation(); }
        catch (Throwable $e) {
            $status = $e instanceof RuntimeException && in_array($e->getCode(), [401, 403, 404, 409, 422], true)
                ? $e->getCode() : 503;
            // Do not log task/comment bodies or SQL parameter values.
            if ($status === 503) { log_message('error', 'Teams operation failed ({type}). Verify team task migrations and database availability.', ['type' => get_class($e)]); }
            $message = $status === 503 ? 'Teams is not available yet. Ask the administrator to apply the Teams database migration, or retry later.' : $e->getMessage();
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
