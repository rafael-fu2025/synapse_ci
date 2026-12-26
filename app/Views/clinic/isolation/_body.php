<?php
$tz = new \DateTimeZone('Asia/Manila');
$todayDt = new \DateTimeImmutable($today, $tz);
$monthStartDt = new \DateTimeImmutable($monthStart, $tz);
$daysInMonth = (int) $monthStartDt->format('t');
$leadingEmpty = ((int) $monthStartDt->format('N')) - 1; // Mon = 0 .. Sun = 6

$fmtDate = static function (?string $iso) use ($tz): string {
    $raw = trim((string) $iso);
    if ($raw === '') {
        return '—';
    }
    try {
        return (new \DateTimeImmutable($raw, $tz))->format('M j, Y');
    } catch (\Throwable) {
        return $raw;
    }
};

$calendarCases = is_array($calendarCases ?? null) ? $calendarCases : $cases;
$overdueCount = (int) ($overdueCount ?? 0);
$crossMonthUnresolvedCount = (int) ($crossMonthUnresolvedCount ?? 0);
$searchQ = (string) ($filters['q'] ?? '');
$currentPage = (int) ($pagination['page'] ?? 1);
$isCrossMonthRoster = in_array((string) ($filters['status'] ?? 'all'), ['active_isolation', 'awaiting_clearance'], true);

$conditionTones = [
    'chickenpox' => 'crimson',
    'measles'    => 'brand',
    'dengue'     => 'amber',
    'covid19'    => 'indigo',
    'influenza'  => 'teal',
    'ptb'        => 'slate',
    'mumps'      => 'violet',
    'other'      => 'zinc',
];

$shortConditionLabels = [
    'chickenpox' => 'Chickenpox',
    'measles'    => 'Measles',
    'dengue'     => 'Dengue',
    'covid19'    => 'COVID-19',
    'influenza'  => 'Influenza',
    'ptb'        => 'PTB',
    'mumps'      => 'Mumps',
    'other'      => 'Other',
];

$totalLoggedAll = 0;
foreach ($conditionCounts as $cc) {
    $totalLoggedAll += (int) ($cc['total'] ?? 0);
}
$activeSharePct = $totalLoggedAll > 0 ? round(((int) $activeCount / $totalLoggedAll) * 100, 1) : 0.0;

// Pick top 3 conditions by active count DESC, then total DESC, with clinical defaults as tie-breakers
$defaultOrder = ['chickenpox', 'measles', 'dengue', 'influenza', 'covid19', 'ptb', 'mumps', 'other'];
$rankedCodes = array_keys($conditions);
usort($rankedCodes, static function (string $a, string $b) use ($conditionCounts, $defaultOrder): int {
    $ca = $conditionCounts[$a] ?? ['active' => 0, 'total' => 0];
    $cb = $conditionCounts[$b] ?? ['active' => 0, 'total' => 0];
    if ($cb['active'] !== $ca['active']) {
        return $cb['active'] <=> $ca['active'];
    }
    if ($cb['total'] !== $ca['total']) {
        return $cb['total'] <=> $ca['total'];
    }
    return array_search($a, $defaultOrder, true) <=> array_search($b, $defaultOrder, true);
});
$highlightCodes = array_slice($rankedCodes, 0, 3);

// Map overlapping cases per day from $calendarCases (always full month, never truncated by roster pagination)
$casesByDay = [];
$monthConditionSet = [];
$monthActiveCount = 0;
$monthClearedCount = 0;
$monthHospitalizedCount = 0;
foreach ($calendarCases as $c) {
    $st = (string) ($c['clearance_status'] ?? 'active_isolation');
    if ($st === 'cleared') {
        $monthClearedCount++;
    } elseif ($st === 'hospitalized') {
        $monthHospitalizedCount++;
    } else {
        $monthActiveCount++;
    }
    $code = (string) ($c['condition_code'] ?? 'other');
    $monthConditionSet[$code] = true;
    for ($d = 1; $d <= $daysInMonth; $d++) {
        $iso = $month . '-' . str_pad((string) $d, 2, '0', STR_PAD_LEFT);
        if ($c['isolation_start_date'] <= $iso && $c['isolation_end_date'] >= $iso) {
            $casesByDay[$iso][] = $c;
        }
    }
}

// Serialize lightweight client-side lookup for Day Inspector drawer (zero <script> tags in fragment)
$inspectorCases = [];
foreach ($calendarCases as $c) {
    $code = (string) ($c['condition_code'] ?? 'other');
    $isUnreadable = !empty($c['decryption_failed']) || $code === \App\Services\Clinic\IsolationTrackingService::REDACTED_CONDITION_PLACEHOLDER;
    $cohort = !empty($c['program'])
        ? trim((string) $c['program'] . (!empty($c['year_level']) ? ' · ' . $c['year_level'] : ''))
        : (!empty($c['emp_dept']) ? (string) $c['emp_dept'] : ucfirst((string) ($c['kind'] ?? 'Campus')));
    $startDisplay = $fmtDate((string) $c['isolation_start_date']);
    $endDisplay = $fmtDate((string) $c['isolation_end_date']);
    $days = max(1, (int) $c['isolation_days']);
    $inspectorCases[(int) $c['id']] = [
        'id'              => (int) $c['id'],
        'person_id'       => (int) $c['person_id'],
        'patient_url'     => site_url('/clinic/patients/' . (int) $c['person_id']),
        'clear_url'       => site_url('/clinic/isolation/' . (int) $c['id'] . '/clear'),
        'extend_url'      => site_url('/clinic/isolation/' . (int) $c['id'] . '/extend'),
        'certificate_url' => site_url('/clinic/isolation/' . (int) $c['id'] . '/certificate'),
        'name'            => (string) ($c['last_name'] . ', ' . $c['first_name']),
        'mis_id'          => (string) ($c['mis_id'] ?? ''),
        'cohort'          => $cohort,
        'condition'       => $isUnreadable ? 'Unreadable diagnosis (key mismatch)' : (string) ($conditions[$code] ?? $code),
        'condition_sub'   => $isUnreadable ? 'Contact administrator to verify encryption key.' : (string) ($c['condition_other'] ?? ''),
        'tone'            => $isUnreadable ? 'crimson' : ($conditionTones[$code] ?? 'zinc'),
        'start'           => (string) $c['isolation_start_date'],
        'end'             => (string) $c['isolation_end_date'],
        'start_display'   => $startDisplay,
        'end_display'     => $endDisplay,
        'window_display'  => $startDisplay . ' → ' . $endDisplay . ' (' . $days . 'd)',
        'days'            => $days,
        'status'          => (string) ($c['clearance_status'] ?? 'active_isolation'),
        'notes'           => (string) ($c['notes'] ?? ''),
    ];
}
$dayIndexMap = [];
foreach ($casesByDay as $iso => $list) {
    $dayIndexMap[$iso] = array_map(static fn (array $item): int => (int) $item['id'], $list);
}
$calendarPayload = json_encode([
    'today'    => $today,
    'canWrite' => !empty($canWrite),
    'cases'    => $inspectorCases,
    'byDay'    => $dayIndexMap,
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

// Pick default active day for mobile tap-to-inspect strip
$defaultSelectedDay = '';
if (isset($casesByDay[$today])) {
    $defaultSelectedDay = $today;
} elseif ($casesByDay !== []) {
    $keys = array_keys($casesByDay);
    $defaultSelectedDay = (string) end($keys);
} elseif (str_starts_with($today, $month . '-')) {
    $defaultSelectedDay = $today;
}
?>
<div class="iso-body-content"
     data-iso-content
     data-month="<?= esc($month, 'attr') ?>"
     data-month-label="<?= esc($monthLabel, 'attr') ?>"
     data-prev-month="<?= esc($prevMonth, 'attr') ?>"
     data-next-month="<?= esc($nextMonth, 'attr') ?>"
     data-condition="<?= esc($filters['condition'], 'attr') ?>"
     data-status="<?= esc($filters['status'], 'attr') ?>"
     data-q="<?= esc($searchQ, 'attr') ?>"
     data-page="<?= $currentPage ?>"
     data-overdue-count="<?= $overdueCount ?>">

  <!-- 1. Anonymized Threshold Advisories (Solid Left-Accent Card, Zero Pastel Banner) -->
  <?php if (!empty($alerts)): ?>
  <section class="iso-advisory" aria-label="Anonymized communicable threshold alerts">
    <div class="iso-advisory-head">
      <div class="iso-advisory-heading">
        <span class="iso-advisory-title">
          <i class="bi bi-exclamation-octagon-fill" aria-hidden="true"></i>
          Anonymized Communicable Threshold Advisories
        </span>
        <span class="iso-advisory-sub">Threshold &ge;2 distinct patients per condition within 14 days · Aggregates exclude patient identity.</span>
      </div>
      <span class="iso-advisory-window">14-day window</span>
    </div>
    <div class="iso-advisory-grid">
      <?php foreach ($alerts as $alert):
          $aCode = (string) ($alert['condition_code'] ?? '');
          $aLabel = (string) ($alert['condition_label'] ?? $aCode);
          $aCount = (int) ($alert['case_count'] ?? 0);
          $aCohort = (string) ($alert['cohort_summary'] ?? 'Campus-wide');
          $isHigh = ($alert['severity'] ?? '') === 'danger';
          $isFiltered = $filters['condition'] === $aCode;
          $advisoryHref = site_url('/clinic/announcements/create?' . http_build_query([
              'prefill_pinned'   => '1',
              'prefill_audience' => 'all',
              'prefill_title'    => 'Health Advisory: ' . $aLabel . ' Prevention Reminder',
              'prefill_body'     => "The University Clinic has observed increased {$aLabel} activity over the past 14 days ({$aCount} cases campus-wide). Students and employees experiencing symptoms are advised to stay home, avoid close contact, and coordinate with the University Clinic before returning to campus. Maintain regular hand hygiene and respiratory etiquette.",
          ]));
      ?>
      <div class="iso-advisory-card-wrap<?= $isFiltered ? ' is-selected' : '' ?>">
        <button type="button"
                class="iso-advisory-card<?= $isFiltered ? ' is-selected' : '' ?>"
                data-iso-quick-condition="<?= esc($aCode, 'attr') ?>"
                title="Filter isolation calendar by <?= esc($aLabel, 'attr') ?>">
          <div class="iso-advisory-copy">
            <span class="iso-advisory-name">
              <span class="iso-cond-dot" data-tone="<?= esc($conditionTones[$aCode] ?? 'crimson', 'attr') ?>" aria-hidden="true"></span>
              <strong><?= esc($aLabel) ?></strong>
            </span>
            <span class="iso-advisory-cohort"><?= esc($aCohort) ?></span>
          </div>
          <span class="iso-advisory-count<?= $isHigh ? ' is-danger' : ' is-warn' ?>"><?= $aCount ?> <?= $aCount === 1 ? 'case' : 'cases' ?></span>
        </button>
        <?php if (!empty($canManageAnnouncements)): ?>
          <a href="<?= esc($advisoryHref, 'attr') ?>"
             class="iso-advisory-draft-link"
             data-app-modal-open
             title="Draft a pinned campus health advisory without patient identifiers">
            <i class="bi bi-megaphone" aria-hidden="true"></i> Draft Advisory
          </a>
        <?php endif; ?>
      </div>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endif; ?>

  <!-- 1b. Cross-Month Unresolved / Overdue Clearance Banner -->
  <?php if (($overdueCount > 0 || $crossMonthUnresolvedCount > 0) && ($filters['status'] ?? 'all') !== 'awaiting_clearance'): ?>
  <section class="iso-overdue-bar" role="status" aria-label="Unresolved isolation clearances">
    <div class="iso-overdue-copy">
      <i class="bi bi-clock-history" aria-hidden="true"></i>
      <span>
        <?php if ($overdueCount > 0): ?>
          <strong><?= $overdueCount ?></strong> <?= $overdueCount === 1 ? 'isolation case has' : 'isolation cases have' ?> elapsed past their monitoring window and await clearance.
        <?php endif; ?>
        <?php if ($crossMonthUnresolvedCount > 0): ?>
          <strong><?= $crossMonthUnresolvedCount ?></strong> open <?= $crossMonthUnresolvedCount === 1 ? 'case falls' : 'cases fall' ?> outside <?= esc($monthLabel) ?>.
        <?php endif; ?>
      </span>
    </div>
    <div class="d-flex flex-wrap gap-2">
      <?php if ($overdueCount > 0): ?>
        <button type="button"
                class="btn btn-outline-danger btn-sm"
                data-iso-status-tab="awaiting_clearance">
          Review Awaiting Clearance (<?= $overdueCount ?>)
        </button>
      <?php elseif ($crossMonthUnresolvedCount > 0): ?>
        <button type="button"
                class="btn btn-outline-secondary btn-sm"
                data-iso-status-tab="active_isolation">
          View All Open Cases
        </button>
      <?php endif; ?>
    </div>
  </section>
  <?php endif; ?>

  <!-- 2. Four Architectural Solid KPI Cards -->
  <section class="iso-kpi-grid" aria-label="Isolation summary metrics">
    <article class="iso-kpi-card iso-kpi-card--lead">
      <div class="iso-kpi-head">
        <span class="iso-kpi-label">Active Isolation</span>
        <i class="bi bi-shield-exclamation iso-kpi-icon" aria-hidden="true"></i>
      </div>
      <div class="iso-kpi-val-row">
        <span class="iso-kpi-value"><?= number_format((int) ($activeCount ?? 0)) ?></span>
        <span class="iso-kpi-status" data-tone="<?= ((int) ($activeCount ?? 0)) > 0 ? 'active' : 'cleared' ?>">
          <span class="iso-dot" aria-hidden="true"></span><?= ((int) ($activeCount ?? 0)) > 0 ? 'Monitoring' : 'Clear' ?>
        </span>
      </div>
      <div class="iso-kpi-bar" aria-hidden="true">
        <span class="iso-kpi-bar-fill" data-tone="crimson" style="width: <?= $activeSharePct ?>%"></span>
      </div>
      <div class="iso-kpi-meta">
        <span>In <?= esc($monthLabel) ?>: <strong><?= $monthActiveCount ?></strong> active</span>
        <span aria-hidden="true">·</span>
        <span><strong><?= $overdueCount ?></strong> overdue</span>
      </div>
    </article>

    <?php foreach ($highlightCodes as $code):
        $counts = $conditionCounts[$code] ?? ['active' => 0, 'total' => 0];
        $activeVal = (int) $counts['active'];
        $totalVal = (int) $counts['total'];
        $barPct = $totalVal > 0 ? round(($activeVal / $totalVal) * 100, 1) : 0.0;
        $tone = $conditionTones[$code] ?? 'zinc';
        $isSelected = $filters['condition'] === $code;
    ?>
    <button type="button"
            class="iso-kpi-card iso-kpi-card--filter<?= $isSelected ? ' is-selected' : '' ?>"
            data-iso-quick-condition="<?= esc($code, 'attr') ?>"
            title="Filter by <?= esc($conditions[$code] ?? $code, 'attr') ?>">
      <div class="iso-kpi-head">
        <span class="iso-kpi-label">
          <span class="iso-cond-dot" data-tone="<?= esc($tone, 'attr') ?>" aria-hidden="true"></span>
          <?= esc($conditions[$code] ?? $code) ?>
        </span>
        <span class="iso-kpi-total"><?= number_format($totalVal) ?> total</span>
      </div>
      <div class="iso-kpi-val-row">
        <span class="iso-kpi-value"><?= number_format($activeVal) ?></span>
        <span class="iso-kpi-unit">active</span>
      </div>
      <div class="iso-kpi-bar" aria-hidden="true">
        <span class="iso-kpi-bar-fill" data-tone="<?= esc($tone, 'attr') ?>" style="width: <?= $barPct ?>%"></span>
      </div>
      <div class="iso-kpi-meta">
        <span>Default protocol: <strong><?= (int) ($defaultDays[$code] ?? 5) ?>d</strong></span>
        <span aria-hidden="true">·</span>
        <span><?= $isSelected ? 'Filtered' : 'Click to filter' ?></span>
      </div>
    </button>
    <?php endforeach; ?>
  </section>

  <!-- 3. Interactive Monthly Isolation Calendar + Selected Day Inspector -->
  <section class="iso-panel" aria-labelledby="iso-calendar-heading"
           data-iso-calendar
           data-default-day="<?= esc($defaultSelectedDay, 'attr') ?>"
           data-calendar-payload="<?= esc($calendarPayload, 'attr') ?>">
    <div class="iso-panel-head">
      <div>
        <h2 class="iso-panel-title" id="iso-calendar-heading">Monthly Isolation Calendar · <?= esc($monthLabel) ?></h2>
        <p class="iso-panel-sub mb-0">Each bar shows a patient’s full isolation window. Click any bar or date to view details and update status.</p>
      </div>
      <div class="iso-calendar-meta">
        <div class="iso-status-key" aria-label="Status key">
          <span class="iso-legend-item"><span class="iso-key-swatch" data-key="active" aria-hidden="true"></span>Active</span>
          <span class="iso-legend-item"><span class="iso-key-swatch" data-key="overdue" aria-hidden="true"></span>Overdue</span>
          <span class="iso-legend-item"><span class="iso-key-swatch" data-key="hospitalized" aria-hidden="true"></span>Hospitalized</span>
          <span class="iso-legend-item"><span class="iso-key-swatch" data-key="cleared" aria-hidden="true"></span>Cleared</span>
        </div>
        <?php if ($monthConditionSet !== []): ?>
        <div class="iso-legend" aria-label="Condition color key">
          <?php foreach (array_keys($monthConditionSet) as $lCode): ?>
          <span class="iso-legend-item">
            <span class="iso-cond-dot" data-tone="<?= esc($conditionTones[$lCode] ?? 'zinc', 'attr') ?>" aria-hidden="true"></span>
            <?= esc($shortConditionLabels[$lCode] ?? $lCode) ?>
          </span>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <span class="iso-panel-count"><?= count($calendarCases) ?> <?= count($calendarCases) === 1 ? 'case' : 'cases' ?> overlapping</span>
      </div>
    </div>

    <div class="iso-cal-wrap">
      <div class="iso-cal-weekdays" aria-hidden="true">
        <span>Mon</span><span>Tue</span><span>Wed</span><span>Thu</span><span>Fri</span><span>Sat</span><span>Sun</span>
      </div>

      <div class="iso-cal-month" role="grid" aria-label="Monthly isolation calendar for <?= esc($monthLabel) ?>">
        <?php
        $totalCells = $leadingEmpty + $daysInMonth;
        $rows = (int) ceil($totalCells / 7);
        $maxVisibleLanes = 3;

        for ($rowIdx = 0; $rowIdx < $rows; $rowIdx++):
            $weekCols = [];
            $weekCaseMap = [];
            $colToIso = [];
            $firstValidIso = null;
            $lastValidIso = null;

            for ($colIdx = 0; $colIdx < 7; $colIdx++) {
                $dNum = ($rowIdx * 7 + $colIdx) - $leadingEmpty + 1;
                if ($dNum < 1 || $dNum > $daysInMonth) {
                    $weekCols[] = ['day' => null, 'iso' => null, 'col' => $colIdx + 1, 'weekend' => $colIdx >= 5];
                    continue;
                }
                $dIso = $month . '-' . str_pad((string) $dNum, 2, '0', STR_PAD_LEFT);
                $weekCols[] = ['day' => $dNum, 'iso' => $dIso, 'col' => $colIdx + 1, 'weekend' => $colIdx >= 5];
                $colToIso[$colIdx + 1] = $dIso;
                if ($firstValidIso === null) {
                    $firstValidIso = $dIso;
                }
                $lastValidIso = $dIso;
                foreach ($casesByDay[$dIso] ?? [] as $wc) {
                    $weekCaseMap[(int) $wc['id']] = $wc;
                }
            }

            $weekCases = array_values($weekCaseMap);
            usort($weekCases, static function (array $a, array $b): int {
                $cmp = strcmp((string) $a['isolation_start_date'], (string) $b['isolation_start_date']);
                if ($cmp !== 0) {
                    return $cmp;
                }
                $lenCmp = ((int) ($b['isolation_days'] ?? 0)) <=> ((int) ($a['isolation_days'] ?? 0));
                if ($lenCmp !== 0) {
                    return $lenCmp;
                }
                return ((int) $a['id']) <=> ((int) $b['id']);
            });

            $laneEnds = [];
            $weekBars = [];
            $colOverflow = array_fill(1, 7, 0);
            if ($firstValidIso !== null && $lastValidIso !== null) {
                $isoToCol = array_flip($colToIso);
                foreach ($weekCases as $wc) {
                    $wStartIso = max((string) $wc['isolation_start_date'], $firstValidIso);
                    $wEndIso = min((string) $wc['isolation_end_date'], $lastValidIso);
                    if (!isset($isoToCol[$wStartIso], $isoToCol[$wEndIso])) {
                        continue;
                    }
                    $startCol = (int) $isoToCol[$wStartIso];
                    $endCol = (int) $isoToCol[$wEndIso];
                    $chosenLane = null;
                    foreach ($laneEnds as $lIdx => $lEndCol) {
                        if ($lEndCol < $startCol) {
                            $chosenLane = $lIdx;
                            break;
                        }
                    }
                    if ($chosenLane === null) {
                        $chosenLane = count($laneEnds);
                    }
                    $laneEnds[$chosenLane] = $endCol;
                    if ($chosenLane < $maxVisibleLanes) {
                        $weekBars[] = [
                            'case'      => $wc,
                            'startCol'  => $startCol,
                            'endCol'    => $endCol,
                            'colSpan'   => $endCol - $startCol + 1,
                            'lane'      => $chosenLane + 1,
                            'startIso'  => $wStartIso,
                            'contLeft'  => (string) $wc['isolation_start_date'] < $wStartIso,
                            'contRight' => (string) $wc['isolation_end_date'] > $wEndIso,
                        ];
                    } else {
                        for ($c = $startCol; $c <= $endCol; $c++) {
                            $colOverflow[$c]++;
                        }
                    }
                }
            }
            $hasOverflow = max($colOverflow) > 0;
        ?>
        <div class="iso-cal-week" role="row">
          <!-- Layer 1: Full-height day cells -->
          <div class="iso-cal-week-days">
            <?php foreach ($weekCols as $wc):
                if ($wc['iso'] === null): ?>
                  <div class="iso-cal-cell iso-cal-cell--pad<?= $wc['weekend'] ? ' is-weekend' : '' ?>" aria-hidden="true"></div>
                <?php else:
                    $isoDate = (string) $wc['iso'];
                    $dayNum = (int) $wc['day'];
                    $dayCases = $casesByDay[$isoDate] ?? [];
                    $dayCount = count($dayCases);
                    $isToday = ($isoDate === $today);
                    $dayDateObj = new \DateTimeImmutable($isoDate, $tz);
                    $dayFullLabel = $dayDateObj->format('l, M j, Y');
                ?>
                  <button type="button"
                          class="iso-cal-cell<?= $isToday ? ' is-today' : '' ?><?= $dayCount > 0 ? ' has-cases' : '' ?><?= $wc['weekend'] ? ' is-weekend' : '' ?>"
                          data-iso-day="<?= esc($isoDate, 'attr') ?>"
                          data-iso-day-label="<?= esc($dayFullLabel, 'attr') ?>"
                          aria-label="<?= esc($dayFullLabel . ': ' . $dayCount . ' ' . ($dayCount === 1 ? 'case' : 'cases'), 'attr') ?>"
                          aria-pressed="false">
                    <span class="iso-cal-day-top">
                      <span class="iso-cal-day-num<?= $isToday ? ' is-today-num' : '' ?>"><?= $dayNum ?></span>
                      <?php if ($dayCount > 0): ?>
                        <span class="iso-cal-day-count" title="<?= $dayCount ?> <?= $dayCount === 1 ? 'case' : 'cases' ?> on this day"><?= $dayCount ?></span>
                      <?php endif; ?>
                    </span>

                    <?php if ($dayCount > 0): ?>
                      <!-- Mobile compact solid condition dots -->
                      <span class="iso-cal-dots" aria-hidden="true">
                        <?php foreach (array_slice($dayCases, 0, 4) as $dc):
                            $dcCode = (string) ($dc['condition_code'] ?? 'other');
                        ?>
                          <span class="iso-cond-dot" data-tone="<?= esc($conditionTones[$dcCode] ?? 'zinc', 'attr') ?>"></span>
                        <?php endforeach; ?>
                      </span>
                    <?php endif; ?>
                  </button>
                <?php endif;
            endforeach; ?>
          </div>

          <!-- Layer 2: Continuous Google-Calendar-style spanning bars (desktop/tablet) -->
          <div class="iso-cal-week-events<?= $hasOverflow ? ' has-overflow' : '' ?>">
            <?php foreach ($weekBars as $bar):
                $dc = $bar['case'];
                $dcId = (int) $dc['id'];
                $dcCode = (string) ($dc['condition_code'] ?? 'other');
                $dcStatus = (string) ($dc['clearance_status'] ?? 'active_isolation');
                $dcDays = max(1, (int) ($dc['isolation_days'] ?? 1));
                $dcStartIso = (string) $dc['isolation_start_date'];
                $dcEndIso = (string) $dc['isolation_end_date'];
                $dcUnreadable = !empty($dc['decryption_failed']) || $dcCode === \App\Services\Clinic\IsolationTrackingService::REDACTED_CONDITION_PLACEHOLDER;
                $dcTone = $dcUnreadable ? 'crimson' : ($conditionTones[$dcCode] ?? 'zinc');
                $dcShort = $dcUnreadable ? 'Unreadable' : ($shortConditionLabels[$dcCode] ?? ucfirst($dcCode));
                $isOverdue = ($dcStatus === 'active_isolation' && $dcEndIso < $today);
                $dcStatusLabel = match (true) {
                    $dcStatus === 'cleared'      => 'Cleared',
                    $dcStatus === 'hospitalized' => 'Hospitalized',
                    $isOverdue                   => 'Overdue',
                    default                      => 'Active',
                };
                $dcTagText = match (true) {
                    $dcStatus === 'cleared'      => 'Cleared',
                    $dcStatus === 'hospitalized' => 'Hospitalized',
                    $isOverdue                   => 'Overdue',
                    default                      => $dcDays . 'd',
                };
                $dcNameText = $bar['colSpan'] >= 2
                    ? trim((string) $dc['last_name'] . ', ' . (string) $dc['first_name'])
                    : (string) $dc['last_name'];
                $dcRange = $fmtDate($dcStartIso) . ' – ' . $fmtDate($dcEndIso);
                $dcTitle = trim((string) $dc['last_name'] . ', ' . (string) $dc['first_name'])
                    . ' · ' . $dcShort . ' · ' . $dcStatusLabel . ' · ' . $dcRange . ' (' . $dcDays . 'd)';
                $gridClasses = 'iso-cs-' . $bar['startCol'] . ' iso-sp-' . $bar['colSpan'] . ' iso-ln-' . $bar['lane'];
            ?>
              <button type="button"
                      class="iso-cal-bar <?= esc($gridClasses, 'attr') ?>"
                      data-tone="<?= esc($dcTone, 'attr') ?>"
                      data-status="<?= esc($dcStatus, 'attr') ?>"
                      data-overdue="<?= $isOverdue ? '1' : '0' ?>"
                      data-cont-left="<?= $bar['contLeft'] ? '1' : '0' ?>"
                      data-cont-right="<?= $bar['contRight'] ? '1' : '0' ?>"
                      data-iso-bar-day="<?= esc($bar['startIso'], 'attr') ?>"
                      data-iso-bar-case="<?= $dcId ?>"
                      title="<?= esc($dcTitle, 'attr') ?>">
                <?php if ($bar['contLeft']): ?>
                  <i class="bi bi-chevron-left iso-cal-bar-arrow" aria-hidden="true"></i>
                <?php endif; ?>
                <?php if ($dcStatus === 'cleared'): ?>
                  <i class="bi bi-check2-circle iso-cal-bar-icon" aria-hidden="true"></i>
                <?php elseif ($dcStatus === 'hospitalized'): ?>
                  <i class="bi bi-hospital iso-cal-bar-icon" aria-hidden="true"></i>
                <?php elseif ($isOverdue): ?>
                  <i class="bi bi-exclamation-circle-fill iso-cal-bar-icon" aria-hidden="true"></i>
                <?php else: ?>
                  <span class="iso-cal-bar-dot" aria-hidden="true"></span>
                <?php endif; ?>
                <span class="iso-cal-bar-name"><?= esc($dcNameText) ?></span>
                <span class="iso-cal-bar-sep" aria-hidden="true">·</span>
                <span class="iso-cal-bar-cond"><?= esc($dcShort) ?></span>
                <?php if ($bar['colSpan'] >= 2): ?>
                  <span class="iso-cal-bar-tag"><?= esc($dcTagText) ?></span>
                <?php endif; ?>
                <?php if ($bar['contRight']): ?>
                  <i class="bi bi-chevron-right iso-cal-bar-arrow" aria-hidden="true"></i>
                <?php endif; ?>
              </button>
            <?php endforeach; ?>

            <?php for ($c = 1; $c <= 7; $c++):
                if (($colOverflow[$c] ?? 0) > 0 && isset($colToIso[$c])): ?>
                  <button type="button"
                          class="iso-cal-more-btn iso-cs-<?= $c ?> iso-sp-1 iso-ln-4"
                          data-iso-more-day="<?= esc($colToIso[$c], 'attr') ?>">
                    +<?= (int) $colOverflow[$c] ?> more
                  </button>
                <?php endif;
            endfor; ?>
          </div>
        </div>
        <?php endfor; ?>
      </div>
    </div>

    <!-- Interactive Selected Day Inspector Drawer -->
    <div class="iso-day-inspector" data-iso-day-inspector hidden>
      <div class="iso-day-inspector-head">
        <div class="iso-day-inspector-title-wrap">
          <strong class="iso-day-inspector-date" data-iso-inspector-date></strong>
          <span class="iso-day-inspector-count" data-iso-inspector-count></span>
        </div>
        <button type="button" class="iso-day-inspector-close" data-iso-inspector-close aria-label="Close day details">
          <i class="bi bi-x-lg" aria-hidden="true"></i>
        </button>
      </div>
      <div class="iso-day-inspector-list" data-iso-inspector-list></div>
    </div>
  </section>

  <!-- 4. Tracked Isolation Cases Roster -->
  <section class="iso-panel" aria-labelledby="iso-roster-heading">
    <div class="iso-panel-head">
      <div>
        <h2 class="iso-panel-title" id="iso-roster-heading">Tracked Isolation Cases</h2>
        <p class="iso-panel-sub mb-0">
          <?php if ($filters['status'] === 'awaiting_clearance'): ?>
            Showing all overdue isolation cases awaiting clearance across all months
          <?php elseif ($filters['status'] === 'active_isolation'): ?>
            Showing all open active isolation cases across all months
          <?php else: ?>
            Showing cases overlapping <?= esc($monthLabel) ?>
            <?php if ($monthActiveCount > 0 || $monthHospitalizedCount > 0 || $monthClearedCount > 0): ?>
              · <?= $monthActiveCount ?> active · <?= $monthHospitalizedCount ?> hospitalized · <?= $monthClearedCount ?> cleared
            <?php endif; ?>
          <?php endif; ?>
        </p>
      </div>
      <span class="iso-panel-count"><?= number_format((int) ($pagination['filtered'] ?? count($cases))) ?> <?= ((int) ($pagination['filtered'] ?? count($cases))) === 1 ? 'record' : 'records' ?></span>
    </div>

    <div class="iso-table-wrap">
      <table class="table table-sm align-middle mb-0 iso-table" data-mobile-cards="false" data-no-mobile-cards="true">
        <thead>
          <tr>
            <th scope="col">Patient</th>
            <th scope="col">Condition</th>
            <th scope="col">Isolation Window</th>
            <th scope="col">Status</th>
            <th scope="col">Notes &amp; Attribution</th>
            <th scope="col" class="text-end">Action</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($cases)): ?>
            <tr class="iso-empty-row">
              <td colspan="6" class="iso-empty-td">
                <i class="bi bi-shield-check" aria-hidden="true"></i>
                <span><?= $isCrossMonthRoster ? 'No open isolation cases match your filters.' : 'No communicable isolation cases match the current month and filters.' ?></span>
              </td>
            </tr>
          <?php else: ?>
            <?php foreach ($cases as $c):
                $code = (string) ($c['condition_code'] ?? 'other');
                $isUnreadable = !empty($c['decryption_failed']) || $code === \App\Services\Clinic\IsolationTrackingService::REDACTED_CONDITION_PLACEHOLDER;
                $tone = $isUnreadable ? 'crimson' : ($conditionTones[$code] ?? 'zinc');
                $condLabel = $isUnreadable ? 'Unreadable diagnosis' : (string) ($conditions[$code] ?? $code);
                $statusVal = (string) ($c['clearance_status'] ?? 'active_isolation');
                $statusLabel = match ($statusVal) {
                    'cleared'      => 'Cleared',
                    'hospitalized' => 'Hospitalized',
                    default        => 'Active Isolation',
                };
                $statusTone = match ($statusVal) {
                    'cleared'      => 'cleared',
                    'hospitalized' => 'hospitalized',
                    default        => 'active',
                };

                $days = max(1, (int) ($c['isolation_days'] ?? 1));
                $startIso = (string) $c['isolation_start_date'];
                $endIso = (string) $c['isolation_end_date'];
                $startDisp = $fmtDate($startIso);
                $endDisp = $fmtDate($endIso);
                $outsideMonth = $endIso < $monthStart || $startIso > $monthEnd;
                $startDt = new \DateTimeImmutable($startIso, $tz);
                $endDt = new \DateTimeImmutable($endIso, $tz);
                if ($statusVal === 'cleared') {
                    $progPct = 100;
                    $progTone = 'cleared';
                    $progText = 'Completed · ' . $days . 'd window';
                } elseif ($todayDt < $startDt) {
                    $progPct = 0;
                    $progTone = 'neutral';
                    $progText = 'Scheduled · ' . $days . 'd';
                } elseif ($todayDt > $endDt) {
                    $progPct = 100;
                    $progTone = $statusVal === 'hospitalized' ? 'amber' : 'crimson';
                    $progText = $statusVal === 'hospitalized' ? ($days . 'd window · Hospitalized') : 'Window elapsed · awaiting clearance';
                } else {
                    $dayNum = ((int) $startDt->diff($todayDt)->days) + 1;
                    $rem = max(0, $days - $dayNum);
                    $progPct = min(100, round(($dayNum / $days) * 100, 1));
                    $progTone = $statusVal === 'hospitalized' ? 'amber' : 'brand';
                    $progText = 'Day ' . $dayNum . ' of ' . $days . ($rem === 0 ? ' · Final day' : ' · ' . $rem . 'd left');
                }
                $cohortLabel = !empty($c['program'])
                    ? (string) $c['program']
                    : (!empty($c['emp_dept']) ? (string) $c['emp_dept'] : '');
            ?>
            <tr>
              <td class="iso-cell-patient">
                <a href="<?= esc(site_url('/clinic/patients/' . (int) $c['person_id']), 'attr') ?>" class="iso-patient-link">
                  <?= esc($c['last_name'] . ', ' . $c['first_name']) ?>
                </a>
                <div class="iso-patient-sub">
                  <span class="iso-mono"><?= esc($c['mis_id']) ?></span>
                  <?php if ($cohortLabel !== ''): ?>
                    <span aria-hidden="true">·</span>
                    <span><?= esc($cohortLabel) ?></span>
                  <?php endif; ?>
                </div>
              </td>
              <td class="iso-cell-condition">
                <span class="iso-cond-line">
                  <span class="iso-cond-dot" data-tone="<?= esc($tone, 'attr') ?>" aria-hidden="true"></span>
                  <span class="iso-cond-name"><?= esc($condLabel) ?></span>
                </span>
                <?php if ($isUnreadable): ?>
                  <div class="iso-cond-other text-danger">Encryption key mismatch — contact administrator</div>
                <?php elseif (!empty($c['condition_other'])): ?>
                  <div class="iso-cond-other"><?= esc($c['condition_other']) ?></div>
                <?php endif; ?>
              </td>
              <td class="iso-cell-window">
                <div class="iso-window-dates iso-mono">
                  <?= esc($startDisp) ?> → <?= esc($endDisp) ?>
                  <?php if ($outsideMonth): ?>
                    <span class="iso-outside-tag" title="Outside <?= esc($monthLabel, 'attr') ?>">Prior window</span>
                  <?php endif; ?>
                </div>
                <div class="iso-window-track" aria-hidden="true">
                  <span class="iso-window-fill" data-tone="<?= esc($progTone, 'attr') ?>" style="width: <?= $progPct ?>%"></span>
                </div>
                <div class="iso-window-meta"><?= esc($progText) ?></div>
              </td>
              <td class="iso-cell-status">
                <span class="iso-status-text" data-tone="<?= esc($statusTone, 'attr') ?>">
                  <span class="iso-dot" aria-hidden="true"></span><?= esc($statusLabel) ?>
                </span>
              </td>
              <td class="iso-cell-notes">
                <div class="iso-notes-body"><?= esc($c['notes'] ?? '—') ?></div>
                <div class="iso-notes-meta">
                  Logged by <?= esc($c['reported_by_name'] ?? 'Clinic staff') ?>
                  <?php if (!empty($c['cleared_by_name'])): ?> · Updated by <?= esc($c['cleared_by_name']) ?><?php endif; ?>
                </div>
              </td>
              <td class="text-end iso-cell-action">
                <div class="iso-action-stack">
                  <?php if (!empty($c['deleted_at'])): ?>
                    <?php if (!empty($canArchive)): ?>
                      <form method="POST"
                            action="<?= esc(site_url('/clinic/isolation/' . (int) $c['id'] . '/restore'), 'attr') ?>"
                            class="d-inline"
                            data-confirm="Restore this archived isolation case?"
                            data-archive-async="restore"
                            data-archive-undo-url="<?= esc(site_url('/clinic/isolation/' . (int) $c['id'] . '/archive'), 'attr') ?>"
                            data-archive-undo-label="Re-archive">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-outline-primary btn-sm iso-clear-btn">
                          <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> Restore
                        </button>
                      </form>
                    <?php else: ?>
                      <span class="iso-closed-label">Archived</span>
                    <?php endif; ?>
                  <?php elseif (in_array($statusVal, ['active_isolation', 'hospitalized'], true) && !empty($canWrite)): ?>
                    <button type="button"
                            class="btn btn-outline-secondary btn-sm iso-clear-btn"
                            data-iso-extend-trigger
                            data-extend-url="<?= esc(site_url('/clinic/isolation/' . (int) $c['id'] . '/extend'), 'attr') ?>"
                            data-patient-name="<?= esc($c['last_name'] . ', ' . $c['first_name'], 'attr') ?>"
                            data-condition-label="<?= esc($condLabel, 'attr') ?>"
                            data-start-date="<?= esc($startIso, 'attr') ?>"
                            data-current-days="<?= $days ?>"
                            data-window-label="<?= esc($startDisp . ' → ' . $endDisp . ' (' . $days . 'd)', 'attr') ?>">
                      <i class="bi bi-calendar-plus" aria-hidden="true"></i> Extend
                    </button>
                    <button type="button"
                            class="btn btn-outline-secondary btn-sm iso-clear-btn"
                            data-iso-clear-trigger
                            data-clear-url="<?= esc(site_url('/clinic/isolation/' . (int) $c['id'] . '/clear'), 'attr') ?>"
                            data-current-status="<?= esc($statusVal, 'attr') ?>"
                            data-patient-name="<?= esc($c['last_name'] . ', ' . $c['first_name'], 'attr') ?>"
                            data-condition-label="<?= esc($condLabel, 'attr') ?>"
                            data-window-label="<?= esc($startDisp . ' → ' . $endDisp . ' (' . $days . 'd)', 'attr') ?>">
                      <i class="bi bi-check2-circle" aria-hidden="true"></i> Update / Clear
                    </button>
                  <?php elseif ($statusVal === 'cleared'): ?>
                    <a href="<?= esc(site_url('/clinic/isolation/' . (int) $c['id'] . '/certificate'), 'attr') ?>"
                       class="btn btn-outline-secondary btn-sm iso-clear-btn"
                       target="_blank"
                       rel="noopener"
                       title="Open Return-to-Campus Clearance Slip">
                      <i class="bi bi-file-earmark-check" aria-hidden="true"></i> Clearance Slip
                    </a>
                    <?php if (!empty($canArchive)): ?>
                      <form method="POST"
                            action="<?= esc(site_url('/clinic/isolation/' . (int) $c['id'] . '/archive'), 'attr') ?>"
                            class="d-inline"
                            data-confirm="Archive this cleared isolation case? It can be restored later."
                            data-archive-async="archive"
                            data-archive-undo-url="<?= esc(site_url('/clinic/isolation/' . (int) $c['id'] . '/restore'), 'attr') ?>"
                            data-archive-undo-label="Undo">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-outline-warning btn-sm iso-clear-btn">
                          <i class="bi bi-archive" aria-hidden="true"></i> Archive
                        </button>
                      </form>
                    <?php endif; ?>
                  <?php else: ?>
                    <span class="iso-closed-label"><?= $statusVal === 'active_isolation' ? 'Active' : ($statusVal === 'hospitalized' ? 'Hospitalized' : 'Closed') ?></span>
                  <?php endif; ?>
                </div>
              </td>
            </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>

    <?php if (!empty($pagination) && ((int) ($pagination['pages'] ?? 1) > 1 || (int) ($pagination['filtered'] ?? 0) > 25)): ?>
      <div class="iso-pagination-band">
        <?= view('partials/table_pagination', [
            'pagination'           => $pagination,
            'rowCount'             => count($cases),
            'filters'              => ['q' => $searchQ, 'status' => $filters['status']],
            'paginationExtraQuery' => ['month' => $month, 'condition' => $filters['condition']],
            'baseUrl'              => site_url('/clinic/isolation'),
            'totalLabel'           => 'isolation cases',
            'paginationLabel'      => 'Isolation roster pages',
        ], ['saveData' => false]) ?>
      </div>
    <?php endif; ?>
  </section>
</div>
