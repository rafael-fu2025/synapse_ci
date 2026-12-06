<?= $this->extend('layouts/app') ?>

<?= $this->section('content') ?>
<?php
$access = $access ?? ['ready' => false, 'grants' => []];
$s = $settings;
$catalog = $catalog ?? ['base_url' => '', 'models' => [], 'imported_at' => null];
$accessReady = !empty($access['ready']);
$grantCount = count($access['grants'] ?? []);
$modelCount = count($catalog['models'] ?? []);
$phase = !$s['saved'] ? 'unconfigured' : ($s['enabled'] ? 'live' : ($s['connection_tested'] ? 'ready' : 'untested'));
$state = $s['enabled']
    ? 'Aggregate AI enabled'
    : ($s['connection_tested']
        ? 'Connection verified · analytics paused'
        : ($s['saved'] ? 'Saved · test connection next' : 'Not configured'));
$railDescriptions = [
    'unconfigured' => 'Connect a provider to begin. Nothing is sent anywhere yet.',
    'untested'     => 'Run the harmless connection test before analytics can be enabled.',
    'ready'        => 'Ready to enable. Nothing leaves the server while paused.',
    'live'         => 'Processing protected aggregates for approved departments.',
];
$publicSettings = $s;
unset($publicSettings['api_key'], $publicSettings['storage_key']);
$aiUnits = ['clinic' => 'Clinic', 'guidance' => 'Guidance', 'bmg' => 'Facilities (BMG)'];
$aiUnitShort = ['clinic' => 'Clinic', 'guidance' => 'Guidance', 'bmg' => 'BMG'];
$aiUnitAnalyses = [
    'clinic'   => 'Encounter activity · Complaint categories',
    'guidance' => 'Session activity · Case themes',
    'bmg'      => 'Batch starts & releases · Rotation reports',
];
$aiUnitSourcePerm = [
    'clinic'   => 'clinic.encounters.read',
    'guidance' => 'guidance.cases.read_any',
    'bmg'      => 'facilities.read',
];
$aiRoles = [
    'clinic' => ['clinic_admin' => 'Clinic admin', 'clinic_staff' => 'Clinic staff', 'superadmin' => 'Superadmin'],
    'guidance' => ['guidance_admin' => 'Guidance admin', 'guidance_supervisor' => 'Guidance supervisor', 'counsellor' => 'Counsellor', 'superadmin' => 'Superadmin'],
    'bmg' => ['bmg_admin' => 'BMG admin', 'facilities_op' => 'Facilities operator', 'superadmin' => 'Superadmin'],
];
$aiPermissions = [
    'ai.insights.read' => ['label' => 'Read', 'title' => 'Read insights', 'short_description' => 'View approved results', 'description' => 'View approved aggregate insight results.'],
    'ai.insights.generate' => ['label' => 'Generate', 'title' => 'Generate insights', 'short_description' => 'Run new analysis', 'description' => 'Request a new aggregate analysis.'],
    'ai.insights.review' => ['label' => 'Review', 'title' => 'Review insights', 'short_description' => 'Inspect drafts', 'description' => 'Review generated insight drafts.'],
    'ai.insights.approve' => ['label' => 'Approve', 'title' => 'Approve insights', 'short_description' => 'Publish for use', 'description' => 'Approve reviewed insights for use.'],
];
$aiGranted = [];
$unitGrantCounts = array_fill_keys(array_keys($aiUnits), 0);
$roleGrantCounts = [];
foreach ($access['grants'] ?? [] as $grant) {
    $unitKey = (string) ($grant['unit'] ?? '');
    $roleKey = (string) ($grant['role'] ?? '');
    $permKey = (string) ($grant['permission'] ?? '');
    $key = $unitKey . ':' . $roleKey . ':' . $permKey;
    $aiGranted[$key] = true;
    if (isset($unitGrantCounts[$unitKey])) {
        ++$unitGrantCounts[$unitKey];
    }
    if ($unitKey !== '' && $roleKey !== '') {
        $roleGrantCounts[$unitKey . ':' . $roleKey] = ($roleGrantCounts[$unitKey . ':' . $roleKey] ?? 0) + 1;
    }
}
$grantedUnitCount = count(array_filter($unitGrantCounts, static fn (int $c): bool => $c > 0));
$hasCounsellorLegacyGrant = isset($aiGranted['guidance:counsellor:ai.insights.generate']);
$approvedUnits = $s['approved_units'] ?? ['clinic'];
$baseUrl = (string) ($s['base_url'] ?? '');
$parsedHost = $baseUrl !== '' ? (string) (parse_url($baseUrl, PHP_URL_HOST) ?? '') : '';
$testedAtLabel = !empty($s['tested_at']) ? (string) $s['tested_at'] : '';
$advancedCustomCount = 0;
if (($s['reasoning_effort'] ?? '') !== '') { ++$advancedCustomCount; }
if (($s['thinking_mode'] ?? '') !== '') { ++$advancedCustomCount; }
if (($s['structured_output'] ?? 'none') !== 'none') { ++$advancedCustomCount; }
if ((int) ($s['max_input_tokens'] ?? 8192) !== 8192) { ++$advancedCustomCount; }
if ((int) ($s['max_output_tokens'] ?? 2000) !== 2000) { ++$advancedCustomCount; }
if (($s['token_field'] ?? 'max_tokens') !== 'max_tokens') { ++$advancedCustomCount; }
?>
<section class="ai-settings-page" data-ai-settings
  data-status-url="<?= esc(site_url('admin/ai/status'), 'attr') ?>"
  data-model-preview-url="<?= esc(site_url('admin/ai/models/preview'), 'attr') ?>"
  data-model-import-url="<?= esc(site_url('admin/ai/models/import'), 'attr') ?>"
  aria-label="AI provider settings">
  <template data-ai-settings-data data-settings="<?= esc(json_encode($publicSettings, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE), 'attr') ?>"></template>
  <template data-ai-access-data data-access="<?= esc(json_encode($access, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE), 'attr') ?>"></template>
  <template data-ai-model-catalog data-catalog="<?= esc(json_encode($catalog, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE), 'attr') ?>"></template>

  <div class="ai-settings-intro mb-3">
    <div class="ai-settings-intro-copy">
      <p class="settings-page-subtitle mb-1">Connect an OpenAI-compatible provider, decide who can use it, then activate protected aggregate analytics.</p>
      <p data-ai-settings-feedback class="small mb-0" role="status" aria-live="polite"></p>
    </div>
    <div class="ai-settings-intro-actions">
      <button class="btn btn-outline-secondary btn-sm" type="button" data-ai-settings-reload>
        <i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>Reload saved settings
      </button>
    </div>
  </div>

  <div class="ai-settings-workspace-grid">
    <!-- Right Sticky Control-Room Status Rail (shown first on narrow screens) -->
    <aside class="ai-settings-rail" aria-label="Aggregate AI status">
      <section class="card ai-rail-card" data-ai-rail-card>
        <div class="ai-rail-header" data-ai-rail-header data-phase="<?= esc($phase, 'attr') ?>">
          <p class="ai-settings-eyebrow mb-1">Aggregate AI</p>
          <div class="ai-rail-status-row">
            <span class="badge <?= $s['enabled'] ? 'bg-success' : 'bg-secondary' ?>" data-ai-settings-state><?= esc($state) ?></span>
          </div>
          <p class="ai-rail-desc mb-0" data-ai-rail-desc><?= esc($railDescriptions[$phase]) ?></p>
        </div>

        <div class="ai-rail-block">
          <p class="ai-settings-eyebrow mb-2">Lifecycle</p>
          <ol class="ai-rail-steps">
            <li class="ai-rail-step" data-ai-progress-step="connection" data-state="<?= $s['saved'] ? 'complete' : 'current' ?>"<?= !$s['saved'] ? ' aria-current="step"' : '' ?>>
              <a class="ai-rail-step-link" href="#ai-endpoint" data-ai-step-link="provider">
                <span class="ai-rail-step-dot" aria-hidden="true">1</span>
                <span class="ai-rail-step-copy">
                  <strong>Save connection</strong>
                  <span data-ai-progress-step-state><?= $s['saved'] ? 'Saved securely' : 'Endpoint, credentials, model, scope' ?></span>
                </span>
              </a>
            </li>
            <li class="ai-rail-step" data-ai-progress-step="verify" data-state="<?= $s['connection_tested'] ? 'complete' : ($s['saved'] ? 'current' : 'blocked') ?>"<?= ($s['saved'] && !$s['connection_tested']) ? ' aria-current="step"' : '' ?>>
              <a class="ai-rail-step-link" href="#ai-section-activation" data-ai-step-link="rail">
                <span class="ai-rail-step-dot" aria-hidden="true">2</span>
                <span class="ai-rail-step-copy">
                  <strong>Verify connection</strong>
                  <span data-ai-progress-step-state><?= $s['connection_tested'] ? ($testedAtLabel !== '' ? 'Passed · ' . $testedAtLabel : 'Passed') : ($s['saved'] ? 'Tests saved config, no patient data' : 'Unlocks after you save') ?></span>
                </span>
              </a>
            </li>
            <li class="ai-rail-step" data-ai-progress-step="activate" data-state="<?= $s['enabled'] ? 'complete' : ($s['connection_tested'] ? 'current' : 'blocked') ?>"<?= ($s['connection_tested'] || $s['enabled']) ? ' aria-current="step"' : '' ?>>
              <a class="ai-rail-step-link" href="#ai-section-activation" data-ai-step-link="rail">
                <span class="ai-rail-step-dot" aria-hidden="true">3</span>
                <span class="ai-rail-step-copy">
                  <strong>Activate analytics</strong>
                  <span data-ai-progress-step-state><?= $s['enabled'] ? 'Live for approved departments' : ($s['connection_tested'] ? 'Requires your explicit consent' : ($s['saved'] ? 'Unlocks after a passing test' : 'Unlocks after save and test')) ?></span>
                </span>
              </a>
            </li>
          </ol>
        </div>

        <div class="ai-rail-block" id="ai-section-activation" data-ai-step="activate">
          <p class="ai-settings-eyebrow mb-2" data-ai-rail-action-heading><?= $s['enabled'] ? 'Kill switch' : 'Next step' ?></p>

          <p class="ai-rail-dirty-warn mb-2" data-ai-rail-dirty-warn hidden>
            <i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i>
            <span>Unsaved Provider changes. Saving pauses analytics until you re-test and enable it.</span>
          </p>

          <form method="post" action="<?= esc(site_url('admin/ai/disable'), 'attr') ?>" data-ai-settings-form="disable" data-navigation-dirty="false"<?= !$s['enabled'] ? ' hidden' : '' ?>>
            <?= csrf_field() ?><input type="hidden" name="version" value="<?= esc($s['version'], 'attr') ?>">
            <button class="btn ai-btn-caution w-100" type="submit">
              <i class="bi bi-pause-circle me-1" aria-hidden="true"></i>Pause aggregate AI
            </button>
            <p class="form-text mt-2 mb-0">Stops new provider requests immediately. Settings and the saved key are kept.</p>
          </form>

          <div class="ai-rail-secondary-actions" data-ai-rail-nonlive-actions>
            <button class="btn btn-success w-100 mb-2" type="button" data-ai-enable-open data-bs-toggle="modal" data-bs-target="#aiConsentModal"<?= ($s['enabled'] || !$s['connection_tested']) ? ' hidden' : '' ?>>
              <i class="bi bi-power me-1" aria-hidden="true"></i>Enable aggregate AI…
            </button>

            <form method="post" action="<?= esc(site_url('admin/ai/test'), 'attr') ?>" data-ai-settings-form="test" data-navigation-dirty="false">
              <?= csrf_field() ?><input type="hidden" name="version" value="<?= esc($s['version'], 'attr') ?>">
              <button class="btn <?= ($s['saved'] && !$s['connection_tested'] && !$s['enabled']) ? 'btn-primary' : 'btn-outline-primary' ?> w-100" type="submit" data-ai-settings-test<?= !$s['saved'] ? ' disabled' : '' ?>>
                <i class="bi bi-activity me-1" aria-hidden="true"></i><span data-ai-settings-test-label><?= $s['enabled'] ? 'Pause analytics and test connection' : 'Test connection' ?></span>
              </button>
              <p class="form-text mt-2 mb-0" data-ai-test-help>
                <?= $s['enabled']
                    ? 'Testing pauses analytics before the probe. It stays paused until you enable it again.'
                    : 'Sends one fixed, harmless message, never departmental data. Your provider may charge for it.' ?>
              </p>
            </form>
          </div>
        </div>

        <div class="ai-rail-block ai-rail-posture-block">
          <p class="ai-settings-eyebrow mb-1">Saved configuration</p>
          <dl class="ai-rail-posture mb-0" data-ai-progress>
            <div class="ai-rail-posture-row" data-ai-progress-item="endpoint" data-state="<?= $baseUrl !== '' ? 'complete' : 'pending' ?>">
              <dt>Endpoint</dt>
              <dd data-ai-progress-endpoint title="<?= esc($baseUrl, 'attr') ?>"><?= esc($baseUrl !== '' ? $baseUrl : 'Not configured') ?></dd>
            </div>
            <div class="ai-rail-posture-row" data-ai-progress-item="model" data-state="<?= $s['model'] !== '' ? 'complete' : 'pending' ?>">
              <dt>Model</dt>
              <dd data-ai-progress-model title="<?= esc($s['model'], 'attr') ?>"><?= esc($s['model'] !== '' ? $s['model'] : 'Not selected') ?></dd>
            </div>
            <div class="ai-rail-posture-row" data-ai-progress-item="key" data-state="<?= $s['has_api_key'] || $s['auth_mode'] === 'none' ? 'complete' : 'pending' ?>">
              <dt>Credential</dt>
              <dd data-ai-progress-key><?= $s['has_api_key'] ? 'Saved securely' : ($s['auth_mode'] === 'none' ? 'Not required' : 'Not saved') ?></dd>
            </div>
            <div class="ai-rail-posture-row" data-ai-progress-item="scope" data-state="<?= $s['saved'] ? 'complete' : 'pending' ?>">
              <dt>Data scope</dt>
              <dd data-ai-progress-scope>
                <?php if ($s['saved']): ?>
                  <?= esc(implode(', ', array_map(static fn (string $u): string => $aiUnitShort[$u] ?? $u, $approvedUnits))) ?>
                <?php else: ?>
                  Not set
                <?php endif; ?>
              </dd>
            </div>
            <div class="ai-rail-posture-row" data-ai-progress-item="grants" data-state="<?= $grantCount > 0 ? 'complete' : 'pending' ?>">
              <dt>Access</dt>
              <dd>
                <button type="button" class="ai-rail-link-btn" data-ai-go-access>
                  <span data-ai-progress-grants><?= esc((string) $grantCount) ?> active</span>
                  <span class="text-muted" data-ai-progress-grant-units>· <?= esc((string) $grantedUnitCount) ?>/3 depts</span>
                </button>
              </dd>
            </div>
            <div class="ai-rail-posture-row" data-ai-progress-item="imports" data-state="<?= $modelCount > 0 ? 'complete' : 'optional' ?>">
              <dt>Catalog</dt>
              <dd data-ai-progress-imports data-ai-overview-models><?= esc((string) $modelCount) ?> imported</dd>
            </div>
          </dl>
        </div>
      </section>

      <section class="card ai-rail-disclosure" aria-label="Disclosure boundary">
        <div class="card-body">
          <h3 class="ai-rail-disclosure-title">
            <i class="bi bi-shield-lock" aria-hidden="true"></i>
            <span>Disclosure boundary</span>
          </h3>
          <p class="ai-settings-eyebrow mt-3 mb-1">Never leaves SYNAPSE</p>
          <ul class="ai-disclosure-list ai-disclosure-blocked">
            <li><i class="bi bi-slash-circle" aria-hidden="true"></i>Patient charts</li>
            <li><i class="bi bi-slash-circle" aria-hidden="true"></i>Identifiers</li>
            <li><i class="bi bi-slash-circle" aria-hidden="true"></i>Complaint narratives</li>
            <li><i class="bi bi-slash-circle" aria-hidden="true"></i>Counseling notes</li>
          </ul>
          <p class="ai-settings-eyebrow mt-3 mb-1">May leave after activation</p>
          <p class="ai-disclosure-allowed mb-0">
            <i class="bi bi-check2-circle" aria-hidden="true"></i>
            <span>Disclosure-validated departmental aggregates, with small-count suppression applied.</span>
          </p>
          <p class="ai-disclosure-foot mb-0">Connection tests and model discovery never send departmental data.</p>
        </div>
      </section>
    </aside>

    <!-- Left Main Column: Explicit Provider vs Access Tabs -->
    <div class="ai-settings-main">
      <div class="ai-workspace-tabs" role="tablist" aria-label="AI configuration workspaces">
        <button
          class="ai-workspace-tab active"
          type="button"
          role="tab"
          id="ai-tab-provider"
          data-ai-tab="provider"
          aria-controls="ai-panel-provider"
          aria-selected="true">
          <span class="ai-workspace-tab-icon" aria-hidden="true"><i class="bi bi-plug" aria-hidden="true"></i></span>
          <span class="ai-workspace-tab-copy">
            <strong>Provider <span class="ai-tab-dirty-dot" data-ai-tab-dirty-dot hidden aria-hidden="true"></span></strong>
            <span data-ai-tab-provider-meta>Draft · save to apply</span>
          </span>
        </button>
        <button
          class="ai-workspace-tab"
          type="button"
          role="tab"
          id="ai-tab-access"
          data-ai-tab="access"
          aria-controls="ai-panel-access"
          aria-selected="false"
          tabindex="-1">
          <span class="ai-workspace-tab-icon" aria-hidden="true"><i class="bi bi-people" aria-hidden="true"></i></span>
          <span class="ai-workspace-tab-copy">
            <strong>Access</strong>
            <span data-ai-tab-grants-meta>Applies instantly · <?= esc((string) $grantCount) ?> <?= $grantCount === 1 ? 'grant' : 'grants' ?></span>
          </span>
        </button>
      </div>

      <!-- Tab 1: Provider Draft -->
      <div id="ai-panel-provider" role="tabpanel" aria-labelledby="ai-tab-provider" data-ai-tab-panel="provider">
        <form id="ai-settings-provider-form" method="post" action="<?= esc(site_url('admin/ai/save'), 'attr') ?>" data-ai-settings-form="save" autocomplete="off">
          <?= csrf_field() ?><input type="hidden" name="version" value="<?= esc($s['version'], 'attr') ?>">

          <!-- Card 1: Endpoint & Credentials -->
          <section class="card ai-settings-section mb-3" id="ai-section-connection" data-ai-step="connection" aria-labelledby="ai-connection-title">
            <div class="card-header ai-settings-section-header">
              <div class="ai-settings-section-title">
                <span class="ai-settings-card-icon" aria-hidden="true"><i class="bi bi-hdd-network" aria-hidden="true"></i></span>
                <div>
                  <h2 class="h6 mb-0" id="ai-connection-title">Endpoint &amp; credentials</h2>
                  <p class="ai-settings-card-sub mb-0">Where SYNAPSE sends requests and how it authenticates. Discovery and tests never send patient records.</p>
                </div>
              </div>
            </div>
            <div class="card-body p-0">
              <div class="ai-setting-row" id="ai-endpoint">
                <div class="ai-setting-label-col">
                  <label class="ai-setting-label" for="ai-base-url">Base URL</label>
                  <p class="ai-setting-desc mb-0" id="ai-base-help">Use the API base; SYNAPSE appends <code>/chat/completions</code> and keeps gateway prefixes.</p>
                </div>
                <div class="ai-setting-control-col">
                  <input class="form-control" id="ai-base-url" name="base_url" type="url" required maxlength="2048" placeholder="https://your-provider.example/v1" value="<?= esc($s['base_url'], 'attr') ?>" aria-describedby="ai-base-help ai-url-preview">
                  <div class="ai-url-preview" id="ai-url-preview" data-ai-url-preview>
                    <span class="ai-url-chip" data-ai-url-chip><i class="bi bi-shield-lock" aria-hidden="true"></i><span><?= $baseUrl !== '' ? 'Endpoint preview' : 'Enter base URL' ?></span></span>
                    <code class="ai-url-target" data-ai-url-target><?= $baseUrl !== '' ? esc(rtrim($baseUrl, '/') . '/chat/completions') : '…/chat/completions' ?></code>
                  </div>
                  <div class="ai-private-network-box mt-2" data-ai-private-network-wrap>
                    <div class="form-check mb-0">
                      <input class="form-check-input" id="ai-private-network" name="allow_private_network" type="checkbox" value="1"<?= $s['allow_private_network'] ? ' checked' : '' ?>>
                      <label class="form-check-label fw-semibold" for="ai-private-network">Allow this exact trusted local/private host and port</label>
                      <div class="form-text mt-0">Metadata/link-local destinations and redirects remain blocked.</div>
                    </div>
                  </div>
                </div>
              </div>

              <div class="ai-setting-row" id="ai-credentials">
                <div class="ai-setting-label-col">
                  <label class="ai-setting-label" for="ai-auth-mode">Authentication &amp; API key</label>
                  <p class="ai-setting-desc mb-0">Keys are encrypted at rest and never sent back to this page.</p>
                </div>
                <div class="ai-setting-control-col">
                  <div class="mb-2">
                    <label class="form-label small text-muted mb-1" for="ai-auth-mode">Authentication mode</label>
                    <select class="form-select" id="ai-auth-mode" name="auth_mode">
                      <?php foreach (['bearer' => 'Bearer API key (standard)', 'api_key_header' => 'X-API-Key header', 'none' => 'No authentication (trusted local server)'] as $value => $label): ?>
                        <option value="<?= esc($value, 'attr') ?>"<?= $s['auth_mode'] === $value ? ' selected' : '' ?>><?= esc($label) ?></option>
                      <?php endforeach; ?>
                    </select>
                  </div>

                  <div class="ai-key-card" data-ai-key-card data-has-key="<?= $s['has_api_key'] ? '1' : '0' ?>">
                    <div class="ai-key-card-head">
                      <span class="ai-key-card-icon" aria-hidden="true"><i class="bi bi-key-fill" aria-hidden="true"></i></span>
                      <div class="ai-key-card-meta">
                        <div class="ai-key-card-title">
                          <span data-ai-key-title><?= $s['has_api_key'] ? 'API key on file' : 'Provider API key' ?></span>
                          <span class="ai-key-badge" data-ai-key-badge<?= !$s['has_api_key'] ? ' hidden' : '' ?>>
                            <i class="bi bi-shield-lock-fill" aria-hidden="true"></i>Encrypted
                          </span>
                        </div>
                        <div id="ai-key-help" class="ai-key-card-sub" data-ai-key-state><?= $s['has_api_key'] ? 'A key is saved. It is never sent back to this page.' : 'No key is saved. Choose No authentication above for keyless local servers.' ?></div>
                      </div>
                    </div>

                    <div class="mt-2">
                      <label class="visually-hidden" for="ai-api-key">API key</label>
                      <input class="form-control" id="ai-api-key" name="api_key" type="password" maxlength="4096" autocomplete="new-password" spellcheck="false" placeholder="<?= $s['has_api_key'] ? 'Saved securely — leave blank to keep it' : 'Enter the provider API key' ?>" aria-describedby="ai-key-help">
                    </div>

                    <div class="form-check mt-2 mb-0 ai-remove-key-row">
                      <input class="form-check-input" id="ai-remove-key" name="remove_api_key" type="checkbox" value="1">
                      <label class="form-check-label small" for="ai-remove-key">Remove the saved API key when saving (required when switching to no authentication).</label>
                    </div>
                  </div>
                </div>
              </div>
            </div>
          </section>

          <!-- Card 2: Model -->
          <section class="card ai-settings-section mb-3" aria-labelledby="ai-model-card-title">
            <div class="card-header ai-settings-section-header">
              <div class="ai-settings-section-title">
                <span class="ai-settings-card-icon" aria-hidden="true"><i class="bi bi-cpu" aria-hidden="true"></i></span>
                <div>
                  <h2 class="h6 mb-0" id="ai-model-card-title">Model</h2>
                  <p class="ai-settings-card-sub mb-0">Exact and case-sensitive, including namespaces and local tags. Pick from your imported catalog or enter an ID manually.</p>
                </div>
              </div>
            </div>
            <div class="card-body p-0">
              <div class="ai-setting-row">
                <div class="ai-setting-label-col">
                  <label class="ai-setting-label" for="ai-model">Model ID</label>
                  <p class="ai-setting-desc mb-0" id="ai-model-help">Choosing a catalog model fills its recommended options. Nothing changes until you save.</p>
                </div>
                <div class="ai-setting-control-col">
                  <input class="form-control" id="ai-model" name="model" type="text" required maxlength="191" spellcheck="false" placeholder="Exact model ID from your provider" value="<?= esc($s['model'], 'attr') ?>" aria-describedby="ai-model-help">

                  <div class="mt-2" data-ai-inline-picker-wrap<?= $modelCount === 0 ? ' hidden' : '' ?>>
                    <label class="form-label small text-muted mb-1" for="ai-inline-model-picker">Or pick from imported catalog</label>
                    <select class="form-select form-select-sm" id="ai-inline-model-picker" form="ai-settings-provider-form" data-ai-inline-model-select>
                      <option value="">Choose an imported model (optional)</option>
                    </select>
                  </div>

                  <div class="ai-model-rec-banner mt-2" data-ai-model-rec-banner hidden>
                    <div class="ai-model-rec-head">
                      <i class="bi bi-stars" aria-hidden="true"></i>
                      <div class="flex-grow-1 min-w-0">
                        <strong class="d-block" data-ai-model-rec-summary>Recommended settings applied</strong>
                        <ul class="ai-model-rec-list mb-0" data-ai-model-rec-list></ul>
                      </div>
                      <button type="button" class="btn btn-link btn-sm p-0 ai-model-rec-undo" data-ai-model-rec-undo>Undo</button>
                    </div>
                  </div>

                  <div class="ai-inline-model-facts mt-2" data-ai-inline-model-facts></div>
                </div>
              </div>

              <div class="ai-setting-row">
                <div class="ai-setting-label-col">
                  <span class="ai-setting-label">Model discovery</span>
                  <p class="ai-setting-desc mb-0">Optional. Fetch your provider’s model list and import only what you want to pick from.</p>
                </div>
                <div class="ai-setting-control-col">
                  <div class="ai-settings-model-launch">
                    <div>
                      <strong><span data-ai-model-launch-count><?= esc((string) $modelCount) ?></span> imported</strong>
                      <span data-ai-model-catalog-origin><?= $parsedHost !== '' && $modelCount > 0 ? esc('From ' . $parsedHost) : 'Manual model IDs always work.' ?></span>
                    </div>
                    <button class="btn btn-outline-primary btn-sm" type="button" data-ai-model-drawer-open aria-controls="ai-settings-model-drawer" aria-expanded="false">
                      <i class="bi bi-cloud-download me-1" aria-hidden="true"></i>Browse provider models
                    </button>
                  </div>
                  <noscript><p class="alert alert-info mt-2 mb-0">Model discovery requires JavaScript. Enter an exact model ID in the Model ID field above, then save and test the connection.</p></noscript>
                </div>
              </div>
            </div>
          </section>

          <!-- Card 3: Data Scope -->
          <section class="card ai-settings-section mb-3" id="ai-data-scope" aria-labelledby="ai-scope-title">
            <div class="card-header ai-settings-section-header">
              <div class="ai-settings-section-title">
                <span class="ai-settings-card-icon" aria-hidden="true"><i class="bi bi-diagram-3" aria-hidden="true"></i></span>
                <div>
                  <h2 class="h6 mb-0" id="ai-scope-title">Data scope</h2>
                  <p class="ai-settings-card-sub mb-0">
                    Which departments’ protected aggregates this provider may process. It does not grant anyone access; manage role permissions on the
                    <button type="button" class="ai-inline-link-btn" data-ai-go-access>Access tab</button>.
                  </p>
                </div>
              </div>
            </div>
            <div class="card-body">
              <fieldset class="ai-settings-departments m-0 p-0 border-0">
                <legend class="visually-hidden">Approved departments</legend>
                <input type="hidden" name="unit_selection" value="1">
                <div class="ai-scope-card-list">
                  <?php foreach ($aiUnits as $unit => $label):
                      $checked = in_array($unit, $approvedUnits, true);
                      $uGrants = (int) ($unitGrantCounts[$unit] ?? 0);
                  ?>
                    <label class="ai-scope-card" for="ai-allow-<?= esc($unit, 'attr') ?>" data-ai-scope-card="<?= esc($unit, 'attr') ?>">
                      <input class="form-check-input ai-scope-checkbox" id="ai-allow-<?= esc($unit, 'attr') ?>" name="allow_<?= esc($unit, 'attr') ?>" type="checkbox" value="1"<?= $checked ? ' checked' : '' ?>>
                      <span class="ai-scope-icon" aria-hidden="true">
                        <?php if ($unit === 'clinic' || $unit === 'guidance'): ?>
                          <?= view('partials/unit_vector_icon', ['unit' => $unit, 'class' => 'ai-access-tab-icon']) ?>
                        <?php else: ?>
                          <i class="bi bi-building-gear" aria-hidden="true"></i>
                        <?php endif; ?>
                      </span>
                      <span class="ai-scope-copy">
                        <strong><?= esc($label) ?></strong>
                        <span><?= esc($aiUnitAnalyses[$unit] ?? '') ?></span>
                      </span>
                      <span class="ai-scope-grant-pill" data-ai-scope-grant-count="<?= esc($unit, 'attr') ?>"><?= esc((string) $uGrants) ?> <?= $uGrants === 1 ? 'grant' : 'grants' ?></span>
                    </label>
                  <?php endforeach; ?>
                </div>
                <p class="form-text mt-2 mb-0">Select at least one department. Changing data scope requires saving, a new connection test, and explicit re-enablement.</p>
              </fieldset>
            </div>
          </section>

          <!-- Card 4: Advanced Options (grouped by intent + customized badge) -->
          <section class="card ai-settings-section mb-3" aria-label="Advanced connection options">
            <details class="ai-settings-advanced">
              <summary>
                <span class="ai-advanced-summary-left">
                  <span class="ai-settings-card-icon" aria-hidden="true"><i class="bi bi-sliders2" aria-hidden="true"></i></span>
                  <span>
                    <strong class="d-block">Advanced options</strong>
                    <small class="text-muted fw-normal">Model behavior and token budgets</small>
                  </span>
                </span>
                <span class="ai-advanced-summary-right">
                  <span class="ai-advanced-count-chip" data-ai-advanced-summary-chip data-custom="<?= $advancedCustomCount > 0 ? '1' : '0' ?>">
                    <?= $advancedCustomCount > 0 ? esc($advancedCustomCount . ' customized') : 'Defaults' ?>
                  </span>
                </span>
              </summary>
              <div class="ai-advanced-groups">
                <div class="ai-setting-row">
                  <div class="ai-setting-label-col">
                    <h3 class="ai-setting-label mb-0">Model behavior</h3>
                    <p class="ai-setting-desc mb-0">Use only values supported by your model. Unsupported options fail the connection test.</p>
                  </div>
                  <div class="ai-setting-control-col">
                    <div class="row g-3">
                      <div class="col-md-6">
                        <label class="form-label" for="ai-reasoning">Reasoning effort</label>
                        <select class="form-select" id="ai-reasoning" name="reasoning_effort">
                          <?php foreach (['' => 'Provider default (recommended)', 'none' => 'None', 'minimal' => 'Minimal', 'low' => 'Low', 'medium' => 'Medium', 'high' => 'High', 'xhigh' => 'Extra high'] as $value => $label): ?>
                            <option value="<?= esc($value, 'attr') ?>"<?= $s['reasoning_effort'] === $value ? ' selected' : '' ?>><?= esc($label) ?></option>
                          <?php endforeach; ?>
                        </select>
                      </div>
                      <div class="col-md-6">
                        <label class="form-label" for="ai-thinking">Thinking mode</label>
                        <select class="form-select" id="ai-thinking" name="thinking_mode" aria-describedby="ai-thinking-help">
                          <?php foreach (['' => 'Provider default', 'disabled' => 'Disabled', 'enabled' => 'Enabled'] as $value => $label): ?>
                            <option value="<?= esc($value, 'attr') ?>"<?= ($s['thinking_mode'] ?? '') === $value ? ' selected' : '' ?>><?= esc($label) ?></option>
                          <?php endforeach; ?>
                        </select>
                        <div id="ai-thinking-help" class="form-text">Independent of reasoning effort; MiniMax M3 needs Disabled to turn thinking off.</div>
                      </div>
                      <div class="col-12">
                        <label class="form-label" for="ai-structured">Structured response</label>
                        <select class="form-select" id="ai-structured" name="structured_output">
                          <option value="none"<?= $s['structured_output'] === 'none' ? ' selected' : '' ?>>Standard (locally validated JSON)</option>
                          <option value="json_object"<?= $s['structured_output'] === 'json_object' ? ' selected' : '' ?>>Provider JSON object mode</option>
                        </select>
                      </div>
                    </div>
                  </div>
                </div>

                <div class="ai-setting-row">
                  <div class="ai-setting-label-col">
                    <h3 class="ai-setting-label mb-0">Token budgets</h3>
                    <p class="ai-setting-desc mb-0">Conservative local allowances, not exact provider tokenizer limits.</p>
                  </div>
                  <div class="ai-setting-control-col">
                    <div class="row g-3">
                      <div class="col-md-6">
                        <label class="form-label" for="ai-input-tokens">Input token budget</label>
                        <input class="form-control" id="ai-input-tokens" name="max_input_tokens" type="number" min="512" max="131072" step="1" required value="<?= (int) $s['max_input_tokens'] ?>">
                        <div class="form-text">512–131,072. Oversized input is rejected, never truncated.</div>
                      </div>
                      <div class="col-md-6">
                        <label class="form-label" for="ai-output-tokens">Maximum output tokens</label>
                        <input class="form-control" id="ai-output-tokens" name="max_output_tokens" type="number" min="1" max="32768" step="1" required value="<?= (int) $s['max_output_tokens'] ?>">
                        <div class="form-text">1–32,768.</div>
                      </div>
                      <div class="col-12">
                        <label class="form-label" for="ai-token-field">Provider output-limit field</label>
                        <select class="form-select" id="ai-token-field" name="token_field">
                          <option value="max_tokens"<?= $s['token_field'] === 'max_tokens' ? ' selected' : '' ?>>max_tokens</option>
                          <option value="max_completion_tokens"<?= $s['token_field'] === 'max_completion_tokens' ? ' selected' : '' ?>>max_completion_tokens</option>
                        </select>
                      </div>
                    </div>
                  </div>
                </div>
              </div>
            </details>
          </section>

          <!-- Sticky Unsaved Changes Bar / Save Footer -->
          <div class="ai-save-bar" data-ai-save-bar data-dirty="false">
            <div class="ai-save-bar-icon" aria-hidden="true">
              <i class="bi bi-floppy" aria-hidden="true"></i>
            </div>
            <div class="ai-save-bar-copy">
              <strong data-ai-save-bar-title>Saved configuration</strong>
              <span data-ai-save-bar-desc>Saving pauses analytics and requires a new connection test.</span>
            </div>
            <div class="ai-settings-form-actions">
              <button class="btn btn-outline-secondary btn-sm" type="button" data-ai-discard hidden>Discard</button>
              <button class="btn btn-primary" type="submit" data-ai-save-submit>Save connection</button>
            </div>
          </div>
        </form>
      </div>

      <!-- Tab 2: Unified Multi-Department Access Matrix -->
      <div id="ai-panel-access" role="tabpanel" aria-labelledby="ai-tab-access" data-ai-tab-panel="access" hidden>
        <section class="card ai-settings-section" id="ai-section-access" data-ai-step="access" aria-labelledby="ai-access-title">
          <div class="card-header ai-settings-section-header ai-access-card-header">
            <div class="ai-settings-section-title">
              <span class="ai-settings-card-icon" aria-hidden="true"><i class="bi bi-people" aria-hidden="true"></i></span>
              <div>
                <h2 class="h6 mb-0" id="ai-access-title">Department AI access</h2>
                <p class="ai-settings-card-sub mb-0">Grant each role only the AI actions it needs. Generate, Review, and Approve also require Read.</p>
              </div>
            </div>
            <ul class="ai-access-legend mb-0" aria-label="Permission state legend">
              <li><span class="ai-legend-swatch is-granted"><i class="bi bi-check-lg" aria-hidden="true"></i></span>Granted</li>
              <li><span class="ai-legend-swatch is-off"></span>Not granted</li>
              <li><span class="ai-legend-swatch is-locked"><i class="bi bi-lock-fill" aria-hidden="true"></i></span>Locked</li>
              <li><span class="ai-legend-dot" aria-hidden="true"></span>Needs Read</li>
            </ul>
          </div>
          <div class="card-body">
            <div class="ai-access-notice mb-3" data-ai-access-notice data-ready="<?= $accessReady ? '1' : '0' ?>">
              <i class="bi <?= $accessReady ? 'bi-lightning-charge-fill' : 'bi-exclamation-octagon-fill' ?>" aria-hidden="true"></i>
              <span><strong>Changes apply instantly</strong> for this tenant and are recorded in the Audit Chain Ledger. AI grants never provide source-data authority.</span>
            </div>

            <div class="ai-access-matrix-wrap">
              <table class="ai-access-matrix">
                <caption class="visually-hidden">AI insight permissions by department and role</caption>
                <thead>
                  <tr>
                    <th scope="col">Role</th>
                    <?php foreach ($aiPermissions as $permissionMeta): ?>
                      <th scope="col" title="<?= esc($permissionMeta['description'], 'attr') ?>">
                        <span class="ai-access-col-title"><?= esc($permissionMeta['label']) ?></span>
                        <span class="ai-access-col-desc"><?= esc($permissionMeta['short_description']) ?></span>
                      </th>
                    <?php endforeach; ?>
                  </tr>
                </thead>
                <?php foreach ($aiUnits as $unit => $unitLabel):
                    $uGrants = (int) ($unitGrantCounts[$unit] ?? 0);
                    $inScope = in_array($unit, $approvedUnits, true);
                    $scopeMismatch = $s['saved'] && !$inScope && $uGrants > 0;
                ?>
                  <tbody data-ai-access-unit-group="<?= esc($unit, 'attr') ?>">
                    <tr class="ai-access-group-row">
                      <th scope="rowgroup" colspan="5">
                        <div class="ai-access-group-head">
                          <span class="ai-access-group-icon" aria-hidden="true">
                            <?php if ($unit === 'clinic' || $unit === 'guidance'): ?>
                              <?= view('partials/unit_vector_icon', ['unit' => $unit, 'class' => 'ai-access-tab-icon']) ?>
                            <?php else: ?>
                              <i class="bi bi-building-gear" aria-hidden="true"></i>
                            <?php endif; ?>
                          </span>
                          <span class="ai-access-group-name"><?= esc($unitLabel) ?></span>
                          <span class="ai-access-tab-count" data-ai-unit-grant-count="<?= esc($unit, 'attr') ?>"><?= esc((string) $uGrants) ?> active</span>
                          <span class="ms-auto ai-scope-status-chip" data-ai-unit-scope-chip="<?= esc($unit, 'attr') ?>" data-scope-state="<?= !$s['saved'] ? 'unconfigured' : ($inScope ? 'in' : ($uGrants > 0 ? 'warn' : 'out')) ?>">
                            <?php if (!$s['saved']): ?>
                              Provider not set up
                            <?php elseif ($inScope): ?>
                              <i class="bi bi-check-circle-fill" aria-hidden="true"></i>In provider data scope
                            <?php else: ?>
                              Not in provider data scope
                            <?php endif; ?>
                          </span>
                        </div>
                        <div class="ai-access-scope-warning" data-ai-unit-scope-warning="<?= esc($unit, 'attr') ?>"<?= !$scopeMismatch ? ' hidden' : '' ?>>
                          <span><?= esc($aiUnitShort[$unit]) ?> has grants, but new analyses cannot be generated until it is approved for provider processing.</span>
                          <button type="button" class="ai-inline-link-btn" data-ai-review-scope>Review data scope</button>
                        </div>
                        <p class="ai-access-group-prereq mb-0">
                          Generate also requires <code><?= esc($aiUnitSourcePerm[$unit]) ?></code>; AI grants never supply it.
                        </p>
                      </th>
                    </tr>
                    <?php foreach ($aiRoles[$unit] as $role => $roleLabel):
                        $roleGrantedCount = (int) ($roleGrantCounts[$unit . ':' . $role] ?? 0);
                        $permTotal = count($aiPermissions);
                        $hasRead = isset($aiGranted[$unit . ':' . $role . ':ai.insights.read']);
                    ?>
                      <tr data-ai-access-role="<?= esc($role, 'attr') ?>" data-ai-access-unit="<?= esc($unit, 'attr') ?>">
                        <th scope="row" class="ai-access-role-cell">
                          <div class="ai-access-role-line">
                            <span class="ai-access-role-name"><?= esc($roleLabel) ?></span>
                            <span class="ai-access-role-count" data-ai-role-grant-count="<?= esc($unit . ':' . $role, 'attr') ?>"><?= esc((string) $roleGrantedCount) ?> / <?= esc((string) $permTotal) ?></span>
                          </div>
                          <span class="ai-access-role-key"><?= esc($role) ?></span>
                        </th>
                        <?php foreach ($aiPermissions as $permission => $permissionMeta):
                            $granted = isset($aiGranted[$unit . ':' . $role . ':' . $permission]);
                            $verb = $granted ? 'Revoke' : 'Grant';
                            $sourceRestricted = $role === 'counsellor' && $permission === 'ai.insights.generate';
                            $sourceBlocked = $sourceRestricted && !$granted;
                            $needsRead = $granted && $permission !== 'ai.insights.read' && !$hasRead;
                            $cellState = $granted ? ($sourceRestricted ? 'restricted-granted' : 'granted') : ($sourceBlocked ? 'unavailable' : 'not-granted');
                            $toggleText = $granted ? ($sourceRestricted ? 'Revoke' : 'Granted') : ($sourceBlocked ? 'Locked' : 'Grant');
                            $buttonTitle = $sourceBlocked
                                ? 'Unavailable: counsellors lack guidance.cases.read_any source access. An AI grant cannot supply it.'
                                : ($granted
                                    ? ($sourceRestricted
                                        ? 'Existing grant cannot enable generation; click to revoke.'
                                        : ($needsRead
                                            ? 'Granted, but requires Read to take effect. Click to revoke.'
                                            : 'Click to revoke ' . $permissionMeta['label'] . ' access for ' . $roleLabel))
                                    : 'Click to grant ' . $permissionMeta['label'] . ' access for ' . $roleLabel);
                        ?>
                          <td class="ai-access-cell" data-ai-permission-row data-label="<?= esc($permissionMeta['label'], 'attr') ?>" data-state="<?= esc($cellState, 'attr') ?>">
                            <form method="post" action="<?= esc(site_url('admin/ai/access'), 'attr') ?>" data-ai-settings-form="access" data-navigation-dirty="false"
                              data-ai-unit-label="<?= esc($unitLabel, 'attr') ?>" data-ai-role-label="<?= esc($roleLabel, 'attr') ?>"
                              data-ai-permission-label="<?= esc($permissionMeta['label'], 'attr') ?>" data-ai-source-restricted="<?= $sourceRestricted ? 'true' : 'false' ?>"
                              data-ai-source-blocked="<?= $sourceBlocked ? 'true' : 'false' ?>">
                              <?= csrf_field() ?>
                              <input type="hidden" name="operation" value="<?= $granted ? 'revoke' : 'grant' ?>">
                              <input type="hidden" name="unit" value="<?= esc($unit, 'attr') ?>">
                              <input type="hidden" name="role" value="<?= esc($role, 'attr') ?>">
                              <input type="hidden" name="permission" value="<?= esc($permission, 'attr') ?>">
                              <button class="ai-access-toggle" type="submit"
                                data-state="<?= esc($cellState, 'attr') ?>"
                                aria-pressed="<?= $granted ? 'true' : 'false' ?>"
                                <?= !$accessReady || $sourceBlocked ? 'disabled ' : '' ?>
                                title="<?= esc($buttonTitle, 'attr') ?>"
                                aria-label="<?= esc($verb . ' ' . $permissionMeta['label'] . ' for ' . $roleLabel . ' in ' . $unitLabel . ($needsRead ? ' (needs Read)' : ''), 'attr') ?>"
                                <?= $sourceRestricted ? 'aria-describedby="ai-access-guidance-source-note"' : '' ?>>
                                <span class="ai-access-toggle-icon" aria-hidden="true"></span>
                                <span class="ai-access-toggle-label visually-hidden" data-ai-permission-state><?= esc($toggleText) ?></span>
                                <span class="ai-access-needs-read-dot" data-ai-needs-read<?= !$needsRead ? ' hidden' : '' ?> aria-hidden="true"></span>
                              </button>
                            </form>
                          </td>
                        <?php endforeach; ?>
                      </tr>
                    <?php endforeach; ?>
                    <?php if ($unit === 'guidance'): ?>
                      <tr class="ai-access-footnote-row">
                        <td colspan="5">
                          <p class="ai-access-footnote mb-0" id="ai-access-guidance-source-note">
                            <i class="bi bi-lock-fill" aria-hidden="true"></i>
                            <span data-ai-source-reason><?= $hasCounsellorLegacyGrant
                                ? 'Counsellor -> Generate: counsellors lack guidance.cases.read_any source access. This existing grant cannot enable generation and remains revocable.'
                                : 'Counsellor -> Generate is locked because counsellors lack guidance.cases.read_any source access. An AI grant cannot supply it.' ?></span>
                          </p>
                        </td>
                      </tr>
                    <?php endif; ?>
                  </tbody>
                <?php endforeach; ?>
              </table>
            </div>

            <div class="ai-access-footer">
              <span class="small text-muted" data-ai-access-state><?= $accessReady ? 'Access storage ready. Changes apply on the next authorization check.' : 'AI access or audit storage is unavailable. Changes are disabled.' ?></span>
              <a href="<?= esc(site_url('admin/audit'), 'attr') ?>" class="ai-audit-link">
                <i class="bi bi-fingerprint me-1" aria-hidden="true"></i>Open Audit Chain Ledger
              </a>
            </div>
          </div>
        </section>
      </div>
    </div>
  </div>

  <!-- Consent-with-Receipt Modal for Enabling Aggregate AI -->
  <div class="modal fade ai-consent-modal" id="aiConsentModal" tabindex="-1" aria-labelledby="aiConsentModalTitle" aria-hidden="true" data-ai-consent-modal>
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
      <div class="modal-content">
        <div class="modal-header">
          <div class="d-flex align-items-start gap-3">
            <span class="ai-consent-icon" aria-hidden="true"><i class="bi bi-power" aria-hidden="true"></i></span>
            <div>
              <h2 class="modal-title fs-6 fw-bold mb-1" id="aiConsentModalTitle">Enable protected aggregate analytics?</h2>
              <p class="small text-muted mb-0">Review exactly what goes live for this tenant.</p>
            </div>
          </div>
          <button type="button" class="btn-close" data-bs-dismiss="modal" data-ai-consent-close aria-label="Close"></button>
        </div>
        <form method="post" action="<?= esc(site_url('admin/ai/enable'), 'attr') ?>" data-ai-settings-form="enable" data-navigation-dirty="false">
          <?= csrf_field() ?><input type="hidden" name="version" value="<?= esc($s['version'], 'attr') ?>">
          <div class="modal-body">
            <dl class="ai-consent-receipt mb-3">
              <div class="ai-consent-receipt-row">
                <dt>Provider</dt>
                <dd data-ai-consent-host><?= esc($parsedHost !== '' ? $parsedHost : $baseUrl) ?></dd>
              </div>
              <div class="ai-consent-receipt-row">
                <dt>Model</dt>
                <dd data-ai-consent-model><?= esc($s['model']) ?></dd>
              </div>
              <div class="ai-consent-receipt-row">
                <dt>Departments</dt>
                <dd data-ai-consent-units><?= esc(implode(', ', array_map(static fn (string $u): string => $aiUnits[$u] ?? $u, $approvedUnits))) ?></dd>
              </div>
              <div class="ai-consent-receipt-row">
                <dt>Verified</dt>
                <dd data-ai-consent-verified><?= $s['connection_tested'] ? ($testedAtLabel !== '' ? 'Test passed · ' . esc($testedAtLabel) : 'Test passed') : 'Connection test required' ?></dd>
              </div>
            </dl>

            <div class="ai-consent-boundary-grid mb-3">
              <div class="ai-consent-boundary-box is-blocked">
                <p class="ai-settings-eyebrow mb-1"><i class="bi bi-slash-circle me-1" aria-hidden="true"></i>Never leaves SYNAPSE</p>
                <p class="small mb-0">Patient charts, identifiers, complaint narratives, counseling notes.</p>
              </div>
              <div class="ai-consent-boundary-box is-allowed">
                <p class="ai-settings-eyebrow mb-1"><i class="bi bi-check2-circle me-1" aria-hidden="true"></i>May leave</p>
                <p class="small mb-0">Disclosure-validated departmental aggregates for approved operational templates.</p>
              </div>
            </div>

            <label class="ai-consent-check" for="ai-confirm-analytics">
              <input class="form-check-input mt-0" id="ai-confirm-analytics" name="confirm_analytics" type="checkbox" value="1" required>
              <span class="small">I confirm this provider may process protected aggregate departmental analytics and the operational templates are approved.</span>
            </label>
          </div>
          <div class="modal-footer justify-content-between">
            <span class="small text-muted">You can pause at any time from the status rail.</span>
            <div class="d-flex gap-2">
              <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal" data-ai-consent-close>Cancel</button>
              <button class="btn btn-success btn-sm" type="submit" data-ai-settings-enable<?= !$s['connection_tested'] ? ' disabled' : '' ?>>Enable aggregate AI</button>
            </div>
          </div>
        </form>
      </div>
    </div>
  </div>

  <!-- Optional Model Discovery & Catalog Drawer -->
  <div class="offcanvas offcanvas-end ai-settings-model-drawer" tabindex="-1" id="ai-settings-model-drawer"
    data-ai-model-drawer data-ai-model-discovery aria-labelledby="ai-settings-model-drawer-title" aria-describedby="ai-settings-model-drawer-description">
    <div class="offcanvas-header ai-settings-drawer-header">
      <div>
        <p class="ai-settings-eyebrow mb-1">Optional model catalog</p>
        <h2 class="offcanvas-title h5" id="ai-settings-model-drawer-title">Browse provider models</h2>
      </div>
      <button type="button" class="btn-close" data-ai-model-drawer-close aria-label="Close model drawer"></button>
    </div>
    <div class="offcanvas-body ai-settings-drawer-body">
      <p class="small text-muted" id="ai-settings-model-drawer-description">Fetch explicitly using the connection fields on the Provider tab, review provider metadata, then import. Credentials are never copied into this drawer or browser storage.</p>

      <section class="ai-settings-catalog-panel" aria-labelledby="ai-settings-catalog-title">
        <div class="ai-settings-drawer-section-heading">
          <h3 class="h6 mb-0" id="ai-settings-catalog-title">Imported catalog</h3>
          <span class="badge text-bg-light" data-ai-model-catalog-badge><?= esc((string) $modelCount) ?> models</span>
        </div>
        <label class="form-label" for="ai-model-catalog-search">Search imported models</label>
        <input class="form-control form-control-sm mb-2" id="ai-model-catalog-search" type="search" maxlength="191" data-ai-model-catalog-search placeholder="Search model ID or name">
        <label class="form-label" for="ai-imported-model">Apply a model recommendation</label>
        <select class="form-select" id="ai-imported-model" form="ai-settings-provider-form" data-ai-model-select aria-describedby="ai-model-catalog-state ai-model-defaults-note">
          <option value="">Choose an imported model (optional)</option>
        </select>
        <p class="form-text mb-1" data-ai-model-catalog-count role="status"></p>
        <p class="form-text" id="ai-model-catalog-state" data-ai-model-catalog-state></p>
        <div class="small ai-settings-model-details" data-ai-model-details></div>
        <p class="form-text mb-0" id="ai-model-defaults-note" data-ai-model-defaults-note>Choosing a model fills the manual ID and recommended app options. Nothing changes until you save.</p>
      </section>

      <section class="ai-settings-preview-panel mt-4" data-ai-model-preview hidden aria-labelledby="ai-settings-preview-title">
        <div class="ai-settings-drawer-section-heading">
          <h3 class="h6 mb-0" id="ai-settings-preview-title">Available to import</h3>
          <span class="small text-muted">Preview only</span>
        </div>
        <p class="small mb-2" data-ai-model-preview-state></p>
        <label class="form-label" for="ai-model-preview-search">Search fetched models</label>
        <input class="form-control form-control-sm mb-2" id="ai-model-preview-search" type="search" maxlength="191" data-ai-model-preview-search placeholder="Search model ID or name">
        <p class="form-text" data-ai-model-preview-count role="status"></p>
        <div data-ai-model-preview-list class="ai-settings-model-list"></div>
      </section>
    </div>
    <div class="ai-settings-drawer-actions">
      <button class="btn btn-primary btn-sm" type="button" data-ai-model-fetch><i class="bi bi-cloud-download me-1" aria-hidden="true"></i>Fetch models</button>
      <button class="btn btn-outline-primary btn-sm" type="button" data-ai-model-import-selected disabled>Import selected</button>
      <button class="btn btn-outline-primary btn-sm" type="button" data-ai-model-import-all disabled>Import all</button>
      <p class="small text-muted mb-0">Selected adds to the catalog. Import all replaces it with the full preview, including filtered-out rows.</p>
    </div>
  </div>
</section>
<script src="<?= esc(base_url('assets/js/ai-settings.js') . '?v=' . ((defined('FCPATH') ? @filemtime(FCPATH . 'assets/js/ai-settings.js') : false) ?: 1), 'attr') ?>"></script>
<?= $this->endSection() ?>
