<?= $this->extend('layouts/app') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= esc(base_url('assets/css/pages/guidance-surveys.css'), 'attr') ?>">
<?= $this->endSection() ?>

<?= $this->section('page_actions') ?>
<div class="d-flex gap-2">
  <a class="btn btn-outline-secondary btn-sm" href="<?= esc(site_url('guidance/surveys')) ?>">
    <i class="bi bi-arrow-left me-1" aria-hidden="true"></i> Back to Surveys
  </a>
</div>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<?php
$baseUrl = $baseUrl ?? site_url('guidance/surveys/' . (int) $survey['id'] . '/responses');
$total = (int) ($pagination['total'] ?? count($items));
$filteredCount = (int) ($pagination['filtered'] ?? $total);
$filters = array_replace(
    ['q' => '', 'interview' => 'all', 'evidence' => ''],
    is_array($filters ?? null) ? $filters : []
);
$counts = array_replace(
    ['all' => $total, 'pending' => 0, 'interviewed' => 0],
    is_array($counts ?? null) ? $counts : []
);
$hasActiveSubFilters = $filters['q'] !== ''
    || $filters['interview'] !== 'all'
    || $filters['evidence'] !== '';
$activeSubQuery = array_filter([
    'tab'       => 'submissions',
    'q'         => $filters['q'] !== '' ? $filters['q'] : null,
    'interview' => $filters['interview'] !== 'all' ? $filters['interview'] : null,
    'evidence'  => $filters['evidence'] !== '' ? $filters['evidence'] : null,
], static fn ($v): bool => $v !== null);
$subTabUrl = static function (string $state) use ($baseUrl, $filters): string {
    $params = ['tab' => 'submissions'];
    if ($state !== 'all') { $params['interview'] = $state; }
    if ($filters['q'] !== '') { $params['q'] = $filters['q']; }
    if ($filters['evidence'] !== '') { $params['evidence'] = $filters['evidence']; }
    return $baseUrl . '?' . http_build_query($params);
};
$isSubmissionsActive = (($activeTab ?? '') === 'submissions')
    || $hasActiveSubFilters
    || ((int) ($pagination['page'] ?? 1) > 1);
$questions = $survey['questions'] ?? [];
$analytics = $analytics ?? [
    'total_submissions' => $total,
    'overall_avg_rating' => null,
    'questions' => [],
    'daily_trend' => [],
];
$overallRating = $analytics['overall_avg_rating'] ?? null;
$refreshOwner = 'survey-responses.' . (int) $survey['id'];
?>
<section class="guidance-ui gs-workspace gs-analytics"
         data-refresh-owner="<?= esc($refreshOwner, 'attr') ?>"
         data-refresh-url="<?= esc((string) current_url(true), 'attr') ?>"
         data-live-filters
         data-filter-url="<?= esc($baseUrl, 'attr') ?>"
         data-filter-key="survey-responses-<?= (int) $survey['id'] ?>">
<div class="gs-sheet">
  <header class="gs-band gs-overview-head">
    <div class="gs-overview-top">
      <div class="gs-overview-copy">
        <div class="gs-overview-meta">
          <span class="gs-status is-<?= esc($survey['status'] ?? 'published', 'attr') ?>"><?= esc(ucfirst($survey['status'] ?? 'published')) ?></span>
          <span class="gs-meta">Audience: <?= esc(ucfirst((string) ($survey['audience'] ?? 'all'))) ?></span>
          <span class="gs-meta">·</span>
          <span class="gs-meta"><?= number_format($total) ?> Response<?= $total === 1 ? '' : 's' ?></span>
        </div>
        <h2 class="gs-intro-title"><?= esc($survey['title']) ?></h2>
        <?php if (!empty($survey['description'])): ?><p class="gs-intro-desc"><?= esc($survey['description']) ?></p><?php endif; ?>
        <p class="gs-overview-note"><i class="bi bi-shield-lock me-1" aria-hidden="true"></i>Identified responses, not anonymous feedback. Response access and CSV downloads are audited.</p>
      </div>
      <?php if (!empty($survey['external_url'])): ?>
        <div class="gs-overview-actions">
          <a href="<?= esc((string) $survey['external_url'], 'attr') ?>" target="_blank" rel="noopener noreferrer" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i>Open External Link
          </a>
        </div>
      <?php endif; ?>
    </div>
  </header>

<section class="gs-metrics" aria-label="Survey response summary">
  <article class="gs-metric nd-kpi-card">
    <span class="gs-metric-label">Submissions</span>
    <strong class="gs-metric-value nd-kpi-value"><?= number_format($total) ?></strong>
    <span class="gs-metric-note">Identified responses</span>
  </article>
  <article class="gs-metric">
    <span class="gs-metric-label">Average Satisfaction</span>
    <strong class="gs-metric-value"><?= $overallRating !== null ? esc(number_format((float) $overallRating, 1)) . ' <small>/ 5.0</small>' : '—' ?></strong>
    <span class="gs-metric-note"><?= $overallRating !== null ? esc(str_repeat('★', (int) round((float) ($overallRating))) . str_repeat('☆', 5 - (int) round((float) $overallRating))) . ' rating' : 'No rating questions' ?></span>
  </article>
  <article class="gs-metric">
    <span class="gs-metric-label">Survey Instrument</span>
    <strong class="gs-metric-value"><?= !empty($survey['external_url']) ? 'External Link' : count($questions) . ' Questions' ?></strong>
    <span class="gs-metric-note"><?= !empty($survey['external_url']) ? 'Hosted form URL' : 'AES-256-GCM encrypted' ?></span>
  </article>
  <article class="gs-metric">
    <span class="gs-metric-label">Availability &amp; Window</span>
    <strong class="gs-metric-value"><?= esc(ucfirst($survey['status'] ?? 'published')) ?></strong>
    <span class="gs-metric-note">Audience: <?= esc(ucfirst($survey['audience'] ?? 'All')) ?></span>
  </article>
</section>

<?php if ($canExportResponses ?? false): ?>
<?php
  $manilaTz = \App\Services\Scheduling\SchedulingClock::timezone();
  $todayIso = \App\Services\Scheduling\SchedulingClock::today();
  $toManilaDate = static function (?string $utcTs) use ($manilaTz): ?string {
      if ($utcTs === null || trim($utcTs) === '') {
          return null;
      }
      try {
          return (new \DateTimeImmutable($utcTs, new \DateTimeZone('UTC')))->setTimezone($manilaTz)->format('Y-m-d');
      } catch (\Throwable) {
          return null;
      }
  };
  $defaultExportFrom = $toManilaDate($survey['starts_at'] ?? null)
      ?? $toManilaDate($survey['published_at'] ?? null)
      ?? $toManilaDate($survey['created_at'] ?? null)
      ?? $todayIso;
  $defaultExportTo = $toManilaDate($survey['ends_at'] ?? null) ?? $todayIso;
  if ($defaultExportTo < $defaultExportFrom) {
      $defaultExportTo = $defaultExportFrom;
  }
  $fmtMdy = static function (string $iso): string {
      $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $iso, \App\Services\Scheduling\SchedulingClock::timezone());
      return $dt !== false ? $dt->format('m/d/Y') : $iso;
  };
  $defaultRangeDisplay = $fmtMdy($defaultExportFrom) . ' – ' . $fmtMdy($defaultExportTo);
  $exportChunkSize = 500;
  $exportTotalParts = max(1, (int) ceil($total / $exportChunkSize));
?>
<section class="gs-band gs-export-section" aria-labelledby="surveyExportHeading" x-data="{ exportMode: 'deidentified' }">
  <div class="gs-export-header">
    <div>
      <h2 class="gs-results-title" id="surveyExportHeading">Export survey responses (CSV)</h2>
      <p class="gs-export-note" x-text="exportMode === 'identified' ? 'Includes respondent names and plaintext answers. Downloads are audited; the server never retains the CSV.' : 'De-identified by default (strips respondent names &amp; IDs for safe reporting). Downloads are audited; the server never retains the CSV.'">De-identified by default (strips respondent names &amp; IDs for safe reporting). Downloads are audited; the server never retains the CSV.</p>
    </div>
    <span class="gs-export-pill">
      <i class="bi bi-layers" aria-hidden="true"></i>
      <?php if ($total === 0): ?>
        0 responses · 500/file cap
      <?php elseif ($exportTotalParts === 1): ?>
        <?= number_format($total) ?> response<?= $total === 1 ? '' : 's' ?> · 1 CSV download
      <?php else: ?>
        <?= number_format($total) ?> responses · <?= $exportTotalParts ?> CSV downloads (500/file)
      <?php endif; ?>
    </span>
  </div>
  <form method="post" action="<?= esc(site_url('guidance/surveys/' . $survey['id'] . '/responses/export'), 'attr') ?>" class="gs-export-bar" data-report-download>
    <?= csrf_field() ?>
    <div class="gs-export-controls">
      <div class="gs-filter-field gs-export-field--range">
        <label class="gs-filter-label" for="response-export-range">Date range (Manila · full survey window by default)</label>
        <input id="response-export-range" class="form-control form-control-sm" type="text" data-daterangepicker data-target="#response-export-from" data-range-end="#response-export-to" autocomplete="off" placeholder="MM/DD/YYYY – MM/DD/YYYY" value="<?= esc($defaultRangeDisplay, 'attr') ?>" aria-describedby="response-export-date-help" required>
        <input id="response-export-from" type="hidden" name="from" value="<?= esc($defaultExportFrom, 'attr') ?>">
        <input id="response-export-to" type="hidden" name="to" value="<?= esc($defaultExportTo, 'attr') ?>">
        <span id="response-export-date-help" class="visually-hidden">Dates use Philippine time (Asia/Manila). Optionally narrow within the survey window.</span>
      </div>

      <div class="gs-filter-field gs-export-field--mode">
        <label class="gs-filter-label" for="response-export-mode">Privacy mode</label>
        <select id="response-export-mode" name="export_mode" class="form-select form-select-sm" x-model="exportMode">
          <option value="deidentified">De-identified (no names)</option>
          <option value="identified">Identified (includes respondent names)</option>
        </select>
      </div>

      <?php if ($exportTotalParts > 1): ?>
        <div class="gs-filter-field gs-export-field--part">
          <label class="gs-filter-label" for="response-export-part">Export batch (<?= $exportTotalParts ?> files total)</label>
          <select id="response-export-part" name="part" class="form-select form-select-sm">
            <?php for ($p = 1; $p <= $exportTotalParts; $p++):
                $rowStart = (($p - 1) * $exportChunkSize) + 1;
                $rowEnd = min($p * $exportChunkSize, $total);
            ?>
              <option value="<?= $p ?>">Part <?= $p ?> of <?= $exportTotalParts ?> (Rows <?= number_format($rowStart) ?>–<?= number_format($rowEnd) ?>)</option>
            <?php endfor; ?>
          </select>
        </div>
      <?php else: ?>
        <input type="hidden" name="part" value="1">
      <?php endif; ?>

      <div class="gs-export-submit">
        <button type="submit" class="btn btn-primary btn-sm gs-btn-export">
          <i class="bi bi-download" aria-hidden="true"></i>
          <span x-text="exportMode === 'identified' ? 'Download Identified CSV<?= $exportTotalParts > 1 ? ' (Batch)' : '' ?>' : 'Download De-identified CSV<?= $exportTotalParts > 1 ? ' (Batch)' : '' ?>'">Download De-identified CSV<?= $exportTotalParts > 1 ? ' (Batch)' : '' ?></span>
        </button>
      </div>
    </div>

    <label class="gs-export-consent" hidden :hidden="exportMode !== 'identified'" x-show="exportMode === 'identified'" x-cloak>
      <input class="form-check-input" type="checkbox" name="confirm_identified" value="1" :required="exportMode === 'identified'" :disabled="exportMode !== 'identified'">
      <span>I understand this download contains identified respondent names and plaintext answers and will handle it securely.</span>
    </label>
  </form>
</section>
<?php else: ?>
<p class="gs-band gs-export-note gs-export-section">Identified CSV downloads additionally require reports.export and Guidance administrator or supervisor access. Viewing responses does not grant export access.</p>
<?php endif; ?>

<div class="gs-tabs-section">
  <ul class="nav nav-tabs gs-tabs" role="tablist">
    <li class="nav-item"><button id="survey-visual-tab" class="nav-link <?= !$isSubmissionsActive ? 'active' : '' ?>" data-bs-toggle="tab" data-bs-target="#tab-visualizations" type="button" role="tab" aria-controls="tab-visualizations" aria-selected="<?= !$isSubmissionsActive ? 'true' : 'false' ?>"><i class="bi bi-bar-chart-line me-1" aria-hidden="true"></i>Visual Analytics &amp; Charts</button></li>
    <li class="nav-item"><button id="survey-submissions-tab" class="nav-link <?= $isSubmissionsActive ? 'active' : '' ?>" data-bs-toggle="tab" data-bs-target="#tab-submissions" type="button" role="tab" aria-controls="tab-submissions" aria-selected="<?= $isSubmissionsActive ? 'true' : 'false' ?>"><i class="bi bi-person-lines-fill me-1" aria-hidden="true"></i>Individual Submissions (<?= number_format($total) ?>)</button></li>
  </ul>
  <div class="tab-content gs-tab-content">
    <!-- TAB 1: VISUAL ANALYTICS -->
    <div class="tab-pane fade <?= !$isSubmissionsActive ? 'show active' : '' ?>" id="tab-visualizations" role="tabpanel" aria-labelledby="survey-visual-tab">
      <?php if ($total === 0): ?>
        <div class="text-center py-5 text-muted">
          <i class="bi bi-pie-chart fs-1 d-block mb-2 opacity-50" aria-hidden="true"></i>
          <h6>No responses recorded yet</h6>
          <p class="small text-muted mb-0">Visual charts and question distributions will appear here as respondents complete this survey.</p>
        </div>
      <?php else: ?>

        <!-- Daily Submission Activity -->
        <?php if (!empty($analytics['daily_trend'])): ?>
          <div class="gs-trend-section">
            <h3 class="gs-results-title">Submission Activity Velocity</h3>
            <div class="gs-trend-list">
              <?php foreach ($analytics['daily_trend'] as $date => $cnt): ?>
                <div class="gs-trend-item">
                  <span class="gs-trend-date"><?= esc($date) ?></span>
                  <strong><?= number_format($cnt) ?></strong>
                  <small>submission<?= $cnt === 1 ? '' : 's' ?></small>
                </div>
              <?php endforeach; ?>
            </div>
          </div>
        <?php endif; ?>

        <?php if (!empty($survey['external_url']) && $analytics['questions'] === []): ?>
          <div class="alert alert-info small mb-0">
            <strong>External Link Survey:</strong> Respondent submissions are collected on the external form provider. Only completion confirmations and staff interview attribution notes are recorded in Synapse.
          </div>
        <?php else: ?>
        <!-- Per-Question Analytics Visualizations -->
        <h6 class="fw-bold text-dark mb-3">Question Breakdowns & Visualizations</h6>

        <?php foreach ($analytics['questions'] as $qIdx => $qStat): ?>
          <div class="survey-q-card">
            <div class="survey-q-header">
              <div>
                <span class="gs-question-number">Q<?= $qIdx + 1 ?></span>
                <strong class="gs-question-label"><?= esc($qStat['label']) ?></strong>
              </div>
              <div>
                <span class="badge bg-light text-dark border text-capitalize">
                  <?= esc($qStat['type']) ?> choice
                </span>
                <span class="badge bg-primary-subtle text-primary border border-primary-subtle ms-1">
                  <?= number_format($qStat['total_answers']) ?> answered
                </span>
              </div>
            </div>

            <div class="survey-q-body">
              <?php if ($qStat['total_answers'] === 0): ?>
                <div class="text-muted small py-2">No answers recorded for this question yet.</div>

              <?php elseif ($qStat['type'] === 'rating'): ?>
                <!-- Rating Question Visual Distribution (1 to 5 Stars) -->
                <?php
                  $minAnchor = trim((string) ($qStat['scale_min_label'] ?? ''));
                  $maxAnchor = trim((string) ($qStat['scale_max_label'] ?? ''));
                ?>
                <?php if ($minAnchor !== '' || $maxAnchor !== ''): ?>
                  <div class="small text-muted mb-2">
                    Scale:
                    <?php if ($minAnchor !== ''): ?><strong>1</strong> = <?= esc($minAnchor) ?><?php endif; ?>
                    <?php if ($minAnchor !== '' && $maxAnchor !== ''): ?> · <?php endif; ?>
                    <?php if ($maxAnchor !== ''): ?><strong>5</strong> = <?= esc($maxAnchor) ?><?php endif; ?>
                  </div>
                <?php endif; ?>
                <div class="row align-items-center mb-3">
                  <div class="col-sm-4 text-center border-end gc-rating-summary-col">
                    <div class="display-5 fw-bold text-warning"><?= esc(number_format((float) ($qStat['avg_rating'] ?? 0), 1)) ?></div>
                    <div class="text-warning fs-5">
                      <?= str_repeat('★', (int) round((float) ($qStat['avg_rating'] ?? 0))) . str_repeat('☆', 5 - (int) round((float) ($qStat['avg_rating'] ?? 0))) ?>
                    </div>
                    <small class="text-muted d-block mt-1">Average Score (<?= number_format($qStat['total_answers']) ?> votes)</small>
                  </div>
                  <div class="col-sm-8 ps-sm-4">
                    <?php for ($star = 5; $star >= 1; $star--): ?>
                      <?php 
                        $cnt = (int) ($qStat['counts'][$star] ?? 0);
                        $pct = $qStat['total_answers'] > 0 ? round(($cnt / $qStat['total_answers']) * 100, 1) : 0;
                      ?>
                      <div class="survey-bar-row">
                        <div class="survey-bar-label">
                          <?php if ($star === 5 && $maxAnchor !== ''): ?><small class="text-muted d-block"><?= esc($maxAnchor) ?></small><?php endif; ?>
                          <span class="gs-rating-stars d-block"><?= $star ?> Star<?= $star === 1 ? '' : 's' ?> <span class="text-warning">★</span></span>
                          <?php if ($star === 1 && $minAnchor !== ''): ?><small class="text-muted d-block"><?= esc($minAnchor) ?></small><?php endif; ?>
                        </div>
                        <div class="survey-bar-track">
                          <div class="survey-bar-fill bar-rating-<?= $star ?>" style="width: <?= max(5, $pct) ?>%;">
                            <?= $pct ?>%
                          </div>
                        </div>
                        <div class="survey-bar-meta">
                          <?= number_format($cnt) ?> <small class="text-muted">vote<?= $cnt === 1 ? '' : 's' ?></small>
                        </div>
                      </div>
                    <?php endfor; ?>
                  </div>
                </div>

              <?php elseif (in_array($qStat['type'], ['single', 'multiple'], true)): ?>
                <!-- Single / Multiple Choice Option Frequency Visual Bars -->
                <div>
                  <?php foreach ($qStat['options'] as $opt): ?>
                    <?php 
                      $cnt = (int) ($qStat['counts'][$opt] ?? 0);
                      $pct = $qStat['total_answers'] > 0 ? round(($cnt / $qStat['total_answers']) * 100, 1) : 0;
                    ?>
                    <div class="survey-bar-row">
                      <div class="survey-bar-label" title="<?= esc($opt) ?>">
                        <?= esc($opt) ?>
                      </div>
                      <div class="survey-bar-track">
                        <div class="survey-bar-fill" style="width: <?= max(6, $pct) ?>%;">
                          <?= $pct ?>%
                        </div>
                      </div>
                      <div class="survey-bar-meta">
                        <?= number_format($cnt) ?> <small class="text-muted">pick<?= $cnt === 1 ? '' : 's' ?></small>
                      </div>
                    </div>
                  <?php endforeach; ?>
                  <?php if (!empty($qStat['other_samples'])): ?>
                    <div class="mt-3 pt-2 border-top">
                      <div class="small fw-bold text-muted text-uppercase mb-2">
                        &ldquo;Other&rdquo; Specified Responses (<?= count($qStat['other_samples']) ?>)
                      </div>
                      <div style="max-height: 200px; overflow-y: auto;">
                        <?php foreach ($qStat['other_samples'] as $sample): ?>
                          <div class="survey-quote-card">
                            <p class="mb-1"><?= esc($sample['text']) ?></p>
                            <small class="text-muted" style="font-size: 0.7rem;"><i class="bi bi-clock me-1" aria-hidden="true"></i><?= esc($sample['date']) ?></small>
                          </div>
                        <?php endforeach; ?>
                      </div>
                    </div>
                  <?php endif; ?>
                </div>

              <?php elseif ($qStat['type'] === 'text'): ?>
                <!-- Qualitative Text Feedback Samples -->
                <div>
                  <div class="d-flex justify-content-between align-items-center mb-2">
                    <span class="small fw-bold text-muted text-uppercase">Qualitative Feedback Responses (<?= count($qStat['text_samples']) ?>)</span>
                  </div>
                  <?php if (empty($qStat['text_samples'])): ?>
                    <p class="text-muted small">No text entries submitted.</p>
                  <?php else: ?>
                    <div style="max-height: 260px; overflow-y: auto;">
                      <?php foreach ($qStat['text_samples'] as $sample): ?>
                        <div class="survey-quote-card">
                          <p class="mb-1 text-dark"><?= esc($sample['text']) ?></p>
                          <small class="text-muted" style="font-size: 0.7rem;"><i class="bi bi-clock me-1" aria-hidden="true"></i><?= esc($sample['date']) ?></small>
                        </div>
                      <?php endforeach; ?>
                    </div>
                  <?php endif; ?>
                </div>

              <?php endif; ?>
            </div>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>

      <?php endif; ?>
    </div>

    <!-- TAB 2: INDIVIDUAL SUBMISSIONS -->
    <div class="tab-pane fade <?= $isSubmissionsActive ? 'show active' : '' ?>" id="tab-submissions" role="tabpanel" aria-labelledby="survey-submissions-tab">
      <div class="gs-filter-band gs-filter-band--inset">
        <form method="get"
              action="<?= esc($baseUrl, 'attr') ?>"
              class="gs-filter-form"
              role="search"
              aria-label="Search and filter survey submissions"
              data-filter-form>
          <input type="hidden" name="tab" value="submissions">

          <div class="gs-filter-field gs-filter-field--search">
            <label for="gs-submission-search" class="gs-filter-label">Search respondents</label>
            <div class="gs-search-wrap">
              <i class="bi bi-search gs-search-icon" aria-hidden="true"></i>
              <input id="gs-submission-search"
                     type="search"
                     name="q"
                     class="form-control form-control-sm gs-search-input"
                     maxlength="120"
                     placeholder="Search name or MIS ID..."
                     value="<?= esc($filters['q'], 'attr') ?>">
            </div>
          </div>

          <div class="gs-filter-field gs-filter-field--select">
            <label for="gs-submission-interview" class="gs-filter-label">Interview status</label>
            <select id="gs-submission-interview" name="interview" class="form-select form-select-sm gs-filter-select">
              <option value="all" <?= $filters['interview'] === 'all' ? 'selected' : '' ?>>All statuses</option>
              <option value="pending" <?= $filters['interview'] === 'pending' ? 'selected' : '' ?>>Pending interview</option>
              <option value="interviewed" <?= $filters['interview'] === 'interviewed' ? 'selected' : '' ?>>Interviewed</option>
            </select>
          </div>

          <div class="gs-filter-field gs-filter-field--select">
            <label for="gs-submission-evidence" class="gs-filter-label">Evidence</label>
            <select id="gs-submission-evidence" name="evidence" class="form-select form-select-sm gs-filter-select">
              <option value="" <?= $filters['evidence'] === '' ? 'selected' : '' ?>>All submissions</option>
              <option value="attached" <?= $filters['evidence'] === 'attached' ? 'selected' : '' ?>>With evidence attached</option>
            </select>
          </div>

          <div class="gs-filter-actions">
            <button class="btn btn-primary btn-sm gs-btn-search" type="submit">
              <i class="bi bi-search" aria-hidden="true"></i> Search
            </button>
            <a href="<?= esc($baseUrl . '?tab=submissions', 'attr') ?>" class="btn btn-outline-secondary btn-sm gs-btn-reset" data-filter-reset>Reset</a>
          </div>
        </form>

        <div class="gs-filter-feedback">
          <p class="visually-hidden" data-filter-status role="status" aria-live="polite"></p>
          <div class="gs-filter-error" data-filter-error role="alert" hidden>
            <span data-filter-error-text></span>
            <button class="btn btn-outline-danger btn-sm" type="button" data-filter-retry>Retry</button>
          </div>
        </div>
      </div>

      <div data-refresh-region="submissions" data-filter-region="submissions">
        <div class="gs-results-head">
          <div class="gs-results-head-left">
            <div class="gs-submissions-notice gs-submissions-notice--inline" role="note">
              <strong><?= number_format($total) ?> identified submissions.</strong> Response access is audited.
            </div>
            <nav class="gs-status-tabs" aria-label="Filter submissions by interview status">
              <?php foreach (['all' => 'All', 'pending' => 'Pending Interview', 'interviewed' => 'Interviewed'] as $iKey => $iLabel):
                  $isActiveSubTab = $filters['interview'] === $iKey;
              ?>
                <a href="<?= esc($subTabUrl($iKey), 'attr') ?>"
                   class="gs-status-tab<?= $isActiveSubTab ? ' is-active' : '' ?>"
                   data-filter-link
                   <?= $isActiveSubTab ? 'aria-current="page"' : '' ?>>
                  <span><?= esc($iLabel) ?></span>
                  <span class="gs-status-tab-count"><?= number_format((int) ($counts[$iKey] ?? 0)) ?></span>
                </a>
              <?php endforeach; ?>
            </nav>
          </div>
          <span class="gs-count">
            <?php if ($hasActiveSubFilters && $filteredCount !== $total): ?>
              <?= number_format($filteredCount) ?> of <?= number_format($total) ?> submissions
            <?php else: ?>
              <?= number_format($filteredCount) ?> submission<?= $filteredCount === 1 ? '' : 's' ?>
            <?php endif; ?>
          </span>
        </div>

        <div class="gs-table-wrap">
          <table class="gs-table gs-submission-table" role="table">
            <caption class="visually-hidden">Identified survey submission list</caption>
            <thead role="rowgroup"><tr role="row"><th scope="col">Respondent</th><th scope="col">Submitted (Manila)</th><th scope="col">Interview Status</th><th scope="col" class="text-end">Actions</th></tr></thead>
            <tbody role="rowgroup">
              <?php if ($items === []): ?>
                <tr role="row"><td colspan="4" class="gs-empty-cell" role="cell"><i class="bi bi-inbox" aria-hidden="true"></i><?= $hasActiveSubFilters ? 'No submissions matched your current filters.' : 'No responses recorded yet.' ?></td></tr>
              <?php else: ?>
                <?php foreach ($items as $response):
                    $respName = trim((string) ($response['first_name'] ?? '') . ' ' . (string) ($response['last_name'] ?? ''));
                    $respUrl = site_url('guidance/surveys/' . $survey['id'] . '/responses/' . $response['id']);
                    $submittedManila = \App\Services\Scheduling\SchedulingClock::formatManilaSafe((string) ($response['submitted_at'] ?? ''), 'M j, Y · g:i A');
                ?>
                  <tr role="row" data-submission-row>
                    <td class="gs-respondent-cell" role="cell">
                      <span class="gs-cell-label" aria-hidden="true">Respondent</span>
                      <strong><?= esc($respName) ?></strong>
                      <?php if (!empty($response['mis_id'])): ?>
                        <span class="gs-meta ce-mono">ID: <?= esc((string) $response['mis_id']) ?></span>
                      <?php endif; ?>
                      <?php if (!empty($response['attachment'])): ?>
                        <span class="badge bg-primary-subtle text-primary border border-primary-subtle mt-1" title="<?= esc((string) $response['attachment']['name'], 'attr') ?>">
                          <i class="bi bi-paperclip me-1" aria-hidden="true"></i>Evidence attached
                        </span>
                      <?php endif; ?>
                    </td>
                    <td class="gs-submitted-cell" role="cell"><span class="gs-cell-label" aria-hidden="true">Submitted (Manila)</span><span class="gs-timestamp"><?= esc($submittedManila) ?></span></td>
                    <td class="gs-interview-cell" role="cell">
                      <span class="gs-cell-label" aria-hidden="true">Interview Status</span>
                      <?php if (!empty($response['interviewed_by_user_id'])): ?>
                        <span class="gs-status is-completed">Interviewed by <?= esc((string) ($response['interviewer_name'] ?? 'Staff')) ?> · <?= esc(\App\Services\Scheduling\SchedulingClock::formatManilaSafe((string) ($response['interviewed_at'] ?? ''), 'M j, Y')) ?></span>
                      <?php else: ?>
                        <span class="gs-status is-pending">Pending Interview</span>
                      <?php endif; ?>
                    </td>
                    <td class="gs-submission-action text-end" role="cell">
                      <div class="dropdown gs-actions-dropdown">
                        <button type="button"
                                class="btn btn-outline-secondary btn-sm gs-actions-toggle"
                                data-bs-toggle="dropdown"
                                data-bs-popper-config='{"strategy":"fixed"}'
                                aria-expanded="false"
                                aria-label="Actions for <?= esc($respName, 'attr') ?>">
                          <i class="bi bi-three-dots-vertical" aria-hidden="true"></i>
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end bd-select-menu gs-actions-menu">
                          <li>
                            <a href="<?= esc($respUrl, 'attr') ?>" class="dropdown-item">
                              <i class="bi bi-eye" aria-hidden="true"></i>
                              <span>Read response</span>
                            </a>
                          </li>
                          <?php if (!empty($response['attachment'])): ?>
                            <li>
                              <a href="<?= esc($respUrl . '/attachment?download=1', 'attr') ?>" class="dropdown-item" data-navigation="false">
                                <i class="bi bi-download" aria-hidden="true"></i>
                                <span>Download evidence</span>
                              </a>
                            </li>
                          <?php endif; ?>
                        </ul>
                      </div>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
        <div class="gs-pagination-band">
          <?= view('partials/table_pagination', [
              'pagination' => $pagination ?? null,
              'baseUrl' => $baseUrl,
              'filters' => $activeSubQuery,
              'paginationExtraQuery' => $activeSubQuery,
              'paginationLiveFilters' => true,
              'paginationLabel' => 'Survey submission pages',
          ], ['saveData' => false]) ?>
        </div>
      </div>
    </div>
  </div>
</div>
</div>
</section>
<?= $this->endSection() ?>
