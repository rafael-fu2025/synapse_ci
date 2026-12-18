<?= $this->extend('layouts/modal_form') ?>

<?= $this->section('content') ?>
<?php
$ticket = is_array($ticket ?? null) ? $ticket : null;
$person = is_array($person ?? null) ? $person : null;
$existingSession = is_array($existingSession ?? null) ? $existingSession : null;
$coveringFromName = is_string($coveringFromName ?? null) ? trim($coveringFromName) : '';
$hasContext = $ticket !== null || $person !== null;
$defaultSessionType = is_string($existingSession['session_type'] ?? null) && in_array($existingSession['session_type'], \App\Services\Guidance\GuidanceCaseService::SESSION_TYPES, true)
    ? (string) $existingSession['session_type']
    : '';
$isResuming = $existingSession !== null;

$clientName = '';
$clientInitials = 'CL';
if ($person !== null) {
    $first = trim((string) ($person['first_name'] ?? ''));
    $middle = trim((string) ($person['middle_name'] ?? ''));
    $last = trim((string) ($person['last_name'] ?? ''));
    $clientName = trim($last . ($last !== '' && $first !== '' ? ', ' : '') . $first . ($middle !== '' ? ' ' . $middle : ''));
    $initials = strtoupper(mb_substr($first, 0, 1) . mb_substr($last, 0, 1));
    if ($initials !== '') {
        $clientInitials = $initials;
    }
}

$ticketCode = trim((string) ($ticket['ticket_code'] ?? ''));
$ticketStatus = trim((string) ($ticket['status'] ?? ''));
$ticketStatusLabel = match ($ticketStatus) {
    'in_consultation' => 'In Consultation',
    'called'          => 'Called',
    default           => $ticketStatus !== '' ? ucwords(str_replace('_', ' ', $ticketStatus)) : 'Queue Ticket',
};
$existingTypeLabel = $defaultSessionType !== '' ? ucwords(str_replace('_', ' ', $defaultSessionType)) : '';
$alpineState = json_encode(['selectedType' => $defaultSessionType], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
?>
<div class="guidance-ui gc-modal-scope gc-case-modal"
     x-data="<?= esc($alpineState ?: '{"selectedType":""}', 'attr') ?>">
  <div class="gc-case-intro">
    <p class="gc-case-intro-heading mb-1">
      <i class="bi bi-shield-lock" aria-hidden="true"></i>
      <span><?= $isResuming ? 'Resume Active Queue Session' : 'Queue Consultation Session' ?></span>
    </p>
    <p class="mb-0">Choose the type for this queue consultation. Resuming an existing session keeps its original type and appointment link.</p>
  </div>

  <form action="<?= esc($formAction) ?>" method="POST" data-modal-submit data-guidance-session-start>
    <?= csrf_field() ?>

    <?php if ($hasContext): ?>
      <!-- 01. Queue Ticket & Client -->
      <div class="gc-case-section">
        <div class="gc-section-head gc-section-head--split">
          <div class="gc-section-head-left">
            <span class="gc-section-num" aria-hidden="true">01</span>
            <span class="gc-section-title">Queue ticket &amp; client</span>
          </div>
          <span class="gc-section-badge">
            <?= $isResuming && !empty($existingSession['session_number'])
                ? esc('Session #' . (int) $existingSession['session_number'])
                : esc($ticketStatusLabel) ?>
          </span>
        </div>

        <div class="card gc-selected-person-card">
          <div class="gc-selected-person-row">
            <div class="gc-selected-person-info">
              <span class="gc-client-avatar" aria-hidden="true"><?= esc($clientInitials) ?></span>
              <div class="gc-selected-person-meta">
                <div class="gc-selected-name-row">
                  <strong><?= esc($clientName !== '' ? $clientName : 'Queued Client') ?></strong>
                  <?php if ($ticketCode !== ''): ?>
                    <span class="ce-tag ce-mono"><?= esc($ticketCode) ?></span>
                  <?php endif; ?>
                  <?php if (!empty($person['kind'])): ?>
                    <span class="ce-tag ce-tag-upper"><?= esc((string) $person['kind']) ?></span>
                  <?php endif; ?>
                </div>
                <small class="gc-client-id">
                  <?php if (!empty($person['mis_id'])): ?>
                    MIS ID: <?= esc((string) $person['mis_id']) ?>
                  <?php else: ?>
                    Ticket #<?= (int) $queueEntryId ?>
                  <?php endif; ?>
                  <?php if (!empty($ticket['appointment_id'])): ?>
                    · Appointment linked
                  <?php endif; ?>
                </small>
              </div>
            </div>
          </div>
        </div>
        <?php if (!$isResuming && $coveringFromName !== ''): ?>
          <div class="gc-case-callout mt-2" role="note">
            <i class="bi bi-person-check" aria-hidden="true"></i>
            <span>Covering appointment originally scheduled with <strong><?= esc($coveringFromName) ?></strong>. Starting this session opens it under your own case and records you as the attending counselor.</span>
          </div>
        <?php endif; ?>
      </div>
    <?php endif; ?>

    <!-- Session Type Selection -->
    <div class="gc-case-section">
      <div class="gc-section-head gc-section-head--split">
        <div class="gc-section-head-left">
          <span class="gc-section-num" aria-hidden="true"><?= $hasContext ? '02' : '01' ?></span>
          <label for="sessionType" class="gc-section-title">Session type</label>
        </div>
        <span class="gc-section-badge"><?= $isResuming ? 'Original type retained' : 'Required' ?></span>
      </div>

      <select id="sessionType"
              name="session_type"
              class="form-select"
              required
              @change="selectedType = $event.target.value">
        <option value="">Select a session type</option>
        <?php foreach (\App\Services\Guidance\GuidanceCaseService::SESSION_TYPES as $type): ?>
          <option value="<?= esc($type) ?>"<?= $defaultSessionType === $type ? ' selected' : '' ?>>
            <?= esc(ucwords(str_replace('_', ' ', $type))) ?>
          </option>
        <?php endforeach; ?>
      </select>

      <div class="gc-case-callout"
           :class="{ 'gc-case-callout--crisis': selectedType === 'crisis' }"
           role="note">
        <i class="bi"
           :class="selectedType === 'crisis' ? 'bi-exclamation-triangle' : 'bi-info-circle'"
           aria-hidden="true"></i>
        <?php if ($isResuming && $existingTypeLabel !== ''): ?>
          <p class="mb-0" x-show="selectedType === '<?= esc($defaultSessionType) ?>'">
            An active <strong><?= esc($existingTypeLabel) ?></strong> session is already open for this ticket. Continuing opens its encrypted workspace without changing its original type or appointment link.
          </p>
        <?php endif; ?>
        <p class="mb-0" x-show="!selectedType"<?= $defaultSessionType !== '' ? ' x-cloak' : '' ?>>
          Select a session type to open or resume the client's confidential counseling workspace.
        </p>
        <p class="mb-0" x-show="selectedType === 'intake'<?= $isResuming && $defaultSessionType === 'intake' ? ' && false' : '' ?>" x-cloak>
          <strong>Intake</strong> — Initial structured assessment for a new or newly referred client to establish baseline concerns.
        </p>
        <p class="mb-0" x-show="selectedType === 'regular'<?= $isResuming && $defaultSessionType === 'regular' ? ' && false' : '' ?>" x-cloak>
          <strong>Regular</strong> — Ongoing scheduled or walk-in counseling consultation linked to the client's active case.
        </p>
        <p class="mb-0" x-show="selectedType === 'crisis'<?= $isResuming && $defaultSessionType === 'crisis' ? ' && false' : '' ?>" x-cloak>
          <strong>Crisis</strong> — Follow immediate campus safety and escalation protocols in addition to opening this session.
        </p>
        <p class="mb-0" x-show="selectedType === 'follow_up'<?= $isResuming && $defaultSessionType === 'follow_up' ? ' && false' : '' ?>" x-cloak>
          <strong>Follow Up</strong> — Review prior goals, monitoring commitments, or post-referral progress from an earlier session.
        </p>
        <p class="mb-0" x-show="selectedType === 'termination'<?= $isResuming && $defaultSessionType === 'termination' ? ' && false' : '' ?>" x-cloak>
          <strong>Termination</strong> — Closing consultation reviewing outcomes, aftercare referrals, and readiness for case closure.
        </p>
      </div>
    </div>

    <div class="form-actions gc-case-modal-actions">
      <span class="gc-footer-hint" x-show="!selectedType"<?= $defaultSessionType !== '' ? ' x-cloak' : '' ?>>
        <i class="bi bi-hand-index" aria-hidden="true"></i>
        Select a session type to continue
      </span>
      <span class="gc-footer-hint" x-show="selectedType"<?= $defaultSessionType === '' ? ' x-cloak' : '' ?>>
        <i class="bi bi-lock" aria-hidden="true"></i>
        Notes are encrypted inside the workspace
      </span>
      <div class="gc-footer-buttons">
        <a href="<?= esc($cancelUrl) ?>" class="btn btn-outline-secondary" data-app-modal-close>Cancel</a>
        <button type="submit" class="btn btn-primary" :disabled="!selectedType">
          <i class="bi bi-play-circle" aria-hidden="true"></i>
          <?= $isResuming ? 'Resume Session' : 'Start / Resume Session' ?>
        </button>
      </div>
    </div>
  </form>
</div>
<?= $this->endSection() ?>
