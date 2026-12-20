<?= $this->extend('layouts/app') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= esc(base_url('assets/css/pages/guidance-question-bank.css'), 'attr') ?>">
<?= $this->endSection() ?>
<?= $this->section('page_actions') ?>
<a class="btn btn-outline-secondary btn-sm" href="<?= esc(site_url('guidance/surveys'), 'attr') ?>"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Surveys</a>
<a class="btn btn-primary btn-sm" href="<?= esc($baseUrl . '/create', 'attr') ?>" data-app-modal-open><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Add bank question</a>
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
$groups = is_array($groups ?? null) ? $groups : [];
$ungroupedCount = (int) ($ungroupedCount ?? 0);
$counts = array_replace(['active' => (int) ($status === 'active' ? $total : 0), 'archived' => (int) ($status === 'archived' ? $total : 0)], is_array($counts ?? null) ? $counts : []);
$viewMode = ($viewMode ?? 'list') === 'grouped' ? 'grouped' : 'list';
$groupNames = array_column($groups, 'name');
$hasActiveFilters = $search !== '' || $category !== '' || $audience !== '' || $status !== 'active';
$tabUrl = static function (string $targetStatus, ?string $targetView = null) use ($baseUrl, $search, $category, $audience, $viewMode): string {
    $params = [];
    if ($targetStatus !== 'active') { $params['status'] = $targetStatus; }
    if ($search !== '') { $params['q'] = $search; }
    if ($category !== '') { $params['category'] = $category; }
    if ($audience !== '') { $params['audience'] = $audience; }
    $v = $targetView ?? $viewMode;
    if ($v === 'grouped') { $params['view'] = 'grouped'; }
    return $baseUrl . ($params !== [] ? '?' . http_build_query($params) : '');
};
$groupedItems = [];
if ($viewMode === 'grouped') {
    foreach ($items as $item) {
        $rawCat = trim((string) ($item['category'] ?? ''));
        $grp = $rawCat !== '' ? $rawCat : '__ungrouped__';
        $groupedItems[$grp][] = $item;
    }
}
$canBulkGroup = $status === 'active' && $items !== [];
?>
<section class="guidance-ui qb-workspace" data-refresh-owner="question-bank.list" data-refresh-url="<?= esc((string) current_url(true), 'attr') ?>">
  <div class="qb-sheet" data-live-filters data-mutation-refresh data-filter-url="<?= esc($baseUrl, 'attr') ?>" data-filter-key="question-bank">
    <header class="qb-band qb-header-band">
      <h2 class="qb-intro-title">Reusable question library</h2>
      <p class="qb-intro-desc">Questions do not need a group when created—select one or more active questions below anytime to assign, move between groups, or ungroup them. Bank edits create revisions; existing survey copies never change.</p>
      <div class="qb-notice" role="note">
        <i class="bi bi-shield-check" aria-hidden="true"></i>
        <p><strong>Author review.</strong> Review sensitive wellbeing questions before reuse. This library does not validate clinical screening tools or provide diagnostic scoring. Respect instrument licensing and administration requirements.</p>
      </div>
    </header>

    <div class="qb-filter-band">
      <form method="GET" action="<?= esc($baseUrl, 'attr') ?>" class="qb-filter-grid" role="search" aria-label="Filter question bank" data-filter-form>
        <?php if ($status !== 'active'): ?>
          <input type="hidden" name="status" value="<?= esc($status, 'attr') ?>">
        <?php endif; ?>
        <?php if ($viewMode === 'grouped'): ?>
          <input type="hidden" name="view" value="grouped">
        <?php endif; ?>

        <div class="qb-filter-field qb-search-field">
          <label for="bank-search" class="qb-filter-label">Search questions</label>
          <div class="qb-search-wrap">
            <i class="bi bi-search qb-search-icon" aria-hidden="true"></i>
            <input id="bank-search" type="search" class="form-control form-control-sm qb-search-input" name="q" maxlength="100" value="<?= esc($search, 'attr') ?>" placeholder="Search question text or group...">
          </div>
        </div>

        <div class="qb-filter-field">
          <label for="bank-category" class="qb-filter-label">Question group</label>
          <select id="bank-category" name="category" class="form-select form-select-sm">
            <option value="" <?= $category === '' ? 'selected' : '' ?>>All groups</option>
            <?php if ($ungroupedCount > 0 || $category === '__ungrouped__'): ?>
              <option value="__ungrouped__" <?= $category === '__ungrouped__' ? 'selected' : '' ?>>Ungrouped (<?= number_format($ungroupedCount) ?>)</option>
            <?php endif; ?>
            <?php foreach ($groups as $g): ?>
              <option value="<?= esc($g['name'], 'attr') ?>" <?= $category === $g['name'] ? 'selected' : '' ?>>
                <?= esc($g['name']) ?> (<?= number_format((int) $g['count']) ?>)
              </option>
            <?php endforeach; ?>
            <?php if ($category !== '' && $category !== '__ungrouped__' && !in_array($category, $groupNames, true)): ?>
              <option value="<?= esc($category, 'attr') ?>" selected><?= esc($category) ?></option>
            <?php endif; ?>
          </select>
        </div>

        <div class="qb-filter-field">
          <label for="bank-audience" class="qb-filter-label">Intended audience</label>
          <select id="bank-audience" name="audience" class="form-select form-select-sm">
            <?php foreach (['' => 'Any audience', 'all' => 'Both audiences', 'students' => 'Students + both', 'employees' => 'Employees + both'] as $value => $label): ?>
              <option value="<?= esc($value, 'attr') ?>" <?= $audience === $value ? 'selected' : '' ?>><?= esc($label) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="qb-filter-actions">
          <button type="submit" class="btn btn-primary btn-sm qb-btn-search"><i class="bi bi-search" aria-hidden="true"></i>Search</button>
          <a href="<?= esc($baseUrl, 'attr') ?>" class="btn btn-outline-secondary btn-sm qb-btn-reset" data-filter-reset>Reset</a>
        </div>
      </form>
      <?= view('partials/live_filter_feedback') ?>
    </div>

    <div class="qb-results-region"
         data-filter-region="results"
         data-refresh-region="results"
         x-data="{
           selected: [],
           bulkGroup: '',
           toggle(id, checked) {
             const key = String(id);
             if (checked) { if (!this.selected.includes(key)) this.selected.push(key); }
             else { this.selected = this.selected.filter(v => v !== key); }
           },
           toggleMany(ids, checked) {
             const keys = ids.map(String);
             if (checked) {
               keys.forEach(k => { if (!this.selected.includes(k)) this.selected.push(k); });
             } else {
               this.selected = this.selected.filter(v => !keys.includes(v));
             }
           },
           allSelected(ids) {
             return ids.length > 0 && ids.every(id => this.selected.includes(String(id)));
           },
           someSelected(ids) {
             return ids.some(id => this.selected.includes(String(id))) && !this.allSelected(ids);
           }
         }">
      <div class="qb-results-head">
        <div class="qb-results-head-left">
          <h3 class="qb-results-title"><?= $status === 'archived' ? 'Archived questions' : 'Question bank' ?></h3>
          <nav class="qb-status-tabs" aria-label="Filter questions by status">
            <a href="<?= esc($tabUrl('active'), 'attr') ?>" class="qb-status-tab<?= $status === 'active' ? ' is-active' : '' ?>" data-filter-link <?= $status === 'active' ? 'aria-current="page"' : '' ?>>
              <span>Active</span>
              <span class="qb-status-tab-count"><?= number_format((int) $counts['active']) ?></span>
            </a>
            <a href="<?= esc($tabUrl('archived'), 'attr') ?>" class="qb-status-tab<?= $status === 'archived' ? ' is-active' : '' ?>" data-filter-link <?= $status === 'archived' ? 'aria-current="page"' : '' ?>>
              <span>Archived</span>
              <span class="qb-status-tab-count"><?= number_format((int) $counts['archived']) ?></span>
            </a>
          </nav>
          <nav class="qb-status-tabs" aria-label="Question bank view mode">
            <a href="<?= esc($tabUrl($status, 'list'), 'attr') ?>" class="qb-status-tab<?= $viewMode === 'list' ? ' is-active' : '' ?>" data-filter-link <?= $viewMode === 'list' ? 'aria-current="page"' : '' ?>>
              <i class="bi bi-list-ul" aria-hidden="true"></i><span>List</span>
            </a>
            <a href="<?= esc($tabUrl($status, 'grouped'), 'attr') ?>" class="qb-status-tab<?= $viewMode === 'grouped' ? ' is-active' : '' ?>" data-filter-link <?= $viewMode === 'grouped' ? 'aria-current="page"' : '' ?>>
              <i class="bi bi-collection" aria-hidden="true"></i><span>Grouped</span>
            </a>
          </nav>
        </div>
        <span class="qb-count"><?= number_format((int) $total) ?> <?= (int) $total === 1 ? 'question' : 'questions' ?></span>
      </div>

      <?php if ($canBulkGroup): ?>
        <div class="qb-bulk-bar" hidden :hidden="selected.length === 0" x-show="selected.length > 0" x-cloak role="region" aria-label="Bulk group assignment">
          <form method="POST" action="<?= esc($baseUrl . '/bulk-group', 'attr') ?>" class="qb-bulk-form">
            <?= csrf_field() ?>
            <template x-for="id in selected" :key="id">
              <input type="hidden" name="ids[]" :value="id">
            </template>
            <div class="qb-bulk-main">
              <span class="qb-bulk-count">
                <i class="bi bi-check2-square" aria-hidden="true"></i>
                <strong x-text="selected.length">0</strong> selected
              </span>
              <div class="qb-bulk-input-wrap">
                <label for="qb-bulk-group-input" class="visually-hidden">Target question group</label>
                <input id="qb-bulk-group-input"
                       type="text"
                       name="category"
                       maxlength="80"
                       class="form-control form-control-sm"
                       x-model="bulkGroup"
                       placeholder="Type new group name or pick below...">
              </div>
              <div class="qb-bulk-actions">
                <button type="submit" name="bulk_action" value="assign" class="btn btn-primary btn-sm" :disabled="bulkGroup.trim() === ''">
                  <i class="bi bi-folder-symlink" aria-hidden="true"></i> Move / Assign to group
                </button>
                <button type="submit" name="bulk_action" value="ungroup" class="btn btn-outline-secondary btn-sm">
                  <i class="bi bi-folder-minus" aria-hidden="true"></i> Ungroup
                </button>
                <button type="button" class="btn btn-outline-secondary btn-sm" @click="selected = []; bulkGroup = ''">Clear</button>
              </div>
            </div>
            <?php if ($groups !== []): ?>
              <div class="qb-bulk-chips" role="group" aria-label="Quick-pick target group">
                <span class="qb-group-chips-label">Move to existing group:</span>
                <?php foreach (array_slice($groups, 0, 12) as $g): ?>
                  <button type="button"
                          class="qb-group-chip"
                          :class="{ 'is-selected': bulkGroup === <?= esc(json_encode($g['name']), 'attr') ?> }"
                          @click="bulkGroup = <?= esc(json_encode($g['name']), 'attr') ?>">
                    <?= esc($g['name']) ?> (<?= (int) $g['count'] ?>)
                  </button>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
          </form>
        </div>
      <?php endif; ?>

      <?php if ($items === []): ?>
        <div class="qb-empty" role="status">
          <i class="bi bi-journal-text" aria-hidden="true"></i>
          <h3>No matching questions</h3>
          <p><?= $hasActiveFilters ? 'No questions matched your current search or group filter.' : 'Add a bank question to start building reusable question groups.' ?></p>
          <?php if ($hasActiveFilters): ?>
            <div class="mt-3">
              <a href="<?= esc($baseUrl, 'attr') ?>" class="btn btn-outline-secondary btn-sm" data-filter-reset>Reset filters</a>
            </div>
          <?php endif; ?>
        </div>
      <?php else: ?>
        <?php $sections = $viewMode === 'grouped' ? $groupedItems : ['' => $items]; ?>
        <div class="<?= $viewMode === 'grouped' ? 'qb-groups-stack' : '' ?>">
          <?php foreach ($sections as $groupKey => $sectionItems):
              $isUngroupedSection = $groupKey === '__ungrouped__';
              $groupLabel = $isUngroupedSection ? 'Ungrouped' : (string) $groupKey;
              $sectionIdsJson = json_encode(array_map(static fn (array $row): int => (int) $row['id'], $sectionItems));
          ?>
            <?php if ($viewMode === 'grouped'): ?>
              <section class="qb-group-block" aria-label="Question group <?= esc($groupLabel, 'attr') ?>">
                <div class="qb-group-head">
                  <div class="qb-group-title-wrap">
                    <i class="bi <?= $isUngroupedSection ? 'bi-inbox' : 'bi-collection' ?>" aria-hidden="true"></i>
                    <h4 class="qb-group-title"><?= esc($groupLabel) ?></h4>
                    <span class="qb-group-badge"><?= count($sectionItems) ?> <?= count($sectionItems) === 1 ? 'question' : 'questions' ?></span>
                  </div>
                  <a href="<?= esc($baseUrl . '?' . http_build_query(array_filter(['status' => $status !== 'active' ? $status : null, 'category' => (string) $groupKey, 'view' => 'grouped'])), 'attr') ?>" class="qb-group-filter-link" data-filter-link>
                    Focus group
                  </a>
                </div>
            <?php endif; ?>
            <div class="qb-table-wrap">
              <table class="qb-table<?= $canBulkGroup ? ' has-select' : '' ?>" role="table">
                <?php if ($viewMode !== 'grouped'): ?>
                  <caption class="visually-hidden">Reusable Guidance questions, newest entries first</caption>
                <?php endif; ?>
                <thead role="rowgroup">
                  <tr role="row">
                    <?php if ($canBulkGroup): ?>
                      <th scope="col" class="qb-select-col">
                        <input type="checkbox"
                               class="form-check-input"
                               aria-label="Select all questions<?= $viewMode === 'grouped' ? ' in ' . esc($groupLabel, 'attr') : ' on this page' ?>"
                               :checked="allSelected(<?= esc($sectionIdsJson, 'attr') ?>)"
                               x-effect="$el.indeterminate = someSelected(<?= esc($sectionIdsJson, 'attr') ?>)"
                               @change="toggleMany(<?= esc($sectionIdsJson, 'attr') ?>, $event.target.checked)">
                      </th>
                    <?php endif; ?>
                    <th scope="col">Question</th>
                    <th scope="col"><?= $viewMode === 'grouped' ? 'Intended audience' : 'Group / audience' ?></th>
                    <th scope="col">Revision</th>
                    <th scope="col" class="text-end">Actions</th>
                  </tr>
                </thead>
                <tbody role="rowgroup">
                  <?php foreach ($sectionItems as $item):
                      $url = $baseUrl . '/' . (int) $item['id'];
                      $itemCat = trim((string) ($item['category'] ?? ''));
                  ?>
                    <tr data-bank-row role="row" :class="{ 'is-selected': selected.includes('<?= (int) $item['id'] ?>') }">
                      <?php if ($canBulkGroup): ?>
                        <td class="qb-select-cell" role="cell">
                          <input type="checkbox"
                                 class="form-check-input"
                                 aria-label="Select question: <?= esc($item['question']['label'], 'attr') ?>"
                                 :checked="selected.includes('<?= (int) $item['id'] ?>')"
                                 @change="toggle(<?= (int) $item['id'] ?>, $event.target.checked)">
                        </td>
                      <?php endif; ?>
                      <td class="qb-question-cell" role="cell">
                        <strong class="qb-question-title"><?= esc($item['question']['label']) ?></strong>
                        <small class="qb-question-meta"><?= esc(ucfirst($item['question']['type'])) ?> <span aria-hidden="true">·</span> <?= $item['question']['required'] ? 'Required by default' : 'Optional by default' ?></small>
                        <details class="qb-preview-disclosure">
                          <summary>Preview</summary>
                          <?= view('question_bank/_preview', ['question' => $item['question'], 'reviewNote' => $item['review_note']], ['saveData' => false]) ?>
                        </details>
                      </td>
                      <td class="qb-category-cell" role="cell">
                        <span class="qb-cell-label" aria-hidden="true"><?= $viewMode === 'grouped' ? 'Intended audience' : 'Group / audience' ?></span>
                        <?php if ($viewMode !== 'grouped'): ?>
                          <?php if ($itemCat !== ''): ?>
                            <span class="qb-group-pill"><?= esc($itemCat) ?></span>
                          <?php else: ?>
                            <span class="qb-group-pill is-ungrouped">Ungrouped</span>
                          <?php endif; ?>
                        <?php endif; ?>
                        <small class="qb-meta"><?= esc($item['audience'] === 'all' ? 'Students and employees' : ucfirst($item['audience'])) ?></small>
                      </td>
                      <td class="qb-revision-cell" role="cell">
                        <span class="qb-cell-label" aria-hidden="true">Revision</span>
                        <span class="qb-revision">Revision <?= (int) $item['revision'] ?></span>
                        <small class="qb-status <?= $item['status'] === 'active' ? 'is-active' : 'is-archived' ?>"><?= esc(ucfirst($item['status'])) ?></small>
                      </td>
                      <td class="qb-actions-cell text-end" role="cell">
                        <span class="qb-cell-label" aria-hidden="true">Actions</span>
                        <div class="dropdown qb-actions-dropdown">
                          <button type="button" class="btn btn-outline-secondary btn-sm qb-actions-toggle" data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' aria-expanded="false" aria-label="Actions for question #<?= (int) $item['id'] ?>">
                            <i class="bi bi-three-dots-vertical" aria-hidden="true"></i>
                          </button>
                          <ul class="dropdown-menu dropdown-menu-end bd-select-menu qb-actions-menu">
                            <li><a class="dropdown-item" href="<?= esc($url, 'attr') ?>"><i class="bi bi-clock-history" aria-hidden="true"></i><span>Revision history</span></a></li>
                            <?php if ($item['status'] === 'active'): ?>
                              <li><a class="dropdown-item" href="<?= esc($url . '/edit', 'attr') ?>" data-app-modal-open><i class="bi bi-pencil-square" aria-hidden="true"></i><span>Revise question</span></a></li>
                              <li><hr class="dropdown-divider my-1"></li>
                              <li>
                                <form method="POST" action="<?= esc($url . '/archive', 'attr') ?>" data-background-submit data-archive-async="archive" data-archive-version-step="1" data-archive-undo-url="<?= esc($url . '/restore', 'attr') ?>" data-archive-undo-label="Undo">
                                  <?= csrf_field() ?>
                                  <input type="hidden" name="version" value="<?= (int) $item['version'] ?>">
                                  <button type="submit" class="dropdown-item"><i class="bi bi-archive" aria-hidden="true"></i><span>Archive</span></button>
                                </form>
                              </li>
                            <?php else: ?>
                              <li><hr class="dropdown-divider my-1"></li>
                              <li>
                                <form method="POST" action="<?= esc($url . '/restore', 'attr') ?>" data-archive-async="restore" data-archive-version-step="1" data-archive-undo-url="<?= esc($url . '/archive', 'attr') ?>" data-archive-undo-label="Re-archive">
                                  <?= csrf_field() ?>
                                  <input type="hidden" name="version" value="<?= (int) $item['version'] ?>">
                                  <button type="submit" class="dropdown-item"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i><span>Restore</span></button>
                                </form>
                              </li>
                            <?php endif; ?>
                          </ul>
                        </div>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
            <?php if ($viewMode === 'grouped'): ?>
              </section>
            <?php endif; ?>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

      <div class="qb-pagination-band">
        <?= view('partials/table_pagination', [
            'pagination' => ['page' => $page, 'pages' => $pages, 'total' => $total, 'per_page' => 20],
            'filters' => ['q' => $search, 'status' => $status], 'baseUrl' => $baseUrl,
            'paginationExtraQuery' => array_filter(['category' => $category, 'audience' => $audience, 'view' => $viewMode === 'grouped' ? 'grouped' : null], static fn ($v) => $v !== null && $v !== ''),
            'paginationLiveFilters' => true, 'paginationLabel' => 'Question bank pages',
        ], ['saveData' => false]) ?>
      </div>
    </div>
  </div>
</section>
<?= $this->endSection() ?>
