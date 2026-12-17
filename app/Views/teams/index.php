<?= $this->extend('layouts/app') ?>
<?= $this->section('content') ?>
<?php
$unitLabel = ['clinic' => 'Clinic', 'guidance' => 'Guidance', 'facilities' => 'BMG'][$unit];
// C1: nav links must be able to force the display mode, so `view` is an explicit
// override rather than defaulting to whatever mode the page happens to be in.
$link = static fn (array $changes): string => $baseUrl . '?' . http_build_query(
    array_replace($filters + ['view' => $mode], $changes)
);
// C2: Reset clears the search/filter facets but keeps the scope you are working in.
$resetLink = $baseUrl . '?' . http_build_query([
    'view' => $mode, 'mine' => $filters['mine'], 'archived' => $filters['archived'],
]);

$avatarTone = static function (int|string $seed): string {
    $tones = ['maroon', 'emerald', 'sky', 'amber', 'slate'];
    return $tones[abs(crc32((string) $seed)) % count($tones)];
};
$initialsOf = static function (string $name): string {
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $letters = '';
    foreach ($parts as $part) {
        if ($part === '') continue;
        $letters .= mb_strtoupper(mb_substr($part, 0, 1));
        if (mb_strlen($letters) >= 2) break;
    }
    return $letters !== '' ? $letters : 'TM';
};

$memberPhotos = is_array($memberPhotos ?? null) ? $memberPhotos : [];
$memberAvatarHtml = static function (?int $userId, string $initials, string $name = '') use ($memberPhotos): string {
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

// D14: order the roster by authority, then name, so the hierarchy is legible.
$tierOrder = ['manager' => 0, 'lead' => 1, 'member' => 2, 'trainee' => 3];
$tierLabel = ['manager' => 'Manager', 'lead' => 'Lead', 'member' => 'Member', 'trainee' => 'Trainee'];
$rosterMembers = $members;
usort($rosterMembers, static function (array $a, array $b) use ($tierOrder): int {
    return [$tierOrder[$a['tier'] ?? 'trainee'] ?? 3, $a['name']]
        <=> [$tierOrder[$b['tier'] ?? 'trainee'] ?? 3, $b['name']];
});
$actorId = (int) ($actor['id'] ?? 0);

// D13: cap the avatar stack but say how many are hidden.
$visibleMembers = array_slice($rosterMembers, 0, 4);
$overflowCount = count($rosterMembers) - count($visibleMembers);

$cardData = static fn (array $task): array => [
    'task' => $task,
    'priorities' => $priorities,
    'memberNames' => $memberNames,
    'memberPhotos' => $memberPhotos,
    'baseUrl' => $baseUrl,
    'today' => $today,
    'avatarTone' => $avatarTone,
    'initialsOf' => $initialsOf,
    'memberAvatarHtml' => $memberAvatarHtml,
];

// D12: the KPI deck now describes the whole filtered set in both display modes,
// sourced from the service's per-status counts rather than the current page.
$counts = $counts ?? [];
$statusTotal = (int) ($counts['total'] ?? 0);
$overdueTotal = (int) ($overdueTotal ?? 0);

$sortOptions = [
    'newest' => 'Newest first',
    'oldest' => 'Oldest first',
    'due_asc' => 'Due date (soonest)',
    'due_desc' => 'Due date (latest)',
    'priority' => 'Priority (high to low)',
    'title' => 'Title (A–Z)',
];
$dueOptions = [
    '' => 'Any due date',
    'overdue' => 'Overdue',
    'today' => 'Due today',
    'week' => 'Due in next 7 days',
    'nodue' => 'No due date',
];
?>
<div class="teams-workspace tws-workspace" data-live-filters data-filter-url="<?= esc($baseUrl) ?>" data-filter-key="teams-tasks-<?= esc($unit) ?>" data-mutation-refresh data-refresh-owner="teams.tasks.<?= esc($unit, 'attr') ?>">
  <div class="tws-sheet">
    <header class="tws-band tws-intro teams-intro">
      <div class="tws-intro-head">
        <div class="tws-intro-primary">
          <div class="tws-title-block">
            <span class="tws-eyebrow"><?= esc($unitLabel) ?> workspace · Teams</span>
            <h2 class="tws-intro-title"><?= $filters['mine'] === '1' ? 'My Tasks & Operational Queue' : 'Team Tasks & Coordination' ?></h2>
          </div>
          <details class="tws-members tws-roster-details">
            <summary class="tws-roster-pill" aria-label="Workstation members (<?= count($members) ?>)">
              <span class="tws-avatar-stack" aria-hidden="true">
                <?php foreach ($visibleMembers as $member): ?>
                  <span class="tws-avatar is-<?= esc($avatarTone($member['id'] ?? $member['name'])) ?>"><?= $memberAvatarHtml(isset($member['id']) ? (int) $member['id'] : null, $initialsOf($member['name']), (string) $member['name']) ?></span>
                <?php endforeach; ?>
                <?php if ($overflowCount > 0): ?>
                  <span class="tws-avatar tws-avatar--overflow">+<?= $overflowCount ?></span>
                <?php endif; ?>
              </span>
              <span class="tws-count"><?= count($members) ?> members</span>
              <i class="bi bi-chevron-down tws-roster-chevron" aria-hidden="true"></i>
            </summary>
            <div class="tws-roster-panel">
              <p class="tws-field-note mb-2">Membership follows active <?= esc($unitLabel) ?> workstation roles. Contact an administrator to change access.</p>
              <ul class="list-unstyled teams-member-list">
                <?php foreach ($rosterMembers as $member): $isYou = (int) ($member['id'] ?? 0) === $actorId; ?>
                  <li>
                    <span class="tws-avatar is-<?= esc($avatarTone($member['id'] ?? $member['name'])) ?>" aria-hidden="true"><?= $memberAvatarHtml(isset($member['id']) ? (int) $member['id'] : null, $initialsOf($member['name']), (string) $member['name']) ?></span>
                    <div class="tws-member-meta">
                      <span class="tws-member-name">
                        <span class="tws-member-label" title="<?= esc($member['name'], 'attr') ?>"><?= esc($member['name']) ?></span>
                        <?php if ($isYou): ?><span class="tws-you-chip">You</span><?php endif; ?>
                      </span>
                      <small class="tws-member-role"><?= esc(ucwords(str_replace('_', ' ', $member['role']))) ?></small>
                    </div>
                    <span class="tws-tier-badge is-<?= esc($member['tier'] ?? 'trainee') ?>"><?= esc($tierLabel[$member['tier'] ?? 'trainee'] ?? 'Member') ?></span>
                  </li>
                <?php endforeach; ?>
              </ul>
            </div>
          </details>
        </div>
        <div class="tws-intro-actions">
          <div class="tws-notice tws-notice--compact" role="note" title="<?= esc('Visible to authorized ' . $unitLabel . ' staff. Do not enter patient information, diagnoses, or confidential counseling notes.') ?>">
            <i class="bi bi-shield-lock" aria-hidden="true"></i>
            <p>Internal ops only · No PHI <span class="visually-hidden">Visible to authorized <?= esc($unitLabel) ?> staff. Do not enter patient information, diagnoses, or confidential counseling notes.</span></p>
          </div>
          <a class="btn btn-primary tws-primary-cta" href="<?= esc($baseUrl . '/create') ?>" data-app-modal-open><i class="bi bi-plus-lg me-2" aria-hidden="true"></i>New task</a>
        </div>
      </div>
    </header>

    <div class="tws-navigation" data-filter-region="navigation" data-refresh-region="navigation">
      <nav class="tws-nav" aria-label="Teams views">
        <a class="tws-nav-link" data-filter-link href="<?= esc($link(['mine' => '', 'archived' => '', 'view' => 'board', 'page' => 1])) ?>" <?= empty($archivedMode) && $filters['mine'] !== '1' ? 'aria-current="page"' : '' ?>><i class="bi bi-kanban me-2" aria-hidden="true"></i>Team board</a>
        <a class="tws-nav-link" data-filter-link href="<?= esc($link(['mine' => '1', 'archived' => '', 'view' => 'board', 'page' => 1])) ?>" <?= empty($archivedMode) && $filters['mine'] === '1' ? 'aria-current="page"' : '' ?>><i class="bi bi-list-check me-2" aria-hidden="true"></i>My tasks</a>
        <?php if (!empty($canViewArchived) || !empty($canArchive) || !empty($archivedMode)): ?>
          <a class="tws-nav-link" data-filter-link href="<?= esc($link(['archived' => '1', 'mine' => '', 'view' => 'list', 'page' => 1])) ?>" <?= !empty($archivedMode) ? 'aria-current="page"' : '' ?>><i class="bi bi-archive me-2" aria-hidden="true"></i>Archived</a>
        <?php endif; ?>
        <a class="tws-nav-link" href="<?= esc($baseUrl . '/chat') ?>"><i class="bi bi-chat-dots me-2" aria-hidden="true"></i>Team chat<?php if (($chatUnread ?? 0) > 0): ?> <span class="badge bg-light text-dark ms-2" data-chat-unread><?= (int) $chatUnread ?></span><?php endif; ?></a>
        <a class="tws-nav-link" href="<?= esc($baseUrl . '/calendar') ?>"><i class="bi bi-calendar3 me-2" aria-hidden="true"></i>Team calendar</a>
      </nav>
      <div class="tws-view-switch" role="group" aria-label="Task display">
        <a class="tws-display-link" data-filter-link href="<?= esc($link(['view' => 'board'])) ?>" aria-label="Board view" <?= $mode === 'board' ? 'aria-current="true"' : '' ?>><i class="bi bi-kanban" aria-hidden="true"></i><span>Board</span></a>
        <a class="tws-display-link" data-filter-link href="<?= esc($link(['view' => 'list'])) ?>" aria-label="List view" <?= $mode === 'list' ? 'aria-current="true"' : '' ?>><i class="bi bi-list-task" aria-hidden="true"></i><span>List</span></a>
      </div>
    </div>

    <form class="tws-filter-band" action="<?= esc($baseUrl) ?>" method="get" role="search" data-filter-form>
      <input type="hidden" name="view" value="<?= esc($mode) ?>"><input type="hidden" name="mine" value="<?= esc($filters['mine']) ?>"><input type="hidden" name="archived" value="<?= esc($filters['archived'] ?? '') ?>">
      <div class="tws-filter-grid">
        <div class="tws-search-field">
          <label class="form-label visually-hidden" for="teamSearch">Search tasks</label>
          <span class="tws-input-icon" aria-hidden="true"><i class="bi bi-search" aria-hidden="true"></i></span>
          <input class="form-control tws-search-input" id="teamSearch" name="q" value="<?= esc($filters['q']) ?>" maxlength="160" placeholder="Search title, description or checklist…">
        </div>
        <div>
          <label class="form-label visually-hidden" for="teamStatus">Status</label>
          <select class="form-select" id="teamStatus" name="status">
            <option value="">All statuses</option>
            <?php foreach ($statuses as $value => $label): ?>
              <option value="<?= esc($value) ?>" <?= $filters['status'] === $value ? 'selected' : '' ?>><?= esc($label) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div>
          <label class="form-label visually-hidden" for="teamPriority">Priority</label>
          <select class="form-select" id="teamPriority" name="priority">
            <option value="">All priorities</option>
            <?php foreach ($priorities as $value => $label): ?>
              <option value="<?= esc($value) ?>" <?= $filters['priority'] === $value ? 'selected' : '' ?>><?= esc($label) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div>
          <label class="form-label visually-hidden" for="teamAssignee">Assigned to</label>
          <select class="form-select" id="teamAssignee" name="assignee">
            <option value="">Anyone</option>
            <option value="me" <?= $filters['assignee'] === 'me' ? 'selected' : '' ?>>Assigned to me</option>
            <option value="unassigned" <?= $filters['assignee'] === 'unassigned' ? 'selected' : '' ?>>Unassigned</option>
            <?php foreach ($rosterMembers as $member): ?>
              <option value="<?= (int) $member['id'] ?>" <?= (string) $filters['assignee'] === (string) $member['id'] ? 'selected' : '' ?>><?= esc($member['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div>
          <label class="form-label visually-hidden" for="teamCreator">Created by</label>
          <select class="form-select" id="teamCreator" name="creator">
            <option value="">Any creator</option>
            <option value="me" <?= $filters['creator'] === 'me' ? 'selected' : '' ?>>Created by me</option>
          </select>
        </div>
        <div>
          <label class="form-label visually-hidden" for="teamDue">Due date</label>
          <select class="form-select" id="teamDue" name="due">
            <?php foreach ($dueOptions as $value => $label): ?>
              <option value="<?= esc($value) ?>" <?= $filters['due'] === $value ? 'selected' : '' ?>><?= esc($label) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div>
          <label class="form-label visually-hidden" for="teamSort">Sort by</label>
          <select class="form-select" id="teamSort" name="sort">
            <?php foreach ($sortOptions as $value => $label): ?>
              <option value="<?= esc($value) ?>" <?= $filters['sort'] === $value ? 'selected' : '' ?>><?= esc($label) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="tws-filter-actions">
          <button class="btn btn-primary" type="submit">Apply</button>
          <a class="btn btn-outline-secondary" href="<?= esc($resetLink) ?>" data-filter-reset>Reset</a>
          <?php // D9: export every matching task, not just the visible page or column window. ?>
          <a class="btn btn-outline-secondary" data-filter-context-link="teams-tasks-<?= esc($unit) ?>" href="<?= esc($baseUrl . '/export?' . http_build_query(array_diff_key($filters, ['page' => null]))) ?>"><i class="bi bi-download me-1" aria-hidden="true"></i>Export CSV</a>
        </div>
      </div>
    </form>

    <div class="tws-feedback"><?= view('partials/live_filter_feedback') ?></div>

    <div class="tws-results" data-filter-region="results" data-refresh-region="results">
      <div class="tws-kpi-deck" aria-label="Task summary">
        <div class="tws-kpi-cell">
          <span class="tws-kpi-label"><span class="tws-kpi-dot is-brand" aria-hidden="true"></span><?= $filters['mine'] === '1' ? 'Assigned to me' : 'Matching tasks' ?></span>
          <strong class="tws-kpi-value"><?= number_format($statusTotal) ?></strong>
          <span class="tws-kpi-sub">Across all statuses</span>
        </div>
        <div class="tws-kpi-cell">
          <span class="tws-kpi-label"><span class="tws-kpi-dot is-brand" aria-hidden="true"></span>In progress</span>
          <strong class="tws-kpi-value is-brand"><?= number_format((int) ($counts['in_progress'] ?? 0)) ?></strong>
          <span class="tws-kpi-sub">Matching this filter</span>
        </div>
        <div class="tws-kpi-cell">
          <span class="tws-kpi-label"><span class="tws-kpi-dot is-danger" aria-hidden="true"></span>Overdue</span>
          <strong class="tws-kpi-value <?= $overdueTotal > 0 ? 'is-danger' : '' ?>"><?= number_format($overdueTotal) ?></strong>
          <span class="tws-kpi-sub"><?= $overdueTotal > 0 ? 'Needs attention' : 'All deadlines on track' ?></span>
        </div>
        <div class="tws-kpi-cell">
          <span class="tws-kpi-label"><span class="tws-kpi-dot is-success" aria-hidden="true"></span>Completed</span>
          <strong class="tws-kpi-value is-success"><?= number_format((int) ($counts['done'] ?? 0)) ?></strong>
          <span class="tws-kpi-sub">Matching this filter</span>
        </div>
      </div>

      <div class="tws-results-head">
        <div class="tws-results-head-left">
          <h3 class="tws-section-title"><?= $filters['mine'] === '1' ? 'Tasks assigned to you' : 'Workstation tasks' ?></h3>
          <span class="tws-count"><?= number_format((int) ($filters['status'] !== '' ? ($total ?? $statusTotal) : $statusTotal)) ?> matching</span>
        </div>
        <?php if ($mode === 'board'): ?>
          <p class="tws-board-help" id="task-drag-help">
            <i class="bi bi-grip-vertical me-1" aria-hidden="true"></i>Drag or press <kbd>Space</kbd> + arrows + <kbd>Enter</kbd> to move
          </p>
        <?php endif; ?>
      </div>

      <?php if ($mode === 'board'): ?>
        <div class="tws-board-band">
          <div class="teams-board" role="group" aria-label="Task board" data-team-board aria-describedby="task-drag-help" data-column-url="<?= esc($baseUrl . '/column', 'attr') ?>">
            <?php foreach ($statuses as $status => $label): $column = $columns[$status] ?? ['tasks' => [], 'total' => 0, 'shown' => 0, 'hasMore' => false]; ?>
              <section class="teams-column" data-task-column="<?= esc($status, 'attr') ?>" aria-label="<?= esc($label, 'attr') ?>" aria-labelledby="column-<?= esc($status) ?>">
                <header class="teams-column-header">
                  <div class="tws-column-title-group">
                    <h2 class="h6 mb-0" id="column-<?= esc($status) ?>"><span class="teams-status-dot is-<?= esc($status) ?>" aria-hidden="true"></span><?= esc($label) ?></h2>
                    <span class="teams-count" aria-label="<?= (int) $column['total'] ?> tasks in this column"><?= number_format((int) $column['total']) ?></span>
                  </div>
                  <?php // C4: the per-column add control now preselects this column's status. ?>
                  <a class="tws-column-add" href="<?= esc($baseUrl . '/create?' . http_build_query(['status' => $status])) ?>" data-app-modal-open aria-label="<?= esc('Add task to ' . $label, 'attr') ?>"><i class="bi bi-plus-lg" aria-hidden="true"></i></a>
                </header>
                <div class="teams-column-body" data-column-body="<?= esc($status, 'attr') ?>">
                  <?php foreach ($column['tasks'] as $task): ?>
                    <?= view('teams/_task_card', $cardData($task), ['saveData' => false]) ?>
                  <?php endforeach; ?>
                  <?php if ($column['tasks'] === []): ?><p class="teams-column-empty">No tasks in this column.</p><?php endif; ?>
                </div>
                <?php if (!empty($column['hasMore'])): ?>
                  <div class="teams-column-footer">
                    <button type="button" class="btn btn-sm btn-outline-secondary w-100 tws-column-more"
                            data-column-more
                            data-status="<?= esc($status, 'attr') ?>"
                            data-offset="<?= (int) $column['shown'] ?>"
                            data-total="<?= (int) $column['total'] ?>">
                      Show more <span class="tws-column-more-count">(<?= number_format((int) $column['total'] - (int) $column['shown']) ?> remaining)</span>
                    </button>
                  </div>
                <?php endif; ?>
              </section>
            <?php endforeach; ?>
          </div>
        </div>
      <?php else: ?>
        <div class="tws-table-wrap" data-mobile-cards="false">
          <table class="table tws-table tws-task-table" role="table">
            <caption class="visually-hidden"><?= $filters['mine'] === '1' ? 'Tasks assigned to you' : 'Team tasks' ?></caption>
            <thead role="rowgroup"><tr role="row"><th scope="col">Task</th><th scope="col">Status</th><th scope="col">Priority</th><th scope="col">Assigned to</th><th scope="col">Due date</th><th scope="col">Actions</th></tr></thead>
            <tbody role="rowgroup">
              <?php foreach ($tasks as $task):
                  $assigneeName = $memberNames[$task['assignee_user_id']] ?? ($task['assignee_user_id'] ? 'Former member' : 'Unassigned');
                  $isOverdue = $task['status'] !== 'done' && !empty($task['due_date']) && $task['due_date'] < $today;
                  $checkTotal = is_array($task['checklist']) ? count($task['checklist']) : 0;
                  $checkDone = $checkTotal > 0 ? count(array_filter($task['checklist'], static fn (array $item): bool => !empty($item['done']))) : 0;
                  $checkPct = $checkTotal > 0 ? (int) round(($checkDone / $checkTotal) * 100) : 0;
              ?>
                <tr role="row">
                  <td class="tws-title-cell" role="cell">
                    <?php if (!empty($archivedMode) || !empty($task['deleted_at'])): ?>
                      <span class="tws-task-link text-muted"><?= esc($task['title']) ?></span>
                    <?php else: ?>
                      <a class="tws-task-link" href="<?= esc($baseUrl . '/' . $task['id']) ?>" data-app-modal-open><?= esc($task['title']) ?></a>
                    <?php endif; ?>
                    <div class="tws-task-submeta">
                      <span class="tws-task-id">#<?= (int) $task['id'] ?></span>
                      <?php if ($checkTotal > 0): ?>
                        <span class="tws-inline-check"><span class="tws-progress-track tws-progress-track--inline" aria-hidden="true"><span class="tws-progress-fill <?= $checkDone === $checkTotal ? 'is-complete' : '' ?>" style="width: <?= $checkPct ?>%;"></span></span><?= $checkDone ?>/<?= $checkTotal ?></span>
                      <?php endif; ?>
                    </div>
                  </td>
                  <td role="cell"><span class="tws-cell-label" aria-hidden="true">Status</span><span class="tws-status is-<?= esc($task['status']) ?>"><?= esc($statuses[$task['status']] ?? $task['status']) ?></span></td>
                  <td role="cell"><span class="tws-cell-label" aria-hidden="true">Priority</span><span class="teams-priority is-<?= esc($task['priority']) ?>"><?= esc($priorities[$task['priority']] ?? $task['priority']) ?></span></td>
                  <td role="cell">
                    <span class="tws-cell-label" aria-hidden="true">Assigned to</span>
                    <span class="tws-table-assignee">
                      <span class="tws-avatar tws-avatar--sm is-<?= esc($task['assignee_user_id'] ? $avatarTone($task['assignee_user_id']) : 'slate') ?>" aria-hidden="true"><?= $task['assignee_user_id'] ? $memberAvatarHtml((int) $task['assignee_user_id'], $initialsOf($assigneeName), (string) $assigneeName) : '—' ?></span>
                      <span><?= esc($assigneeName) ?></span>
                    </span>
                  </td>
                  <td role="cell">
                    <span class="tws-cell-label" aria-hidden="true">Due date</span>
                    <span class="tws-date <?= $isOverdue ? 'tws-due-pill tws-overdue' : '' ?>"><?= esc($task['due_date'] ?? 'No due date') ?><?= $isOverdue ? ' · Overdue' : '' ?></span>
                  </td>
                  <td class="tws-action-cell" role="cell">
                    <span class="tws-cell-label" aria-hidden="true">Actions</span>
                    <?php if (!empty($archivedMode) || !empty($task['deleted_at'])): ?>
                      <?php if (!empty($canArchive)): ?>
                        <div class="dropdown tws-action-menu">
                          <button type="button"
                                  class="btn btn-sm tws-action-trigger"
                                  data-bs-toggle="dropdown"
                                  data-bs-popper-config='{"strategy":"fixed"}'
                                  aria-expanded="false"
                                  aria-label="<?= esc('Actions for ' . $task['title'], 'attr') ?>">
                            <i class="bi bi-three-dots-vertical" aria-hidden="true"></i>
                          </button>
                          <ul class="dropdown-menu dropdown-menu-end tws-action-dropdown">
                            <li>
                              <form method="post" action="<?= esc($baseUrl . '/' . $task['id'] . '/restore') ?>" data-archive-async="restore" data-archive-undo-url="<?= esc($baseUrl . '/' . $task['id'] . '/archive', 'attr') ?>" data-archive-undo-label="Re-archive">
                                <?= csrf_field() ?>
                                <button type="submit" class="dropdown-item"><i class="bi bi-arrow-counterclockwise me-2" aria-hidden="true"></i>Restore</button>
                              </form>
                            </li>
                          </ul>
                        </div>
                      <?php else: ?>
                        <span class="text-muted small">Archived</span>
                      <?php endif; ?>
                    <?php else: ?>
                      <div class="dropdown tws-action-menu">
                        <button type="button"
                                class="btn btn-sm tws-action-trigger"
                                data-bs-toggle="dropdown"
                                data-bs-popper-config='{"strategy":"fixed"}'
                                aria-expanded="false"
                                aria-label="<?= esc('Actions for ' . $task['title'], 'attr') ?>">
                          <i class="bi bi-three-dots-vertical" aria-hidden="true"></i>
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end tws-action-dropdown">
                          <?php if (!empty($task['canEditAuthority'])): ?>
                            <li><a class="dropdown-item" href="<?= esc($baseUrl . '/' . $task['id'] . '/edit') ?>" data-app-modal-open><i class="bi bi-pencil me-2" aria-hidden="true"></i>Edit</a></li>
                          <?php elseif (!empty($task['canEdit'])): ?>
                            <li><a class="dropdown-item" href="<?= esc($baseUrl . '/' . $task['id'] . '/edit') ?>" data-app-modal-open><i class="bi bi-pencil-square me-2" aria-hidden="true"></i>Update progress</a></li>
                          <?php else: ?>
                            <li><a class="dropdown-item" href="<?= esc($baseUrl . '/' . $task['id']) ?>" data-app-modal-open><i class="bi bi-eye me-2" aria-hidden="true"></i>View</a></li>
                          <?php endif; ?>
                          <?php if (!empty($canArchive) && ($task['status'] ?? '') === 'done'): ?>
                            <li><hr class="dropdown-divider"></li>
                            <li>
                              <form method="post" action="<?= esc($baseUrl . '/' . $task['id'] . '/archive') ?>" data-archive-async="archive" data-archive-undo-url="<?= esc($baseUrl . '/' . $task['id'] . '/restore', 'attr') ?>" data-archive-undo-label="Undo">
                                <?= csrf_field() ?>
                                <button type="submit" class="dropdown-item tws-action-archive"><i class="bi bi-archive me-2" aria-hidden="true"></i>Archive</button>
                              </form>
                            </li>
                          <?php endif; ?>
                        </ul>
                      </div>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
              <?php if ($tasks === []): ?><tr role="row"><td colspan="6" class="tws-empty-cell" role="cell">No matching tasks. Create a task or adjust your filters.</td></tr><?php endif; ?>
            </tbody>
          </table>
        </div>
        <?php // B1/J1/J2: the board is windowed per column and never paginated, so the
              // pagination band renders in list mode only. ?>
        <?php if ($pages > 1): ?>
          <div class="tws-pagination-band">
            <?= view('partials/table_pagination', [
                'pagination' => ['page' => $page, 'pages' => $pages, 'total' => $total, 'per_page' => $limit],
                'filters' => $filters, 'baseUrl' => $baseUrl,
                'paginationExtraQuery' => array_intersect_key($filters, array_flip(['mine', 'priority', 'view', 'archived', 'assignee', 'creator', 'due', 'sort'])),
                'paginationLiveFilters' => true, 'paginationLabel' => 'Task pages',
            ], ['saveData' => false]) ?>
          </div>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </div>
</div>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?>
<script src="<?= base_url('assets/js/team-board.js') ?>"></script>
<?= $this->endSection() ?>
