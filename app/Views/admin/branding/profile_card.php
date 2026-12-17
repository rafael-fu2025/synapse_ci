<?= $this->extend('layouts/app') ?>

<?php
$isDefault = (bool) ($branding['is_default'] ?? true);
$logoUrl   = (string) ($branding['web_url'] ?? base_url('assets/img/brand/levin7-white-fade.svg'));
$mimeType  = (string) ($branding['mime_type'] ?? 'image/svg+xml');
$width     = (int) ($branding['width'] ?? 638);
$height    = (int) ($branding['height'] ?? 529);
$label     = (string) ($branding['school_year_label'] ?? '');
$updatedAt = $branding['updated_at'] ?? null;
$version   = (string) ($branding['version'] ?? 'default');
$currentYear = (int) date('Y');
$presetYears = [
    sprintf('AY %d-%d', $currentYear, $currentYear + 1),
    sprintf('AY %d-%d', $currentYear + 1, $currentYear + 2),
];
$formatLabel = match ($mimeType) {
    'image/svg+xml' => 'SVG',
    'image/png'     => 'PNG',
    default         => strtoupper($mimeType),
};
?>

<?php if (!$isDefault): ?>
<?= $this->section('page_actions') ?>
<form action="<?= site_url('/admin/branding/profile-card/reset') ?>"
      method="POST"
      class="d-inline"
      data-confirm-submit="Revert the portal profile card logo back to the built-in Levin7 default across web and mobile?">
  <?= csrf_field() ?>
  <button type="submit" class="btn btn-outline-danger adm-btn">
    <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>
    <span>Reset to Default</span>
  </button>
</form>
<?= $this->endSection() ?>
<?php endif; ?>

<?= $this->section('content') ?>
<section class="adm-workspace adm-branding-page">
  <div class="adm-sheet">
    <!-- Header Band -->
    <div class="adm-band bcs-header-band">
      <div class="bcs-header-copy">
        <h2 class="adm-intro-title">Yearly Student &amp; Employee Profile Card Logo</h2>
        <p class="adm-intro-desc">
          Manage the watermark emblem displayed on the university ID profile card across the web portal and mobile app.
        </p>
      </div>

      <dl class="bcs-header-summary" aria-label="Current deployment summary">
        <div>
          <dt>State</dt>
          <dd class="<?= $isDefault ? '' : 'is-active-custom' ?>">
            <?= $isDefault ? 'Built-in default' : 'Custom upload active' ?>
          </dd>
        </div>
        <div>
          <dt>Applies to</dt>
          <dd>Web &amp; Mobile</dd>
        </div>
        <?php if ($label !== ''): ?>
          <div>
            <dt>School year</dt>
            <dd><?= esc($label) ?></dd>
          </div>
        <?php endif; ?>
      </dl>
    </div>

    <!-- Main Split: Card Preview Stage + Upload Controls -->
    <div class="bcs-layout-grid">
      <!-- Left: Live Card Preview Stage -->
      <div class="bcs-stage-col">
        <div class="bcs-stage-toolbar">
          <div class="bcs-stage-heading">
            <h3 class="bcs-stage-title">Card Preview</h3>
            <span class="bcs-stage-state" id="previewStatusText">Showing active logo</span>
          </div>

          <div class="bcs-segmented" role="group" aria-label="Preview profile type">
            <button type="button" class="bcs-seg-btn is-active" data-persona-switch="student" aria-pressed="true">
              Student
            </button>
            <button type="button" class="bcs-seg-btn" data-persona-switch="employee" aria-pressed="false">
              Employee
            </button>
          </div>
        </div>

        <div class="bcs-stage-surface">
          <div class="bcs-cards-grid">
            <!-- Light Mode Card -->
            <figure class="bcs-card-slot">
              <figcaption class="bcs-card-caption">
                <span class="bcs-card-mode">
                  <i class="bi bi-sun" aria-hidden="true"></i> Light mode
                </span>
                <span class="bcs-card-spec">Maroon · 85% opacity</span>
              </figcaption>

              <div id="profileCardPreviewLight" class="portal-profile-card bcs-preview-card">
                <img src="<?= esc($logoUrl, 'attr') ?>"
                     alt=""
                     aria-hidden="true"
                     draggable="false"
                     class="card-art-logo"
                     data-logo-preview>
                <div class="card-art-noise" aria-hidden="true"></div>
                <div class="card-content">
                  <div class="card-caption">
                    <i class="bi bi-person-vcard" aria-hidden="true"></i>
                    <span data-persona-caption>Student Profile</span>
                  </div>
                  <div class="card-name" data-persona-name>Juan Dela Cruz</div>
                  <div class="card-id" data-persona-id>ID: 2026-00142</div>
                  <dl class="card-details" data-persona-details>
                    <dt>Email</dt>
                    <dd>juan.delacruz@foundationu.com</dd>
                    <dt>Course</dt>
                    <dd>BS Computer Science</dd>
                    <dt>Year level</dt>
                    <dd>Year 3</dd>
                  </dl>
                </div>
              </div>
            </figure>

            <!-- Dark Mode Card -->
            <figure class="bcs-card-slot">
              <figcaption class="bcs-card-caption">
                <span class="bcs-card-mode">
                  <i class="bi bi-moon-stars" aria-hidden="true"></i> Dark mode
                </span>
                <span class="bcs-card-spec">Charcoal · 15% opacity</span>
              </figcaption>

              <div id="profileCardPreviewDark" class="portal-profile-card bcs-preview-card">
                <img src="<?= esc($logoUrl, 'attr') ?>"
                     alt=""
                     aria-hidden="true"
                     draggable="false"
                     class="card-art-logo"
                     data-logo-preview>
                <div class="card-art-noise" aria-hidden="true"></div>
                <div class="card-content">
                  <div class="card-caption">
                    <i class="bi bi-person-vcard" aria-hidden="true"></i>
                    <span data-persona-caption>Student Profile</span>
                  </div>
                  <div class="card-name" data-persona-name>Juan Dela Cruz</div>
                  <div class="card-id" data-persona-id>ID: 2026-00142</div>
                  <dl class="card-details" data-persona-details>
                    <dt>Email</dt>
                    <dd>juan.delacruz@foundationu.com</dd>
                    <dt>Course</dt>
                    <dd>BS Computer Science</dd>
                    <dt>Year level</dt>
                    <dd>Year 3</dd>
                  </dl>
                </div>
              </div>
            </figure>
          </div>
        </div>

        <!-- Asset Technical Ledger -->
        <div class="bcs-ledger">
          <div class="bcs-swatch-cell" title="Raw emblem over transparency grid">
            <img src="<?= esc($logoUrl, 'attr') ?>" alt="Active emblem preview" class="bcs-swatch-img" data-logo-preview>
          </div>
          <dl class="bcs-spec-grid">
            <div class="bcs-spec-item">
              <dt>Source</dt>
              <dd><?= $isDefault ? 'levin7-white-fade.svg' : 'Tenant upload' ?></dd>
            </div>
            <div class="bcs-spec-item">
              <dt>Format</dt>
              <dd class="bcs-mono"><?= esc($formatLabel) ?></dd>
            </div>
            <div class="bcs-spec-item">
              <dt>Dimensions</dt>
              <dd class="bcs-mono"><?= $width ?> &times; <?= $height ?></dd>
            </div>
            <div class="bcs-spec-item">
              <dt><?= !empty($updatedAt) ? 'Updated' : 'Revision' ?></dt>
              <dd class="bcs-mono"><?= !empty($updatedAt) ? esc((string) $updatedAt) : esc($version) ?></dd>
            </div>
          </dl>
        </div>
      </div>

      <!-- Right: Upload & Label Controls -->
      <div class="bcs-controls-col">
        <form action="<?= site_url('/admin/branding/profile-card/upload') ?>"
              method="POST"
              enctype="multipart/form-data"
              id="profileCardLogoForm"
              class="bcs-controls-form">
          <?= csrf_field() ?>

          <div>
            <div class="bcs-field-head">
              <label class="bcs-field-label" for="logo_file">Logo File</label>
              <span class="bcs-field-hint">SVG, PNG, WebP, or JPEG</span>
            </div>

            <div class="bcs-dropzone" id="logoDropzone">
              <input type="file"
                     id="logo_file"
                     name="logo_file"
                     class="bcs-file-input"
                     accept=".svg,image/svg+xml,image/png,image/webp,image/jpeg">

              <div class="bcs-dz-idle" id="dzIdle">
                <i class="bi bi-upload bcs-dz-icon" aria-hidden="true"></i>
                <div class="bcs-dz-title">
                  Drop file here or <span class="bcs-dz-link">browse</span>
                </div>
                <div class="bcs-dz-sub">SVG up to 512 KB · PNG, WebP, JPEG up to 5 MB</div>
              </div>

              <div class="bcs-dz-selected d-none" id="dzSelected">
                <div class="bcs-dz-thumb">
                  <img src="" alt="" id="dzThumbImg">
                </div>
                <div class="bcs-dz-filemeta">
                  <strong id="dzFileName">selected-logo.svg</strong>
                  <span id="dzFileStats">Ready to publish</span>
                </div>
                <button type="button" class="bcs-dz-clear" id="dzClearBtn" aria-label="Discard selected file" title="Discard selected file">
                  <i class="bi bi-x-lg" aria-hidden="true"></i>
                </button>
              </div>
            </div>
          </div>

          <div>
            <div class="bcs-field-head">
              <label class="bcs-field-label" for="school_year_label">School Year / Theme Label</label>
              <span class="bcs-field-hint">Optional</span>
            </div>
            <input type="text"
                   id="school_year_label"
                   name="school_year_label"
                   class="form-control adm-input"
                   maxlength="64"
                   placeholder="e.g. AY 2026-2027 · Levin 8"
                   value="<?= esc($label) ?>">
            <div class="bcs-preset-row">
              <span class="bcs-preset-caption">Insert:</span>
              <?php foreach ($presetYears as $preset): ?>
                <button type="button" class="bcs-preset-btn" data-fill-label="<?= esc($preset, 'attr') ?>">
                  <?= esc($preset) ?>
                </button>
              <?php endforeach; ?>
            </div>
          </div>

          <div class="adm-note bcs-art-note">
            <i class="bi bi-info-circle" aria-hidden="true"></i>
            <div>
              White or translucent light artwork (~6:5 ratio) reads best on both cards. SVGs are sanitized automatically and raster uploads keep alpha transparency.
            </div>
          </div>

          <div class="bcs-actions">
            <button type="submit" class="btn btn-primary adm-btn bcs-publish-btn">
              <i class="bi bi-upload" aria-hidden="true"></i>
              <span>Save &amp; Publish Logo</span>
            </button>
            <button type="submit" name="update_label_only" value="1" class="btn btn-outline-secondary adm-btn">
              Save Label Only
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>
</section>
<?= $this->endSection() ?>

<?= $this->section('styles') ?>
<style>
  .adm-branding-page {
    --bcs-stage-bg: var(--adm-surface-subtle, #f9fafb);
    --bcs-checker-a: #e5e7eb;
    --bcs-checker-b: #ffffff;
    --bcs-seg-track: #eef0f4;
    --bcs-seg-active-bg: #ffffff;
    --bcs-seg-active-border: rgba(17, 24, 39, 0.1);
  }

  :is(html[data-theme="dark"], html:not([data-theme="light"]) body.dark-mode) .adm-branding-page {
    --bcs-stage-bg: #151515;
    --bcs-checker-a: #292929;
    --bcs-checker-b: #1e1e1e;
    --bcs-seg-track: #141414;
    --bcs-seg-active-bg: #2c2c2c;
    --bcs-seg-active-border: rgba(255, 255, 255, 0.16);
  }

  /* Header Band */
  .bcs-header-band {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    justify-content: space-between;
    gap: 1rem 1.75rem;
  }

  .bcs-header-copy {
    min-width: 0;
    flex: 1 1 320px;
  }

  .bcs-header-summary {
    margin: 0;
    display: flex;
    flex-wrap: wrap;
    align-items: stretch;
    border: 1px solid var(--adm-border);
    border-radius: 8px;
    background: var(--adm-surface-subtle);
    overflow: hidden;
  }

  .bcs-header-summary > div {
    padding: 0.5rem 0.9rem;
    min-width: 0;
  }

  .bcs-header-summary > div + div {
    border-left: 1px solid var(--adm-border-subtle);
  }

  .bcs-header-summary dt {
    font-size: 0.68rem;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--adm-muted);
    margin-bottom: 0.1rem;
  }

  .bcs-header-summary dd {
    margin: 0;
    font-size: 0.8rem;
    font-weight: 600;
    color: var(--adm-heading);
    white-space: nowrap;
  }

  .bcs-header-summary dd.is-active-custom {
    color: var(--adm-success);
  }

  /* Main Split Grid */
  .bcs-layout-grid {
    display: grid;
    grid-template-columns: minmax(0, 1.4fr) minmax(310px, 0.9fr);
    border-top: 1px solid var(--adm-border-subtle);
  }

  @media (max-width: 1120px) {
    .bcs-layout-grid {
      grid-template-columns: 1fr;
    }
  }

  /* Left: Preview Stage */
  .bcs-stage-col {
    display: flex;
    flex-direction: column;
    border-right: 1px solid var(--adm-border-subtle);
    min-width: 0;
  }

  @media (max-width: 1120px) {
    .bcs-stage-col {
      border-right: 0;
      border-bottom: 1px solid var(--adm-border-subtle);
    }
  }

  .bcs-stage-toolbar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 0.75rem;
    padding: 0.9rem 1.45rem;
    border-bottom: 1px solid var(--adm-border-subtle);
    background: var(--adm-surface);
  }

  .bcs-stage-heading {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    gap: 0.65rem;
  }

  .bcs-stage-title {
    margin: 0;
    font-size: 0.88rem;
    font-weight: 600;
    color: var(--adm-heading);
  }

  .bcs-stage-state {
    font-size: 0.78rem;
    color: var(--adm-muted);
  }

  .bcs-stage-state.is-draft {
    color: var(--adm-warning);
    font-weight: 600;
  }

  .bcs-segmented {
    display: inline-flex;
    padding: 2px;
    border-radius: 7px;
    border: 1px solid var(--adm-border);
    background: var(--bcs-seg-track, var(--adm-surface-subtle));
  }

  .bcs-seg-btn {
    border: 1px solid transparent;
    background: transparent;
    color: var(--adm-muted);
    font-size: 0.78rem;
    font-weight: 600;
    padding: 0.3rem 0.75rem;
    border-radius: 5px;
    cursor: pointer;
    transition: background-color 0.14s ease, color 0.14s ease, border-color 0.14s ease;
  }

  .bcs-seg-btn:hover {
    color: var(--adm-heading);
  }

  .bcs-seg-btn.is-active {
    background: var(--bcs-seg-active-bg, var(--adm-surface));
    border-color: var(--bcs-seg-active-border, transparent);
    color: var(--adm-heading);
    box-shadow: 0 1px 2px rgba(0, 0, 0, 0.12);
  }

  /* Clean Flat Stage Surface */
  .bcs-stage-surface {
    flex: 1 1 auto;
    padding: 1.5rem 1.45rem;
    background: var(--bcs-stage-bg);
    display: flex;
    align-items: center;
  }

  .bcs-cards-grid {
    width: 100%;
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(290px, 1fr));
    gap: 1.35rem;
    align-items: start;
  }

  .bcs-card-slot {
    margin: 0;
    display: flex;
    flex-direction: column;
    gap: 0.55rem;
    min-width: 0;
  }

  .bcs-card-caption {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    justify-content: space-between;
    gap: 0.4rem;
  }

  .bcs-card-mode {
    display: inline-flex;
    align-items: center;
    gap: 0.35rem;
    font-size: 0.78rem;
    font-weight: 600;
    color: var(--adm-heading);
  }

  .bcs-card-mode > i {
    color: var(--adm-muted);
    font-size: 0.82rem;
  }

  .bcs-card-spec {
    font-size: 0.73rem;
    color: var(--adm-muted);
  }

  .bcs-preview-card {
    width: 100% !important;
    min-width: 0 !important;
    max-width: 100% !important;
  }

  /* Pin Light Mode preview to the exact maroon light-theme card even when the page is in dark mode. */
  #profileCardPreviewLight.portal-profile-card {
    background: linear-gradient(135deg, var(--fu-maroon, #800000) 0%, #5a0000 100%) !important;
    border: 1px solid rgba(255, 255, 255, 0.18) !important;
    color: #ffffff !important;
    box-shadow: 0 1px 2px rgba(0, 0, 0, 0.06), 0 16px 36px -10px rgba(128, 0, 0, 0.35) !important;
  }
  #profileCardPreviewLight.portal-profile-card:hover {
    box-shadow: 0 4px 6px rgba(0, 0, 0, 0.08), 0 20px 42px -10px rgba(128, 0, 0, 0.45) !important;
  }
  #profileCardPreviewLight.portal-profile-card .card-art-logo {
    opacity: 0.85 !important;
  }
  #profileCardPreviewLight.portal-profile-card .card-caption {
    color: rgba(255, 255, 255, 0.72) !important;
  }
  #profileCardPreviewLight.portal-profile-card .card-name {
    color: #ffffff !important;
  }
  #profileCardPreviewLight.portal-profile-card .card-id {
    color: rgba(255, 255, 255, 0.75) !important;
  }
  #profileCardPreviewLight.portal-profile-card .card-details dt {
    color: rgba(255, 255, 255, 0.65) !important;
  }
  #profileCardPreviewLight.portal-profile-card .card-details dd {
    color: #ffffff !important;
  }

  /* Pin Dark Mode preview to the exact charcoal dark-theme card even when the page is in light mode. */
  #profileCardPreviewDark.portal-profile-card {
    background: linear-gradient(135deg, #242424 0%, #161616 100%) !important;
    border: 1px solid rgba(255, 255, 255, 0.12) !important;
    color: #f0f0f0 !important;
    box-shadow: 0 1px 2px rgba(0, 0, 0, 0.2), 0 16px 36px -10px rgba(0, 0, 0, 0.5) !important;
  }
  #profileCardPreviewDark.portal-profile-card:hover {
    box-shadow: 0 4px 6px rgba(0, 0, 0, 0.3), 0 20px 42px -10px rgba(0, 0, 0, 0.65) !important;
  }
  #profileCardPreviewDark.portal-profile-card .card-art-logo {
    opacity: 0.15 !important;
  }
  #profileCardPreviewDark.portal-profile-card .card-caption {
    color: #a3a3a3 !important;
  }
  #profileCardPreviewDark.portal-profile-card .card-name {
    color: #ffffff !important;
  }
  #profileCardPreviewDark.portal-profile-card .card-id {
    color: #888888 !important;
  }
  #profileCardPreviewDark.portal-profile-card .card-details dt {
    color: #888888 !important;
  }
  #profileCardPreviewDark.portal-profile-card .card-details dd {
    color: #f0f0f0 !important;
  }

  /* Asset Technical Ledger */
  .bcs-ledger {
    display: flex;
    align-items: center;
    gap: 1rem;
    padding: 0.9rem 1.45rem;
    border-top: 1px solid var(--adm-border-subtle);
    background: var(--adm-surface);
  }

  .bcs-swatch-cell {
    width: 52px;
    height: 44px;
    flex-shrink: 0;
    border-radius: 6px;
    border: 1px solid var(--adm-border);
    background-color: var(--bcs-checker-b);
    background-image:
      linear-gradient(45deg, var(--bcs-checker-a) 25%, transparent 25%),
      linear-gradient(-45deg, var(--bcs-checker-a) 25%, transparent 25%),
      linear-gradient(45deg, transparent 75%, var(--bcs-checker-a) 75%),
      linear-gradient(-45deg, transparent 75%, var(--bcs-checker-a) 75%);
    background-size: 10px 10px;
    background-position: 0 0, 0 5px, 5px -5px, -5px 0;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 5px;
    overflow: hidden;
  }

  .bcs-swatch-img {
    max-width: 100%;
    max-height: 100%;
    object-fit: contain;
  }

  .bcs-spec-grid {
    flex: 1 1 auto;
    margin: 0;
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 0.65rem 1rem;
  }

  @media (max-width: 720px) {
    .bcs-spec-grid {
      grid-template-columns: repeat(2, minmax(0, 1fr));
    }
  }

  .bcs-spec-item {
    min-width: 0;
  }

  .bcs-spec-item dt {
    font-size: 0.68rem;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--adm-muted);
    margin-bottom: 0.12rem;
  }

  .bcs-spec-item dd {
    margin: 0;
    font-size: 0.8rem;
    font-weight: 600;
    color: var(--adm-heading);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
  }

  .bcs-mono {
    font-family: var(--mono-font, ui-monospace, SFMono-Regular, Menlo, monospace);
    font-variant-numeric: tabular-nums;
  }

  /* Right: Upload & Label Controls */
  .bcs-controls-col {
    padding: 1.35rem 1.5rem;
    background: var(--adm-surface);
    display: flex;
    flex-direction: column;
    min-width: 0;
  }

  .bcs-controls-form {
    display: flex;
    flex-direction: column;
    gap: 1.2rem;
    flex: 1 1 auto;
  }

  .bcs-field-head {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 0.5rem;
    margin-bottom: 0.4rem;
  }

  .bcs-field-label {
    font-size: 0.82rem;
    font-weight: 600;
    color: var(--adm-heading);
    margin: 0;
  }

  .bcs-field-hint {
    font-size: 0.73rem;
    color: var(--adm-muted);
  }

  /* Restrained Dropzone */
  .bcs-dropzone {
    position: relative;
    border: 1px dashed var(--adm-border-input);
    border-radius: 8px;
    background: var(--adm-surface-subtle);
    padding: 1.35rem 1rem;
    cursor: pointer;
    transition: border-color 0.15s ease, background-color 0.15s ease;
  }

  .bcs-dropzone:hover,
  .bcs-dropzone:focus-within,
  .bcs-dropzone.is-dragover {
    border-color: var(--adm-accent);
  }
  .bcs-dropzone:has(.bcs-file-input:focus-visible) {
    outline: 2px solid var(--adm-accent);
    outline-offset: 2px;
  }

  .bcs-file-input {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    opacity: 0;
    cursor: pointer;
  }

  .bcs-dz-idle {
    display: flex;
    flex-direction: column;
    align-items: center;
    text-align: center;
    gap: 0.35rem;
    pointer-events: none;
  }

  .bcs-dz-icon {
    font-size: 1.3rem;
    color: var(--adm-muted);
    margin-bottom: 0.1rem;
  }

  .bcs-dz-title {
    font-size: 0.84rem;
    font-weight: 500;
    color: var(--adm-heading);
  }

  .bcs-dz-link {
    color: var(--adm-accent);
    font-weight: 600;
    text-decoration: underline;
    text-underline-offset: 2px;
  }

  :is(html[data-theme="dark"], html:not([data-theme="light"]) body.dark-mode) .bcs-dz-link {
    color: #f0a8a8;
  }

  .bcs-dz-sub {
    font-size: 0.74rem;
    color: var(--adm-muted);
  }

  .bcs-dz-selected {
    position: relative;
    z-index: 2;
    display: flex;
    align-items: center;
    gap: 0.8rem;
    pointer-events: auto;
  }

  .bcs-dz-thumb {
    width: 56px;
    height: 46px;
    flex-shrink: 0;
    border-radius: 6px;
    border: 1px solid var(--adm-border);
    background-color: #6b0000;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 5px;
    overflow: hidden;
  }

  .bcs-dz-thumb img {
    max-width: 100%;
    max-height: 100%;
    object-fit: contain;
  }

  .bcs-dz-filemeta {
    flex: 1 1 auto;
    min-width: 0;
  }

  .bcs-dz-filemeta strong {
    display: block;
    font-size: 0.82rem;
    color: var(--adm-heading);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
  }

  .bcs-dz-filemeta span {
    display: block;
    font-size: 0.73rem;
    color: var(--adm-muted);
  }

  .bcs-dz-clear {
    width: 30px;
    height: 30px;
    flex-shrink: 0;
    border-radius: 6px;
    border: 1px solid var(--adm-border);
    background: var(--adm-surface);
    color: var(--adm-muted);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
  }

  .bcs-dz-clear:hover {
    color: var(--adm-danger);
    border-color: var(--adm-danger);
  }

  /* Quick-fill Year Buttons */
  .bcs-preset-row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0.4rem;
    margin-top: 0.45rem;
  }

  .bcs-preset-caption {
    font-size: 0.73rem;
    color: var(--adm-muted);
  }

  .bcs-preset-btn {
    border: 1px solid var(--adm-border);
    background: var(--adm-surface-subtle);
    color: var(--adm-text);
    font-size: 0.73rem;
    font-weight: 500;
    padding: 0.18rem 0.52rem;
    border-radius: 6px;
    cursor: pointer;
  }

  .bcs-preset-btn:hover {
    border-color: var(--adm-border-input);
    color: var(--adm-heading);
  }

  .bcs-art-note {
    margin-top: 0 !important;
  }

  .bcs-actions {
    margin-top: auto;
    padding-top: 0.85rem;
    border-top: 1px solid var(--adm-border-subtle);
    display: flex;
    flex-wrap: wrap;
    gap: 0.55rem;
  }

  .bcs-publish-btn {
    flex: 1 1 auto;
  }
</style>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script>
(function () {
  var originalSrc = <?= json_encode($logoUrl) ?>;
  var personas = {
    student: {
      caption: 'Student Profile',
      name: 'Juan Dela Cruz',
      id: 'ID: 2026-00142',
      rows: [
        ['Email', 'juan.delacruz@foundationu.com'],
        ['Course', 'BS Computer Science'],
        ['Year level', 'Year 3']
      ]
    },
    employee: {
      caption: 'Employee Profile',
      name: 'Maria Clara Santos',
      id: 'ID: EMP-04819',
      rows: [
        ['Email', 'maria.santos@foundationu.com'],
        ['Department', 'College of Computer Studies'],
        ['Position', 'Faculty · Active']
      ]
    }
  };

  function formatBytes(bytes) {
    if (bytes < 1024) { return bytes + ' B'; }
    if (bytes < 1024 * 1024) { return (bytes / 1024).toFixed(1) + ' KB'; }
    return (bytes / (1024 * 1024)).toFixed(2) + ' MB';
  }

  function mount(root) {
    var container = root && root.querySelector ? root : document;
    var scope = container.matches && container.matches('.adm-branding-page')
      ? container
      : container.querySelector('.adm-branding-page');
    if (!scope || scope.dataset.brandingBound === '1') { return; }
    scope.dataset.brandingBound = '1';

    var controller = typeof AbortController === 'function' ? new AbortController() : null;
    var listenerOpts = controller ? { signal: controller.signal } : undefined;
    var input = scope.querySelector('#logo_file');
    var dropzone = scope.querySelector('#logoDropzone');
    var dzIdle = scope.querySelector('#dzIdle');
    var dzSelected = scope.querySelector('#dzSelected');
    var dzThumbImg = scope.querySelector('#dzThumbImg');
    var dzFileName = scope.querySelector('#dzFileName');
    var dzFileStats = scope.querySelector('#dzFileStats');
    var dzClearBtn = scope.querySelector('#dzClearBtn');
    var labelInput = scope.querySelector('#school_year_label');
    var previews = scope.querySelectorAll('[data-logo-preview]');
    var statusText = scope.querySelector('#previewStatusText');
    var personaButtons = scope.querySelectorAll('[data-persona-switch]');
    var currentObjectUrl = null;

    function revokeObjectUrl() {
      if (currentObjectUrl) {
        URL.revokeObjectURL(currentObjectUrl);
        currentObjectUrl = null;
      }
    }

    function resetPreview() {
      revokeObjectUrl();
      previews.forEach(function (img) { img.src = originalSrc; });
      if (dzIdle) { dzIdle.classList.remove('d-none'); }
      if (dzSelected) { dzSelected.classList.add('d-none'); }
      if (statusText) {
        statusText.textContent = 'Showing active logo';
        statusText.classList.remove('is-draft');
      }
    }

    function applyFile(file) {
      if (!file) {
        resetPreview();
        return;
      }
      revokeObjectUrl();
      currentObjectUrl = URL.createObjectURL(file);
      previews.forEach(function (img) { img.src = currentObjectUrl; });
      if (dzThumbImg) { dzThumbImg.src = currentObjectUrl; }
      if (dzFileName) { dzFileName.textContent = file.name; }
      if (dzFileStats) { dzFileStats.textContent = formatBytes(file.size) + ' · Unsaved preview'; }
      if (dzIdle) { dzIdle.classList.add('d-none'); }
      if (dzSelected) { dzSelected.classList.remove('d-none'); }
      if (statusText) {
        statusText.textContent = 'Unsaved preview: ' + file.name;
        statusText.classList.add('is-draft');
      }
    }

    if (input) {
      input.addEventListener('change', function () {
        applyFile(input.files && input.files[0]);
      }, listenerOpts);
    }

    if (dzClearBtn && input) {
      dzClearBtn.addEventListener('click', function (e) {
        e.preventDefault();
        e.stopPropagation();
        input.value = '';
        resetPreview();
      }, listenerOpts);
    }

    if (dropzone && input) {
      ['dragenter', 'dragover'].forEach(function (evt) {
        dropzone.addEventListener(evt, function (e) {
          e.preventDefault();
          dropzone.classList.add('is-dragover');
        }, listenerOpts);
      });
      ['dragleave', 'drop'].forEach(function (evt) {
        dropzone.addEventListener(evt, function (e) {
          e.preventDefault();
          dropzone.classList.remove('is-dragover');
        }, listenerOpts);
      });
      dropzone.addEventListener('drop', function (e) {
        var files = e.dataTransfer && e.dataTransfer.files;
        if (files && files.length > 0) {
          try {
            var dt = new DataTransfer();
            dt.items.add(files[0]);
            input.files = dt.files;
          } catch (_) {
            // Older browser fallback still previews.
          }
          applyFile(files[0]);
        }
      }, listenerOpts);
    }

    scope.querySelectorAll('[data-fill-label]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        if (labelInput) {
          labelInput.value = btn.getAttribute('data-fill-label') || '';
          labelInput.focus();
        }
      }, listenerOpts);
    });

    personaButtons.forEach(function (btn) {
      btn.addEventListener('click', function () {
        var key = btn.getAttribute('data-persona-switch');
        var data = personas[key];
        if (!data) { return; }

        personaButtons.forEach(function (other) {
          var active = other === btn;
          other.classList.toggle('is-active', active);
          other.setAttribute('aria-pressed', active ? 'true' : 'false');
        });

        scope.querySelectorAll('[data-persona-caption]').forEach(function (el) { el.textContent = data.caption; });
        scope.querySelectorAll('[data-persona-name]').forEach(function (el) {
          el.textContent = data.name;
          el.setAttribute('title', data.name);
        });
        scope.querySelectorAll('[data-persona-id]').forEach(function (el) { el.textContent = data.id; });
        scope.querySelectorAll('[data-persona-details]').forEach(function (dl) {
          dl.textContent = '';
          data.rows.forEach(function (pair) {
            var dt = document.createElement('dt');
            dt.textContent = pair[0];
            var dd = document.createElement('dd');
            dd.textContent = pair[1];
            dd.setAttribute('title', pair[1]);
            dl.appendChild(dt);
            dl.appendChild(dd);
          });
        });
      }, listenerOpts);
    });

    if (window.SynapseNavigation && typeof window.SynapseNavigation.registerCleanup === 'function') {
      window.SynapseNavigation.registerCleanup(function () {
        revokeObjectUrl();
        if (controller) { controller.abort(); }
      });
    }
  }

  // Full page load: content is already in the DOM when #page-scripts executes.
  // Soft navigation (navigation.js): scripts execute BEFORE #main swaps, so synapse:page-load mounts the new root.
  if (document.querySelector('.adm-branding-page')) {
    mount(document);
  }
  document.addEventListener('synapse:page-load', function (event) {
    mount(event.detail && event.detail.root ? event.detail.root : document);
  }, { once: true });
})();
</script>
<?= $this->endSection() ?>
