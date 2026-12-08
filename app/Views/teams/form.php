<?= $this->extend('layouts/modal_form') ?>
<?= $this->section('content') ?>
<?php
$value = static fn (string $key, mixed $default = ''): mixed => $task[$key] ?? $default;
$checklist = $value('checklist', []);
$checklistJson = json_encode($checklist, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
$unitLabel = ['clinic' => 'Clinic', 'guidance' => 'Guidance', 'facilities' => 'BMG'][$unit];

$canEditAuthority = !empty($canEditAuthority);
$isEdit = !empty($isEdit);
$assignableMembers = $assignableMembers ?? $members;
$allowedPriorities = $allowedPriorities ?? array_keys($priorities);
$presetStatus = $presetStatus ?? null;
$presetDueDate = $presetDueDate ?? null;
$currentAssignee = $value('assignee_user_id');
$actorId = (int) ($actor['id'] ?? 0);
$assignableIds = array_column($assignableMembers, 'id');
$memberById = array_column($members, null, 'id');
$currentAssigneeAssignable = $currentAssignee && in_array((int) $currentAssignee, $assignableIds, true);
$currentAssigneeMember = $currentAssignee ? ($memberById[(int) $currentAssignee] ?? null) : null;
$currentPriority = (string) $value('priority', 'normal');
?>
<div class="tws-editor">
  <div class="tws-editor-intro">
    <i class="bi bi-shield-lock" aria-hidden="true"></i>
    <p>For <?= esc($unitLabel) ?> operational work only. Do not include patient information or confidential counseling notes.</p>
  </div>
  <?php if (!$canEditAuthority): ?>
    <div class="alert alert-info" role="status">
      <i class="bi bi-info-circle me-1" aria-hidden="true"></i>
      You can update progress, the description and the checklist on this task. Priority, due date and assignee are set by the task owner or a manager.
    </div>
  <?php endif; ?>
  <form action="<?= esc($formAction) ?>" method="post" data-modal-submit x-data="{ items: <?= esc($checklistJson, 'attr') ?> }">
    <?= csrf_field() ?>
    <?php if ($isEdit): ?><input type="hidden" name="version" value="<?= (int) $task['version'] ?>"><?php endif; ?>

    <section class="tws-editor-section" aria-labelledby="tws-task-details">
      <div class="tws-section-head">
        <span class="tws-section-icon" aria-hidden="true"><i class="bi bi-check2-square" aria-hidden="true"></i></span>
        <div>
          <h2 class="tws-section-title" id="tws-task-details">Task details</h2>
          <p class="tws-section-sub">Clear operational title and concise context for <?= esc($unitLabel) ?> staff.</p>
        </div>
      </div>
      <div class="tws-field">
        <label for="teamTaskTitle" class="form-label">Title *</label>
        <input class="form-control" id="teamTaskTitle" name="title" required maxlength="160" placeholder="e.g., Audit triage crash cart expiry dates" value="<?= esc($value('title')) ?>">
      </div>
      <div class="tws-field">
        <label for="teamTaskDescription" class="form-label">Description</label>
        <textarea class="form-control" id="teamTaskDescription" name="description" rows="4" maxlength="4000" placeholder="Optional operational notes or steps…"><?= esc($value('description')) ?></textarea>
        <div class="form-text">Optional operational context, up to 4,000 characters.</div>
      </div>
    </section>

    <section class="tws-editor-section" aria-labelledby="tws-task-ownership">
      <div class="tws-section-head">
        <span class="tws-section-icon" aria-hidden="true"><i class="bi bi-sliders" aria-hidden="true"></i></span>
        <div>
          <h2 class="tws-section-title" id="tws-task-ownership">Ownership &amp; timing</h2>
          <p class="tws-section-sub">Set workflow column, urgency, owner, and operational deadline.</p>
        </div>
      </div>
      <div class="tws-field-grid">
        <div>
          <label for="teamTaskStatus" class="form-label">Status</label>
          <select class="form-select" id="teamTaskStatus" name="status">
            <?php $selectedStatus = $value('status', $presetStatus ?? 'todo'); ?>
            <?php foreach ($statuses as $key => $label): ?>
              <option value="<?= esc($key) ?>" <?= $selectedStatus === $key ? 'selected' : '' ?>><?= esc($label) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div>
          <label for="teamTaskPriority" class="form-label">Priority</label>
          <select class="form-select" id="teamTaskPriority" name="priority" <?= $canEditAuthority ? '' : 'disabled' ?>>
            <?php foreach ($priorities as $key => $label): ?>
              <?php if (!in_array($key, $allowedPriorities, true) && $key !== $currentPriority) { continue; } ?>
              <option value="<?= esc($key) ?>" <?= $currentPriority === $key ? 'selected' : '' ?>><?= esc($label) ?></option>
            <?php endforeach; ?>
          </select>
          <?php if (!$canEditAuthority): ?>
            <input type="hidden" name="priority" value="<?= esc($currentPriority) ?>">
          <?php endif; ?>
        </div>
        <div>
          <label for="teamTaskAssignee" class="form-label">Assigned to</label>
          <div class="tws-inline-form">
            <select class="form-select" id="teamTaskAssignee" name="assignee_user_id" <?= $canEditAuthority ? '' : 'disabled' ?>>
              <option value="">Unassigned</option>
              <?php if ($currentAssignee && !$currentAssigneeAssignable): ?>
                <?php if ($currentAssigneeMember !== null): ?>
                  <option value="<?= (int) $currentAssignee ?>" selected><?= esc((string) $currentAssigneeMember['name']) ?> (current assignee)</option>
                <?php else: ?>
                  <option value="<?= (int) $currentAssignee ?>" selected>Former member — choose a current member or Unassigned</option>
                <?php endif; ?>
              <?php endif; ?>
              <?php foreach ($assignableMembers as $member): ?>
                <option value="<?= (int) $member['id'] ?>" <?= (int) $currentAssignee === (int) $member['id'] ? 'selected' : '' ?>><?= esc($member['name']) ?><?= (int) $member['id'] === $actorId ? ' (you)' : '' ?></option>
              <?php endforeach; ?>
            </select>
            <?php if ($canEditAuthority && $actorId > 0 && in_array($actorId, $assignableIds, true)): ?>
              <button type="button" class="btn btn-outline-secondary" data-assign-to-me data-target="#teamTaskAssignee" data-value="<?= $actorId ?>">Assign to me</button>
            <?php endif; ?>
          </div>
          <?php if (!$canEditAuthority): ?>
            <input type="hidden" name="assignee_user_id" value="<?= esc((string) ($currentAssignee ?? '')) ?>">
          <?php endif; ?>
          <?php if (count($assignableMembers) < count($members)): ?>
            <div class="form-text">You can assign to members at your role level or below.</div>
          <?php endif; ?>
        </div>
        <div>
          <label for="teamTaskDueDisplay" class="form-label">Due date (Asia/Manila)</label>
          <input type="text" class="form-control" id="teamTaskDueDisplay" data-datepicker data-target="#teamTaskDue" autocomplete="off" placeholder="DD/MM/YYYY" <?= $canEditAuthority ? '' : 'disabled' ?>>
          <input type="hidden" id="teamTaskDue" name="due_date" value="<?= esc($value('due_date', $presetDueDate ?? '')) ?>">
          <div class="form-text">Optional. A due date does not reserve an appointment.</div>
        </div>
      </div>
    </section>

    <section class="tws-editor-section" aria-labelledby="tws-task-checklist">
      <div class="tws-checklist-card">
        <div class="tws-checklist-card-head">
          <h2 class="tws-section-title" id="tws-task-checklist">Checklist</h2>
          <span class="tws-checklist-summary" x-text="items.length + ' of 20 max'">0 of 20 max</span>
        </div>
        <fieldset class="tws-checklist-editor">
          <legend class="visually-hidden">Checklist items</legend>
          <p class="tws-field-note">Up to 20 items. Check an item when it is complete.</p>
          <input type="hidden" name="checklist" value="<?= esc($checklistJson, 'attr') ?>" :value="JSON.stringify(items)">
          <template x-for="(item, index) in items" :key="index">
            <div class="tws-checklist-row">
              <input :id="'teamChecklistDone-' + index" type="checkbox" class="form-check-input flex-shrink-0" x-model="item.done" :aria-label="'Complete checklist item ' + (index + 1)">
              <input :id="'teamChecklistText-' + index" type="text" class="form-control" x-model="item.text" required maxlength="160" :aria-label="'Checklist item ' + (index + 1)">
              <button type="button" class="btn btn-outline-danger btn-sm" @click="items.splice(index, 1)" :aria-label="'Remove checklist item ' + (index + 1)"><i class="bi bi-trash" aria-hidden="true"></i></button>
            </div>
          </template>
          <button type="button" class="btn btn-outline-primary btn-sm tws-add-item-btn" :disabled="items.length >= 20" @click="items.push({ text: '', done: false })"><i class="bi bi-plus me-1" aria-hidden="true"></i>Add checklist item</button>
          <?php // E4: without JavaScript the checklist was read-only. This textarea is only
                // rendered when scripts are off, and the service prefers it over the hidden
                // JSON input when present. One item per line; [x] marks an item done. ?>
          <noscript>
            <label class="form-label mt-3" for="teamChecklistText">Checklist items (one per line)</label>
            <textarea class="form-control" id="teamChecklistText" name="checklist_text" rows="6" maxlength="4000" aria-describedby="teamChecklistTextHelp"><?php foreach ($checklist as $item): echo esc(($item['done'] ? '[x] ' : '[ ] ') . $item['text']) . "\n"; endforeach; ?></textarea>
            <div class="form-text" id="teamChecklistTextHelp">Up to 20 items. Prefix an item with [x] to mark it complete. Leave a line blank to remove an item.</div>
          </noscript>
        </fieldset>
      </div>
    </section>

    <div class="form-actions tws-form-actions">
      <a class="btn btn-outline-secondary" href="<?= esc($cancelUrl) ?>" data-app-modal-close>Cancel</a>
      <?php if ($isEdit): ?>
        <a class="btn btn-outline-secondary" href="<?= esc(rtrim($cancelUrl, '/') . '/create?duplicate=' . (int) $task['id']) ?>" data-app-modal-open>Duplicate</a>
      <?php endif; ?>
      <button class="btn btn-primary" type="submit"><?= $isEdit ? 'Save changes' : 'Create task' ?></button>
    </div>
  </form>
</div>
<?= $this->endSection() ?>
