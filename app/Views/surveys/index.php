<?= $this->extend('layouts/app') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= esc(base_url('assets/css/pages/guidance-surveys.css'), 'attr') ?>">
<?= $this->endSection() ?>
<?= $this->section('page_actions') ?>
<a class="btn btn-outline-secondary btn-sm" href="<?= esc(site_url('guidance/question-bank'), 'attr') ?>"><i class="bi bi-journal-text me-1" aria-hidden="true"></i>Question bank</a>
<a class="btn btn-primary btn-sm" href="<?= esc(site_url('guidance/surveys/create'), 'attr') ?>" data-app-modal-open><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Create survey</a>
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
$baseUrl = $baseUrl ?? site_url('guidance/surveys');
$filters = array_replace(
    ['q' => '', 'status' => !empty($archivedView) ? 'archived' : 'all', 'audience' => '', 'format' => ''],
    is_array($filters ?? null) ? $filters : []
);
$isArchivedTab = $filters['status'] === 'archived' || !empty($archivedView);
$defaultTotal = (int) ($pagination['total'] ?? count($items));
$counts = array_replace(
    ['all' => $defaultTotal, 'draft' => 0, 'published' => 0, 'closed' => 0, 'archived' => 0],
    is_array($counts ?? null) ? $counts : []
);
$hasActiveFilters = $filters['q'] !== ''
    || $filters['status'] !== 'all'
    || $filters['audience'] !== ''
    || $filters['format'] !== '';
$activeFilterQuery = array_filter([
    'q'        => $filters['q'] !== '' ? $filters['q'] : null,
    'status'   => $filters['status'] !== 'all' ? $filters['status'] : null,
    'audience' => $filters['audience'] !== '' ? $filters['audience'] : null,
    'format'   => $filters['format'] !== '' ? $filters['format'] : null,
], static fn ($v): bool => $v !== null);
$statusTabUrl = static function (string $state) use ($baseUrl, $filters): string {
    $params = [];
    if ($state !== 'all') { $params['status'] = $state; }
    if ($filters['q'] !== '') { $params['q'] = $filters['q']; }
    if ($filters['audience'] !== '') { $params['audience'] = $filters['audience']; }
    if ($filters['format'] !== '') { $params['format'] = $filters['format']; }
    return $baseUrl . ($params !== [] ? '?' . http_build_query($params) : '');
};
$statusTabs = [
    'all'       => 'All',
    'draft'     => 'Draft',
    'published' => 'Published',
    'closed'    => 'Closed',
    'archived'  => 'Archived',
];
$filteredCount = (int) ($pagination['filtered'] ?? $pagination['total'] ?? count($items));
$totalCount = (int) ($pagination['total'] ?? $filteredCount);
?>
<section class="guidance-ui gs-workspace"
         data-refresh-owner="surveys.staff"
         data-refresh-url="<?= esc((string) current_url(true), 'attr') ?>"
         data-live-filters
         data-filter-url="<?= esc($baseUrl, 'attr') ?>"
         data-filter-key="guidance-surveys">
  <div class="gs-sheet">
    <header class="gs-band gs-intro">
      <h2 class="gs-intro-title">Survey management</h2>
      <p class="gs-intro-desc">Prepare drafts, publish questionnaires, and review identified responses from your Guidance surveys.</p>
      <div class="gs-notice" role="note">
        <i class="bi bi-shield-lock" aria-hidden="true"></i>
        <p>These surveys collect identified responses, not anonymous feedback. Published surveys cannot be edited; create a new survey for corrections. Windows use Asia/Manila when entered.</p>
      </div>
    </header>

    <!-- Search & Filter Toolbar -->
    <div class="gs-filter-band">
      <form method="get"
            action="<?= esc($baseUrl, 'attr') ?>"
            class="gs-filter-form"
            role="search"
            aria-label="Search and filter Guidance surveys"
            data-filter-form>
        <?php if ($filters['status'] !== 'all'): ?>
          <input type="hidden" name="status" value="<?= esc($filters['status'], 'attr') ?>">
        <?php endif; ?>

        <div class="gs-filter-field gs-filter-field--search">
          <label for="gs-survey-search" class="gs-filter-label">Search surveys</label>
          <div class="gs-search-wrap">
            <i class="bi bi-search gs-search-icon" aria-hidden="true"></i>
            <input id="gs-survey-search"
                   type="search"
                   name="q"
                   class="form-control form-control-sm gs-search-input"
                   maxlength="120"
                   placeholder="Search title or description..."
                   value="<?= esc($filters['q'], 'attr') ?>">
          </div>
        </div>

        <div class="gs-filter-field gs-filter-field--select">
          <label for="gs-survey-audience" class="gs-filter-label">Audience</label>
          <select id="gs-survey-audience" name="audience" class="form-select form-select-sm gs-filter-select">
            <option value="" <?= $filters['audience'] === '' ? 'selected' : '' ?>>All audiences</option>
            <option value="all" <?= $filters['audience'] === 'all' ? 'selected' : '' ?>>All students &amp; employees</option>
            <option value="students" <?= $filters['audience'] === 'students' ? 'selected' : '' ?>>Students</option>
            <option value="employees" <?= $filters['audience'] === 'employees' ? 'selected' : '' ?>>Employees</option>
          </select>
        </div>

        <div class="gs-filter-field gs-filter-field--select">
          <label for="gs-survey-format" class="gs-filter-label">Format</label>
          <select id="gs-survey-format" name="format" class="form-select form-select-sm gs-filter-select">
            <option value="" <?= $filters['format'] === '' ? 'selected' : '' ?>>All formats</option>
            <option value="in_app" <?= $filters['format'] === 'in_app' ? 'selected' : '' ?>>In-app questionnaire</option>
            <option value="external" <?= $filters['format'] === 'external' ? 'selected' : '' ?>>External link</option>
          </select>
        </div>

        <div class="gs-filter-actions">
          <button class="btn btn-primary btn-sm gs-btn-search" type="submit">
            <i class="bi bi-search" aria-hidden="true"></i> Search
          </button>
          <a href="<?= esc($baseUrl, 'attr') ?>" class="btn btn-outline-secondary btn-sm gs-btn-reset" data-filter-reset>Reset</a>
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

    <div class="gs-results-region" data-refresh-region="surveys.list" data-filter-region="list">
      <div class="gs-results-head">
        <div class="gs-results-head-left">
          <h3 class="gs-results-title"><?= $isArchivedTab ? 'Archived surveys' : 'Survey library' ?></h3>
          <nav class="gs-status-tabs" aria-label="Filter surveys by status">
            <?php foreach ($statusTabs as $sKey => $sLabel):
                $isActiveTab = $filters['status'] === $sKey;
            ?>
              <a href="<?= esc($statusTabUrl($sKey), 'attr') ?>"
                 class="gs-status-tab<?= $isActiveTab ? ' is-active' : '' ?>"
                 data-filter-link
                 <?= $isActiveTab ? 'aria-current="page"' : '' ?>>
                <span><?= esc($sLabel) ?></span>
                <span class="gs-status-tab-count"><?= number_format((int) ($counts[$sKey] ?? 0)) ?></span>
              </a>
            <?php endforeach; ?>
          </nav>
        </div>
        <span class="gs-count">
          <?php if ($hasActiveFilters && $filteredCount !== $totalCount): ?>
            <?= number_format($filteredCount) ?> of <?= number_format($totalCount) ?> surveys
          <?php else: ?>
            <?= number_format($filteredCount) ?> survey<?= $filteredCount === 1 ? '' : 's' ?>
          <?php endif; ?>
        </span>
      </div>
      <?php if ($items === []): ?>
        <div class="gs-empty" role="status">
          <i class="bi bi-clipboard2" aria-hidden="true"></i>
          <?php if ($hasActiveFilters): ?>
            <h3>No matching surveys.</h3>
            <p>No Guidance surveys matched your current search or filter criteria.</p>
            <div class="gs-empty-action">
              <a href="<?= esc($baseUrl, 'attr') ?>" class="btn btn-outline-secondary btn-sm" data-filter-reset>Reset filters</a>
            </div>
          <?php else: ?>
            <h3>No surveys yet.</h3>
            <p>Create a survey draft to begin collecting responses.</p>
          <?php endif; ?>
        </div>
      <?php else: ?>
        <div class="gs-table-wrap">
          <table class="gs-table gs-survey-table" role="table">
            <caption class="visually-hidden">Guidance surveys, newest first</caption>
            <thead role="rowgroup"><tr role="row"><th scope="col">Survey</th><th scope="col">Audience</th><th scope="col">Status</th><th scope="col" class="text-end">Actions</th></tr></thead>
            <tbody role="rowgroup">
              <?php foreach ($items as $survey): $base = site_url('guidance/surveys/' . $survey['id']); $externalUrl = trim((string) ($survey['external_url'] ?? '')); ?>
                <tr data-survey-row role="row">
                  <td class="gs-survey-cell" role="cell">
                    <strong class="gs-survey-title"><?= esc($survey['title']) ?></strong>
                    <span class="gs-meta">
                      <i class="bi <?= $externalUrl !== '' ? 'bi-box-arrow-up-right' : 'bi-ui-checks' ?>" aria-hidden="true"></i><?= $externalUrl !== '' ? ('External Link · ' . (!empty($survey['require_evidence']) ? 'Evidence required' : 'Evidence optional')) : 'In-app questionnaire' ?>
                    </span>
                  </td>
                  <td class="gs-audience-cell" role="cell">
                    <span class="gs-cell-label" aria-hidden="true">Audience</span>
                    <span><?= esc(ucfirst($survey['audience'])) ?></span>
                    <?= view('announcements/_targeting_summary', ['targetRecord' => $survey], ['saveData' => false]) ?>
                  </td>
                  <td class="gs-status-cell" role="cell">
                    <span class="gs-cell-label" aria-hidden="true">Status</span>
                    <span class="gs-status is-<?= esc($survey['status'], 'attr') ?>"><?= esc(ucfirst($survey['status'])) ?></span>
                  </td>
                  <td class="gs-actions-cell text-end" role="cell">
                    <span class="gs-cell-label" aria-hidden="true">Actions</span>
                    <div class="dropdown gs-actions-dropdown">
                      <button type="button"
                              class="btn btn-outline-secondary btn-sm gs-actions-toggle"
                              data-bs-toggle="dropdown"
                              data-bs-popper-config='{"strategy":"fixed"}'
                              aria-expanded="false"
                              aria-label="Actions for <?= esc($survey['title'], 'attr') ?>">
                        <i class="bi bi-three-dots-vertical" aria-hidden="true"></i>
                      </button>
                      <ul class="dropdown-menu dropdown-menu-end bd-select-menu gs-actions-menu">
                        <?php if ($isArchivedTab): ?>
                          <li>
                            <form method="post" action="<?= esc($base . '/restore', 'attr') ?>" data-archive-async="restore" data-archive-undo-url="<?= esc($base . '/archive', 'attr') ?>" data-archive-undo-label="Re-archive">
                              <?= csrf_field() ?>
                              <button class="dropdown-item" type="submit">
                                <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>
                                <span>Restore survey</span>
                              </button>
                            </form>
                          </li>
                        <?php else: ?>
                          <?php if ($survey['status'] === 'draft'): ?>
                            <li>
                              <a href="<?= esc($base . '/edit', 'attr') ?>" class="dropdown-item" data-app-modal-open>
                                <i class="bi bi-pencil-square" aria-hidden="true"></i>
                                <span>Edit draft</span>
                              </a>
                            </li>
                            <li>
                              <form method="post" action="<?= esc($base . '/publish', 'attr') ?>" data-background-submit data-confirm="Publish this identified survey? Questions, audience and dates will become immutable." data-confirm-title="Publish survey" data-confirm-label="Publish" data-confirm-tone="warning">
                                <?= csrf_field() ?>
                                <input type="hidden" name="version" value="<?= esc($survey['version'], 'attr') ?>">
                                <button class="dropdown-item" type="submit">
                                  <i class="bi bi-megaphone" aria-hidden="true"></i>
                                  <span>Publish</span>
                                </button>
                              </form>
                            </li>
                          <?php else: ?>
                            <li>
                              <a href="<?= esc($base . '/responses', 'attr') ?>" class="dropdown-item">
                                <i class="bi bi-bar-chart-line" aria-hidden="true"></i>
                                <span>Responses</span>
                              </a>
                            </li>
                          <?php endif; ?>
                          <?php if ($externalUrl !== ''): ?>
                            <li>
                              <a href="<?= esc($externalUrl, 'attr') ?>" target="_blank" rel="noopener noreferrer" class="dropdown-item">
                                <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i>
                                <span>Open external link</span>
                              </a>
                            </li>
                          <?php endif; ?>
                          <?php if ($survey['status'] === 'published' || $survey['status'] !== 'published'): ?>
                            <li><hr class="dropdown-divider my-1"></li>
                          <?php endif; ?>
                          <?php if ($survey['status'] === 'published'): ?>
                            <li>
                              <form method="post" action="<?= esc($base . '/close', 'attr') ?>" data-background-submit data-confirm="Close this survey? No further submissions will be accepted. Existing responses will remain available." data-confirm-title="Close survey" data-confirm-label="Close survey" data-confirm-tone="warning">
                                <?= csrf_field() ?>
                                <input type="hidden" name="version" value="<?= esc($survey['version'], 'attr') ?>">
                                <button class="dropdown-item text-danger" type="submit">
                                  <i class="bi bi-slash-circle" aria-hidden="true"></i>
                                  <span>Close survey</span>
                                </button>
                              </form>
                            </li>
                          <?php endif; ?>
                          <?php if ($survey['status'] !== 'published'): ?>
                            <li>
                              <form method="post" action="<?= esc($base . '/archive', 'attr') ?>" data-archive-async="archive" data-archive-undo-url="<?= esc($base . '/restore', 'attr') ?>" data-archive-undo-label="Undo">
                                <?= csrf_field() ?>
                                <button class="dropdown-item" type="submit">
                                  <i class="bi bi-archive" aria-hidden="true"></i>
                                  <span>Archive</span>
                                </button>
                              </form>
                            </li>
                          <?php endif; ?>
                        <?php endif; ?>
                      </ul>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
      <div class="gs-pagination-band">
        <?= view('partials/table_pagination', [
            'pagination' => $pagination ?? null,
            'baseUrl' => $baseUrl,
            'filters' => $activeFilterQuery,
            'paginationExtraQuery' => $activeFilterQuery,
            'paginationLiveFilters' => true,
            'paginationLabel' => 'Survey pages',
        ], ['saveData' => false]) ?>
      </div>
    </div>
  </div>
</section>
<?= $this->endSection() ?>
