<?= $this->extend('layouts/app') ?>
<?php
$unit = $detail['unit'];
$schedule = $detail['schedule'];
$device = $detail['device'] ?? null;
$id = (int) $unit['id'];
$base = '/facilities/unit/' . $id;
$releases = $releases ?? [];
$flashEnabled = !empty($flashEnabled);
$flashBlockers = $flashBlockers ?? [];
$builder = $builder ?? [];
$boundMac = is_array($device) ? (string) ($device['chip_mac'] ?? '') : '';
$deviceId = is_array($device) && isset($device['id']) ? (int) $device['id'] : 0;
?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= esc(base_url('assets/css/bmg.css'), 'attr') ?>">
<link rel="stylesheet" href="<?= esc(base_url('assets/css/pages/bmg-workstation.css'), 'attr') ?>">
<link rel="stylesheet" href="<?= esc(base_url('assets/css/bmg-usb.css'), 'attr') ?>">
<?= $this->endSection() ?>
<?= $this->section('page_actions') ?>
<div class="ce-page-actions">
  <a class="btn btn-outline-secondary btn-sm" href="<?= esc(site_url($base), 'attr') ?>" data-navigation="false"><i class="bi bi-arrow-left" aria-hidden="true"></i> Back to drum</a>
</div>
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<section class="bmg-workspace bmg-workstation ce-workspace bmg-usb-workspace" data-bmg-usb
         data-unit-id="<?= $id ?>"
         data-usb-build-url="<?= esc(site_url($base . '/usb/build'), 'attr') ?>"
         data-usb-setup-status-url="<?= esc(site_url($base . '/usb/setup-status'), 'attr') ?>"
         data-usb-sketch-url="<?= esc(site_url($base . '/usb/sketch'), 'attr') ?>"
         data-usb-device-url="<?= esc(site_url($base . '/device'), 'attr') ?>"
         data-device-id="<?= $deviceId > 0 ? $deviceId : '' ?>"
         data-builder-available="<?= !empty($builder['available']) && ($builder['motor_outputs_enabled'] ?? null) === false ? '1' : '0' ?>"
         data-motor-available="<?= !empty($builder['motor_profile_available']) ? '1' : '0' ?>"
         data-expected-version="<?= (int) ($schedule['version'] ?? 0) ?>"
         data-authorize-url="<?= esc(site_url($base . '/usb/authorize-flash'), 'attr') ?>"
         data-releases-base="<?= esc(site_url($base . '/usb/releases'), 'attr') ?>"
         data-esptool-url="<?= esc(base_url('assets/vendor/esptool-js/bundle.js'), 'attr') ?>"
         data-bound-mac="<?= esc($boundMac, 'attr') ?>"
         data-flash-enabled="<?= $flashEnabled ? '1' : '0' ?>"
         aria-labelledby="usbHeading">
  <form id="bmgUsbCsrf" hidden>
    <?= csrf_field() ?>
  </form>

  <header class="card ce-card bmg-unit-intro bmg-usb-hero mb-3">
    <div class="card-body bmg-intro-body">
      <div class="bmg-intro-copy">
        <span class="bmg-eyebrow"><span class="bmg-code"><?= esc($unit['unit_code'] ?? '') ?></span> · USB commissioning</span>
        <h2 class="card-title" id="usbHeading">USB commissioning · <?= esc($unit['name'] ?? 'Drum') ?></h2>
        <p class="bmg-caption mb-0">Connect the ESP32-S3, issue or paste its token, compile the reviewed network firmware, and install — all from one screen. Motor outputs stay hard-disabled during commissioning.</p>
      </div>
      <div class="bmg-usb-hero-tags">
        <span class="ce-tag" data-usb-bound-pill>
          <span class="ce-status-dot ce-status-<?= $boundMac !== '' ? 'emerald' : 'slate' ?>" data-usb-bound-label><?= $boundMac !== '' ? 'Bound · ' . esc(strtolower($boundMac)) : 'No controller bound' ?></span>
        </span>
        <span class="ce-tag">
          <span class="ce-status-dot ce-status-<?= $flashEnabled ? 'emerald' : 'slate' ?>"><?= $flashEnabled ? 'Commissioning ready' : 'Install gated' ?></span>
        </span>
      </div>
    </div>
  </header>

  <ol class="bmg-usb-workflow" aria-label="Commissioning workflow">
    <li data-usb-step-item="1"><a class="bmg-usb-step-link" href="#usb-step-1"><span class="bmg-usb-step" aria-hidden="true">01</span><div><strong>Connect &amp; identify</strong><span data-usb-step-note="1">Select USB port &amp; confirm isolation</span></div></a></li>
    <li data-usb-step-item="2"><a class="bmg-usb-step-link" href="#usb-step-2"><span class="bmg-usb-step" aria-hidden="true">02</span><div><strong>Configure &amp; build</strong><span data-usb-step-note="2">Wi-Fi, server URL &amp; device token</span></div></a></li>
    <li data-usb-step-item="3"><a class="bmg-usb-step-link" href="#usb-step-3"><span class="bmg-usb-step" aria-hidden="true">03</span><div><strong>Install</strong><span data-usb-step-note="3">Flash &amp; verify SHA-256 readback</span></div></a></li>
    <li data-usb-step-item="4"><a class="bmg-usb-step-link" href="#usb-step-4"><span class="bmg-usb-step" aria-hidden="true">04</span><div><strong>Verify network</strong><span data-usb-step-note="4">Check live backend heartbeat</span></div></a></li>
  </ol>

  <div class="bmg-usb-layout">
    <div class="bmg-usb-main">
      <!-- STEP 1 -->
      <section class="card ce-card bmg-panel bmg-usb-step-card" id="usb-step-1" aria-labelledby="usbStep1Heading">
        <div class="card-header bmg-panel-heading">
          <h3 class="card-title" id="usbStep1Heading"><i class="bi bi-usb-plug" aria-hidden="true"></i> Select and identify</h3>
          <span class="ce-tag" data-usb-step-badge="1">Step 1 · Connection</span>
        </div>
        <div class="card-body bmg-panel-body">
          <p class="bmg-usb-port-hint mb-3" id="usbSelectHelp">
            <i class="bi bi-info-circle" aria-hidden="true"></i>
            <span>Plug USB-C into the ESP32-S3 <strong>COM / UART</strong> port (not USB-OTG) so both flashing and live serial logs work cleanly. Selecting a port grants browser access only; it does not open or reset the board.</span>
          </p>

          <label class="bmg-usb-isolation-card mb-3" for="usbIsolated">
            <input type="checkbox" class="form-check-input mt-0" id="usbIsolated" data-usb-isolated aria-describedby="usbIsolationHelp">
            <span>
              <strong class="bmg-usb-isolation-title">Motor power is physically isolated and the work area is safe</strong>
              <span id="usbIsolationHelp" class="bmg-usb-isolation-sub">Required before identifying, compiling, monitoring, or installing. A web switch or disabled schedule is not physical isolation.</span>
            </span>
          </label>

          <div class="bmg-usb-action-row mb-3">
            <button type="button" class="btn btn-primary" data-usb-select aria-describedby="usbSelectHelp"><i class="bi bi-usb-symbol me-1" aria-hidden="true"></i>Select USB port</button>
            <button type="button" class="btn btn-outline-primary" data-usb-identify disabled aria-describedby="usbIsolationHelp usbIdentifyHelp"><i class="bi bi-cpu me-1" aria-hidden="true"></i>Identify ESP32</button>
            <button type="button" class="btn btn-outline-secondary" data-usb-disconnect disabled>Release USB port</button>
          </div>

          <div class="bmg-usb-identity" aria-live="polite">
            <div class="bmg-usb-identity-head">
              <span class="bmg-eyebrow">Hardware identity</span>
              <span class="bmg-usb-id-pills" data-usb-id-pills hidden>
                <span class="bmg-usb-pill" data-usb-pill-chip></span>
                <span class="bmg-usb-pill bmg-code" data-usb-pill-mac></span>
                <span class="bmg-usb-pill" data-usb-pill-flash></span>
              </span>
            </div>
            <p data-usb-identity class="text-break mb-0">Not identified. A selected USB port is not a verified ESP32.</p>
          </div>

          <details class="bmg-usb-note-details mt-3">
            <summary>Reset safety &amp; access details</summary>
            <p id="usbIdentifyHelp" class="small text-muted mt-2 mb-1">Identification enters the bootloader and can reset the board. A separate reset-safety confirmation is required before proceeding; selecting a port is not that confirmation.</p>
            <p class="small text-muted mb-0">Configuration-admin access is required for this page. Identification and monitoring do not require a hardware-control grant; neither operation authorizes motor commands.</p>
          </details>
        </div>
      </section>

      <!-- STEP 2 -->
      <section class="card ce-card bmg-panel bmg-usb-step-card" id="usb-step-2" aria-labelledby="usbStep2Heading">
        <div class="card-header bmg-panel-heading">
          <h3 class="card-title" id="usbStep2Heading"><i class="bi bi-wifi" aria-hidden="true"></i> Wi-Fi, server &amp; device token</h3>
          <span class="ce-tag" data-usb-step-badge="2">Step 2 · Network only</span>
        </div>
        <div class="card-body bmg-panel-body">
          <div class="bmg-usb-builder-bar mb-3">
            <div class="bmg-usb-builder-copy">
              <p class="bmg-usb-builder-msg mb-1" data-setup-builder role="status"><?= esc($builder['message'] ?? 'Builder prerequisites have not been checked. Check status before building.') ?></p>
              <p class="small text-muted mb-0">Profile: <span class="bmg-code" data-setup-profile><?= esc($builder['board_profile'] ?? 'Not confirmed') ?></span> · Firmware: <span class="bmg-code" data-setup-version><?= esc($builder['firmware_version'] ?? 'Not confirmed') ?></span> · Motors hard-disabled.</p>
            </div>
            <button type="button" class="btn btn-outline-secondary btn-sm flex-shrink-0" data-setup-check><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>Check builder prerequisites</button>
          </div>

          <form data-setup-form autocomplete="off" novalidate>
            <fieldset data-setup-fields disabled>
              <div class="bmg-usb-profile-box mb-3">
                <label for="setupFirmwareProfile" class="form-label mb-1">Firmware profile</label>
                <select id="setupFirmwareProfile" class="form-select" data-setup-firmware-profile aria-describedby="setupFirmwareProfileHelp">
                  <option value="commissioning" selected>Network commissioning (<?= esc($builder['firmware_version'] ?? 'bmg-commissioning-0.1.0') ?> · motors disabled)</option>
                  <option value="motor" <?= !empty($builder['motor_profile_available']) ? '' : 'disabled' ?>>Operational motor controller (<?= esc($builder['motor_firmware_version'] ?? 'bmg-motor-1.0.0') ?> · GPIO 4/5/6, 5s countdown)</option>
                </select>
                <p id="setupFirmwareProfileHelp" class="form-text mb-0 mt-1">Choose <strong>Operational motor controller</strong> to compile motor-capable firmware for a new ESP32-S3, or keep <strong>Network commissioning</strong> to test Wi-Fi only.</p>
                <p class="small mb-0 mt-2 bmg-usb-motor-warning" data-setup-motor-warning hidden><i class="bi bi-exclamation-triangle-fill me-1" aria-hidden="true"></i>Motor outputs are <strong>ENABLED</strong> in this build (IN1=GPIO 4, IN2=GPIO 5, EN=GPIO 6, 5-second safety countdown). Keep motor power physically isolated until flashing finishes.</p>
              </div>

              <div class="bmg-usb-form-grid mb-3">
                <div>
                  <label for="setupSsid" class="form-label">Wi-Fi network name (SSID)</label>
                  <input id="setupSsid" class="form-control" data-setup-ssid maxlength="32" placeholder="2.4 GHz Wi-Fi name" required aria-describedby="setupWifiHelp">
                  <p id="setupWifiHelp" class="form-text mb-0">2.4 GHz network reachable by the ESP32 (max 32 UTF-8 bytes).</p>
                </div>
                <div>
                  <label for="setupPassword" class="form-label">Wi-Fi password</label>
                  <div class="input-group">
                    <input id="setupPassword" type="password" class="form-control" data-setup-password autocomplete="new-password" required minlength="8" maxlength="64" placeholder="8–63 characters or 64-hex PSK" aria-describedby="setupPasswordHelp">
                    <button type="button" class="btn btn-outline-secondary" data-setup-toggle-secret="password" aria-label="Show or hide Wi-Fi password" title="Show or hide password"><i class="bi bi-eye" aria-hidden="true"></i></button>
                  </div>
                  <p id="setupPasswordHelp" class="form-text mb-0">8–63 UTF-8 bytes, or a 64-character hexadecimal PSK.</p>
                </div>
              </div>

              <div class="mb-3">
                <label for="setupApi" class="form-label">Device API base URL</label>
                <input id="setupApi" type="url" class="form-control" data-setup-api required placeholder="http://192.168.x.x:8080 or https://your-host" aria-describedby="setupApiHelp">
                <p id="setupApiHelp" class="form-text mb-2">Backend address reachable from the ESP32 on Wi-Fi. Do not use <code>localhost</code> or <code>127.0.0.1</code> (those point to the ESP32 itself).</p>

                <label class="bmg-usb-inline-check" for="setupHttp">
                  <input id="setupHttp" type="checkbox" class="form-check-input mt-0" data-setup-http>
                  <span>Allow plain HTTP on my trusted LAN. I understand the device token travels unencrypted.</span>
                </label>
              </div>

              <details class="bmg-usb-note-details mb-3">
                <summary>HTTPS trust · required for HTTPS</summary>
                <label for="setupCa" class="form-label mt-2">Root CA PEM</label>
                <textarea id="setupCa" class="form-control font-monospace" rows="4" data-setup-ca spellcheck="false" aria-describedby="setupCaHelp"></textarea>
                <p id="setupCaHelp" class="form-text mb-0">For HTTPS, paste the reviewed root CA certificate that trusts the backend. There is no insecure TLS fallback. Not required for explicitly acknowledged LAN HTTP.</p>
              </details>

              <div class="bmg-usb-token-box mb-3">
                <div class="bmg-usb-token-head">
                  <label for="setupToken" class="form-label mb-0">Device token</label>
                  <button type="button" class="btn btn-outline-primary btn-sm" data-setup-issue-token>
                    <i class="bi bi-key me-1" aria-hidden="true"></i><?= $boundMac !== '' ? 'Rotate &amp; fill new token' : 'Issue &amp; fill token' ?>
                  </button>
                </div>
                <div class="input-group">
                  <input id="setupToken" type="password" class="form-control font-monospace" data-setup-token required minlength="64" maxlength="64" pattern="[0-9a-f]{64}" autocomplete="new-password" placeholder="64-character lowercase hex token" aria-describedby="setupTokenHelp">
                  <button type="button" class="btn btn-outline-secondary" data-setup-toggle-secret="token" aria-label="Show or hide device token" title="Show or hide token"><i class="bi bi-eye" aria-hidden="true"></i></button>
                  <button type="button" class="btn btn-outline-secondary" data-setup-copy-token disabled aria-label="Copy device token" title="Copy token"><i class="bi bi-clipboard" aria-hidden="true"></i></button>
                </div>
                <p class="small mb-0 mt-2 bmg-usb-token-status" data-setup-token-status role="status" aria-live="polite" hidden></p>
                <p id="setupTokenHelp" class="form-text mb-0 mt-1">Click <strong><?= $boundMac !== '' ? 'Rotate &amp; fill new token' : 'Issue &amp; fill token' ?></strong> to generate a fresh 64-character hex credential right here, or paste an existing one. You can also <a href="<?= esc(site_url($base) . '#bmg-device', 'attr') ?>" data-navigation="false">Issue a token in device registration</a>. Secrets stay in memory only and are never saved to browser storage.</p>
              </div>

              <p class="small text-danger mb-2" data-setup-validation role="alert"></p>

              <div class="bmg-usb-compile-footer">
                <button type="submit" class="btn btn-primary" data-setup-build disabled aria-describedby="setupBuildHelp">Compile reviewed network firmware</button>
                <span id="setupBuildHelp" class="small text-muted">Confirm physical isolation in Step 1 first. First compile may take ~3 minutes; keep this page open.</span>
              </div>
            </fieldset>
          </form>

          <div class="mt-3" data-setup-waiting hidden aria-hidden="true"><div class="progress"><div class="progress-bar progress-bar-striped progress-bar-animated w-100">Waiting for compiler</div></div></div>
          <p data-setup-message class="small mt-3 mb-0 bmg-usb-setup-message" role="status" aria-live="polite">No build requested.</p>
          <noscript><p class="alert alert-warning mt-3 mb-0">Guided setup requires JavaScript. Use the reviewed board profile in the local Arduino IDE instead; this form never submits credentials without JavaScript.</p></noscript>

          <details class="bmg-usb-note-details mt-3">
            <summary>Advanced · reviewed source / local Arduino IDE export</summary>
            <p class="small text-muted mt-2">This sanitized source contains no entered credentials. Editing or uploading a sketch disables guided compilation: custom edits are export-only for local review in the Arduino IDE with the reviewed board profile. Edits do not imply API compatibility or hardware approval. Export includes your exact editor contents: a local sketch you open or edit may already contain secrets, so protect its ZIP even though form credentials are not added.</p>
            <div class="d-flex flex-wrap gap-2 mb-2">
              <button type="button" class="btn btn-outline-secondary btn-sm" data-setup-source>Load / reset reviewed source</button>
              <button type="button" class="btn btn-outline-secondary btn-sm" data-setup-support>Load reviewed support files (keep local edits)</button>
              <button type="button" class="btn btn-outline-secondary btn-sm" data-setup-download disabled>Download project (.zip, no entered credentials)</button>
            </div>
            <label for="setupUpload" class="form-label">Open local .ino (browser only)</label>
            <input id="setupUpload" type="file" accept=".ino" class="form-control mb-2" data-setup-upload>
            <label for="setupEditor" class="form-label">Local source editor</label>
            <textarea id="setupEditor" rows="10" class="form-control font-monospace mb-2" data-setup-editor spellcheck="false" disabled></textarea>
            <p data-setup-source-status class="small mb-2" role="status">Reviewed source not loaded.</p>
            <p class="small text-muted mb-0">Load reviewed support files before exporting a locally opened sketch. The ZIP contains your editor source, commissioning_policy.h, a credential-free device_config.h.example and README. No form credentials are inserted into the editor or ZIP. Copy the example to device_config.h and configure it locally before compiling in the Arduino IDE with the reviewed profile.</p>
          </details>
        </div>
      </section>

      <!-- STEP 3 -->
      <section class="card ce-card bmg-panel bmg-usb-step-card" id="usb-step-3" aria-labelledby="usbStep3Heading">
        <div class="card-header bmg-panel-heading">
          <h3 class="card-title" id="usbStep3Heading"><i class="bi bi-box-arrow-in-down" aria-hidden="true"></i> Install approved firmware</h3>
          <span class="ce-tag" data-usb-step-badge="3">Step 3 · Firmware</span>
        </div>
        <div class="card-body bmg-panel-body">
          <p class="text-muted small mb-3">Only server-approved releases — including the private build you compiled in Step 2 — can be installed. Every written part is verified by SHA-256 readback.</p>

          <label class="form-label" for="usbRelease">Approved firmware release</label>
          <select id="usbRelease" class="form-select mb-3" data-usb-release aria-describedby="usbFlashHelp">
            <?php if ($releases === []): ?>
            <option value="">No approved firmware available</option>
            <?php else: ?>
            <option value="">Select approved firmware</option>
            <?php foreach ($releases as $release): ?>
            <option value="<?= esc((string) $release['id'], 'attr') ?>"><?= esc((string) $release['name']) ?> · <?= esc((string) $release['chip_family']) ?> · <?= esc((string) $release['flash_size']) ?></option>
            <?php endforeach; ?>
            <?php endif; ?>
          </select>

          <div id="usbFlashHelp" class="bmg-usb-gates mb-3">
            <div class="bmg-usb-gates-head">
              <span class="bmg-eyebrow">Install readiness checklist</span>
              <span class="small text-muted" data-usb-gate-summary>Complete all 5 items to unlock installation</span>
            </div>
            <ul class="bmg-usb-checklist" data-usb-checklist>
              <li data-usb-gate="port"><i class="bi bi-circle" aria-hidden="true"></i><span>USB serial port selected in Step 1</span></li>
              <li data-usb-gate="isolated"><i class="bi bi-circle" aria-hidden="true"></i><span>Motor power physical isolation confirmed</span></li>
              <li data-usb-gate="identity"><i class="bi bi-circle" aria-hidden="true"></i><span>ESP32-S3 (16MB) identified &amp; matches bound MAC</span></li>
              <li data-usb-gate="release"><i class="bi bi-circle" aria-hidden="true"></i><span>Approved or compiled firmware release selected</span></li>
              <li data-usb-gate="server"><i class="bi bi-<?= $flashEnabled ? 'check-circle-fill' : 'x-circle-fill' ?>" aria-hidden="true"></i><span>Server commissioning gate ready (<code>BMG_USB_FLASH_ENABLED</code> on, <code>BMG_HARDWARE_ENABLED</code> <code>false</code>, maintenance mode, schedule disabled)</span></li>
            </ul>
          </div>

          <?php if (!$flashEnabled): ?>
          <div class="alert alert-secondary bmg-empty bmg-usb-unavailable">
            <div class="bmg-usb-unavailable-heading"><i class="bi bi-lock" aria-hidden="true"></i> Installation unavailable</div>
            <?php if ($flashBlockers !== []): ?>
            <ul class="small ps-3 mb-2"><?php foreach ($flashBlockers as $blocker): ?><li><?= esc($blocker) ?></li><?php endforeach; ?></ul>
            <p class="small mb-0">Resolve these prerequisites, then reload this workspace. Building and identification do not grant installation access.</p>
            <?php else: ?>
            <p class="small mb-0">Installation prerequisites are not yet satisfied: check the commissioning permission, USB flash gate, maintenance status, disabled schedule, device binding and pending commands. Identification and receive-only monitoring remain available separately.</p>
            <?php endif; ?>
          </div>
          <?php endif; ?>

          <div class="bmg-usb-action-row mb-3">
            <button type="button" class="btn btn-primary" data-usb-flash disabled aria-describedby="usbFlashHelp"><i class="bi bi-download me-1" aria-hidden="true"></i>Install approved firmware</button>
          </div>

          <label for="usbProgress" class="form-label d-block">Installation progress</label>
          <progress id="usbProgress" class="bmg-usb-progress" data-usb-progress max="100" value="0" aria-describedby="usbProgressLabel">0%</progress>
          <p id="usbProgressLabel" data-usb-progress-label class="small text-muted mb-0" role="status">No installation started.</p>
        </div>
      </section>

      <!-- STEP 4 -->
      <section class="card ce-card bmg-panel bmg-usb-step-card" id="usb-step-4" aria-labelledby="usbStep4Heading">
        <div class="card-header bmg-panel-heading">
          <h3 class="card-title" id="usbStep4Heading"><i class="bi bi-activity" aria-hidden="true"></i> Check network reporting</h3>
          <span class="ce-tag" data-usb-step-badge="4">Step 4 · Heartbeat</span>
        </div>
        <div class="card-body bmg-panel-body">
          <p class="small mb-3">After installation finishes, keep motor power isolated, press the physical <strong>RST</strong> button on the board (nothing reboots automatically), watch the Serial Monitor connect to Wi-Fi, then check backend heartbeat below. A historical timestamp is not proof of a new heartbeat, RTC correctness, or a safe motor state.</p>
          <div class="bmg-usb-action-row">
            <button type="button" class="btn btn-outline-primary" data-setup-verify><i class="bi bi-heart-pulse me-1" aria-hidden="true"></i>Check backend heartbeat now</button>
          </div>
          <p data-setup-heartbeat class="small mt-3 mb-0 bmg-usb-heartbeat-box" role="status" aria-live="polite">No backend status received in this session.</p>
        </div>
      </section>
    </div>

    <aside class="bmg-usb-rail" aria-label="Live connection status and serial monitor">
      <section class="card ce-card bmg-usb-connection-card mb-3">
        <div class="card-body bmg-usb-connection-status">
          <div class="bmg-eyebrow"><i class="bi bi-usb-symbol" aria-hidden="true"></i> Connection status</div>
          <p class="bmg-usb-status" data-usb-status role="status" aria-live="polite" aria-atomic="true">No USB port selected. Nothing opens or resets automatically.</p>
          <p class="bmg-caption mb-0" data-usb-support role="status">Browser support has not been checked. Web Serial requires a supported desktop browser (such as Chrome or Edge), a secure context (HTTPS or localhost), and permission to access a USB serial port.</p>
          <noscript><p class="alert alert-warning mt-3 mb-0">JavaScript is required for USB commissioning. No USB operation will run without it.</p></noscript>
        </div>
      </section>

      <aside class="alert alert-warning bmg-safety-note bmg-usb-safety mb-3" role="note">
        <h3 class="h6"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> Physically isolate motor power first</h3>
        <p>Opening a port or identifying the chip can reset the controller and restart existing firmware. Always use the local physical isolation procedure.</p>
        <p class="mb-0"><strong>USB release and Stop monitor are not emergency stops.</strong> Use the physical emergency stop when needed.</p>
      </aside>

      <section class="card ce-card bmg-panel bmg-usb-monitor">
        <div class="card-header bmg-panel-heading">
          <h3 class="card-title" id="usbLogHeading"><i class="bi bi-terminal" aria-hidden="true"></i> Serial monitor</h3>
          <span class="ce-tag bmg-usb-monitor-mode">Receive only</span>
        </div>
        <div class="card-body bmg-panel-body">
          <div class="bmg-usb-terminal">
            <div class="bmg-usb-log-header">
              <span class="bmg-usb-log-title"><i class="bi bi-terminal" aria-hidden="true"></i> 115200 baud</span>
              <div class="bmg-usb-log-toolbar">
                <button type="button" class="btn btn-outline-primary btn-sm" data-usb-monitor disabled aria-describedby="usbMonitorHelp usbIsolationHelp">Start serial monitor</button>
                <button type="button" class="btn btn-outline-secondary btn-sm" data-usb-stop-monitor disabled>Stop monitor</button>
                <button type="button" class="btn btn-outline-secondary btn-sm" data-usb-clear>Clear log</button>
              </div>
            </div>
            <pre class="bmg-usb-log p-3 mb-0" data-usb-log tabindex="0" role="region" aria-labelledby="usbLogHeading" aria-describedby="usbLogPrivacy" aria-live="off"></pre>
          </div>
          <p id="usbMonitorHelp" class="small text-muted mt-2 mb-1">Opening the monitor may reset the controller. Physical isolation is required; no serial transmit controls are provided (legacy <code>s</code>/<code>r</code> commands can activate motors).</p>
          <p id="usbLogPrivacy" class="small text-muted mb-0">Logs stay local to this page and are bounded and scrollable. Redact sensitive output before sharing and clear when finished.</p>
        </div>
      </section>
    </aside>
  </div>
</section>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?>
<script src="<?= esc(base_url('assets/js/bmg-usb.js'), 'attr') ?>"></script>
<script src="<?= esc(base_url('assets/js/bmg-setup.js'), 'attr') ?>"></script>
<?= $this->endSection() ?>
