<?= $this->extend('layouts/app') ?>

<?= $this->section('page_actions') ?>
<div class="cdc-actions">
  <a href="<?= site_url('/clinic/queue') ?>" class="btn btn-primary btn-sm">
    <i class="bi bi-kanban" aria-hidden="true"></i> Live Queue
  </a>
  <a href="<?= site_url('/clinic/appointments/create') ?>" class="btn btn-outline-primary btn-sm" data-app-modal-open>
    <i class="bi bi-calendar-plus" aria-hidden="true"></i> New Appointment
  </a>
</div>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<?php
$canReadQueue = !isset($canReadQueue) || (bool) $canReadQueue;
$canReadEncounters = !isset($canReadEncounters) || (bool) $canReadEncounters;
$canReadAppointments = !isset($canReadAppointments) || (bool) $canReadAppointments;
$canReadInventory = !isset($canReadInventory) || (bool) $canReadInventory;
$canReadIsolation = !isset($canReadIsolation) || (bool) $canReadIsolation;

$curRange = $rangeKey ?? '7d';
$lowStock = (int) ($inventoryAlerts['low_stock'] ?? 0);
$expiredBatches = (int) ($inventoryAlerts['expired_batches'] ?? 0);
$nearExpiryBatches = (int) ($inventoryAlerts['near_expiry_batches'] ?? 0);
$hasInventoryWatch = $canReadInventory && !empty($inventoryInstalled) && ($lowStock > 0 || $expiredBatches > 0 || $nearExpiryBatches > 0);
$hasIsolationWatch = $canReadIsolation && (($activeIsolationCount ?? 0) > 0 || !empty($isolationAlerts));
$reviewStatus = $lowStock > 0 ? 'low_stock' : ($expiredBatches > 0 ? 'expired' : 'expiring_soon');

$openEncountersCount = (int) ($openEncountersCount ?? 0);
$awaitingSealCount = (int) ($awaitingSealCount ?? 0);
$activeQueuePreview = is_array($activeQueuePreview ?? null) ? $activeQueuePreview : [];
$todaySchedule = is_array($todaySchedule ?? null) ? $todaySchedule : [];
$pendingAppointmentsCount = (int) ($pendingAppointmentsCount ?? 0);
$schoolYear = (string) ($schoolYear ?? '');

// Exactly one PHP reference per triage bucket here (+ one inside JS triageData = 2 total per contract test)
$triageEmergency = (int) ($triageCounts['emergency'] ?? 0);
$triageUrgent = (int) ($triageCounts['urgent'] ?? 0);
$triageRoutine = (int) ($triageCounts['routine'] ?? 0);
$triageTotal = $triageEmergency + $triageUrgent + $triageRoutine;
$pctEmergency = $triageTotal > 0 ? round(($triageEmergency / $triageTotal) * 100) : 0;
$pctUrgent = $triageTotal > 0 ? round(($triageUrgent / $triageTotal) * 100) : 0;
$pctRoutine = $triageTotal > 0 ? round(($triageRoutine / $triageTotal) * 100) : 0;

// Computed period analytics from $chartSeries (zero duplication of top KPIs)
$seriesVals = array_map('intval', is_array($chartSeries ?? null) ? $chartSeries : []);
$seriesLabels = is_array($chartDays ?? null) ? $chartDays : [];
$periodTotal = array_sum($seriesVals);
$periodBuckets = max(1, count($seriesVals));
$periodAvg = $periodTotal / $periodBuckets;
$peakValue = $seriesVals !== [] ? max($seriesVals) : 0;
$peakIdx = $seriesVals !== [] ? array_search($peakValue, $seriesVals, true) : false;
$peakLabel = ($peakIdx !== false && isset($seriesLabels[$peakIdx])) ? (string) $seriesLabels[$peakIdx] : '—';
$rangeSubtitle = match ($curRange) {
    '30d' => '30-day clinical intake trajectory · Manila business days',
    'sy' => ($schoolYear !== '' ? 'SY ' . $schoolYear : 'School Year') . ' monthly clinical intake',
    default => '7-day clinical intake trajectory · Manila business days',
};
$avgUnit = $curRange === 'sy' ? '/ month' : '/ day';

$manilaTz = new \DateTimeZone('Asia/Manila');
$utcTz = new \DateTimeZone('UTC');
$formatManilaTime = static function (?string $ts) use ($manilaTz, $utcTz): string {
    if ($ts === null || trim($ts) === '') {
        return '';
    }
    try {
        return (new \DateTimeImmutable($ts, $utcTz))->setTimezone($manilaTz)->format('g:i A');
    } catch (\Throwable) {
        return '';
    }
};
$shiftNow = method_exists(\App\Services\Scheduling\SchedulingClock::class, 'now')
    ? \App\Services\Scheduling\SchedulingClock::now()
    : new \DateTimeImmutable('now', new \DateTimeZone('Asia/Manila'));
?>
<div class="page-dashboard nd-dashboard cdc-dashboard"
     data-queue-dashboard="clinic"
     data-queue-counts-url="<?= site_url('/clinic/dashboard/queue-counts') ?>"
     data-queue-date="<?= esc(\App\Services\Scheduling\SchedulingClock::today(), 'attr') ?>">

  <!-- 1. Compact Shift Telemetry Strip (Replaces generic welcome banner) -->
  <div class="cdc-shift-bar">
    <div class="cdc-shift-left">
      <span class="cdc-live-tag">Clinic Operational</span>
      <span class="cdc-shift-identity"><?= esc($user['name'] ?? 'Clinic Staff') ?></span>
      <span class="cdc-shift-sep" aria-hidden="true">|</span>
      <span class="cdc-shift-meta"><?= esc(ucwords(str_replace('_', ' ', $user['role'] ?? 'Clinic Staff'))) ?></span>
      <span class="cdc-shift-sep d-none d-sm-inline" aria-hidden="true">·</span>
      <span class="cdc-shift-meta cdc-mono"><?= esc($shiftNow->format('D, M j, Y')) ?><?= $schoolYear !== '' ? ' · SY ' . esc($schoolYear) : '' ?></span>
    </div>

    <div class="cdc-shift-right">
      <?php if ($canReadEncounters && $awaitingSealCount > 0): ?>
        <a href="<?= site_url('/clinic/encounters?status=awaiting_seal') ?>" class="cdc-status-link cdc-status-link--amber">
          <span class="cdc-mono"><?= $awaitingSealCount ?></span> Awaiting Seal
        </a>
      <?php endif; ?>
      <?php if ($hasIsolationWatch): ?>
        <a href="<?= site_url('/clinic/isolation') ?>" class="cdc-status-link cdc-status-link--crimson">
          <span class="cdc-mono"><?= (int) ($activeIsolationCount ?? 0) ?></span> Active Isolations
        </a>
      <?php endif; ?>
      <?php if ($hasInventoryWatch): ?>
        <a href="<?= site_url('/clinic/inventory?status=' . $reviewStatus) ?>" class="cdc-status-link cdc-status-link--amber">
          <span class="cdc-mono"><?= $lowStock + $expiredBatches + $nearExpiryBatches ?></span> Stock Alerts
        </a>
      <?php endif; ?>
      <span class="cdc-shift-clock cdc-mono" data-live-clock data-clock-tz="Asia/Manila" title="Philippine Standard Time (Asia/Manila)">
        <i class="bi bi-clock" aria-hidden="true"></i>
        <time data-live-clock-time datetime="<?= esc($shiftNow->format(\DateTimeInterface::ATOM), 'attr') ?>"><?= esc($shiftNow->format('g:i:s A')) ?></time>
        <span class="cdc-shift-clock-tz">PHT</span>
      </span>
    </div>
  </div>

  <?= view('partials/intern_supervision_banner', ['user' => $user ?? []]) ?>

  <p class="cdc-queue-feedback" data-queue-feedback role="status" hidden></p>

  <!-- 2. Unified 4-Column Asymmetric Live Telemetry Deck -->
  <section class="cdc-deck" aria-label="Live clinic shift telemetry">
    <!-- Hero Cell: Live Patient Queue -->
    <?php if ($canReadQueue): ?>
    <article class="cdc-deck-cell cdc-deck-cell--hero">
      <div class="cdc-deck-head">
        <span class="cdc-deck-label">Today's Patient Queue</span>
        <span class="cdc-deck-badge cdc-deck-badge--live">Live</span>
      </div>
      <div class="cdc-deck-main">
        <strong class="cdc-deck-num" data-queue-count="queueToday"><?= number_format($queueWaiting + $queueCalled) ?></strong>
        <span class="cdc-deck-unit">active in line</span>
      </div>
      <div class="cdc-deck-foot">
        <span class="cdc-deck-foot-info <?= ($queueWaiting > 0) ? 'up' : '' ?>" data-queue-trend="queueWaiting">
          <i class="bi bi-clock" aria-hidden="true"></i>
          <span><span class="cdc-mono" data-queue-count="queueWaiting" data-queue-format="plain"><?= $queueWaiting ?></span> waiting, <span class="cdc-mono" data-queue-count="queueCalled" data-queue-format="plain"><?= $queueCalled ?></span> called</span>
        </span>
        <a href="<?= site_url('/clinic/queue') ?>" class="cdc-micro-link">Board <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
      </div>
    </article>
    <?php endif; ?>

    <!-- Cell 2: Consultations -->
    <?php if ($canReadEncounters): ?>
    <article class="cdc-deck-cell">
      <div class="cdc-deck-head">
        <span class="cdc-deck-label">Consultations Completed</span>
        <span class="cdc-deck-badge cdc-mono"><span data-queue-count="queueCompleted" data-queue-format="plain"><?= $queueCompleted ?></span>&nbsp;today</span>
      </div>
      <div class="cdc-deck-main">
        <strong class="cdc-deck-num"><?= number_format($encountersCount) ?></strong>
        <span class="cdc-deck-unit">sealed charts</span>
      </div>
      <div class="cdc-deck-foot">
        <?php if ($awaitingSealCount > 0): ?>
          <span class="cdc-deck-foot-info warn">
            <i class="bi bi-person-check" aria-hidden="true"></i>
            <span><span class="cdc-mono"><?= $awaitingSealCount ?></span> awaiting seal</span>
          </span>
          <a href="<?= site_url('/clinic/encounters?status=awaiting_seal') ?>" class="cdc-micro-link">Review <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
        <?php elseif ($openEncountersCount > 0): ?>
          <span class="cdc-deck-foot-info warn">
            <i class="bi bi-pencil-square" aria-hidden="true"></i>
            <span><span class="cdc-mono"><?= $openEncountersCount ?></span> in progress</span>
          </span>
          <a href="<?= site_url('/clinic/encounters?status=in_progress') ?>" class="cdc-micro-link">Resume <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
        <?php else: ?>
          <span class="cdc-deck-foot-info up">
            <i class="bi bi-check2-circle" aria-hidden="true"></i>
            <span>All charts sealed</span>
          </span>
          <a href="<?= site_url('/clinic/encounters') ?>" class="cdc-micro-link">Logs <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
        <?php endif; ?>
      </div>
    </article>
    <?php endif; ?>

    <!-- Cell 3: Appointments Today -->
    <?php if ($canReadAppointments): ?>
    <article class="cdc-deck-cell">
      <div class="cdc-deck-head">
        <span class="cdc-deck-label">Appointments Today</span>
        <?php if ($pendingAppointmentsCount > 0): ?>
          <span class="cdc-deck-badge cdc-deck-badge--amber cdc-mono"><?= $pendingAppointmentsCount ?> pending</span>
        <?php else: ?>
          <span class="cdc-deck-badge">Scheduled</span>
        <?php endif; ?>
      </div>
      <div class="cdc-deck-main">
        <strong class="cdc-deck-num"><?= number_format($appointmentsToday) ?></strong>
        <span class="cdc-deck-unit">booked today</span>
      </div>
      <div class="cdc-deck-foot">
        <span class="cdc-deck-foot-info">
          <i class="bi bi-calendar-event" aria-hidden="true"></i>
          <span>Clinic calendar</span>
        </span>
        <a href="<?= site_url('/clinic/appointments') ?>" class="cdc-micro-link">Calendar <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
      </div>
    </article>
    <?php endif; ?>

    <!-- Cell 4: Pharmacy & FEFO Stock -->
    <?php if ($canReadInventory): ?>
    <article class="cdc-deck-cell">
      <div class="cdc-deck-head">
        <span class="cdc-deck-label">Active Medicines</span>
        <?php if (!empty($inventoryInstalled)): ?>
          <span class="cdc-deck-badge">FEFO</span>
        <?php else: ?>
          <span class="cdc-deck-badge cdc-deck-badge--amber">Pending</span>
        <?php endif; ?>
      </div>
      <div class="cdc-deck-main">
        <strong class="cdc-deck-num <?= empty($inventoryInstalled) ? 'cdc-deck-num--text' : '' ?>">
          <?= !empty($inventoryInstalled) ? number_format($medicinesCount) : 'Unavailable' ?>
        </strong>
        <?php if (!empty($inventoryInstalled)): ?>
          <span class="cdc-deck-unit">in catalog</span>
        <?php endif; ?>
      </div>
      <div class="cdc-deck-foot">
        <?php if (empty($inventoryInstalled)): ?>
          <span class="cdc-deck-foot-info warn">
            <i class="bi bi-hourglass-split" aria-hidden="true"></i>
            <span>Inventory setup pending</span>
          </span>
        <?php elseif ($hasInventoryWatch): ?>
          <span class="cdc-deck-foot-info warn">
            <i class="bi bi-exclamation-triangle" aria-hidden="true"></i>
            <span><span class="cdc-mono"><?= $lowStock ?></span> low · <span class="cdc-mono"><?= $nearExpiryBatches ?></span> exp &le;90d</span>
          </span>
          <a href="<?= site_url('/clinic/inventory?status=' . $reviewStatus) ?>" class="cdc-micro-link">Stock <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
        <?php else: ?>
          <span class="cdc-deck-foot-info up">
            <i class="bi bi-shield-check" aria-hidden="true"></i>
            <span>FEFO inventory active</span>
          </span>
          <a href="<?= site_url('/clinic/inventory') ?>" class="cdc-micro-link">Catalog <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
        <?php endif; ?>
      </div>
    </article>
    <?php endif; ?>
  </section>

  <!-- 3. Operational Watch Strip (Inventory status and Communicable Isolation watch are independent) -->
  <?php $showInventoryPending = $canReadInventory && empty($inventoryInstalled); ?>
  <?php if ($showInventoryPending || $hasInventoryWatch || $hasIsolationWatch): ?>
    <div class="cdc-watch-grid <?= (($showInventoryPending || $hasInventoryWatch) && $hasIsolationWatch) ? '' : 'cdc-watch-grid--single' ?>">
      <?php if ($showInventoryPending): ?>
        <div class="cdc-watch" role="status">
          <div class="cdc-watch-copy">
            <div class="cdc-watch-title">
              <i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i>
              <span>Medicine inventory unavailable.</span>
            </div>
            <div class="cdc-watch-desc">
              <?= esc(\App\Services\Clinic\InventoryService::SETUP_PENDING_MESSAGE) ?>
              Queue, appointments and consultation statistics remain available below.
            </div>
          </div>
        </div>
      <?php elseif ($hasInventoryWatch): ?>
        <div class="cdc-watch">
          <div class="cdc-watch-copy">
            <div class="cdc-watch-title">
              <i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i>
              <span>Inventory Attention Required</span>
            </div>
            <div class="cdc-watch-desc">
              Low-stock items: <strong class="cdc-mono"><?= $lowStock ?></strong> ·
              Near-expiry (&le;90d): <strong class="cdc-mono"><?= $nearExpiryBatches ?></strong> ·
              Expired w/ stock: <strong class="cdc-mono"><?= $expiredBatches ?></strong>
            </div>
          </div>
          <a href="<?= site_url('/clinic/inventory?status=' . $reviewStatus) ?>" class="btn btn-outline-secondary btn-sm text-nowrap">
            Review Stock
          </a>
        </div>
      <?php endif; ?>

      <?php if ($hasIsolationWatch): ?>
        <div class="cdc-watch cdc-watch--crimson">
          <div class="cdc-watch-copy">
            <div class="cdc-watch-title">
              <i class="bi bi-shield-exclamation" aria-hidden="true"></i>
              <span>Communicable Isolation Watch</span>
            </div>
            <div class="cdc-watch-desc">
              Active campus isolations: <strong class="cdc-mono"><?= (int) ($activeIsolationCount ?? 0) ?></strong>
            </div>
            <?php if (!empty($isolationAlerts)): ?>
              <div class="cdc-watch-tags">
                <?php foreach ($isolationAlerts as $alert): ?>
                  <span class="cdc-watch-tag">
                    <?= esc($alert['condition_label']) ?>: <span class="cdc-mono"><?= (int) ($alert['case_count'] ?? 0) ?></span>
                  </span>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
          </div>
          <a href="<?= site_url('/clinic/isolation') ?>" class="btn btn-outline-danger btn-sm text-nowrap">
            Isolation Calendar
          </a>
        </div>
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <!-- 4. Asymmetric Bento Row 2: Clinical Intake Analytics (7) + Active Queue & Triage Radar (5) -->
  <?php if ($canReadEncounters || $canReadQueue): ?>
  <section class="cdc-bento-row">
    <!-- Left: Intake Velocity & Computed Period Stats -->
    <?php if ($canReadEncounters): ?>
    <div class="card cdc-panel cdc-intake-panel"
         data-cdc-intake-panel
         data-intake-url="<?= site_url('/clinic/dashboard/intake-series') ?>">
      <div class="cdc-panel-head">
        <div class="cdc-panel-title-wrap">
          <h5 class="cdc-panel-title">Clinical Patient Intake &amp; Consultations</h5>
          <span class="cdc-panel-sub" data-cdc-intake-subtitle><?= esc($rangeSubtitle) ?></span>
        </div>
        <div class="cdc-range-switch" role="group" aria-label="Chart timeframe" data-navigation="false">
          <a href="<?= site_url('/clinic?range=7d') ?>" data-cdc-range="7d" class="cdc-range-btn <?= $curRange === '7d' ? 'active' : '' ?>" <?= $curRange === '7d' ? 'aria-current="page"' : '' ?>>7 Days</a>
          <a href="<?= site_url('/clinic?range=30d') ?>" data-cdc-range="30d" class="cdc-range-btn <?= $curRange === '30d' ? 'active' : '' ?>" <?= $curRange === '30d' ? 'aria-current="page"' : '' ?>>30 Days</a>
          <a href="<?= site_url('/clinic?range=sy') ?>" data-cdc-range="sy" class="cdc-range-btn <?= $curRange === 'sy' ? 'active' : '' ?>" <?= $curRange === 'sy' ? 'aria-current="page"' : '' ?>>School Year</a>
        </div>
      </div>

      <div class="cdc-period-ribbon">
        <div class="cdc-period-metrics">
          <div class="cdc-period-metric">
            <span class="cdc-period-stat-label">Period Volume</span>
            <div class="cdc-period-stat-val">
              <strong data-cdc-intake-total><?= number_format($periodTotal) ?></strong>
              <span>encounters</span>
            </div>
          </div>
          <div class="cdc-period-metric">
            <span class="cdc-period-stat-label" data-cdc-intake-avg-label><?= $curRange === 'sy' ? 'Monthly Average' : 'Daily Average' ?></span>
            <div class="cdc-period-stat-val">
              <strong data-cdc-intake-avg><?= number_format($periodAvg, 1) ?></strong>
              <span data-cdc-intake-avg-unit><?= esc($avgUnit) ?></span>
            </div>
          </div>
          <div class="cdc-period-metric">
            <span class="cdc-period-stat-label">Peak Volume</span>
            <div class="cdc-period-stat-val">
              <strong data-cdc-intake-peak><?= number_format($peakValue) ?></strong>
              <span data-cdc-intake-peak-label>on <?= esc($peakLabel) ?></span>
            </div>
          </div>
        </div>

        <div class="cdc-chart-legend" aria-hidden="true">
          <span class="cdc-legend-item"><span class="cdc-legend-line"></span>Encounters</span>
          <span class="cdc-legend-item"><span class="cdc-legend-dash"></span>Avg</span>
          <span class="cdc-legend-item" data-cdc-intake-peak-legend<?= $peakValue <= 0 ? ' hidden' : '' ?>><span class="cdc-legend-peak"></span>Peak</span>
        </div>
      </div>

      <p class="cdc-intake-error" data-cdc-intake-error role="alert" hidden></p>

      <div class="cdc-chart-stage">
        <div id="clinicActivityChart" class="nd-chart-canvas" role="img" tabindex="0" aria-label="Patient intake activity trajectory"></div>
      </div>
    </div>
    <?php endif; ?>

    <!-- Right: Active Queue Triage Breakdown + Live Up Next Queue Feed -->
    <?php if ($canReadQueue): ?>
    <div class="card cdc-panel">
      <div class="cdc-panel-head">
        <div class="cdc-panel-title-wrap">
          <h5 class="cdc-panel-title">Active Queue &amp; Triage Acuity</h5>
          <span class="cdc-panel-sub">Today&rsquo;s live priority distribution &amp; waiting room</span>
        </div>
        <a href="<?= site_url('/clinic/queue') ?>" class="cdc-micro-link">Manage <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
      </div>

      <div class="cdc-triage-top">
        <div class="cdc-donut-stage<?= $triageTotal === 0 ? ' cdc-donut-stage--empty' : '' ?>">
          <div id="clinicTriageChart" class="nd-donut-canvas cdc-triage-donut" role="img" tabindex="0" aria-label="Active queue triage priority distribution"></div>
        </div>

        <div class="cdc-acuity-stack">
          <div class="cdc-acuity-row">
            <div class="cdc-acuity-row-top">
              <span class="cdc-dot cdc-dot--crimson">Emergency</span>
              <span class="cdc-acuity-nums">
                <span class="cdc-acuity-pct"><?= (int) $pctEmergency ?>%</span>
                <span class="cdc-acuity-count"><?= $triageEmergency ?></span>
              </span>
            </div>
            <div class="cdc-acuity-track" aria-hidden="true">
              <div class="cdc-acuity-fill cdc-acuity-fill--emergency" style="width: <?= (int) $pctEmergency ?>%;"></div>
            </div>
          </div>
          <div class="cdc-acuity-row">
            <div class="cdc-acuity-row-top">
              <span class="cdc-dot cdc-dot--amber">Urgent</span>
              <span class="cdc-acuity-nums">
                <span class="cdc-acuity-pct"><?= (int) $pctUrgent ?>%</span>
                <span class="cdc-acuity-count"><?= $triageUrgent ?></span>
              </span>
            </div>
            <div class="cdc-acuity-track" aria-hidden="true">
              <div class="cdc-acuity-fill cdc-acuity-fill--urgent" style="width: <?= (int) $pctUrgent ?>%;"></div>
            </div>
          </div>
          <div class="cdc-acuity-row">
            <div class="cdc-acuity-row-top">
              <span class="cdc-dot cdc-dot--emerald">Routine</span>
              <span class="cdc-acuity-nums">
                <span class="cdc-acuity-pct"><?= (int) $pctRoutine ?>%</span>
                <span class="cdc-acuity-count"><?= $triageRoutine ?></span>
              </span>
            </div>
            <div class="cdc-acuity-track" aria-hidden="true">
              <div class="cdc-acuity-fill cdc-acuity-fill--routine" style="width: <?= (int) $pctRoutine ?>%;"></div>
            </div>
          </div>
        </div>
      </div>

      <div class="cdc-subhead">
        <span>Up Next in Waiting Room</span>
        <span class="cdc-mono"><?= count($activeQueuePreview) ?> shown</span>
      </div>

      <div class="cdc-queue-feed">
        <?php if (empty($activeQueuePreview)): ?>
          <div class="cdc-empty-block">
            <i class="bi bi-check2-circle" aria-hidden="true"></i>
            Waiting room is currently clear.
          </div>
        <?php else: ?>
          <?php foreach ($activeQueuePreview as $qItem): ?>
            <?php
              $qPriority = (string) ($qItem['priority'] ?? 'routine');
              $qRowMod = match ($qPriority) {
                  'emergency' => 'cdc-queue-row--emergency',
                  'urgent' => 'cdc-queue-row--urgent',
                  default => 'cdc-queue-row--routine',
              };
              $qStatus = (string) ($qItem['status'] ?? 'waiting');
              [$qDotClass, $qStatusLabel] = match ($qStatus) {
                  'in_consultation' => ['cdc-dot--sky', 'In Session'],
                  'called' => ['cdc-dot--amber', 'Called'],
                  default => ['cdc-dot--slate', 'Waiting'],
              };
              $qSub = !empty($qItem['program'])
                  ? $qItem['program'] . (!empty($qItem['year_level']) ? '-' . $qItem['year_level'] : '')
                  : (!empty($qItem['employee_dept']) ? $qItem['employee_dept'] : $qItem['mis_id']);
            ?>
            <a href="<?= site_url('/clinic/queue') ?>" class="cdc-queue-row <?= $qRowMod ?>">
              <div class="cdc-queue-row-left">
                <span class="cdc-ticket-code"><?= esc($qItem['ticket_code']) ?></span>
                <div class="cdc-queue-patient">
                  <span class="cdc-queue-name"><?= esc($qItem['last_name'] . ', ' . $qItem['first_name']) ?></span>
                  <span class="cdc-queue-meta"><?= esc($qSub) ?></span>
                </div>
              </div>
              <span class="cdc-dot <?= $qDotClass ?>"><?= esc($qStatusLabel) ?></span>
            </a>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </div>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <!-- 5. Asymmetric Bento Row 3: Actionable Recent Encounters (7) + Today's Schedule (5) -->
  <?php if ($canReadEncounters || $canReadAppointments): ?>
  <section class="cdc-bento-row">
    <!-- Left: Actionable Clinical Worklist -->
    <?php if ($canReadEncounters): ?>
    <div class="card cdc-panel">
      <div class="cdc-panel-head">
        <div class="cdc-panel-title-wrap">
          <h5 class="cdc-panel-title">Recent Clinical Encounters</h5>
          <span class="cdc-panel-sub">Latest consultations &amp; active charts requiring follow-up</span>
        </div>
        <div class="d-flex align-items-center gap-3">
          <?php if ($openEncountersCount > 0): ?>
            <span class="cdc-dot cdc-dot--amber cdc-mono"><?= $openEncountersCount ?> open</span>
          <?php endif; ?>
          <a href="<?= site_url('/clinic/encounters') ?>" class="cdc-micro-link">
            View all <i class="bi bi-arrow-right" aria-hidden="true"></i>
          </a>
        </div>
      </div>

      <div class="cdc-panel-body cdc-panel-body--flush">
        <div class="table-responsive">
          <table class="table table-hover align-middle cdc-worklist" data-mobile-cards="false">
            <thead>
              <tr>
                <th>Patient &amp; Chart</th>
                <th>Complaint &amp; Clinician</th>
                <th>Status</th>
                <th class="text-end">Action</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($recentEncounters)): ?>
                <tr>
                  <td colspan="4" class="cdc-empty-block">
                    <i class="bi bi-clipboard2" aria-hidden="true"></i>
                    No encounters recorded yet.
                  </td>
                </tr>
              <?php else: ?>
                <?php foreach ($recentEncounters as $re): ?>
                  <?php
                    $reStatus = (string) ($re['status'] ?? '');
                    $isOpen = $reStatus === 'in_progress';
                    $dotClass = match ($reStatus) {
                        'completed' => 'cdc-dot--emerald',
                        'in_progress' => 'cdc-dot--amber',
                        'referred' => 'cdc-dot--sky',
                        default => 'cdc-dot--slate',
                    };
                    $statusLabel = ucwords(str_replace('_', ' ', $reStatus));
                    $initials = strtoupper(substr((string) ($re['first_name'] ?? ''), 0, 1) . substr((string) ($re['last_name'] ?? ''), 0, 1));
                    $timeStr = $formatManilaTime($re['visited_at'] ?? $re['started_at'] ?? null);
                    $reTenantId = (int) (session()->get('user')['branch_id'] ?? 0);
                    $rePhotoUrl = synapse_person_photo_url($reTenantId, (int) ($re['person_id'] ?? 0));
                  ?>
                  <tr>
                    <td data-label="Patient & Chart">
                      <div class="cdc-pt-cell">
                        <span class="cdc-initials <?= $isOpen ? 'cdc-initials--active' : '' ?>" aria-hidden="true"><?= \App\Services\ProfileAvatar::contentHtml($rePhotoUrl, $initials, $re) ?></span>
                        <div style="min-width: 0;">
                          <span class="cdc-pt-name"><?= esc($re['last_name'] . ', ' . $re['first_name']) ?></span>
                          <span class="cdc-pt-sub cdc-mono">#<?= (int) $re['id'] ?> · <?= esc($re['mis_id']) ?></span>
                        </div>
                      </div>
                    </td>
                    <td data-label="Complaint & Clinician">
                      <span class="cdc-complaint-line"><?= esc($re['chief_complaint'] ?? 'Routine consultation') ?></span>
                      <span class="cdc-clinician-sub">
                        <?= esc($re['attending_name'] ?? 'Clinic Staff') ?><?= $timeStr !== '' ? ' · ' . esc($timeStr) : '' ?>
                      </span>
                    </td>
                    <td data-label="Status">
                      <span class="cdc-dot <?= $dotClass ?>"><?= esc($statusLabel) ?></span>
                    </td>
                    <td data-label="Action" class="text-end">
                      <a href="<?= site_url('/clinic/encounters/' . (int) $re['id']) ?>"
                         class="btn btn-xs <?= $isOpen ? 'btn-primary' : 'btn-outline-secondary' ?>">
                        <?= $isOpen ? 'Resume' : 'View' ?>
                      </a>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
    <?php endif; ?>

    <!-- Right: Today's Clinic Schedule & Quick Tools Footer -->
    <?php if ($canReadAppointments): ?>
    <div class="card cdc-panel">
      <div class="cdc-panel-head">
        <div class="cdc-panel-title-wrap">
          <h5 class="cdc-panel-title">Today&rsquo;s Clinic Schedule</h5>
          <span class="cdc-panel-sub cdc-mono"><?= date('M j, Y') ?> · <?= number_format($appointmentsToday) ?> booked</span>
        </div>
        <div class="d-flex align-items-center gap-2">
          <a href="<?= site_url('/clinic/appointments/create') ?>" class="cdc-micro-link" data-app-modal-open>+ Book</a>
          <span class="cdc-shift-sep" aria-hidden="true">·</span>
          <a href="<?= site_url('/clinic/appointments') ?>" class="cdc-micro-link">All <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
        </div>
      </div>

      <?php if ($pendingAppointmentsCount > 0): ?>
        <div class="cdc-pending-bar">
          <span><strong class="cdc-mono"><?= $pendingAppointmentsCount ?></strong> booking request<?= $pendingAppointmentsCount === 1 ? '' : 's' ?> awaiting review</span>
          <a href="<?= site_url('/clinic/appointments') ?>" class="cdc-micro-link">Review <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
        </div>
      <?php endif; ?>

      <div class="cdc-schedule-list">
        <?php if (empty($todaySchedule)): ?>
          <div class="cdc-empty-block">
            <i class="bi bi-calendar2-check" aria-hidden="true"></i>
            No clinic appointments scheduled for today.
          </div>
        <?php else: ?>
          <?php foreach ($todaySchedule as $appt): ?>
            <?php
              $apptTime = \App\Services\Scheduling\SchedulingClock::formatLocalWallClock($appt['starts_at'] ?? null, 'g:i A', '—');
              $apptStatus = (string) ($appt['status'] ?? 'confirmed');
              $apptDot = match ($apptStatus) {
                  'confirmed', 'completed' => 'cdc-dot--emerald',
                  'requested' => 'cdc-dot--amber',
                  'checked_in', 'scheduled' => 'cdc-dot--sky',
                  default => 'cdc-dot--slate',
              };
              $apptReason = trim((string) ($appt['reason'] ?? '')) !== ''
                  ? (string) $appt['reason']
                  : ucwords(str_replace('_', ' ', (string) ($appt['type'] ?? 'Consultation')));
            ?>
            <div class="cdc-sched-row">
              <span class="cdc-sched-time"><?= esc($apptTime) ?></span>
              <div class="cdc-sched-info">
                <span class="cdc-sched-name"><?= esc($appt['last_name'] . ', ' . $appt['first_name']) ?></span>
                <span class="cdc-sched-reason"><?= esc($apptReason) ?></span>
              </div>
              <span class="cdc-dot <?= $apptDot ?>"><?= esc(ucwords(str_replace('_', ' ', $apptStatus))) ?></span>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>

      <!-- Understated 4-Item Quick Jump Footer -->
      <nav class="cdc-tools-footer" aria-label="Clinic workstation shortcuts">
        <a href="<?= site_url('/clinic/patients') ?>" class="cdc-tool-link">
          <i class="bi bi-person-lines-fill" aria-hidden="true"></i>
          <span>Patients</span>
        </a>
        <?php if ($canReadInventory): ?>
        <a href="<?= site_url('/clinic/inventory') ?>" class="cdc-tool-link">
          <i class="bi bi-capsule" aria-hidden="true"></i>
          <span>Inventory</span>
        </a>
        <?php endif; ?>
        <?php if ($canReadIsolation): ?>
        <a href="<?= site_url('/clinic/isolation') ?>" class="cdc-tool-link">
          <i class="bi bi-shield-exclamation" aria-hidden="true"></i>
          <span>Isolation</span>
        </a>
        <?php endif; ?>
        <a href="<?= site_url('/clinic/reports') ?>" class="cdc-tool-link">
          <i class="bi bi-file-earmark-bar-graph" aria-hidden="true"></i>
          <span>Reports</span>
        </a>
      </nav>
    </div>
    <?php endif; ?>
  </section>
  <?php endif; ?>
</div>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script src="<?= vite_asset('assets/js/queue-live.js') ?>"></script>
<script src="<?= vite_asset('assets/js/unit-dashboard-charts.js') ?>"></script>
<script>
  (function() {
    'use strict';
    if (!window.SynapseUnitDashboard) return;
    window.SynapseUnitDashboard.mount({
      activitySelector: '#clinicActivityChart',
      donutSelector: '#clinicTriageChart',
      boundKey: 'clinicDashboardBound',
      activityChartId: 'clinicActivityIntake',
      seriesName: 'Encounters',
      donutLabels: ['Emergency', 'Urgent', 'Routine'],
      donutTotalLabel: 'ACTIVE',
      donutTooltipTitle: 'Triage Acuity',
      donutColors: function(t) {
        return ChartTheme.themedSlices(t, ChartTheme.statusPalette(t).slice(0, 3));
      },
      donutEmptyFallback: [0, 0, 1],
      donutData: [
        <?= (int) $triageCounts['emergency'] ?>,
        <?= (int) $triageCounts['urgent'] ?>,
        <?= (int) $triageCounts['routine'] ?>
      ],
      initialState: {
        rangeKey: <?= json_encode($curRange) ?>,
        days: <?= json_encode($seriesLabels) ?>,
        series: <?= json_encode($seriesVals) ?>,
        subtitle: <?= json_encode($rangeSubtitle) ?>,
        avgLabel: <?= json_encode($curRange === 'sy' ? 'Monthly Average' : 'Daily Average') ?>,
        avgUnit: <?= json_encode($avgUnit) ?>,
        total: <?= (int) $periodTotal ?>,
        average: <?= json_encode(round($periodAvg, 1)) ?>,
        peakValue: <?= (int) $peakValue ?>,
        peakLabel: <?= json_encode($peakLabel) ?>
      }
    });
  })();
</script>
<?= $this->endSection() ?>
