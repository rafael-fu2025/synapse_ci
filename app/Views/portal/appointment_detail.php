<?= $this->extend('layouts/modal_form') ?>
<?= $this->section('content') ?>
<?php
$status = (string) $appointment['status'];
$queueStatus = isset($appointment['queue_status']) ? (string) $appointment['queue_status'] : null;
$unit = (string) $appointment['unit'];
$statusLabel = $status === 'checked_in'
    ? (in_array((string) $queueStatus, ['called', 'in_consultation'], true)
        ? 'In Progress'
        : ((string) $queueStatus === 'skipped' ? 'Skipped' : 'In Queue'))
    : match ($status) {
        'requested' => 'Awaiting confirmation',
        'scheduled' => 'Scheduled',
        'confirmed' => 'Confirmed',
        'completed' => 'Completed',
        'cancelled' => 'Cancelled',
        'no_show' => 'No show',
        default => ucwords(str_replace('_', ' ', $status)),
    };
$statusTone = $status === 'checked_in'
    ? (in_array((string) $queueStatus, ['called', 'in_consultation'], true)
        ? 'is-in-progress'
        : ((string) $queueStatus === 'skipped' ? 'is-requested' : 'is-queue'))
    : match ($status) {
        'requested' => 'is-requested',
        'scheduled', 'confirmed' => 'is-confirmed',
        'completed' => 'is-completed',
        default => 'is-inactive',
    };
$reason = trim((string) ($appointment['reason'] ?? ''));
$cancellationReason = trim((string) ($appointment['cancellation_reason'] ?? ''));
$formatDateTime = static function (?string $value, \DateTimeZone $storedTimezone): string {
    if (empty($value)) {
        return '';
    }
    $dateTime = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, $storedTimezone);
    if ($dateTime === false || $dateTime->format('Y-m-d H:i:s') !== $value) {
        return '';
    }
    return $dateTime->setTimezone(\App\Services\Scheduling\SchedulingClock::timezone())->format('M j, Y · g:i A');
};
$startsAt = strtotime((string) $appointment['starts_at']);
$timeLabel = $startsAt === false ? 'Time unavailable' : date('g:i A', $startsAt);
$createdAt = $formatDateTime($appointment['created_at'] ?? null, new \DateTimeZone('UTC'));
$confirmedAt = $formatDateTime($appointment['confirmed_at'] ?? null, \App\Services\Scheduling\SchedulingClock::timezone());
$unitName = $unit === 'clinic' ? 'University Clinic' : 'Guidance & Counseling';
?>

<div class="pa-detail">
  <div class="pa-detail-top">
    <span class="pa-status <?= esc($statusTone) ?>"><?= esc($statusLabel) ?></span>
    <span class="pa-detail-ref">Reference #<?= (int) $appointment['id'] ?></span>
  </div>

  <div class="pa-detail-schedule">
    <div class="pa-detail-unit">
      <?= view('partials/unit_vector_icon', ['unit' => $unit === 'clinic' ? 'clinic' : 'guidance', 'class' => 'pa-unit-icon']) ?>
      <span><?= esc($unitName) ?></span>
    </div>
    <div class="pa-detail-date">
      <?= $startsAt === false ? 'Date unavailable' : esc(date('l, F j, Y', $startsAt)) ?>
    </div>
    <div class="pa-detail-time">
      <?= esc($timeLabel) ?>
      <?php if ($status === 'requested'): ?>
        <span class="pa-detail-hint">Preferred time—not yet confirmed</span>
      <?php elseif ($status === 'checked_in'): ?>
        <?php if (in_array((string) $queueStatus, ['called', 'in_consultation'], true)): ?>
          <span class="pa-detail-hint">In progress—your consultation has started</span>
        <?php elseif ((string) $queueStatus === 'skipped'): ?>
          <span class="pa-detail-hint">Ticket skipped—please check in with the front desk</span>
        <?php else: ?>
          <span class="pa-detail-hint">Checked in—please wait for your turn</span>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </div>

  <dl class="row mb-0 pa-detail-dl">
    <dt class="col-sm-4">Service</dt>
    <dd class="col-sm-8"><?= esc($unitName) ?></dd>

    <dt class="col-sm-4">Type</dt>
    <dd class="col-sm-8"><?= esc(ucwords(str_replace('_', ' ', (string) $appointment['type']))) ?></dd>

    <dt class="col-sm-4">Assigned staff</dt>
    <dd class="col-sm-8"><?= esc(!empty($appointment['provider_name']) ? $appointment['provider_name'] : 'Not yet assigned') ?></dd>

    <dt class="col-sm-4">Status</dt>
    <dd class="col-sm-8"><?= esc($statusLabel) ?></dd>

    <dt class="col-sm-4">Appointment reason</dt>
    <dd class="col-sm-8 text-break"><?= nl2br(esc($reason !== '' ? $reason : 'Not provided')) ?></dd>

    <?php if ($status === 'cancelled'): ?>
      <dt class="col-sm-4">Cancellation reason</dt>
      <dd class="col-sm-8 text-break"><?= nl2br(esc($cancellationReason !== '' ? $cancellationReason : 'Not recorded')) ?></dd>
    <?php endif; ?>

    <?php if ($createdAt !== ''): ?>
      <dt class="col-sm-4">Requested on</dt>
      <dd class="col-sm-8"><?= esc($createdAt) ?></dd>
    <?php endif; ?>

    <?php if ($confirmedAt !== ''): ?>
      <dt class="col-sm-4">Confirmed on</dt>
      <dd class="col-sm-8"><?= esc($confirmedAt) ?></dd>
    <?php endif; ?>
  </dl>

  <?php
    $viewerUserId = (int) (session()->get('user.id') ?? 0);
    $officeScheduled = \App\Services\Scheduling\AppointmentService::isOfficeScheduled($appointment, $viewerUserId);
    $canPersonalCancel = in_array($status, ['requested', 'scheduled', 'confirmed'], true) && !$officeScheduled;
  ?>
  <?php if ($canPersonalCancel): ?>
    <p class="pa-detail-note">You can cancel this appointment below or from your Dashboard.</p>
  <?php elseif ($officeScheduled && in_array($status, ['requested', 'scheduled', 'confirmed'], true)): ?>
    <p class="pa-detail-note">This appointment was scheduled by <?= esc($unitName) ?> and cannot be cancelled from the portal. Contact the office directly if you need to reschedule.</p>
  <?php elseif ($status === 'completed'): ?>
    <p class="pa-detail-note">This visit is complete. Contact the department if you need a follow-up appointment.</p>
  <?php elseif (in_array($status, ['cancelled', 'no_show'], true)): ?>
    <p class="pa-detail-note">This appointment is no longer active. You can request a new appointment from your Dashboard.</p>
  <?php endif; ?>

  <div class="pa-detail-actions">
    <?php if ($canPersonalCancel): ?>
      <form action="<?= site_url('/portal/appointments/' . $unit . '/cancel/' . (int) $appointment['id']) ?>" method="POST" class="d-inline" data-modal-submit
            data-confirm-reason
            data-confirm="Cancel this appointment or pending request? Any reserved slot will be released."
            data-confirm-title="Cancel appointment"
            data-confirm-label="Cancel appointment"
            data-confirm-tone="danger">
        <?= csrf_field() ?>
        <input type="hidden" name="reason" value="">
        <button type="submit" class="btn btn-outline-danger btn-sm">Cancel appointment</button>
      </form>
    <?php endif; ?>
    <button type="button" class="btn btn-outline-secondary btn-sm" data-app-modal-close>Close</button>
  </div>
</div>
<?= $this->endSection() ?>
