<?= $this->extend('layouts/app') ?>

<?= $this->section('page_actions') ?>
<a href="<?= site_url('/admin/carousel/create') ?>"
   class="btn btn-primary btn-sm" data-app-modal-open>
  <i class="bi bi-plus-circle me-1" aria-hidden="true"></i> Add Carousel Slide
</a>
<?= $this->endSection() ?>

<?= $this->section('content') ?>

<?php
$activeSlideCount = 0;
foreach ($slides as $s) {
    if ((int) ($s['is_active'] ?? 0) === 1) {
        $activeSlideCount++;
    }
}
?>
<section class="adm-workspace adm-carousel-workspace carousel-admin" data-refresh-owner="carousel.admin" data-refresh-url="<?= esc((string) current_url(true), 'attr') ?>">
<div data-refresh-region="carousel.slides">
  <div class="adm-sheet">
    <div class="adm-band">
      <div class="adm-carousel-header">
        <div class="adm-carousel-header-copy">
          <h2 class="adm-intro-title">Slide Deck &amp; Display Order</h2>
          <p class="adm-intro-desc">Drag rows or use Move up / Move down to reorder. Inactive slides are hidden from the login screen.</p>
        </div>
        <div class="adm-carousel-counts">
          <?php $archivedView = !empty($archivedView); $archivedCount = (int) ($archivedCount ?? 0); ?>
          <a href="<?= site_url('/admin/carousel') ?>" class="btn btn-sm <?= !$archivedView ? 'btn-primary' : 'btn-outline-secondary' ?>">
            Active (<?= !$archivedView ? count($slides) : 'View' ?>)
          </a>
          <a href="<?= site_url('/admin/carousel?view=archived') ?>" class="btn btn-sm <?= $archivedView ? 'btn-primary' : 'btn-outline-secondary' ?>">
            Archived (<?= $archivedCount ?>)
          </a>
          <?php if (!$archivedView): ?>
            <span class="adm-carousel-count-pill"><?= $activeSlideCount ?> visible</span>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <div class="adm-band p-0">
      <?php if (empty($slides)): ?>
        <div class="adm-carousel-empty">
          <div class="adm-carousel-empty-icon" aria-hidden="true">
            <i class="bi bi-images" aria-hidden="true"></i>
          </div>
          <p class="adm-carousel-empty-title">No slides configured yet</p>
          <p class="adm-carousel-empty-desc">No slides configured yet. The login screen will use default imagery.</p>
        </div>
      <?php else: ?>
        <ul class="list-group list-group-flush adm-carousel-list" id="slideList">
          <?php foreach ($slides as $position => $slide): ?>
            <?php $slideTitle = $slide['title'] ?: 'Untitled Slide'; ?>
            <?php $isProtected = $protectedSlides[(int) $slide['id']] ?? false; ?>
            <li class="list-group-item d-flex align-items-center gap-3 slide-row<?= (int) $slide['is_active'] === 1 ? '' : ' slide-row-inactive' ?>" data-id="<?= esc($slide['id']) ?>" draggable="true">
              <span class="drag-handle" data-bs-toggle="tooltip" data-bs-title="Drag to reorder">
                <i class="bi bi-grip-vertical fs-5" aria-hidden="true"></i>
              </span>

              <?php
                $hasDarkVariant = ! empty($slide['dark_image']);
                $lightPreviewUrl = base_url((string) $slide['light_image']);
                $darkPreviewUrl  = $hasDarkVariant ? base_url((string) $slide['dark_image']) : '';
                $fitModeValue    = ($slide['fit_mode'] ?? 'cover') === 'contain_blur' ? 'contain_blur' : 'cover';
              ?>
              <div class="d-flex flex-shrink-0 slide-thumbnails<?= $hasDarkVariant ? '' : ' slide-thumbnails-single' ?>"
                   tabindex="0"
                   aria-label="Preview images for <?= esc($slideTitle, 'attr') ?>"
                   data-preview-light="<?= esc($lightPreviewUrl, 'attr') ?>"
                   data-preview-dark="<?= esc($darkPreviewUrl, 'attr') ?>"
                   data-preview-title="<?= esc($slideTitle, 'attr') ?>"
                   data-preview-subtitle="<?= esc((string) ($slide['subtitle'] ?? ''), 'attr') ?>"
                   data-preview-fit="<?= esc($fitModeValue, 'attr') ?>">
                <!-- Light thumb: front card in light mode, peeks out behind in dark mode -->
                <div class="slide-thumb slide-thumb-light">
                  <img src="<?= esc($lightPreviewUrl, 'attr') ?>" alt="Light">
                </div>
                <!-- Dark thumb: front card in dark mode, peeks out behind in light mode -->
                <?php if ($hasDarkVariant): ?>
                  <div class="slide-thumb slide-thumb-dark">
                    <img src="<?= esc($darkPreviewUrl, 'attr') ?>" alt="Dark">
                  </div>
                <?php endif; ?>
              </div>

              <div class="flex-grow-1 slide-copy">
                <div class="fw-semibold text-dark slide-title"><?= esc($slideTitle) ?></div>
                <div class="slide-subtitle"><?= esc($slide['subtitle'] ?: '—') ?></div>
                <div class="slide-meta">
                  <span class="adm-slide-chip <?= $slide['fit_mode'] === 'cover' ? 'adm-slide-chip-cover' : 'adm-slide-chip-contain' ?>">
                    <i class="bi <?= $slide['fit_mode'] === 'cover' ? 'bi-aspect-ratio' : 'bi-bounding-box-circles' ?>" aria-hidden="true"></i>
                    <?= $slide['fit_mode'] === 'cover' ? 'Full Cover' : 'Contained + Blur' ?>
                  </span>
                  <?php if ($isProtected): ?>
                    <span class="adm-slide-chip adm-slide-chip-protected">
                      <i class="bi bi-shield-lock" aria-hidden="true"></i>
                      Default image &middot; protected
                    </span>
                  <?php endif; ?>
                  <?php if ((int) $slide['is_active'] !== 1): ?>
                    <span class="adm-slide-chip adm-slide-chip-hidden">
                      <i class="bi bi-eye-slash" aria-hidden="true"></i>
                      Hidden
                    </span>
                  <?php endif; ?>
                </div>
              </div>

              <div class="d-flex align-items-center gap-1 flex-shrink-0 slide-actions">
                <div class="d-flex gap-1 slide-reorder" role="group" aria-label="Reorder <?= esc($slideTitle, 'attr') ?>">
                  <button type="button" class="slide-btn" data-slide-move="up"
                          aria-label="Move up: <?= esc($slideTitle, 'attr') ?>" data-bs-toggle="tooltip" data-bs-title="Move up" <?= $position === 0 ? 'disabled' : '' ?>>
                    <i class="bi bi-arrow-up" aria-hidden="true"></i>
                  </button>
                  <button type="button" class="slide-btn" data-slide-move="down"
                          aria-label="Move down: <?= esc($slideTitle, 'attr') ?>" data-bs-toggle="tooltip" data-bs-title="Move down" <?= $position === count($slides) - 1 ? 'disabled' : '' ?>>
                    <i class="bi bi-arrow-down" aria-hidden="true"></i>
                  </button>
                </div>
                <span class="slide-actions-divider" aria-hidden="true"></span>
                <?php if ($isProtected): ?>
                  <span class="slide-btn slide-btn-primary" aria-disabled="true"
                        data-bs-toggle="tooltip" data-bs-title="The permanent default image cannot be edited">
                    <i class="bi bi-lock" aria-hidden="true"></i>
                  </span>
                <?php else: ?>
                  <a href="<?= site_url('/admin/carousel/' . $slide['id'] . '/edit') ?>"
                     class="slide-btn slide-btn-primary"
                     data-app-modal-open
                     aria-label="Edit slide: <?= esc($slideTitle, 'attr') ?>" data-bs-toggle="tooltip" data-bs-title="Edit slide">
                    <i class="bi bi-pencil" aria-hidden="true"></i>
                  </a>
                <?php endif; ?>

                <?php
                // The default image stays visible; only the platform owner may hide it.
                $canToggle = !$isProtected || (int) $slide['is_active'] !== 1 || $isSuperadmin;
                ?>
                <?php if ($canToggle): ?>
                  <form action="<?= site_url('/admin/carousel/' . $slide['id'] . '/toggle') ?>" method="POST" class="d-inline" data-background-submit>
                    <?= csrf_field() ?>
                    <button type="submit" class="slide-btn slide-btn-success"
                            aria-label="<?= (int) $slide['is_active'] === 1 ? 'Hide from login' : 'Show on login' ?>: <?= esc($slideTitle, 'attr') ?>"
                            data-bs-toggle="tooltip" data-bs-title="<?= (int) $slide['is_active'] === 1 ? 'Hide from login' : 'Show on login' ?>">
                      <i class="bi <?= (int) $slide['is_active'] === 1 ? 'bi-eye' : 'bi-eye-slash' ?>" aria-hidden="true"></i>
                    </button>
                  </form>
                <?php endif; ?>

                <?php if (!$isProtected || $isSuperadmin): ?>
                  <?php if ($archivedView): ?>
                    <form action="<?= site_url('/admin/carousel/' . $slide['id'] . '/restore') ?>" method="POST" class="d-inline" data-background-submit
                          data-archive-async="restore"
                          data-archive-row="li.slide-row"
                          data-archive-undo-url="<?= esc(site_url('/admin/carousel/' . $slide['id'] . '/archive'), 'attr') ?>"
                          data-archive-undo-label="Re-archive"
                          data-confirm="Restore this slide back into the active slide manager (as hidden)?"
                          data-confirm-title="Restore carousel slide"
                          data-confirm-label="Restore slide"
                          data-confirm-tone="primary">
                      <?= csrf_field() ?>
                      <button type="submit" class="slide-btn slide-btn-success" aria-label="Restore slide: <?= esc($slideTitle, 'attr') ?>"
                              data-bs-toggle="tooltip" data-bs-title="Restore slide">
                        <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>
                      </button>
                    </form>
                  <?php else: ?>
                    <form action="<?= site_url('/admin/carousel/' . $slide['id'] . '/archive') ?>" method="POST" class="d-inline" data-background-submit
                          data-archive-async="archive"
                          data-archive-row="li.slide-row"
                          data-archive-undo-url="<?= esc(site_url('/admin/carousel/' . $slide['id'] . '/restore'), 'attr') ?>"
                          data-archive-undo-label="Restore (hidden)"
                          data-confirm="<?= $isProtected ? 'Archive the slide carrying the permanent default login image? It will be hidden from the login screen and can be restored anytime.' : 'Archive this slide? Its uploaded images are retained and it can be restored anytime.' ?>"
                          data-confirm-title="Archive carousel slide"
                          data-confirm-label="Archive slide"
                          data-confirm-tone="warning">
                      <?= csrf_field() ?>
                      <button type="submit" class="slide-btn slide-btn-danger" aria-label="Archive slide: <?= esc($slideTitle, 'attr') ?>"
                              data-bs-toggle="tooltip" data-bs-title="Archive slide">
                        <i class="bi bi-archive" aria-hidden="true"></i>
                      </button>
                    </form>
                  <?php endif; ?>
                <?php else: ?>
                  <span class="slide-btn slide-btn-danger" aria-disabled="true"
                        data-bs-toggle="tooltip" data-bs-title="Only a superadmin may archive or delete the permanent default image">
                    <i class="bi bi-lock" aria-hidden="true"></i>
                  </span>
                <?php endif; ?>
              </div>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>
  </div>
</div>
</section>

<style>

  .carousel-admin .slide-thumbnails {
    position: relative;
    width: 78px;
    height: 58px;
    cursor: zoom-in;
    border-radius: 0.5rem;
  }
  .carousel-admin .slide-thumbnails:focus-visible {
    outline: 2px solid var(--fu-brand, #800000);
    outline-offset: 4px;
  }
  /* Single-variant slides have no stack: one flat thumb, no reserved peek space. */
  .carousel-admin .slide-thumbnails-single { width: 64px; height: 44px; }

  /* Floating hover preview popover mounted on document.body */
  .carousel-hover-preview {
    position: fixed;
    top: 0;
    left: 0;
    z-index: 1080;
    width: 472px;
    max-width: calc(100vw - 24px);
    padding: 0.75rem;
    border-radius: 10px;
    border: 1px solid #dfe3ea;
    background: #ffffff;
    color: #111827;
    box-shadow: 0 18px 40px -12px rgba(15, 23, 42, 0.24), 0 4px 12px -2px rgba(15, 23, 42, 0.1);
    pointer-events: none;
    opacity: 0;
    transform: translateY(4px) scale(0.985);
    transition: opacity 0.14s ease, transform 0.14s ease;
  }
  .carousel-hover-preview.is-single {
    width: 312px;
  }
  .carousel-hover-preview.is-visible {
    opacity: 1;
    transform: translateY(0) scale(1);
  }
  :is(html[data-theme="dark"], html:not([data-theme="light"]) body.dark-mode) .carousel-hover-preview {
    border-color: rgba(255, 255, 255, 0.14);
    background: #1c1c1c;
    color: #f3f4f6;
    box-shadow: 0 20px 44px -10px rgba(0, 0, 0, 0.7), 0 4px 14px rgba(0, 0, 0, 0.45);
  }
  .carousel-hover-preview-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 0.65rem;
  }
  .carousel-hover-preview.is-single .carousel-hover-preview-grid {
    grid-template-columns: 1fr;
  }
  .carousel-hover-preview-pane {
    display: flex;
    flex-direction: column;
    gap: 0.35rem;
    min-width: 0;
  }
  .carousel-hover-preview-label {
    display: flex;
    align-items: center;
    gap: 0.32rem;
    font-size: 0.72rem;
    font-weight: 600;
    color: #596577;
  }
  :is(html[data-theme="dark"], html:not([data-theme="light"]) body.dark-mode) .carousel-hover-preview-label {
    color: #9ca3af;
  }
  .carousel-hover-preview-stage {
    position: relative;
    width: 100%;
    aspect-ratio: 16 / 10;
    border-radius: 7px;
    overflow: hidden;
    border: 1px solid #e5e7eb;
    background: #f3f4f6;
  }
  .carousel-hover-preview-stage.is-dark-slot {
    background: #141414;
    border-color: rgba(255, 255, 255, 0.12);
  }
  :is(html[data-theme="dark"], html:not([data-theme="light"]) body.dark-mode) .carousel-hover-preview-stage {
    border-color: rgba(255, 255, 255, 0.12);
  }
  .carousel-hover-preview-bg {
    position: absolute;
    inset: -12px;
    width: calc(100% + 24px);
    height: calc(100% + 24px);
    object-fit: cover;
    filter: blur(14px) brightness(0.75);
    transform: scale(1.06);
  }
  .carousel-hover-preview-fg {
    position: relative;
    z-index: 1;
    width: 100%;
    height: 100%;
    display: block;
    object-fit: cover;
  }
  .carousel-hover-preview-stage.is-contain .carousel-hover-preview-fg {
    object-fit: contain;
    padding: 6px;
  }
  .carousel-hover-preview-foot {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 0.75rem;
    margin-top: 0.6rem;
    padding-top: 0.55rem;
    border-top: 1px solid #eef0f4;
  }
  :is(html[data-theme="dark"], html:not([data-theme="light"]) body.dark-mode) .carousel-hover-preview-foot {
    border-top-color: rgba(255, 255, 255, 0.08);
  }
  .carousel-hover-preview-copy {
    min-width: 0;
  }
  .carousel-hover-preview-title {
    font-size: 0.8rem;
    font-weight: 600;
    line-height: 1.3;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
  }
  .carousel-hover-preview-subtitle {
    font-size: 0.72rem;
    color: #596577;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
  }
  :is(html[data-theme="dark"], html:not([data-theme="light"]) body.dark-mode) .carousel-hover-preview-subtitle {
    color: #9ca3af;
  }
  .carousel-hover-preview-fit {
    flex-shrink: 0;
    font-size: 0.7rem;
    font-weight: 600;
    color: #596577;
  }
  :is(html[data-theme="dark"], html:not([data-theme="light"]) body.dark-mode) .carousel-hover-preview-fit {
    color: #9ca3af;
  }
  .carousel-admin .slide-thumb {
    position: absolute;
    top: 0;
    left: 0;
    width: 64px;
    height: 44px;
    border-radius: 0.5rem;
    overflow: hidden;
    background: #f1f3f5;
    border: 1px solid var(--na-border, #e9ecef);
    display: flex;
    align-items: center;
    justify-content: center;
    transition: transform 0.2s ease, opacity 0.2s ease;
  }
  .carousel-admin .slide-thumb img { width: 100%; height: 100%; object-fit: cover; }
  .carousel-admin .slide-thumb-dark { background: #2b2b2b; }
  /* Card stack: the active theme's variant sits in front; the other variant
     peeks out from behind, tilted, and the stack swaps live on theme toggle. */
  .carousel-admin .slide-thumbnails:not(.slide-thumbnails-single) .slide-thumb-light {
    z-index: 2;
    box-shadow: 0 1px 4px rgba(0, 0, 0, 0.18);
  }
  .carousel-admin .slide-thumbnails:not(.slide-thumbnails-single) .slide-thumb-dark {
    z-index: 1;
    transform: rotate(6deg) translate(9px, 5px);
  }
  :is(html[data-theme="dark"], html:not([data-theme="light"]) body.dark-mode) .carousel-admin .slide-thumbnails:not(.slide-thumbnails-single) .slide-thumb-dark {
    z-index: 2;
    transform: none;
    box-shadow: 0 1px 4px rgba(0, 0, 0, 0.45);
  }
  :is(html[data-theme="dark"], html:not([data-theme="light"]) body.dark-mode) .carousel-admin .slide-thumbnails:not(.slide-thumbnails-single) .slide-thumb-light {
    z-index: 1;
    transform: rotate(6deg) translate(9px, 5px);
    box-shadow: none;
  }
  /* Hover: the deck fans out a little further, front card lifts slightly. */
  .carousel-admin .slide-thumbnails:not(.slide-thumbnails-single):hover .slide-thumb-dark {
    transform: rotate(11deg) translate(13px, 8px);
  }
  .carousel-admin .slide-thumbnails:not(.slide-thumbnails-single):hover .slide-thumb-light {
    transform: scale(1.03);
  }
  :is(html[data-theme="dark"], html:not([data-theme="light"]) body.dark-mode) .carousel-admin .slide-thumbnails:not(.slide-thumbnails-single):hover .slide-thumb-light {
    transform: rotate(11deg) translate(13px, 8px);
  }
  :is(html[data-theme="dark"], html:not([data-theme="light"]) body.dark-mode) .carousel-admin .slide-thumbnails:not(.slide-thumbnails-single):hover .slide-thumb-dark {
    transform: scale(1.03);
  }
  /* Hidden slides ease the back card further out while fading it: the active
     theme's variant remains alone until the slide is shown again. */
  .carousel-admin .slide-row-inactive .slide-thumbnails:not(.slide-thumbnails-single) .slide-thumb-dark {
    opacity: 0;
    transform: rotate(6deg) translate(14px, 8px);
  }
  :is(html[data-theme="dark"], html:not([data-theme="light"]) body.dark-mode) .carousel-admin .slide-row-inactive .slide-thumbnails:not(.slide-thumbnails-single) .slide-thumb-dark {
    opacity: 1;
    transform: none;
  }
  :is(html[data-theme="dark"], html:not([data-theme="light"]) body.dark-mode) .carousel-admin .slide-row-inactive .slide-thumbnails:not(.slide-thumbnails-single) .slide-thumb-light {
    opacity: 0;
    transform: rotate(6deg) translate(14px, 8px);
  }
  .carousel-admin .slide-row.dragging { opacity: 0.5; }
  .carousel-admin .slide-copy { min-width: 0; overflow-wrap: anywhere; }
  /* Quiet ghost actions: neutral at rest, semantic tone on hover only. */
  .carousel-admin .slide-btn {
    width: 44px;
    height: 44px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    padding: 0;
    border: 0;
    border-radius: 0.5rem;
    background: transparent;
    color: #6b7280;
    font-size: 1.05rem;
    transition: background-color 0.15s ease, color 0.15s ease, opacity 0.15s ease;
  }
  .carousel-admin .slide-btn:hover { background: rgba(15, 15, 15, 0.07); color: #374151; }
  .carousel-admin .slide-btn:focus-visible { outline: 2px solid var(--fu-brand, #800000); outline-offset: 2px; }
  .carousel-admin .slide-btn[disabled], .carousel-admin .slide-btn[aria-disabled="true"] { opacity: 0.35; }
  .carousel-admin .slide-btn-primary:hover { background: rgba(128, 0, 27, 0.10); color: var(--fu-brand, #800000); }
  .carousel-admin .slide-btn-success:hover { background: rgba(46, 202, 106, 0.13); color: #1e9e58; }
  .carousel-admin .slide-btn-danger:hover { background: rgba(255, 77, 77, 0.13); color: #d43a3a; }
  :is(html[data-theme="dark"], html:not([data-theme="light"]) body.dark-mode) .carousel-admin .slide-btn { color: #9ca3af; }
  :is(html[data-theme="dark"], html:not([data-theme="light"]) body.dark-mode) .carousel-admin .slide-btn:hover { background: rgba(255, 255, 255, 0.09); color: #e5e7eb; }
  :is(html[data-theme="dark"], html:not([data-theme="light"]) body.dark-mode) .carousel-admin .slide-btn-primary:hover { background: rgba(255, 138, 138, 0.12); color: #ff8a8a; }
  :is(html[data-theme="dark"], html:not([data-theme="light"]) body.dark-mode) .carousel-admin .slide-btn-success:hover { background: rgba(46, 202, 106, 0.14); color: #8bebb0; }
  :is(html[data-theme="dark"], html:not([data-theme="light"]) body.dark-mode) .carousel-admin .slide-btn-danger:hover { background: rgba(255, 77, 77, 0.14); color: #ff9999; }
  @media (max-width: 767.98px) {
    .carousel-admin .slide-row {
      display: grid !important;
      grid-template-columns: 24px minmax(0, 1fr);
      gap: 12px !important;
    }
    .carousel-admin .slide-copy,
    .carousel-admin .slide-actions { grid-column: 1 / -1; }
    .carousel-admin .slide-actions { flex-wrap: wrap; }
    .carousel-admin .card-header > div { min-width: 0; }
    .carousel-admin .card-header > .badge { flex-shrink: 0; }
  }
</style>

<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script>
(function() {
  var lifecycle = new AbortController();
  var disposeCurrent = null;
  function init(root) {

  // --- Drag-and-drop reordering of the slide list ---
  var list = (root || document).querySelector('#slideList');
  if (!list || list.dataset.reorderReady) return;
  list.dataset.reorderReady = 'true';

  var dragged = null;
  var submitting = false;
  var savedOrder = currentOrder();
  var feedback = null;
  var events = new AbortController();
  var previewPopover = null;
  var activePreviewTrigger = null;
  var canHover = window.matchMedia ? window.matchMedia('(hover: hover)').matches : true;
  var fallbackThumbSrc = <?= json_encode(base_url('assets/img/favicon.png')) ?>;

  function hideSlidePreview() {
    activePreviewTrigger = null;
    if (previewPopover) {
      previewPopover.classList.remove('is-visible');
      previewPopover.setAttribute('aria-hidden', 'true');
    }
  }

  function ensurePreviewPopover() {
    if (previewPopover && previewPopover.isConnected) return previewPopover;
    var el = document.createElement('div');
    el.className = 'carousel-hover-preview';
    el.setAttribute('role', 'tooltip');
    el.setAttribute('aria-hidden', 'true');
    document.body.appendChild(el);
    previewPopover = el;
    return el;
  }

  function buildPreviewPane(labelText, iconClass, src, fitMode, isDarkSlot) {
    var pane = document.createElement('div');
    pane.className = 'carousel-hover-preview-pane';

    var label = document.createElement('div');
    label.className = 'carousel-hover-preview-label';
    var icon = document.createElement('i');
    icon.className = 'bi ' + iconClass;
    icon.setAttribute('aria-hidden', 'true');
    label.appendChild(icon);
    label.appendChild(document.createTextNode(labelText));
    pane.appendChild(label);

    var stage = document.createElement('div');
    stage.className = 'carousel-hover-preview-stage'
      + (isDarkSlot ? ' is-dark-slot' : '')
      + (fitMode === 'contain_blur' ? ' is-contain' : '');

    if (fitMode === 'contain_blur') {
      var bg = document.createElement('img');
      bg.className = 'carousel-hover-preview-bg';
      bg.src = src;
      bg.alt = '';
      bg.addEventListener('error', function() { bg.src = fallbackThumbSrc; }, { once: true });
      stage.appendChild(bg);
    }

    var fg = document.createElement('img');
    fg.className = 'carousel-hover-preview-fg';
    fg.src = src;
    fg.alt = labelText;
    fg.addEventListener('error', function() { fg.src = fallbackThumbSrc; }, { once: true });
    stage.appendChild(fg);

    pane.appendChild(stage);
    return pane;
  }

  function positionSlidePreview(trigger, popover) {
    var margin = 12;
    var gap = 14;
    var rect = trigger.getBoundingClientRect();
    var popRect = popover.getBoundingClientRect();
    var vw = window.innerWidth;
    var vh = window.innerHeight;

    var left = rect.right + gap;
    var top = rect.top + (rect.height - popRect.height) / 2;

    if (left + popRect.width + margin > vw) {
      left = Math.max(margin, Math.min(rect.left, vw - popRect.width - margin));
      top = rect.bottom + 10;
      if (top + popRect.height + margin > vh) {
        top = rect.top - popRect.height - 10;
      }
    }

    top = Math.max(margin, Math.min(top, vh - popRect.height - margin));
    left = Math.max(margin, Math.min(left, vw - popRect.width - margin));

    popover.style.left = Math.round(left) + 'px';
    popover.style.top = Math.round(top) + 'px';
  }

  function showSlidePreview(trigger) {
    if (!trigger || dragged) return;
    var lightSrc = trigger.dataset.previewLight || '';
    if (!lightSrc) return;
    var darkSrc = trigger.dataset.previewDark || '';
    var title = trigger.dataset.previewTitle || 'Untitled Slide';
    var subtitle = trigger.dataset.previewSubtitle || '';
    var fitMode = trigger.dataset.previewFit === 'contain_blur' ? 'contain_blur' : 'cover';

    var popover = ensurePreviewPopover();
    popover.classList.toggle('is-single', !darkSrc);
    popover.textContent = '';

    var grid = document.createElement('div');
    grid.className = 'carousel-hover-preview-grid';
    grid.appendChild(buildPreviewPane(darkSrc ? 'Light mode' : 'Light & Dark mode', 'bi-sun', lightSrc, fitMode, false));
    if (darkSrc) {
      grid.appendChild(buildPreviewPane('Dark mode', 'bi-moon-stars', darkSrc, fitMode, true));
    }
    popover.appendChild(grid);

    var foot = document.createElement('div');
    foot.className = 'carousel-hover-preview-foot';
    var copy = document.createElement('div');
    copy.className = 'carousel-hover-preview-copy';
    var titleEl = document.createElement('div');
    titleEl.className = 'carousel-hover-preview-title';
    titleEl.textContent = title;
    copy.appendChild(titleEl);
    if (subtitle) {
      var subEl = document.createElement('div');
      subEl.className = 'carousel-hover-preview-subtitle';
      subEl.textContent = subtitle;
      copy.appendChild(subEl);
    }
    var fitEl = document.createElement('span');
    fitEl.className = 'carousel-hover-preview-fit';
    fitEl.textContent = fitMode === 'contain_blur' ? 'Contained + Blur' : 'Full Cover';
    foot.appendChild(copy);
    foot.appendChild(fitEl);
    popover.appendChild(foot);

    activePreviewTrigger = trigger;
    positionSlidePreview(trigger, popover);
    popover.setAttribute('aria-hidden', 'false');
    popover.classList.add('is-visible');
  }

  disposeCurrent = function() {
    events.abort();
    feedback?.dismiss();
    if (previewPopover) {
      previewPopover.remove();
      previewPopover = null;
    }
    activePreviewTrigger = null;
    delete list.dataset.reorderReady;
    disposeCurrent = null;
  };
  var options = { signal: events.signal };
  list.querySelectorAll('.slide-thumb img').forEach(function(image) {
    image.addEventListener('error', function fallback() {
      image.src = fallbackThumbSrc;
    }, { once: true, signal: events.signal });
  });

  list.querySelectorAll('.slide-thumbnails').forEach(function(thumbs) {
    if (canHover) {
      thumbs.addEventListener('mouseenter', function() { showSlidePreview(thumbs); }, options);
      thumbs.addEventListener('mouseleave', function() {
        if (activePreviewTrigger === thumbs) hideSlidePreview();
      }, options);
    }
    thumbs.addEventListener('focusin', function() { showSlidePreview(thumbs); }, options);
    thumbs.addEventListener('focusout', function() {
      if (activePreviewTrigger === thumbs) hideSlidePreview();
    }, options);
  });
  window.addEventListener('scroll', hideSlidePreview, { passive: true, capture: true, signal: events.signal });
  window.addEventListener('resize', hideSlidePreview, { passive: true, signal: events.signal });
  document.addEventListener('keydown', function(event) {
    if (event.key === 'Escape' && activePreviewTrigger) hideSlidePreview();
  }, options);

  function announce(message, state) {
    feedback = window.SynapseToast.show(message, {
      type: state === 'muted' ? 'info' : state === 'danger' ? 'error' : state,
      key: 'carousel-reorder',
      duration: state === 'success' ? 5000 : 0
    });
  }

  function guardNavigation(event) {
    if (submitting) event.preventDefault();
  }
  function guardUnload(event) {
    if (!submitting) return;
    event.preventDefault();
    event.returnValue = '';
  }
  document.addEventListener('synapse:before-navigate', guardNavigation, options);
  window.addEventListener('beforeunload', guardUnload, options);
  window.SynapseNavigation?.registerCleanup(function() {
    lifecycle.abort();
    disposeCurrent?.();
  });
  document.addEventListener('synapse:before-region-swap', function(event) {
    if (event.detail?.owner === 'carousel.admin') disposeCurrent?.();
  }, { signal: lifecycle.signal });

  function currentOrder() {
    return [].slice.call(list.querySelectorAll('.slide-row')).map(function(row) { return row.dataset.id; }).join(',');
  }

  function updateControls() {
    var rows = list.querySelectorAll('.slide-row');
    rows.forEach(function(row, index) {
      row.draggable = !submitting;
      row.querySelectorAll('.slide-actions button').forEach(function(button) { button.disabled = submitting; });
      row.querySelectorAll('.slide-actions a').forEach(function(link) {
        if (submitting) link.setAttribute('aria-disabled', 'true');
        else link.removeAttribute('aria-disabled');
      });
      row.querySelector('[data-slide-move="up"]').disabled = submitting || index === 0;
      row.querySelector('[data-slide-move="down"]').disabled = submitting || index === rows.length - 1;
    });
  }

  list.addEventListener('click', function(event) {
    if (submitting && event.target.closest('button, a')) {
      event.preventDefault();
      event.stopPropagation();
      return;
    }
    var button = event.target.closest('[data-slide-move]');
    if (!button || button.disabled || submitting || dragged) return;
    var row = button.closest('.slide-row');
    var sibling = button.dataset.slideMove === 'up' ? row.previousElementSibling : row.nextElementSibling;
    if (!sibling) return;
    if (button.dataset.slideMove === 'up') list.insertBefore(row, sibling);
    else list.insertBefore(sibling, row);
    persistOrder();
  }, { capture: true, signal: events.signal });
  updateControls();

  list.querySelectorAll('.slide-row').forEach(function(row) {
    row.addEventListener('dragstart', function(event) {
      hideSlidePreview();
      if (submitting || event.target.closest('button, a, form')) {
        event.preventDefault();
        return;
      }
      dragged = row;
      if (event.dataTransfer) {
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', row.dataset.id);
      }
      row.classList.add('dragging');
    }, options);
    row.addEventListener('dragend', function() {
      if (dragged !== row) return;
      row.classList.remove('dragging');
      dragged = null;
      persistOrder();
    }, options);
  });

  list.addEventListener('dragover', function(e) {
    e.preventDefault();
    if (!dragged || submitting) return;
    var after = getDragAfterElement(list, e.clientY);
    if (after == null) {
      list.appendChild(dragged);
    } else {
      list.insertBefore(dragged, after);
    }
  }, options);

  function getDragAfterElement(container, y) {
    var rows = [].slice.call(container.querySelectorAll('.slide-row:not(.dragging)'));
    return rows.reduce(function(closest, child) {
      var box = child.getBoundingClientRect();
      var offset = y - box.top - box.height / 2;
      if (offset < 0 && offset > closest.offset) {
        return { offset: offset, element: child };
      }
      return closest;
    }, { offset: Number.NEGATIVE_INFINITY }).element;
  }

  async function persistOrder() {
    var orderValue = currentOrder();
    if (submitting || orderValue === savedOrder) return;
    submitting = true;
    var focused = list.contains(document.activeElement) ? document.activeElement : null;
    list.setAttribute('aria-busy', 'true');
    updateControls();
    if (!window.fetch) {
      postOrderNormally(orderValue);
      return;
    }
    announce('Saving slide order…', 'muted');
    var body = new URLSearchParams();
    body.set(document.querySelector('meta[name="csrf-name"]')?.content || <?= json_encode(csrf_token()) ?>,
      document.querySelector('meta[name="csrf-token"]')?.content || <?= json_encode(csrf_hash()) ?>);
    body.set('order', orderValue);
    var controller = new AbortController();
    var timeout = setTimeout(function() { controller.abort(); }, 15000);
    try {
      var response = await fetch(<?= json_encode(site_url('/admin/carousel/reorder')) ?>, {
        method: 'POST', credentials: 'same-origin', body: body, signal: controller.signal,
        headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json',
          ...(window.SynapseMutations ? { 'X-Synapse-Feedback': 'toast' } : {}) }
      });
      window.SynapseCsrf?.fromResponse(response);
      if (response.redirected || !(response.headers.get('Content-Type') || '').includes('application/json')) {
        throw new Error('Unexpected save response. Reload to check your session and slide order.');
      }
      var data = await response.json();
      window.SynapseCsrf?.sync(data.csrf);
      if (!response.ok || data.success !== true) {
        throw new Error(typeof data.message === 'string' ? data.message : 'The order could not be saved.');
      }
      if (data.refresh !== undefined && data.refresh?.mode !== 'none') {
        throw new Error('Unexpected reorder refresh instruction. Reload to verify the saved order.');
      }
      if (data.refresh?.mode === 'none') {
        await window.SynapseMutations?.refresh(location.href, data.message, { descriptor: data.refresh, key: 'carousel-reorder' });
      }
      savedOrder = orderValue;
      if (data.refresh?.mode !== 'none') announce(data.message || 'Slide order updated.', 'success');
    } catch (error) {
      var rows = new Map([].slice.call(list.querySelectorAll('.slide-row')).map(function(row) { return [row.dataset.id, row]; }));
      savedOrder.split(',').forEach(function(id) { if (rows.has(id)) list.appendChild(rows.get(id)); });
      announce('Could not confirm the update. ' + (error.name === 'AbortError' ? 'The request timed out.' : error.message)
        + ' Display restored to the last confirmed order. Try reordering again or reload to verify.', 'danger');
    } finally {
      clearTimeout(timeout);
      submitting = false;
      list.removeAttribute('aria-busy');
      updateControls();
      if (focused?.isConnected && (document.activeElement === document.body || list.contains(document.activeElement))) {
        var target = focused.disabled ? focused.closest('.slide-row')?.querySelector('[data-slide-move]:not(:disabled)') : focused;
        target?.focus({ preventScroll: true });
      }
    }
  }

  function postOrderNormally(orderValue) {
    var form = document.createElement('form');
    form.method = 'POST';
    form.action = <?= json_encode(site_url('/admin/carousel/reorder')) ?>;

    var csrf = document.createElement('input');
    csrf.type = 'hidden';
    // Modal saves and navigation can rotate the token after this page initializes.
    csrf.name = document.querySelector('meta[name="csrf-name"]')?.content || <?= json_encode(csrf_token()) ?>;
    csrf.value = document.querySelector('meta[name="csrf-token"]')?.content || <?= json_encode(csrf_hash()) ?>;
    form.appendChild(csrf);

    var order = document.createElement('input');
    order.type = 'hidden';
    order.name = 'order';
    order.value = orderValue;
    form.appendChild(order);

    document.body.appendChild(form);
    form.submit();
  }
  }

  if (window.SynapseNavigation) {
    document.addEventListener('synapse:page-load', function(event) { init(event.detail?.root); }, { once: true });
  } else if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function() { init(document); }, { once: true });
  } else {
    init(document);
  }
  document.addEventListener('synapse:region-load', function(event) {
    if (event.detail?.owner === 'carousel.admin') init(event.detail.root);
  }, { signal: lifecycle.signal });
})();
</script>
<?= $this->endSection() ?>
