<?php
$period = $summary['period'];
$totals = $summary['totals'];
$totalEncounters = (int) ($totals['encounters'] ?? 0);
$studentCount = (int) ($totals['student'] ?? 0);
$employeeCount = (int) ($totals['employee'] ?? 0);
$kindSum = max(1, $studentCount + $employeeCount);
$studentPct = $totalEncounters > 0 ? round(($studentCount / $kindSum) * 100, 1) : 0.0;
$employeePct = $totalEncounters > 0 ? round(100 - $studentPct, 1) : 0.0;

$completedCount = (int) ($totals['completed'] ?? 0);
$referredCount = (int) ($totals['referred'] ?? 0);
$inProgressCount = (int) ($totals['in_progress'] ?? 0);
$resolvedCount = $completedCount + $referredCount;
$resolvedPct = $totalEncounters > 0 ? round(($resolvedCount / $totalEncounters) * 100, 1) : 0.0;
$completedPctBar = $totalEncounters > 0 ? round(($completedCount / $totalEncounters) * 100, 1) : 0.0;
$referredPctBar = $totalEncounters > 0 ? round(($referredCount / $totalEncounters) * 100, 1) : 0.0;
$openPctBar = $totalEncounters > 0 ? max(0.0, round(100 - $completedPctBar - $referredPctBar, 1)) : 0.0;

$dispensedCount = (int) ($totals['dispensed'] ?? 0);
$avgDispensed = $totalEncounters > 0 ? number_format($dispensedCount / $totalEncounters, 2) : '0.00';

$isolationCount = (int) ($totals['isolation'] ?? 0);
$clearedCount = (int) ($summary['clearances']['cleared'] ?? 0);
$pendingClearanceCount = (int) ($summary['clearances']['pending'] ?? 0);
$holdClearanceCount = (int) ($summary['clearances']['hold_followup'] ?? 0);
$clearanceTotal = $clearedCount + $pendingClearanceCount + $holdClearanceCount;
$clearedPct = $clearanceTotal > 0 ? round(($clearedCount / $clearanceTotal) * 100, 1) : 0.0;
$pendingPct = $clearanceTotal > 0 ? round(($pendingClearanceCount / $clearanceTotal) * 100, 1) : 0.0;
$holdPct = $clearanceTotal > 0 ? round(($holdClearanceCount / $clearanceTotal) * 100, 1) : 0.0;

$formatRangeDisplay = static function (string $fromIso, string $toIso): string {
    $fromTs = strtotime($fromIso);
    $toTs = strtotime($toIso);
    if ($fromTs === false || $toTs === false) {
        return $fromIso . ' – ' . $toIso;
    }
    if ($fromIso === $toIso) {
        return date('M j, Y', $fromTs);
    }
    if (date('Y', $fromTs) === date('Y', $toTs)) {
        return date('M j', $fromTs) . ' – ' . date('M j, Y', $toTs);
    }
    return date('M j, Y', $fromTs) . ' – ' . date('M j, Y', $toTs);
};

$pluralizeUnit = static function (int $n, string $unit): string {
    $trimmed = trim($unit);
    if ($trimmed === '') {
        return $n === 1 ? 'unit' : 'units';
    }
    if ($n === 1 || str_ends_with(strtolower($trimmed), 's')) {
        return $trimmed;
    }
    return $trimmed . 's';
};

$dispositionTone = static function (string $label): string {
    $l = strtolower($label);
    if (str_contains($l, 'return') || str_contains($l, 'discharg') || str_contains($l, 'cleared')) {
        return 'emerald';
    }
    if (str_contains($l, 'hospital') || str_contains($l, 'er') || str_contains($l, 'isolation')) {
        return 'rose';
    }
    if (str_contains($l, 'rest') || str_contains($l, 'guidance') || str_contains($l, 'observ') || str_contains($l, 'follow') || str_contains($l, 'refer')) {
        return 'amber';
    }
    return 'slate';
};

$coverageDisplay = $formatRangeDisplay((string) $period['from'], (string) $period['to']);
$schoolYearRaw = (string) ($summary['school_year'] ?? '');
$schoolYearDisplay = str_replace('-', '–', $schoolYearRaw);

// Resolve adaptive trend series (daily for <= 45d, monthly otherwise) with legacy fallback
$trend = $summary['trend_series'] ?? null;
if (is_array($trend) && isset($trend['points']) && is_array($trend['points'])) {
    $granularity = ($trend['granularity'] ?? 'month') === 'day' ? 'day' : 'month';
    $spanDays = (int) ($trend['span_days'] ?? count($trend['points']));
    $trendPoints = array_values($trend['points']);
} else {
    $granularity = 'month';
    $fromTs = strtotime((string) $period['from']);
    $toTs = strtotime((string) $period['to']);
    $spanDays = ($fromTs !== false && $toTs !== false) ? max(1, (int) round(($toTs - $fromTs) / 86400) + 1) : 30;
    $trendPoints = [];
    foreach (($summary['monthly_series'] ?? []) as $m) {
        $lbl = (string) ($m['label'] ?? '');
        $trendPoints[] = [
            'key'         => (string) ($m['ym'] ?? ''),
            'label'       => $lbl,
            'short_label' => preg_replace('/\s+\d{4}$/', '', $lbl) ?: $lbl,
            'count'       => (int) ($m['count'] ?? 0),
        ];
    }
}

$pointCount = count($trendPoints);
$seriesTotal = array_sum(array_map(static fn (array $p): int => (int) ($p['count'] ?? 0), $trendPoints));
$seriesAvg = $pointCount > 0 ? round($seriesTotal / $pointCount, 1) : 0.0;
$activeBuckets = count(array_filter($trendPoints, static fn (array $p): bool => (int) ($p['count'] ?? 0) > 0));
$activeAvg = $activeBuckets > 0 ? round($seriesTotal / $activeBuckets, 1) : 0.0;

$peakLabel = null;
$peakShortLabel = null;
$peakKey = null;
$peakCount = 0;
foreach ($trendPoints as $p) {
    $c = (int) ($p['count'] ?? 0);
    if ($c > $peakCount) {
        $peakCount = $c;
        $peakLabel = (string) ($p['label'] ?? '');
        $peakShortLabel = (string) ($p['short_label'] ?? $peakLabel);
        $peakKey = (string) ($p['key'] ?? '');
    }
}

$paceText = $granularity === 'day'
    ? number_format($seriesAvg, 1) . ' / day'
    : number_format($seriesAvg, 1) . ' / mo';

$complaints = $summary['complaints'] ?? [];
$complaintsTotal = max(1, array_sum(array_map('intval', $complaints)));
$complaintsMax = $complaints !== [] ? max(1, max(array_map('intval', $complaints))) : 1;

$dispositions = $summary['dispositions'] ?? [];
$dispositionsTotal = max(1, array_sum(array_map('intval', $dispositions)));
$dispositionsMax = $dispositions !== [] ? max(1, max(array_map('intval', $dispositions))) : 1;

$topMedicines = $summary['top_medicines'] ?? [];
$topMedMax = $topMedicines !== [] ? max(1, max(array_map(static fn (array $m): int => (int) ($m['total_qty'] ?? 0), $topMedicines))) : 1;

$isolationSummary = $summary['isolation_summary'] ?? [];
$isolationMax = $isolationSummary !== [] ? max(1, max(array_map(static fn (array $i): int => (int) ($i['count'] ?? 0), $isolationSummary))) : 1;
?>
<div class="cr-body-content"
     data-cr-content
     data-preset="<?= esc($period['preset'], 'attr') ?>"
     data-from="<?= esc($period['from'], 'attr') ?>"
     data-to="<?= esc($period['to'], 'attr') ?>"
     data-range-label="<?= esc($coverageDisplay, 'attr') ?>"
     data-sy="<?= esc($schoolYearRaw, 'attr') ?>">

  <!-- Print-only Institutional Masthead -->
  <header class="cr-print-header">
    <div class="cr-print-brand">
      <div class="cr-print-univ">Foundation University · University Clinic</div>
      <h1 class="cr-print-title">Clinic Periodic &amp; CHED Health Services Summary</h1>
    </div>
    <div class="cr-print-meta">
      <div><strong>Horizon:</strong> <?= esc($period['label']) ?></div>
      <div><strong>Coverage:</strong> <?= esc($coverageDisplay) ?> (Asia/Manila)</div>
      <div><strong>School Year:</strong> SY <?= esc($schoolYearDisplay) ?></div>
      <div><strong>Generated:</strong> <?= esc(date('M j, Y g:i A')) ?></div>
    </div>
  </header>

  <!-- Communicable Cluster Advisories (14-day rolling window) -->
  <?php if (!empty($summary['isolation_alerts'])): ?>
  <section class="cr-advisory" aria-label="Communicable cluster advisories">
    <div class="cr-advisory-head">
      <div class="cr-advisory-head-left">
        <span class="cr-advisory-icon" aria-hidden="true"><i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i></span>
        <span class="cr-advisory-title">Communicable Cluster Advisories</span>
        <span class="cr-advisory-window">14-day rolling window</span>
      </div>
      <a href="<?= esc(site_url('/clinic/isolation'), 'attr') ?>" class="cr-advisory-link d-print-none">
        Open Isolation Monitoring <i class="bi bi-arrow-right" aria-hidden="true"></i>
      </a>
    </div>
    <div class="cr-advisory-list">
      <?php foreach ($summary['isolation_alerts'] as $a):
          $aCount = (int) ($a['case_count'] ?? 0);
          $isDanger = ($a['severity'] ?? '') === 'danger' || $aCount >= 5;
      ?>
      <div class="cr-advisory-item<?= $isDanger ? ' is-danger' : ' is-warning' ?>">
        <div class="cr-advisory-copy">
          <strong><?= esc($a['condition_label']) ?></strong>
          <span><?= esc($a['cohort_summary'] ?? 'Campus') ?></span>
        </div>
        <span class="cr-advisory-pill<?= $isDanger ? ' is-danger' : ' is-warning' ?>">
          <?= $aCount ?> <?= $aCount === 1 ? 'case' : 'cases' ?>
        </span>
      </div>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endif; ?>

  <!-- Top KPI Strip (4 Balanced Architectural Cards) -->
  <section class="cr-kpi-grid" aria-label="Report summary metrics">
    <article class="cr-kpi-card cr-kpi-card--brand">
      <div class="cr-kpi-head">
        <span class="cr-kpi-label">Total Encounters</span>
        <span class="cr-kpi-icon-box" aria-hidden="true"><i class="bi bi-clipboard2-pulse" aria-hidden="true"></i></span>
      </div>
      <div class="cr-kpi-value-row">
        <span class="cr-kpi-value"><?= number_format($totalEncounters) ?></span>
        <?php if ($totalEncounters > 0): ?><span class="cr-kpi-chip cr-kpi-chip--neutral"><?= esc($paceText) ?></span><?php endif; ?>
      </div>
      <div class="cr-kpi-visual">
        <div class="cr-split-bar" aria-hidden="true">
          <?php if ($totalEncounters > 0): ?>
            <span class="cr-split-seg cr-split-seg--brand" style="width: <?= $studentPct ?>%"></span>
            <?php if ($employeeCount > 0): ?><span class="cr-split-seg cr-split-seg--neutral" style="width: <?= $employeePct ?>%"></span><?php endif; ?>
          <?php endif; ?>
        </div>
      </div>
      <div class="cr-kpi-meta">
        <span>Students <strong><?= number_format($studentCount) ?></strong></span>
        <span class="cr-meta-dot" aria-hidden="true">·</span>
        <span>Employees <strong><?= number_format($employeeCount) ?></strong></span>
      </div>
    </article>

    <article class="cr-kpi-card cr-kpi-card--emerald">
      <div class="cr-kpi-head">
        <span class="cr-kpi-label">Clinical Resolution</span>
        <span class="cr-kpi-icon-box" aria-hidden="true"><i class="bi bi-check2-circle" aria-hidden="true"></i></span>
      </div>
      <div class="cr-kpi-value-row">
        <span class="cr-kpi-value"><?= number_format($resolvedCount) ?></span>
        <?php if ($totalEncounters > 0): ?><span class="cr-kpi-chip cr-kpi-chip--emerald"><?= number_format($resolvedPct, 1) ?>%</span><?php endif; ?>
      </div>
      <div class="cr-kpi-visual">
        <div class="cr-split-bar" aria-hidden="true">
          <?php if ($totalEncounters > 0): ?>
            <?php if ($completedCount > 0): ?><span class="cr-split-seg cr-split-seg--emerald" style="width: <?= $completedPctBar ?>%"></span><?php endif; ?>
            <?php if ($referredCount > 0): ?><span class="cr-split-seg cr-split-seg--slate" style="width: <?= $referredPctBar ?>%"></span><?php endif; ?>
            <?php if ($inProgressCount > 0): ?><span class="cr-split-seg cr-split-seg--amber" style="width: <?= $openPctBar ?>%"></span><?php endif; ?>
          <?php endif; ?>
        </div>
      </div>
      <div class="cr-kpi-meta">
        <span>Completed <strong><?= number_format($completedCount) ?></strong></span>
        <span class="cr-meta-dot" aria-hidden="true">·</span>
        <span>Referred <strong><?= number_format($referredCount) ?></strong></span>
        <?php if ($inProgressCount > 0): ?>
        <span class="cr-meta-dot" aria-hidden="true">·</span>
        <span>Open <strong><?= number_format($inProgressCount) ?></strong></span>
        <?php endif; ?>
      </div>
    </article>

    <article class="cr-kpi-card cr-kpi-card--indigo">
      <div class="cr-kpi-head">
        <span class="cr-kpi-label">Medicines Dispensed</span>
        <span class="cr-kpi-icon-box" aria-hidden="true"><i class="bi bi-capsule" aria-hidden="true"></i></span>
      </div>
      <div class="cr-kpi-value-row">
        <span class="cr-kpi-value"><?= number_format($dispensedCount) ?></span>
        <span class="cr-kpi-unit"><?= $dispensedCount === 1 ? 'unit' : 'units' ?></span>
      </div>
      <div class="cr-kpi-visual cr-kpi-visual--text">
        <span class="cr-kpi-context">Avg <strong><?= esc($avgDispensed) ?></strong> / visit</span>
        <span class="cr-meta-dot" aria-hidden="true">·</span>
        <span class="cr-kpi-context"><strong><?= count($topMedicines) ?></strong> <?= count($topMedicines) === 1 ? 'item' : 'items' ?></span>
      </div>
      <div class="cr-kpi-meta">
        <span>Net FEFO deductions (excl. reversals)</span>
      </div>
    </article>

    <article class="cr-kpi-card <?= $isolationCount > 0 ? 'cr-kpi-card--rose' : 'cr-kpi-card--emerald' ?>">
      <div class="cr-kpi-head">
        <span class="cr-kpi-label">Surveillance &amp; Clearances</span>
        <span class="cr-kpi-icon-box" aria-hidden="true"><i class="bi bi-shield-check" aria-hidden="true"></i></span>
      </div>
      <div class="cr-kpi-value-row">
        <span class="cr-kpi-value"><?= number_format($isolationCount) ?></span>
        <span class="cr-kpi-unit"><?= $isolationCount === 1 ? 'isolation' : 'isolations' ?></span>
        <?php if ($clearanceTotal > 0): ?><span class="cr-kpi-chip cr-kpi-chip--emerald"><?= number_format($clearedPct, 1) ?>% cleared</span><?php endif; ?>
      </div>
      <div class="cr-kpi-visual">
        <div class="cr-split-bar" aria-hidden="true">
          <?php if ($clearanceTotal > 0): ?>
            <?php if ($clearedCount > 0): ?><span class="cr-split-seg cr-split-seg--emerald" style="width: <?= $clearedPct ?>%"></span><?php endif; ?>
            <?php if ($pendingClearanceCount > 0): ?><span class="cr-split-seg cr-split-seg--amber" style="width: <?= $pendingPct ?>%"></span><?php endif; ?>
            <?php if ($holdClearanceCount > 0): ?><span class="cr-split-seg cr-split-seg--rose" style="width: <?= $holdPct ?>%"></span><?php endif; ?>
          <?php endif; ?>
        </div>
      </div>
      <div class="cr-kpi-meta">
        <span>SY Cleared <strong><?= number_format($clearedCount) ?></strong></span>
        <span class="cr-meta-dot" aria-hidden="true">·</span>
        <span>Pending <strong><?= number_format($pendingClearanceCount) ?></strong></span>
        <span class="cr-meta-dot" aria-hidden="true">·</span>
        <span>Hold <strong><?= number_format($holdClearanceCount) ?></strong></span>
      </div>
    </article>
  </section>

  <!-- Adaptive Encounter Volume Telemetry (Daily or Monthly) -->
  <section class="cr-panel" aria-labelledby="cr-trend-heading">
    <div class="cr-panel-head">
      <div class="cr-panel-head-title">
        <h2 class="cr-panel-title" id="cr-trend-heading">
          <?= $granularity === 'day' ? 'Daily Encounter Volume' : 'Monthly Encounter Volume' ?>
        </h2>
        <p class="cr-panel-sub mb-0">
          <?= $granularity === 'day'
              ? 'Recorded clinic encounters by calendar day across ' . esc($coverageDisplay) . '.'
              : 'Recorded clinic encounters by calendar month across the selected reporting horizon.' ?>
        </p>
      </div>
      <?php if ($seriesTotal > 0 && $trendPoints !== []): ?>
      <div class="cr-panel-metrics">
        <?php if ($peakLabel !== null): ?>
        <div class="cr-metric-inline">
          <span class="cr-metric-k"><?= $granularity === 'day' ? 'Peak day' : 'Peak month' ?></span>
          <strong class="cr-metric-v"><?= esc($granularity === 'day' ? $peakShortLabel : $peakLabel) ?> · <?= number_format($peakCount) ?></strong>
        </div>
        <?php endif; ?>
        <div class="cr-metric-inline">
          <span class="cr-metric-k"><?= $granularity === 'day' ? 'Daily avg' : 'Monthly avg' ?></span>
          <strong class="cr-metric-v"><?= number_format($seriesAvg, 1) ?></strong>
        </div>
        <div class="cr-metric-inline">
          <span class="cr-metric-k">Period total</span>
          <strong class="cr-metric-v"><?= number_format($seriesTotal) ?></strong>
        </div>
      </div>
      <?php endif; ?>
    </div>

    <div class="cr-panel-body">
      <?php if ($seriesTotal === 0 || $trendPoints === []): ?>
        <div class="cr-empty">
          <i class="bi bi-bar-chart" aria-hidden="true"></i>
          <span>No clinical encounters recorded within this reporting range.</span>
        </div>
      <?php else: ?>
        <?php
        $chartPayload = json_encode([
            'granularity' => $granularity,
            'series'      => $trendPoints,
            'total'       => $seriesTotal,
            'avg'         => $seriesAvg,
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        ?>
        <div class="cr-chart-stage" data-cr-monthly-viz data-series="<?= esc($chartPayload, 'attr') ?>">
          <div class="cr-chart-svg-wrap" data-cr-svg-host></div>
          <div class="cr-chart-tooltip" data-cr-tooltip hidden></div>
        </div>

        <?php if ($granularity === 'month' && $pointCount > 1): ?>
        <div class="cr-month-grid" role="list" aria-label="Monthly encounter counts">
          <?php foreach ($trendPoints as $idx => $m):
              $cnt = (int) ($m['count'] ?? 0);
              $share = $seriesTotal > 0 ? round(($cnt / $seriesTotal) * 100, 1) : 0.0;
              $isPeakCell = $peakKey !== null && ($m['key'] ?? '') === $peakKey && $cnt > 0;
          ?>
          <div class="cr-month-cell<?= $isPeakCell ? ' is-peak' : '' ?>" role="listitem" data-cr-month-col="<?= $idx ?>">
            <span class="cr-month-label"><?= esc($m['label']) ?></span>
            <strong class="cr-month-val"><?= number_format($cnt) ?></strong>
            <span class="cr-month-share"><?= number_format($share, 1) ?>%</span>
          </div>
          <?php endforeach; ?>
        </div>
        <?php else: ?>
        <div class="cr-day-summary-strip" role="list" aria-label="Period telemetry summary">
          <div class="cr-day-summary-cell" role="listitem">
            <span class="cr-day-summary-label">Peak <?= $granularity === 'day' ? 'Day' : 'Month' ?></span>
            <strong class="cr-day-summary-val"><?= $peakCount > 0 ? number_format($peakCount) : '—' ?></strong>
            <span class="cr-day-summary-sub"><?= $peakLabel ? esc($peakLabel) : 'No visits' ?></span>
          </div>
          <div class="cr-day-summary-cell" role="listitem">
            <span class="cr-day-summary-label">Active <?= $granularity === 'day' ? 'Clinic Days' : 'Months' ?></span>
            <strong class="cr-day-summary-val"><?= number_format($activeBuckets) ?> <span class="cr-day-summary-of">of <?= number_format($pointCount) ?></span></strong>
            <span class="cr-day-summary-sub"><?= $pointCount > 0 ? number_format(($activeBuckets / $pointCount) * 100, 0) . '% with visits' : '—' ?></span>
          </div>
          <div class="cr-day-summary-cell" role="listitem">
            <span class="cr-day-summary-label">Avg per Active <?= $granularity === 'day' ? 'Day' : 'Month' ?></span>
            <strong class="cr-day-summary-val"><?= number_format($activeAvg, 1) ?></strong>
            <span class="cr-day-summary-sub">Across active periods</span>
          </div>
          <div class="cr-day-summary-cell" role="listitem">
            <span class="cr-day-summary-label">Total Encounters</span>
            <strong class="cr-day-summary-val"><?= number_format($seriesTotal) ?></strong>
            <span class="cr-day-summary-sub"><?= esc($coverageDisplay) ?></span>
          </div>
        </div>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </section>

  <!-- 2x2 Analytical Breakdown Grid -->
  <div class="cr-breakdown-grid">
    <!-- 1. Chief Complaints Breakdown -->
    <section class="cr-panel" aria-labelledby="cr-complaints-heading">
      <div class="cr-panel-head">
        <div>
          <h2 class="cr-panel-title" id="cr-complaints-heading">
            <i class="bi bi-journal-medical cr-panel-title-icon" aria-hidden="true"></i> Chief Complaints Breakdown
          </h2>
          <p class="cr-panel-sub mb-0">Recorded presentation categories ordered by frequency.</p>
        </div>
        <span class="cr-panel-count"><?= count($complaints) ?> <?= count($complaints) === 1 ? 'category' : 'categories' ?></span>
      </div>
      <div class="cr-table-wrap">
        <table class="table table-sm align-middle mb-0 cr-data-table" data-mobile-cards="false" data-no-mobile-cards="true">
          <thead>
            <tr>
              <th scope="col">Category / Complaint</th>
              <th scope="col" class="cr-col-bar">Share</th>
              <th scope="col" class="text-end">Cases</th>
            </tr>
          </thead>
          <tbody>
            <?php if ($complaints === []): ?>
              <tr><td colspan="3" class="cr-empty-td">No recorded complaints.</td></tr>
            <?php else: ?>
              <?php foreach ($complaints as $label => $cnt):
                  $cntInt = (int) $cnt;
                  $share = round(($cntInt / $complaintsTotal) * 100, 1);
                  $barWidth = round(($cntInt / $complaintsMax) * 100, 1);
              ?>
              <tr>
                <td class="cr-label-cell"><?= esc($label) ?></td>
                <td class="cr-col-bar">
                  <div class="cr-bar-cell">
                    <span class="cr-bar-track" aria-hidden="true"><span class="cr-bar-fill cr-bar-fill--brand" style="width: <?= $barWidth ?>%"></span></span>
                    <span class="cr-bar-pct"><?= number_format($share, 1) ?>%</span>
                  </div>
                </td>
                <td class="text-end cr-num-cell">
                  <span><?= number_format($cntInt) ?></span>
                  <span class="cr-mobile-pct"><?= number_format($share, 1) ?>%</span>
                </td>
              </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </section>

    <!-- 2. Clinical Dispositions -->
    <section class="cr-panel" aria-labelledby="cr-dispositions-heading">
      <div class="cr-panel-head">
        <div>
          <h2 class="cr-panel-title" id="cr-dispositions-heading">
            <i class="bi bi-signpost-split cr-panel-title-icon" aria-hidden="true"></i> Clinical Dispositions
          </h2>
          <p class="cr-panel-sub mb-0">Recorded clinical outcomes for encounters in this horizon.</p>
        </div>
        <span class="cr-panel-count"><?= number_format($totalEncounters) ?> <?= $totalEncounters === 1 ? 'encounter' : 'encounters' ?></span>
      </div>
      <div class="cr-table-wrap">
        <table class="table table-sm align-middle mb-0 cr-data-table" data-mobile-cards="false" data-no-mobile-cards="true">
          <thead>
            <tr>
              <th scope="col">Outcome / Disposition</th>
              <th scope="col" class="cr-col-bar">Share</th>
              <th scope="col" class="text-end">Visits</th>
            </tr>
          </thead>
          <tbody>
            <?php if ($dispositions === []): ?>
              <tr><td colspan="3" class="cr-empty-td">No dispositions logged.</td></tr>
            <?php else: ?>
              <?php foreach ($dispositions as $label => $cnt):
                  $cntInt = (int) $cnt;
                  $share = round(($cntInt / $dispositionsTotal) * 100, 1);
                  $barWidth = round(($cntInt / $dispositionsMax) * 100, 1);
                  $tone = $dispositionTone((string) $label);
              ?>
              <tr>
                <td class="cr-label-cell">
                  <span class="cr-disp-label">
                    <span class="cr-disp-dot cr-disp-dot--<?= esc($tone, 'attr') ?>" aria-hidden="true"></span>
                    <span><?= esc($label) ?></span>
                  </span>
                </td>
                <td class="cr-col-bar">
                  <div class="cr-bar-cell">
                    <span class="cr-bar-track" aria-hidden="true"><span class="cr-bar-fill cr-bar-fill--<?= esc($tone, 'attr') ?>" style="width: <?= $barWidth ?>%"></span></span>
                    <span class="cr-bar-pct"><?= number_format($share, 1) ?>%</span>
                  </div>
                </td>
                <td class="text-end cr-num-cell">
                  <span><?= number_format($cntInt) ?></span>
                  <span class="cr-mobile-pct"><?= number_format($share, 1) ?>%</span>
                </td>
              </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </section>

    <!-- 3. Top Dispensed Medicines (Net FEFO) -->
    <section class="cr-panel" aria-labelledby="cr-medicines-heading">
      <div class="cr-panel-head">
        <div>
          <h2 class="cr-panel-title" id="cr-medicines-heading">
            <i class="bi bi-capsule cr-panel-title-icon" aria-hidden="true"></i> Top Dispensed Medicines
          </h2>
          <p class="cr-panel-sub mb-0">Net FEFO allocations excluding reversed dispensations.</p>
        </div>
        <span class="cr-panel-count"><?= number_format($dispensedCount) ?> <?= $dispensedCount === 1 ? 'unit' : 'units' ?></span>
      </div>
      <div class="cr-table-wrap">
        <table class="table table-sm align-middle mb-0 cr-data-table" data-mobile-cards="false" data-no-mobile-cards="true">
          <thead>
            <tr>
              <th scope="col">Medicine</th>
              <th scope="col" class="text-end">Visits</th>
              <th scope="col" class="text-end">Qty</th>
            </tr>
          </thead>
          <tbody>
            <?php if ($topMedicines === []): ?>
              <tr><td colspan="3" class="cr-empty-td">No medicines dispensed in this range.</td></tr>
            <?php else: ?>
              <?php foreach ($topMedicines as $idx => $med):
                  $qty = (int) ($med['total_qty'] ?? 0);
                  $barWidth = round(($qty / $topMedMax) * 100, 1);
                  $unitLabel = $pluralizeUnit($qty, (string) ($med['unit'] ?? 'unit'));
                  $dosageForm = trim((string) ($med['dosage_form'] ?? ''));
              ?>
              <tr>
                <td class="cr-label-cell">
                  <div class="cr-med-row">
                    <span class="cr-rank"><?= str_pad((string) ($idx + 1), 2, '0', STR_PAD_LEFT) ?></span>
                    <div class="cr-med-copy">
                      <div class="cr-med-title-line">
                        <span class="cr-med-name"><?= esc($med['name']) ?></span>
                        <?php if ($dosageForm !== ''): ?>
                          <span class="cr-form-chip"><?= esc(ucfirst(strtolower($dosageForm))) ?></span>
                        <?php endif; ?>
                      </div>
                      <span class="cr-bar-track cr-bar-track--thin" aria-hidden="true"><span class="cr-bar-fill cr-bar-fill--indigo" style="width: <?= $barWidth ?>%"></span></span>
                    </div>
                  </div>
                </td>
                <td class="text-end cr-num-muted"><?= number_format((int) ($med['encounter_count'] ?? 0)) ?></td>
                <td class="text-end cr-num-cell text-nowrap"><?= number_format($qty) ?> <span class="cr-unit-text"><?= esc($unitLabel) ?></span></td>
              </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </section>

    <!-- 4. Communicable Diseases & SY Clearances -->
    <section class="cr-panel" aria-labelledby="cr-communicable-heading">
      <div class="cr-panel-head">
        <div>
          <h2 class="cr-panel-title" id="cr-communicable-heading">
            <i class="bi bi-shield-plus cr-panel-title-icon" aria-hidden="true"></i> Communicable &amp; SY Clearances
          </h2>
          <p class="cr-panel-sub mb-0">Isolation cases in range and SY <?= esc($schoolYearDisplay) ?> enrollment clearances.</p>
        </div>
        <a href="<?= esc(site_url('/clinic/isolation'), 'attr') ?>" class="cr-panel-link d-print-none">
          Manage <i class="bi bi-arrow-right" aria-hidden="true"></i>
        </a>
      </div>
      <div class="cr-panel-body cr-communicable-body">
        <div class="cr-subblock">
          <div class="cr-subblock-head">
            <h3 class="cr-subblock-title">Communicable Cases in Range</h3>
            <span class="cr-panel-count"><?= number_format($isolationCount) ?> logged</span>
          </div>
          <?php if ($isolationSummary === []): ?>
            <p class="cr-empty-inline mb-0">No communicable isolation cases logged within range.</p>
          <?php else: ?>
            <table class="table table-sm align-middle mb-0 cr-data-table cr-data-table--inner" data-mobile-cards="false" data-no-mobile-cards="true">
              <tbody>
                <?php foreach ($isolationSummary as $iso):
                    $isoCnt = (int) ($iso['count'] ?? 0);
                    $barWidth = round(($isoCnt / $isolationMax) * 100, 1);
                ?>
                <tr>
                  <td class="cr-label-cell"><?= esc($iso['label']) ?></td>
                  <td class="cr-col-bar">
                    <div class="cr-bar-cell">
                      <span class="cr-bar-track" aria-hidden="true"><span class="cr-bar-fill cr-bar-fill--rose" style="width: <?= $barWidth ?>%"></span></span>
                    </div>
                  </td>
                  <td class="text-end cr-num-cell"><?= number_format($isoCnt) ?></td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          <?php endif; ?>
        </div>

        <div class="cr-subblock cr-subblock--clearances">
          <div class="cr-subblock-head">
            <div class="cr-clearance-title-wrap">
              <h3 class="cr-subblock-title">SY <?= esc($schoolYearDisplay) ?> Enrollment Clearances</h3>
              <?php if ($clearanceTotal > 0): ?>
                <span class="cr-kpi-chip cr-kpi-chip--emerald"><?= number_format($clearedPct, 1) ?>% Cleared</span>
              <?php endif; ?>
            </div>
            <span class="cr-panel-count"><?= number_format($clearanceTotal) ?> total records</span>
          </div>

          <?php if ($clearanceTotal > 0): ?>
          <div class="cr-clearance-bar" role="img" aria-label="SY <?= esc($schoolYearDisplay) ?> clearances: <?= number_format($clearedCount) ?> cleared, <?= number_format($pendingClearanceCount) ?> pending labs, <?= number_format($holdClearanceCount) ?> on hold">
            <?php if ($clearedCount > 0): ?><span class="cr-cl-seg cr-cl-seg--cleared" style="width: <?= $clearedPct ?>%"></span><?php endif; ?>
            <?php if ($pendingClearanceCount > 0): ?><span class="cr-cl-seg cr-cl-seg--pending" style="width: <?= $pendingPct ?>%"></span><?php endif; ?>
            <?php if ($holdClearanceCount > 0): ?><span class="cr-cl-seg cr-cl-seg--hold" style="width: <?= $holdPct ?>%"></span><?php endif; ?>
          </div>
          <?php endif; ?>

          <div class="cr-clearance-grid">
            <div class="cr-clearance-stat cr-clearance-stat--cleared">
              <span class="cr-status-line" data-tone="cleared"><span class="cr-dot" aria-hidden="true"></span>Cleared</span>
              <strong class="cr-clearance-num"><?= number_format($clearedCount) ?></strong>
              <span class="cr-clearance-pct"><?= number_format($clearedPct, 1) ?>%</span>
            </div>
            <div class="cr-clearance-stat cr-clearance-stat--pending">
              <span class="cr-status-line" data-tone="pending"><span class="cr-dot" aria-hidden="true"></span>Pending Labs</span>
              <strong class="cr-clearance-num"><?= number_format($pendingClearanceCount) ?></strong>
              <span class="cr-clearance-pct"><?= number_format($pendingPct, 1) ?>%</span>
            </div>
            <div class="cr-clearance-stat cr-clearance-stat--hold">
              <span class="cr-status-line" data-tone="hold"><span class="cr-dot" aria-hidden="true"></span>Hold / Follow-up</span>
              <strong class="cr-clearance-num"><?= number_format($holdClearanceCount) ?></strong>
              <span class="cr-clearance-pct"><?= number_format($holdPct, 1) ?>%</span>
            </div>
          </div>
        </div>
      </div>
    </section>
  </div>

  <!-- Print-only Institutional Signatories -->
  <footer class="cr-print-footer">
    <div class="cr-sig-block">
      <div class="cr-sig-line"></div>
      <div class="cr-sig-role">Prepared by</div>
      <div class="cr-sig-sub">University Clinic Staff / Nurse</div>
    </div>
    <div class="cr-sig-block">
      <div class="cr-sig-line"></div>
      <div class="cr-sig-role">Noted by</div>
      <div class="cr-sig-sub">University Physician / Director of Student Services</div>
    </div>
  </footer>
</div>
