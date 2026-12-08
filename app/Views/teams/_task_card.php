<?php
/**
 * Shared Kanban card. Rendered by the board and by the per-column "Show more" endpoint
 * so both produce identical markup.
 *
 * @var array<string,mixed> $task
 * @var array<string,string> $priorities
 * @var array<int,string> $memberNames
 * @var array<int,string> $memberPhotos
 * @var string $baseUrl
 * @var string $today
 * @var callable $avatarTone
 * @var callable $initialsOf
 * @var callable $memberAvatarHtml
 */
$assigneeName = $memberNames[$task['assignee_user_id']] ?? ($task['assignee_user_id'] ? 'Former member' : 'Unassigned');
$isOverdue = $task['status'] !== 'done' && !empty($task['due_date']) && $task['due_date'] < $today;
$checkTotal = is_array($task['checklist']) ? count($task['checklist']) : 0;
$checkDone = $checkTotal > 0 ? count(array_filter($task['checklist'], static fn (array $item): bool => !empty($item['done']))) : 0;
$checkPct = $checkTotal > 0 ? (int) round(($checkDone / $checkTotal) * 100) : 0;
$canEdit = !empty($task['canEdit']);
$canEditAuthority = !empty($task['canEditAuthority']);
?>
<article class="teams-task" data-task-id="<?= (int) $task['id'] ?>" data-task-status="<?= esc($task['status'], 'attr') ?>"
         <?php if ($canEdit): ?>draggable="true" data-task-version="<?= (int) $task['version'] ?>" data-task-move-url="<?= esc($baseUrl . '/' . $task['id'] . '/move', 'attr') ?>"<?php endif; ?>>
  <div class="tws-task-top">
    <div class="tws-task-top-left">
      <span class="teams-priority is-<?= esc($task['priority']) ?>"><?= esc($priorities[$task['priority']] ?? $task['priority']) ?></span>
      <span class="tws-task-id">#<?= (int) $task['id'] ?></span>
    </div>
    <?php if ($canEdit): ?>
      <button type="button" class="tws-drag-icon-btn teams-drag-handle" data-task-drag-handle aria-pressed="false" aria-label="<?= esc('Move task: ' . $task['title'], 'attr') ?>" aria-describedby="task-drag-help"><i class="bi bi-grip-vertical" aria-hidden="true"></i><span class="visually-hidden">Move task</span></button>
    <?php endif; ?>
  </div>
  <h3 class="teams-task-title"><a href="<?= esc($baseUrl . '/' . $task['id']) ?>" data-app-modal-open><?= esc($task['title']) ?></a></h3>
  <?php if ($task['description'] !== ''): ?>
    <p class="teams-task-excerpt"><?= esc(mb_strimwidth($task['description'], 0, 140, '…')) ?></p>
  <?php endif; ?>
  <?php if ($checkTotal > 0): ?>
    <div class="tws-card-checklist" aria-label="<?= $checkDone ?> of <?= $checkTotal ?> checklist items complete">
      <div class="tws-card-checklist-head">
        <span><i class="bi bi-check2-square me-1" aria-hidden="true"></i>Checklist</span>
        <span class="tws-card-checklist-count <?= $checkDone === $checkTotal ? 'is-complete' : '' ?>"><?= $checkDone ?>/<?= $checkTotal ?></span>
      </div>
      <div class="tws-progress-track" aria-hidden="true"><div class="tws-progress-fill <?= $checkDone === $checkTotal ? 'is-complete' : '' ?>" style="width: <?= $checkPct ?>%;"></div></div>
    </div>
  <?php endif; ?>
  <div class="teams-task-meta tws-card-footer">
    <span class="tws-card-assignee">
      <span class="tws-avatar tws-avatar--sm is-<?= esc($task['assignee_user_id'] ? $avatarTone($task['assignee_user_id']) : 'slate') ?>" aria-hidden="true"><?= $task['assignee_user_id'] ? $memberAvatarHtml((int) $task['assignee_user_id'], $initialsOf($assigneeName), (string) $assigneeName) : '—' ?></span>
      <span class="tws-card-assignee-name"><?= esc($assigneeName) ?></span>
    </span>
    <?php if ($task['due_date']): ?>
      <span class="tws-due-pill <?= $isOverdue ? 'tws-overdue' : '' ?>"><?= esc($task['due_date']) ?><?= $isOverdue ? ' · Overdue' : '' ?></span>
    <?php endif; ?>
  </div>
  <?php if ($canEdit): ?>
    <div class="tws-task-actions">
      <?php if ($canEditAuthority): ?>
        <a href="<?= esc($baseUrl . '/' . $task['id'] . '/edit') ?>" class="btn btn-sm btn-outline-secondary tws-card-edit-link" data-app-modal-open>Edit / move</a>
      <?php else: ?>
        <a href="<?= esc($baseUrl . '/' . $task['id']) ?>" class="btn btn-sm btn-outline-secondary tws-card-edit-link" data-app-modal-open>Update progress</a>
      <?php endif; ?>
    </div>
  <?php endif; ?>
</article>
