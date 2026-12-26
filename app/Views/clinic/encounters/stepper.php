<?= $this->extend('layouts/app') ?>

<?= $this->section('page_actions') ?>
<div class="ce-page-actions">
  <a href="<?= site_url('/clinic/encounters') ?>" class="btn btn-outline-secondary btn-sm">
    <i class="bi bi-arrow-left" aria-hidden="true"></i> Back to Encounters
  </a>
  <?php $referralActor = session()->get('user') ?? []; ?>
  <?php if (($referralActor['role'] ?? '') === 'superadmin' || in_array('referrals.create', $referralActor['permissions'] ?? [], true)): ?>
    <a href="<?= esc(site_url('/clinic/referrals/create?' . http_build_query(['person_id' => $encounter['patient']['id'], 'source_encounter_id' => $encounter['encounter']['id']]))) ?>"
       class="btn btn-outline-primary btn-sm"
       data-app-modal-open>
      <i class="bi bi-send" aria-hidden="true"></i> Refer to Guidance
    </a>
  <?php endif; ?>
</div>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<?php
$patient = $encounter['patient'];
$enc = $encounter['encounter'];
$vitals = $encounter['vitals'] ?? [];
$treatment = $encounter['treatment'] ?? [];
$dispensations = $encounter['dispensations'] ?? [];
$health = $healthProfile ?? [];
$previousVitals = $previousVitals ?? null;
$canSeal = $canSeal ?? true;
$canAddendum = $canAddendum ?? false;
$canCreateReferral = $canCreateReferral ?? false;
$canWriteIsolation = $canWriteIsolation ?? false;
$canWriteHealth = $canWriteHealth ?? false;
$activeIsolation = $activeIsolation ?? null;
$linkedIsolationCase = $linkedIsolationCase ?? null;
$isolationConditions = $isolationConditions ?? \App\Services\Clinic\IsolationTrackingService::CONDITIONS;
$isolationDefaultDays = $isolationDefaultDays ?? \App\Services\Clinic\IsolationTrackingService::DEFAULT_ISOLATION_DAYS;
$linkedGuidanceReferral = $linkedGuidanceReferral ?? null;
$complaintCatalog = $complaintCatalog ?? \App\Services\Clinic\EncounterService::COMPLAINT_CATALOG;
$visitCount = (int) ($encounter['patient_visit_count'] ?? 1);
$visitedRaw = (string) ($enc['visited_at'] ?? $enc['started_at'] ?? '');
$visitedManilaIso = '';
if ($visitedRaw !== '') {
    try {
        $dtUtc = new \DateTimeImmutable($visitedRaw, new \DateTimeZone('UTC'));
        $visitedManilaIso = $dtUtc->setTimezone(new \DateTimeZone('Asia/Manila'))->format('Y-m-d\TH:i');
    } catch (\Throwable) {
        $visitedManilaIso = '';
    }
}
$selectedCategory = (string) ($enc['complaint_category'] ?? '');
$selectedQualifier = (string) ($enc['complaint_qualifier'] ?? '');
if ($selectedCategory === '' && !empty($enc['chief_complaint'])) {
    $lowerCc = strtolower(trim((string) $enc['chief_complaint']));
    foreach ($complaintCatalog as $catKey => $catMeta) {
        if ($catKey !== 'other' && str_starts_with($lowerCc, strtolower($catKey))) {
            $selectedCategory = $catKey;
            break;
        }
    }
}
$dispenseOldValue = static function (string $field, string $default = ''): string {
    $value = old($field, $default, false);
    return is_string($value) || is_int($value) ? (string) $value : $default;
};
$formatPrevVital = static function (string $key) use ($previousVitals): string {
    if (!is_array($previousVitals) || !isset($previousVitals[$key]) || $previousVitals[$key] === null || $previousVitals[$key] === '') {
        return '';
    }
    if (in_array($key, ['temp_c', 'weight_kg', 'height_cm'], true) && is_numeric($previousVitals[$key])) {
        return rtrim(rtrim(number_format((float) $previousVitals[$key], 2, '.', ''), '0'), '.');
    }
    return (string) $previousVitals[$key];
};
$prevVitalsPayload = [];
$prevVitalsDateLabel = '';
if (is_array($previousVitals)) {
    foreach (['bp_systolic', 'bp_diastolic', 'pulse_bpm', 'temp_c', 'spo2_pct', 'weight_kg', 'height_cm'] as $vk) {
        $formatted = $formatPrevVital($vk);
        if ($formatted !== '') {
            $prevVitalsPayload[$vk] = $formatted;
        }
    }
    $prevRecordedRaw = (string) ($previousVitals['recorded_at'] ?? '');
    if ($prevRecordedRaw !== '') {
        try {
            $prevVitalsDateLabel = (new \DateTimeImmutable($prevRecordedRaw, new \DateTimeZone('UTC')))
                ->setTimezone(new \DateTimeZone('Asia/Manila'))
                ->format('M j, Y · g:i A');
        } catch (\Throwable) {
            $prevVitalsDateLabel = $prevRecordedRaw;
        }
    }
}
$initialVitalsJson = (string) json_encode([
    'bpSys' => $vitals['bp_systolic'] ?? null,
    'bpDia' => $vitals['bp_diastolic'] ?? null,
    'tempC' => $vitals['temp_c'] ?? null,
    'weight' => $vitals['weight_kg'] ?? null,
    'height' => $vitals['height_cm'] ?? null,
    'prevBmi' => $previousVitals['bmi'] ?? null,
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
?>

<section class="ce-encounter">
  <!-- 1. Patient Context Header -->
  <div class="ce-patient-card clinic-patient-header">
    <div class="ce-patient-top">
      <div class="ce-patient-identity">
        <?php
          $ceTenantId = (int) (session()->get('user')['branch_id'] ?? 0);
          $cePhotoUrl = synapse_person_photo_url($ceTenantId, (int) ($patient['id'] ?? 0));
          $ceInitials = strtoupper(substr((string) $patient['first_name'], 0, 1) . substr((string) $patient['last_name'], 0, 1));
        ?>
        <div class="ce-avatar" aria-hidden="true">
          <?= \App\Services\ProfileAvatar::contentHtml($cePhotoUrl, $ceInitials, $patient) ?>
        </div>
        <div style="min-width: 0;">
          <div class="ce-patient-heading">
            <h4 class="ce-patient-name"><?= esc($patient['last_name'] . ', ' . $patient['first_name']) ?></h4>
            <span class="ce-tag ce-tag-upper"><?= esc($patient['kind']) ?></span>
            <?php if (!empty($enc['status']) && $enc['status'] === 'in_progress'): ?>
              <span class="ce-status-dot ce-status-amber">In Visit</span>
            <?php else: ?>
              <span class="ce-status-dot ce-status-emerald">Closed</span>
            <?php endif; ?>
          </div>
          <div class="ce-patient-meta">
            <span>MIS ID: <strong class="ce-mono"><?= esc($patient['mis_id']) ?></strong></span>
            <?php if (!empty($studentProfile)): ?>
              <span class="ce-meta-sep" aria-hidden="true">·</span>
              <span><?= esc($studentProfile['program']) ?> (Year <?= esc($studentProfile['year_level']) ?>)</span>
            <?php elseif (!empty($employeeProfile)): ?>
              <span class="ce-meta-sep" aria-hidden="true">·</span>
              <span><?= esc($employeeProfile['department']) ?></span>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <a href="<?= site_url('/clinic/patients/' . $patient['id']) ?>" target="_blank" rel="noopener" class="btn btn-outline-secondary btn-sm flex-shrink-0">
        <i class="bi bi-file-earmark-medical" aria-hidden="true"></i> Full Chart
      </a>
    </div>

    <!-- Clinical Alert Flags Bar -->
    <div class="ce-flags-bar">
      <div class="ce-flag-cell" title="Total clinic visits on record">
        <span class="ce-flag-label"><i class="bi bi-calendar2-check" aria-hidden="true"></i> Visits</span>
        <span class="ce-flag-value ce-mono <?= $visitCount >= 3 ? 'ce-flag-value--warn' : '' ?>"><?= $visitCount ?></span>
      </div>
      <div class="ce-flag-cell">
        <span class="ce-flag-label"><i class="bi bi-droplet" aria-hidden="true"></i> Blood Type</span>
        <span class="ce-flag-value ce-mono" data-header-blood-type><?= esc(!empty($health['blood_type']) ? $health['blood_type'] : 'Unknown') ?></span>
      </div>
      <div class="ce-flag-cell ce-flag-cell--wide<?= !empty($health['allergies']) ? ' ce-flag-cell--allergy' : '' ?>" title="Known allergies" data-header-allergies-cell>
        <span class="ce-flag-label"><i class="bi bi-exclamation-triangle<?= !empty($health['allergies']) ? '-fill' : '' ?>" aria-hidden="true"></i> Allergies</span>
        <span class="ce-flag-value<?= empty($health['allergies']) ? ' text-muted fw-normal' : '' ?>" data-header-allergies><?= esc(!empty($health['allergies']) ? $health['allergies'] : 'None recorded') ?></span>
      </div>
      <?php if (!empty($activeIsolation)):
        $aiStatus = ($activeIsolation['clearance_status'] ?? '') === 'hospitalized' ? 'Hospitalized' : 'Active Isolation';
        $aiEnd = '';
        if (!empty($activeIsolation['isolation_end_date'])) {
            try {
                $aiEnd = (new \DateTimeImmutable((string) $activeIsolation['isolation_end_date'], new \DateTimeZone('Asia/Manila')))->format('M j, Y');
            } catch (\Throwable) {
                $aiEnd = (string) $activeIsolation['isolation_end_date'];
            }
        }
      ?>
        <div class="ce-flag-cell ce-flag-cell--wide ce-flag-cell--allergy" title="Patient currently has an open isolation case">
          <span class="ce-flag-label"><i class="bi bi-shield-exclamation" aria-hidden="true"></i> <?= esc($aiStatus) ?></span>
          <span class="ce-flag-value">
            <a href="<?= esc(site_url('/clinic/isolation?status=active_isolation'), 'attr') ?>" class="text-reset text-decoration-underline">
              <?= esc((string) ($activeIsolation['condition_label'] ?? 'Communicable illness')) ?><?= $aiEnd !== '' ? ' · until ' . esc($aiEnd) : '' ?>
            </a>
          </span>
        </div>
      <?php endif; ?>
      <?php if (!empty($health['chronic_conditions'])): ?>
        <div class="ce-flag-cell ce-flag-cell--wide" title="Chronic conditions">
          <span class="ce-flag-label"><i class="bi bi-heart-pulse" aria-hidden="true"></i> Chronic Conditions</span>
          <span class="ce-flag-value"><?= esc($health['chronic_conditions']) ?></span>
        </div>
      <?php endif; ?>
    </div>
  </div>

  <?php if ($enc['status'] !== 'in_progress'): ?>
    <?= view('clinic/encounters/_closed', compact('enc', 'vitals', 'treatment', 'dispensations', 'encounter', 'canAddendum', 'linkedGuidanceReferral', 'canCreateReferral', 'linkedIsolationCase', 'canWriteIsolation'), ['saveData' => false]) ?>
  <?php else: ?>
    <!-- 2. The 4-Step Consultation Stepper -->
    <div class="ce-card"
         x-data="encounterStepper(<?= esc($initialVitalsJson, 'attr') ?>)"
         data-encounter-stepper
         data-navigation-dirty="false"
         data-encounter-id="<?= (int) $enc['id'] ?>"
         data-complaint-catalog="<?= esc((string) json_encode($complaintCatalog, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), 'attr') ?>"
         data-refresh-owner="clinic.encounter.<?= (int) $enc['id'] ?>"
         data-refresh-url="<?= esc((string) current_url(true), 'attr') ?>"
         data-draft-url="<?= site_url('/clinic/encounters/' . $enc['id'] . '/draft') ?>">

      <!-- Stepper Utility & Autosave Strip -->
      <div class="ce-stepper-utility">
        <?php
          $reviewRequestedAt = (string) ($enc['review_requested_at'] ?? '');
          $reviewRequestedBy = (string) ($encounter['review_requested_by_name'] ?? $encounter['encoder_display_name'] ?? $encounter['encoder_user_name'] ?? 'Student Nurse');
          $reviewRequestedLabel = '';
          if ($reviewRequestedAt !== '') {
              try {
                  $reviewRequestedLabel = (new \DateTimeImmutable($reviewRequestedAt, new \DateTimeZone('UTC')))
                      ->setTimezone(new \DateTimeZone('Asia/Manila'))
                      ->format('M j, Y · g:i A');
              } catch (\Throwable) {
                  $reviewRequestedLabel = $reviewRequestedAt;
              }
          }
        ?>
        <?php if (empty($canSeal)): ?>
          <div class="ce-notice ce-notice-sky" role="status">
            <div class="ce-notice-body">
              <i class="bi bi-info-circle ce-notice-icon" aria-hidden="true"></i>
              <div><strong>Student Nurse / Intern Mode:</strong> You can record vitals, structured complaints, and clinical draft notes. An attending nurse or physician must finalize dispensing and seal the encounter.</div>
            </div>
          </div>
          <div class="ce-notice ce-notice-emerald" role="status" data-review-requested-banner<?= $reviewRequestedAt === '' ? ' hidden' : '' ?>>
            <div class="ce-notice-body">
              <i class="bi bi-bell-fill ce-notice-icon" aria-hidden="true"></i>
              <div><strong>Flagged for Attending Review:</strong> Sealing clinicians have been notified and can open this draft from <em>Encounters &rarr; Awaiting Attending Seal</em><?= $reviewRequestedLabel !== '' ? ' (flagged ' . esc($reviewRequestedLabel) . ')' : '' ?>.</div>
            </div>
          </div>
        <?php elseif ($reviewRequestedAt !== ''): ?>
          <div class="ce-notice ce-notice-amber" role="status">
            <div class="ce-notice-body">
              <i class="bi bi-person-check-fill ce-notice-icon" aria-hidden="true"></i>
              <div><strong>Intern Draft Ready for Attending Review:</strong> Encoded by <?= esc($reviewRequestedBy) ?><?= $reviewRequestedLabel !== '' ? ' · flagged ' . esc($reviewRequestedLabel) : '' ?>. Review Steps 1–2, dispense medicine on Step 3 if needed, and seal on Step 4.</div>
            </div>
          </div>
        <?php endif; ?>

        <div data-local-backup-banner hidden>
          <div class="ce-notice ce-notice-amber">
            <div class="ce-notice-body">
              <i class="bi bi-cloud-arrow-up ce-notice-icon" aria-hidden="true"></i>
              <span>Unsaved local draft recovered from browser backup.</span>
            </div>
            <button type="button" class="btn btn-outline-secondary btn-sm flex-shrink-0" data-discard-local-backup>Dismiss</button>
          </div>
        </div>

        <div class="ce-save-bar">
          <div class="ce-save-left">
            <span class="ce-save-indicator">
              <span role="status" aria-live="polite" data-encounter-save-status>Saved</span>
            </span>
            <button type="button" class="btn btn-outline-primary btn-sm" data-save-draft hidden>Retry saving draft</button>
            <a href="<?= site_url('/clinic/encounters/' . $enc['id']) ?>" target="_blank" rel="noopener" class="ce-review-link" data-review-completion hidden>Check saved encounter in a new tab</a>
          </div>
          <p class="ce-save-hint">All consultation sections are on one page—skip any optional section that does not apply. Clinical entries auto-save; medicine dispensing always requires confirmation.</p>
        </div>
      </div>

      <!-- Quick Section Navigation Bar -->
      <nav class="ce-stepper-track ce-section-jumpbar" aria-label="Jump to consultation section">
        <ul class="nav ce-stepper-tabs clinic-stepper-tabs">
          <li class="nav-item">
            <a class="nav-link" href="#step-triage">
              <span class="ce-step-num" aria-hidden="true">01</span>
              <i class="bi bi-heart-pulse" aria-hidden="true"></i>
              <span>Triage &amp; Vitals</span>
            </a>
          </li>
          <li class="nav-item">
            <a class="nav-link" href="#step-assessment">
              <span class="ce-step-num" aria-hidden="true">02</span>
              <i class="bi bi-clipboard2-pulse" aria-hidden="true"></i>
              <span>Assessment &amp; Plan</span>
            </a>
          </li>
          <li class="nav-item">
            <a class="nav-link" href="#step-dispense">
              <span class="ce-step-num" aria-hidden="true">03</span>
              <i class="bi bi-capsule" aria-hidden="true"></i>
              <span>Medicine &amp; Dispensing</span>
            </a>
          </li>
          <li class="nav-item">
            <a class="nav-link" href="#step-outcome">
              <span class="ce-step-num" aria-hidden="true">04</span>
              <i class="bi bi-check2-circle" aria-hidden="true"></i>
              <span>Outcome &amp; Finish</span>
            </a>
          </li>
        </ul>
      </nav>

      <div class="ce-stepper-body ce-single-page-body">

        <!-- SECTION 01: TRIAGE & VITALS -->
        <section class="ce-section-card" id="step-triage" aria-labelledby="heading-step-triage">
          <header class="ce-section-card-head">
            <span class="ce-section-badge" aria-hidden="true">01</span>
            <div>
              <h2 class="ce-section-card-title" id="heading-step-triage">Triage &amp; Vitals</h2>
              <p class="ce-section-card-sub mb-0">Optional—skip if no vital signs were taken for this visit.</p>
            </div>
          </header>
          <form action="<?= site_url('/clinic/encounters/' . $enc['id'] . '/vitals') ?>" method="POST" data-clinical-form>
            <?= csrf_field() ?>

            <div class="ce-visit-time-band">
              <div>
                <label for="visitedAtDisplay" class="form-label">Actual Visit Date &amp; Time <span class="text-muted fw-normal">(Asia/Manila)</span></label>
                <input type="text"
                       class="form-control ce-mono"
                       id="visitedAtDisplay"
                       data-datetimepicker
                       data-target="#visited_at_iso"
                       placeholder="MM/DD/YYYY hh:mm AM/PM">
                <input type="hidden" name="visited_at" id="visited_at_iso" value="<?= esc($visitedManilaIso) ?>">
              </div>
              <div class="form-text m-0">
                Adjust only when encoding a paper/brownout backlog visit from an earlier hour or date. Current school year: <strong class="ce-mono"><?= esc($schoolYear ?? '') ?></strong>.
              </div>
            </div>

            <?php if ($prevVitalsPayload !== []): ?>
              <div class="ce-prev-vitals-bar" data-prev-vitals="<?= esc((string) json_encode($prevVitalsPayload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), 'attr') ?>">
                <div class="ce-prev-vitals-copy">
                  <i class="bi bi-clock-history" aria-hidden="true"></i>
                  <span>Last recorded vitals<?= $prevVitalsDateLabel !== '' ? ' (' . esc($prevVitalsDateLabel) . ')' : '' ?> shown in grey — type any updated reading, or reuse below.</span>
                </div>
                <div class="ce-prev-vitals-actions">
                  <?php if (isset($prevVitalsPayload['weight_kg']) || isset($prevVitalsPayload['height_cm'])): ?>
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-fill-prev-vitals="anthropometrics">Reuse Height &amp; Weight</button>
                  <?php endif; ?>
                  <button type="button" class="btn btn-outline-secondary btn-sm" data-fill-prev-vitals="all">Copy All from Last Visit</button>
                </div>
              </div>
            <?php endif; ?>

            <div class="ce-vitals-input-grid">
              <div class="ce-vital-field">
                <label for="vital_bp_systolic" class="form-label">Systolic BP (mmHg)</label>
                <input type="number"
                       id="vital_bp_systolic"
                       name="bp_systolic" min="30" max="300" step="1"
                       class="form-control"
                       placeholder="<?= esc($formatPrevVital('bp_systolic'), 'attr') ?>"
                       x-model.number="bpSys"
                       value="<?= esc($vitals['bp_systolic'] ?? '') ?>">
                <span x-show="bpSys >= 140" class="ce-vital-flag ce-vital-flag--crimson">High BP Warning</span>
              </div>

              <div class="ce-vital-field">
                <label for="vital_bp_diastolic" class="form-label">Diastolic BP (mmHg)</label>
                <input type="number"
                       id="vital_bp_diastolic"
                       name="bp_diastolic" min="10" max="200" step="1"
                       class="form-control"
                       placeholder="<?= esc($formatPrevVital('bp_diastolic'), 'attr') ?>"
                       x-model.number="bpDia"
                       value="<?= esc($vitals['bp_diastolic'] ?? '') ?>">
              </div>

              <div class="ce-vital-field">
                <label for="vital_pulse_bpm" class="form-label">Pulse Rate (bpm)</label>
                <input type="number"
                       id="vital_pulse_bpm"
                       name="pulse_bpm" min="20" max="300" step="1"
                       class="form-control"
                       placeholder="<?= esc($formatPrevVital('pulse_bpm'), 'attr') ?>"
                       value="<?= esc($vitals['pulse_bpm'] ?? '') ?>">
              </div>

              <div class="ce-vital-field">
                <label for="vital_temp_c" class="form-label">Temperature (°C)</label>
                <input type="number"
                       id="vital_temp_c"
                       step="0.1"
                       name="temp_c" min="25" max="45"
                       class="form-control"
                       placeholder="<?= esc($formatPrevVital('temp_c'), 'attr') ?>"
                       x-model.number="tempC"
                       value="<?= esc($vitals['temp_c'] ?? '') ?>">
                <span x-show="tempC >= 37.8" class="ce-vital-flag ce-vital-flag--amber">Fever</span>
              </div>

              <div class="ce-vital-field">
                <label for="vital_spo2_pct" class="form-label">SpO2 (%)</label>
                <input type="number"
                       id="vital_spo2_pct"
                       name="spo2_pct" min="0" max="100" step="1"
                       class="form-control"
                       placeholder="<?= esc($formatPrevVital('spo2_pct'), 'attr') ?>"
                       value="<?= esc($vitals['spo2_pct'] ?? '') ?>">
              </div>

              <div class="ce-vital-field">
                <label for="vital_weight_kg" class="form-label">Weight (kg)</label>
                <input type="number"
                       id="vital_weight_kg"
                       step="0.1"
                       name="weight_kg" min="0.1" max="500"
                       class="form-control"
                       placeholder="<?= esc($formatPrevVital('weight_kg'), 'attr') ?>"
                       x-model.number="weight"
                       value="<?= esc($vitals['weight_kg'] ?? '') ?>">
              </div>

              <div class="ce-vital-field">
                <label for="vital_height_cm" class="form-label">Height (cm)</label>
                <input type="number"
                       id="vital_height_cm"
                       step="0.1"
                       name="height_cm" min="10" max="300"
                       class="form-control"
                       placeholder="<?= esc($formatPrevVital('height_cm'), 'attr') ?>"
                       x-model.number="height"
                       value="<?= esc($vitals['height_cm'] ?? '') ?>">
              </div>

              <div>
                <div class="form-label">Body Mass Index (BMI)</div>
                <div class="ce-bmi-box">
                  <span class="ce-bmi-val" :class="(!calcBmi() && <?= !empty($vitals['bmi']) ? 'false' : 'true' ?> && prevBmi) ? 'ce-bmi-val--muted' : ''" x-text="calcBmi() || '<?= esc($vitals['bmi'] ?? '', 'js') ?>' || prevBmi || '—'"></span>
                  <span class="badge ce-bmi-tag" :class="bmiBadgeClass()" x-show="calcBmi()" x-text="bmiCategory()"></span>
                  <span class="badge ce-bmi-tag" x-show="!calcBmi() && <?= !empty($vitals['bmi']) ? 'false' : 'true' ?> && prevBmi">Last visit</span>
                </div>
              </div>
            </div>

            <div class="ce-baseline-health-band">
              <div>
                <label for="vital_blood_type" class="form-label">Blood Type</label>
                <select id="vital_blood_type" name="blood_type" class="form-select"<?= empty($canWriteHealth) ? ' disabled' : '' ?>>
                  <option value="">Unknown</option>
                  <?php foreach (\App\Services\Clinic\EncounterService::VALID_BLOOD_TYPES as $bt): ?>
                    <option value="<?= esc($bt, 'attr') ?>" <?= (($health['blood_type'] ?? '') === $bt) ? 'selected' : '' ?>><?= esc($bt) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div>
                <label for="vital_allergies" class="form-label">Drug &amp; Food Allergies</label>
                <input type="text"
                       id="vital_allergies"
                       name="allergies"
                       maxlength="1000"
                       class="form-control"
                       placeholder=""
                       value="<?= esc($health['allergies'] ?? '') ?>"<?= empty($canWriteHealth) ? ' disabled' : '' ?>>
              </div>
              <div class="form-text m-0 ce-baseline-health-note">
                <?php if (!empty($canWriteHealth)): ?>
                  Synced with the patient's chart and Student / Employee profile card.
                <?php else: ?>
                  Baseline profile is read-only in intern mode; attending clinic staff can update Blood Type and Allergies.
                <?php endif; ?>
              </div>
            </div>
          </form>
        </section>

        <!-- SECTION 02: ASSESSMENT & PLAN -->
        <section class="ce-section-card" id="step-assessment" aria-labelledby="heading-step-assessment">
          <header class="ce-section-card-head">
            <span class="ce-section-badge" aria-hidden="true">02</span>
            <div>
              <h2 class="ce-section-card-title" id="heading-step-assessment">Assessment &amp; Plan</h2>
              <p class="ce-section-card-sub mb-0">Optional for vitals-only or medicine-only visits—fill in what applies.</p>
            </div>
          </header>
          <form action="<?= site_url('/clinic/encounters/' . $enc['id'] . '/assessment') ?>" method="POST" data-clinical-form>
            <?= csrf_field() ?>

            <div class="row g-3 mb-3">
              <div class="col-md-4">
                <label for="complaint_category" class="form-label">Structured Complaint Category</label>
                <select name="complaint_category" id="complaint_category" class="form-select" data-complaint-category>
                  <option value="">-- Select category --</option>
                  <?php foreach ($complaintCatalog as $catKey => $catMeta): ?>
                    <option value="<?= esc($catKey) ?>" <?= $selectedCategory === $catKey ? 'selected' : '' ?>><?= esc($catMeta['label']) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="col-md-4">
                <label for="complaint_qualifier" class="form-label">Body Location / Qualifier</label>
                <?php $initialQualifiers = $selectedCategory !== '' && isset($complaintCatalog[$selectedCategory]['qualifiers']) ? $complaintCatalog[$selectedCategory]['qualifiers'] : []; ?>
                <select name="complaint_qualifier" id="complaint_qualifier" class="form-select" data-complaint-qualifier data-initial-value="<?= esc($selectedQualifier) ?>">
                  <option value="">-- Optional qualifier --</option>
                  <?php foreach ($initialQualifiers as $qOpt): ?>
                    <option value="<?= esc($qOpt) ?>" <?= $selectedQualifier === $qOpt ? 'selected' : '' ?>><?= esc($qOpt) ?></option>
                  <?php endforeach; ?>
                  <?php if ($selectedQualifier !== '' && !in_array($selectedQualifier, $initialQualifiers, true)): ?>
                    <option value="<?= esc($selectedQualifier) ?>" selected><?= esc($selectedQualifier) ?></option>
                  <?php endif; ?>
                </select>
              </div>
              <div class="col-md-4">
                <label for="chief_complaint" class="form-label">Chief Complaint / Specifics <span class="text-muted fw-normal">(Optional)</span></label>
                <input type="text"
                       name="chief_complaint" maxlength="255"
                       id="chief_complaint"
                       class="form-control"
                       placeholder="e.g. Fever, headache, vitals check, medicine request"
                       value="<?= esc($enc['chief_complaint'] ?? '') ?>"
                       data-chief-complaint-input>
              </div>
            </div>

            <div class="mb-3">
              <label for="assessment_notes" class="form-label">Clinical Examination &amp; Subjective Notes</label>
              <textarea name="assessment_notes" maxlength="10000"
                        id="assessment_notes"
                        rows="4"
                        class="form-control"
                        placeholder="Enter physical observations, symptom duration, history..."><?= esc($enc['assessment_notes'] ?? '') ?></textarea>
            </div>

            <div class="row g-3">
              <div class="col-md-6">
                <label for="diagnosis" class="form-label">Clinical Diagnosis / Impression</label>
                <input type="text"
                       name="diagnosis" maxlength="255"
                       id="diagnosis"
                       class="form-control"
                       placeholder="e.g. Upper Respiratory Tract Infection (URTI), Tension Headache"
                       value="<?= esc($treatment['diagnosis'] ?? '') ?>">
              </div>

              <div class="col-md-6">
                <label for="services_rendered" class="form-label">Services / Procedures Rendered</label>
                <input type="text"
                       name="services_rendered" maxlength="10000"
                       id="services_rendered"
                       class="form-control"
                       placeholder="e.g. Wound dressing, ice pack application, vitals check"
                       value="<?= esc($treatment['services_rendered'] ?? '') ?>">
              </div>

              <div class="col-12">
                <label for="treatment_plan" class="form-label">Treatment Plan &amp; Non-Pharmacological Advice</label>
                <textarea name="treatment_plan" maxlength="10000"
                          id="treatment_plan"
                          rows="3"
                          class="form-control"
                          placeholder="Bed rest, increase fluid intake, avoid heavy lifting..."><?= esc($treatment['treatment_plan'] ?? '') ?></textarea>
              </div>
            </div>
          </form>
        </section>

        <!-- SECTION 03: MEDICINE & FEFO DISPENSING -->
        <section class="ce-section-card" id="step-dispense" aria-labelledby="heading-step-dispense">
          <header class="ce-section-card-head">
            <span class="ce-section-badge" aria-hidden="true">03</span>
            <div>
              <h2 class="ce-section-card-title" id="heading-step-dispense">Medicine &amp; Dispensing</h2>
              <p class="ce-section-card-sub mb-0">Optional—skip if no medicine is issued. Dispensing here automatically links the medicine to this patient for inventory audit.</p>
            </div>
          </header>
          <div class="row g-4">
            <!-- Dispensed items list -->
            <div class="col-lg-7">
              <h6 class="ce-section-heading">
                <i class="bi bi-card-checklist" aria-hidden="true"></i> Medicines Dispensed for this Visit
              </h6>
              <div class="ce-dispense-table-wrap" data-refresh-region="dispensed-items">
                <div class="table-responsive">
                  <table class="table table-hover align-middle ce-table ce-table-mobile" data-mobile-cards="false">
                    <thead>
                      <tr>
                        <th>Medicine</th>
                        <th>Batch / Expiry</th>
                        <th>Quantity</th>
                        <th>Directions</th>
                      </tr>
                    </thead>
                    <tbody>
                      <?php if (empty($dispensations)): ?>
                        <tr>
                          <td colspan="4" class="ce-empty-row">
                            <i class="bi bi-capsule" aria-hidden="true"></i>
                            No medicines dispensed yet for this encounter.
                          </td>
                        </tr>
                      <?php else: ?>
                        <?php foreach ($dispensations as $d): ?>
                          <tr>
                            <td data-label="Medicine">
                              <div class="ce-disp-med-name">
                                <span><?= esc($d['medicine_name']) ?></span>
                                <span class="badge ce-strength-tag"><?= esc($d['strength']) ?></span>
                              </div>
                            </td>
                            <td data-label="Batch / Expiry">
                              <div class="ce-disp-meta">Lot: <?= esc($d['batch_number']) ?></div>
                              <div class="ce-disp-meta">Exp: <?= date('M j, Y', strtotime((string) $d['expiration_date'])) ?></div>
                              <?php if (!empty($d['snapshot_reconstructed'])): ?>
                                <span class="ce-disp-legacy">Legacy description reconstructed at inventory cutover</span>
                              <?php endif; ?>
                            </td>
                            <td data-label="Quantity">
                              <div class="ce-disp-qty"><?= esc($d['quantity']) ?> <?= esc($d['unit_of_measure']) ?></div>
                              <?php if (!empty($d['reversed_by_operation_id'])): ?>
                                <span class="badge ce-corrected-tag">Corrected: <?= $d['correction_mode'] === 'restore_unissued' ? 'unissued units restored' : 'stock unchanged' ?></span>
                              <?php endif; ?>
                            </td>
                            <td data-label="Directions" class="text-muted">
                              <?= esc($d['instructions'] ?? 'As directed') ?>
                            </td>
                          </tr>
                        <?php endforeach; ?>
                      <?php endif; ?>
                    </tbody>
                  </table>
                </div>
              </div>
            </div>

            <!-- Dispense new item form -->
            <div class="col-lg-5" data-refresh-region="dispense-form">
              <?php if (!empty($canDispense) && $enc['status'] === 'in_progress'): ?>
                <div class="ce-dispense-panel">
                  <h6 class="ce-section-heading">
                    <i class="bi bi-plus-circle" aria-hidden="true"></i> Dispense from Stock (FEFO)
                  </h6>
                  <form action="<?= site_url('/clinic/encounters/' . $enc['id'] . '/dispense') ?>" method="POST"
                        data-confirm="Dispense the selected quantity? Usable stock will be deducted and this action recorded. Patient returns must not be restocked."
                        data-confirm-title="Confirm dispensing"
                        data-confirm-label="Dispense medicine"
                        data-confirm-tone="primary">
                    <?= csrf_field() ?>
                    <input type="hidden" name="idempotency_key" value="<?= esc($dispenseKey) ?>">

                    <?php
                      $todayManila = \App\Services\Scheduling\SchedulingClock::today();
                      $inStockGroups = [];
                      $outOfStockMeds = [];
                      foreach ($availableMedicines as $med) {
                          $usable = (int) ($med['usable_stock'] ?? 0);
                          if ($usable <= 0) {
                              $outOfStockMeds[] = $med;
                              continue;
                          }
                          $cat = trim((string) ($med['category'] ?? ''));
                          $catKey = $cat !== '' ? $cat : 'General';
                          $inStockGroups[$catKey][] = $med;
                      }
                      if (count($inStockGroups) > 1) {
                          ksort($inStockGroups, SORT_NATURAL | SORT_FLAG_CASE);
                      }
                      $renderMedOption = static function (array $med, string $catLabel) use ($dispenseOldValue, $todayManila): void {
                          $usable = (int) ($med['usable_stock'] ?? 0);
                          $expiredStock = (int) ($med['expired_stock'] ?? 0);
                          $quarantinedStock = (int) ($med['quarantined_stock'] ?? 0);
                          $rawExpiry = (string) ($med['next_expiration_date'] ?? $med['next_expiry'] ?? '');
                          $nextExp = $rawExpiry !== '' ? date('M j, Y', strtotime($rawExpiry)) : null;
                          $expDays = $rawExpiry !== '' ? (int) ((strtotime($rawExpiry) - strtotime($todayManila)) / 86400) : null;
                          $blockedParts = [];
                          if ($usable <= 0) {
                              if ($expiredStock > 0) {
                                  $blockedParts[] = $expiredStock . ' expired';
                              }
                              if ($quarantinedStock > 0) {
                                  $blockedParts[] = $quarantinedStock . ' quarantined';
                              }
                              $stockText = 'OUT OF STOCK' . ($blockedParts !== [] ? ' (' . implode(', ', $blockedParts) . ')' : '');
                          } else {
                              $stockText = 'Usable: ' . $usable . ' ' . $med['unit_of_measure'];
                          }
                          $expiringSoon = $usable > 0 && $nextExp !== null && $expDays !== null && $expDays <= 90;
                          $expText = $usable > 0 && $nextExp !== null ? ($expiringSoon ? ' · Expiring ' . $nextExp : ' · Exp ' . $nextExp) : '';

                          $name = trim((string) ($med['name'] ?? ''));
                          $genericName = trim((string) ($med['generic_name'] ?? ''));
                          $strength = trim((string) ($med['strength'] ?? ''));
                          $dosageForm = trim((string) ($med['dosage_form'] ?? ''));
                          $dosageFormLabel = $dosageForm !== '' ? ucfirst(strtolower($dosageForm)) : '';
                          $displayTitle = ($strength !== '' && stripos($name, $strength) === false) ? ($name . ' ' . $strength) : $name;
                          $displaySub = '';
                          if ($genericName !== '' && strcasecmp($genericName, $name) !== 0) {
                              $displaySub = $genericName;
                              if ($strength !== '' && stripos($genericName, $strength) === false && stripos($displayTitle, $strength) === false) {
                                  $displaySub .= ' ' . $strength;
                              }
                          }
                          $unit = trim((string) ($med['unit_of_measure'] ?? 'unit'));
                          $unitDisplay = ($usable === 1 || str_ends_with(strtolower($unit), 's')) ? $unit : $unit . 's';
                          $minStock = max(5, (int) ($med['minimum_stock_level'] ?? 0));
                          if ($usable <= 0) {
                              $badgeText = 'Out of stock';
                              $badgeTone = 'danger';
                          } elseif ($usable <= $minStock) {
                              $badgeText = $usable . ' ' . $unitDisplay;
                              $badgeTone = 'warn';
                          } else {
                              $badgeText = $usable . ' ' . $unitDisplay;
                              $badgeTone = 'ok';
                          }
                          $metaText = '';
                          $metaTone = 'muted';
                          if ($usable > 0 && $nextExp !== null) {
                              $metaText = $expiringSoon ? 'Expiring ' . $nextExp : 'Exp ' . $nextExp;
                              $metaTone = $expiringSoon ? 'warn' : 'muted';
                          } elseif ($usable <= 0 && $blockedParts !== []) {
                              $metaText = implode(' · ', $blockedParts);
                              $metaTone = 'danger';
                          }
                          $searchText = trim($name . ' ' . $genericName . ' ' . $strength . ' ' . $dosageForm . ' ' . $catLabel);
                          ?>
                          <option value="<?= (int) $med['id'] ?>"
                                  <?= $usable <= 0 ? 'disabled' : '' ?>
                                  <?= $dispenseOldValue('medicine_id') === (string) $med['id'] ? 'selected' : '' ?>
                                  data-bd-title="<?= esc($displayTitle) ?>"
                                  data-bd-form="<?= esc($dosageFormLabel) ?>"
                                  data-bd-sub="<?= esc($displaySub) ?>"
                                  data-bd-badge="<?= esc($badgeText) ?>"
                                  data-bd-badge-tone="<?= esc($badgeTone) ?>"
                                  data-bd-meta="<?= esc($metaText) ?>"
                                  data-bd-meta-tone="<?= esc($metaTone) ?>"
                                  data-bd-search="<?= esc($searchText) ?>"
                                  data-usable="<?= $usable ?>"
                                  data-unit="<?= esc($unit) ?>"
                                  data-unit-display="<?= esc($unitDisplay) ?>"
                                  data-expiry="<?= esc((string) ($nextExp ?? '')) ?>"
                                  data-expiring-soon="<?= $expiringSoon ? '1' : '0' ?>"
                                  data-category="<?= esc($catLabel) ?>">
                            <?= esc($med['name']) ?> (<?= esc($med['generic_name']) ?> <?= esc($med['strength']) ?>) — <?= esc($stockText . $expText) ?>
                          </option>
                          <?php
                      };
                    ?>

                    <div class="mb-3">
                      <label for="medicine_id" class="form-label">Select Medicine</label>
                      <select name="medicine_id"
                              id="medicine_id"
                              class="form-select"
                              data-searchable="true"
                              data-search-placeholder="Search brand, generic, or category…"
                              data-bd-rich-menu
                              required>
                        <option value="">-- Choose Medicine --</option>
                        <?php foreach ($inStockGroups as $catLabel => $groupMeds): ?>
                          <optgroup label="<?= esc($catLabel) ?>">
                            <?php foreach ($groupMeds as $med): ?>
                              <?php $renderMedOption($med, $catLabel); ?>
                            <?php endforeach; ?>
                          </optgroup>
                        <?php endforeach; ?>
                        <?php if ($outOfStockMeds !== []): ?>
                          <optgroup label="Out of Stock / Unavailable">
                            <?php foreach ($outOfStockMeds as $med): ?>
                              <?php $renderMedOption($med, 'Out of Stock / Unavailable'); ?>
                            <?php endforeach; ?>
                          </optgroup>
                        <?php endif; ?>
                      </select>
                      <div class="ce-dispense-selected-bar" data-dispense-selected-bar hidden>
                        <div class="ce-dispense-selected-stock" data-dispense-selected-stock></div>
                        <div class="ce-dispense-selected-exp" data-dispense-selected-exp></div>
                      </div>
                      <div class="form-text">Only usable stock is shown. Whole stock units are allocated from active, unexpired batches in earliest-expiry order. No fractional dosing or pack conversion is performed.</div>
                    </div>

                    <div class="mb-3">
                      <div class="ce-qty-label-row">
                        <label for="quantity" class="form-label mb-0">Quantity to Dispense</label>
                        <span class="ce-qty-stock-hint" data-dispense-qty-hint hidden></span>
                      </div>
                      <input type="number" name="quantity" id="quantity" class="form-control ce-mono" min="1" max="1000000" step="1" value="<?= esc($dispenseOldValue('quantity', '1')) ?>" required>
                      <div class="invalid-feedback" data-dispense-qty-error role="alert"></div>
                    </div>

                    <div class="mb-3">
                      <label for="instructions" class="form-label">Usage Instructions / Dosage</label>
                      <input type="text"
                             name="instructions"
                             id="instructions"
                             class="form-control"
                             maxlength="255"
                             value="<?= esc($dispenseOldValue('instructions')) ?>"
                             placeholder="Enter the clinician’s usage instructions">
                    </div>

                    <div class="ce-dispense-feedback" data-dispense-feedback role="alert" aria-live="assertive" hidden>
                      <i class="bi bi-exclamation-triangle-fill ce-dispense-feedback-icon" aria-hidden="true"></i>
                      <span class="ce-dispense-feedback-text" data-dispense-feedback-text></span>
                    </div>

                    <button type="submit" class="btn btn-primary w-100" data-dispense-submit>
                      <i class="bi bi-box-seam" aria-hidden="true"></i> Dispense &amp; Deduct Inventory
                    </button>
                  </form>
                </div>
              <?php else: ?>
                <div class="alert ce-notice" data-banner-dismiss="off" role="status">
                  <div class="ce-notice-body">
                    <i class="bi bi-lock ce-notice-icon" aria-hidden="true"></i>
                    <?php if (isset($inventoryInstalled) && !$inventoryInstalled): ?>
                      <span>Medicine inventory setup is pending. Dispensing is unavailable until an administrator completes the inventory migration.</span>
                    <?php else: ?>
                      <span>Dispensing is unavailable. The encounter must be open and your active account must have inventory write access.</span>
                    <?php endif; ?>
                  </div>
                </div>
              <?php endif; ?>
            </div>
          </div>

          <div class="ce-step-footer">
            <button type="button" class="btn btn-outline-secondary btn-sm" data-discard-medicine>Discard unfinished medicine entry</button>
          </div>
        </section>

        <!-- SECTION 04: OUTCOME, REFERRAL & FINISH -->
        <section class="ce-section-card" id="step-outcome" aria-labelledby="heading-step-outcome">
          <header class="ce-section-card-head">
            <span class="ce-section-badge" aria-hidden="true">04</span>
            <div>
              <h2 class="ce-section-card-title" id="heading-step-outcome">Outcome, Referral &amp; Finish</h2>
              <p class="ce-section-card-sub mb-0">Choose the visit disposition, attach an optional Guidance referral, and seal this visit.</p>
            </div>
          </header>
          <form action="<?= site_url('/clinic/encounters/' . $enc['id'] . '/complete') ?>" method="POST" data-clinical-form data-complete-encounter
                data-confirm="Save your clinical entries and permanently seal this encounter? Once sealed, it becomes read-only and later updates must be appended as addenda."
                data-confirm-title="Seal clinical encounter"
                data-confirm-label="Save & seal encounter"
                data-confirm-tone="success">
            <?= csrf_field() ?>

            <div class="row g-3 mb-4">
              <div class="col-md-6">
                <label for="disposition" class="form-label">Final Disposition / Outcome</label>
                <select name="disposition" id="disposition" class="form-select" required>
                  <option value="discharged" <?= ($enc['disposition'] === 'discharged') ? 'selected' : '' ?>>Discharged (Back to Class / Work)</option>
                  <option value="sent_home" <?= ($enc['disposition'] === 'sent_home') ? 'selected' : '' ?>>Sent Home (Rest Advised)</option>
                  <option value="sent_home_isolation" <?= ($enc['disposition'] === 'sent_home_isolation') ? 'selected' : '' ?>>Sent Home / Isolation (Communicable)</option>
                  <option value="referred_to_guidance" <?= ($enc['disposition'] === 'referred_to_guidance') ? 'selected' : '' ?>>Refer to Guidance &amp; Counseling</option>
                  <option value="admitted" <?= ($enc['disposition'] === 'admitted') ? 'selected' : '' ?>>Admitted to Clinic Bed</option>
                  <option value="referred_to_hospital" <?= ($enc['disposition'] === 'referred_to_hospital') ? 'selected' : '' ?>>Hospital Transfer</option>
                </select>
              </div>

              <div class="col-md-6">
                <label for="follow_up_date" class="form-label">Recommended Follow-up Date (Optional)</label>
                <input type="text"
                       class="form-control ce-mono"
                       id="follow_up_date"
                       data-datepicker
                       data-target="#follow_up_date_iso"
                       data-min="today"
                       placeholder="Select follow-up date"
                       value="">
                <input type="hidden" name="follow_up_date" id="follow_up_date_iso" value="<?= esc($enc['follow_up_date'] ?? '') ?>">
              </div>

              <div class="col-12">
                <label for="disposition_notes" class="form-label">Discharge / Transfer Notes</label>
                <textarea name="disposition_notes" maxlength="10000"
                          id="disposition_notes"
                          rows="3"
                          class="form-control"
                          placeholder="Notes on student condition upon discharge or guidance referral context..."><?= esc($enc['disposition_notes'] ?? '') ?></textarea>
              </div>
            </div>

            <?php
            $isIsolationDisposition = ($enc['disposition'] ?? '') === 'sent_home_isolation';
            $todayIsoManila = \App\Services\Scheduling\SchedulingClock::today();
            $qualLower = strtolower($selectedQualifier);
            $suggestedCondition = 'influenza';
            if (str_contains($qualLower, 'chickenpox') || str_contains($qualLower, 'varicella')) {
                $suggestedCondition = 'chickenpox';
            } elseif (str_contains($qualLower, 'measles')) {
                $suggestedCondition = 'measles';
            } elseif (str_contains($qualLower, 'dengue')) {
                $suggestedCondition = 'dengue';
            } elseif (str_contains($qualLower, 'covid')) {
                $suggestedCondition = 'covid19';
            } elseif (str_contains($qualLower, 'ptb') || str_contains($qualLower, 'tuberculosis')) {
                $suggestedCondition = 'ptb';
            } elseif (str_contains($qualLower, 'mumps')) {
                $suggestedCondition = 'mumps';
            }
            $suggestedDays = (int) ($isolationDefaultDays[$suggestedCondition] ?? 5);
            ?>
            <div class="mb-4" data-isolation-handoff-panel<?= $isIsolationDisposition ? '' : ' hidden' ?>>
              <?php if (!empty($linkedIsolationCase)): ?>
                <div class="ce-notice ce-notice-sky">
                  <div class="ce-notice-body">
                    <i class="bi bi-shield-check ce-notice-icon" aria-hidden="true"></i>
                    <div>
                      An isolation case (<strong><?= esc((string) ($isolationConditions[$linkedIsolationCase['condition_code'] ?? ''] ?? 'Communicable Illness')) ?></strong>) is already linked to this encounter. Sealing will not create a duplicate.
                    </div>
                  </div>
                </div>
              <?php elseif (!empty($canWriteIsolation)): ?>
                <div class="p-3 border rounded bg-body-tertiary"
                     data-isolation-handoff-fields
                     data-default-days="<?= esc((string) json_encode($isolationDefaultDays, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), 'attr') ?>">
                  <div class="d-flex align-items-center justify-content-between gap-2 mb-2">
                    <h3 class="h6 mb-0"><i class="bi bi-shield-exclamation me-1 text-danger" aria-hidden="true"></i> Isolation &amp; Outbreak Case Handoff</h3>
                  </div>
                  <p class="small text-muted mb-3">Completing this encounter logs a linked communicable isolation case directly on the Isolation &amp; Outbreaks calendar.</p>
                  <div class="row g-3">
                    <div class="col-md-6">
                      <label for="isolation_condition_code" class="form-label">Communicable Condition</label>
                      <select name="isolation_condition_code" id="isolation_condition_code" class="form-select" required<?= $isIsolationDisposition ? '' : ' disabled' ?> data-iso-handoff-condition>
                        <?php foreach ($isolationConditions as $iCode => $iLabel): ?>
                          <option value="<?= esc($iCode, 'attr') ?>" <?= $suggestedCondition === $iCode ? 'selected' : '' ?>><?= esc($iLabel) ?></option>
                        <?php endforeach; ?>
                      </select>
                    </div>
                    <div class="col-md-6" data-iso-handoff-other-wrap hidden>
                      <label for="isolation_condition_other" class="form-label">Specify Illness</label>
                      <input type="text" name="isolation_condition_other" id="isolation_condition_other" class="form-control" maxlength="100" placeholder="Enter illness name" disabled>
                    </div>
                    <div class="col-sm-4">
                      <label for="isolation_start_date_iso_enc" class="form-label">Start Date</label>
                      <input type="date" name="isolation_start_date" id="isolation_start_date_iso_enc" class="form-control ce-mono" value="<?= esc($todayIsoManila, 'attr') ?>" required<?= $isIsolationDisposition ? '' : ' disabled' ?>>
                    </div>
                    <div class="col-sm-4">
                      <label for="isolation_days_enc" class="form-label">Duration (Days)</label>
                      <input type="number" name="isolation_days" id="isolation_days_enc" class="form-control ce-mono" min="1" max="90" value="<?= $suggestedDays ?>" required<?= $isIsolationDisposition ? '' : ' disabled' ?> data-iso-handoff-days>
                    </div>
                    <div class="col-sm-4">
                      <label for="isolation_status_enc" class="form-label">Initial Status</label>
                      <select name="isolation_status" id="isolation_status_enc" class="form-select"<?= $isIsolationDisposition ? '' : ' disabled' ?>>
                        <option value="active_isolation">Active Isolation</option>
                        <option value="hospitalized">Hospitalized</option>
                      </select>
                    </div>
                    <div class="col-12">
                      <label for="isolation_notes_enc" class="form-label">Isolation &amp; Tracing Notes (Optional)</label>
                      <textarea name="isolation_notes" id="isolation_notes_enc" rows="2" class="form-control" maxlength="2000"<?= $isIsolationDisposition ? '' : ' disabled' ?> placeholder="Symptom onset, quarantine advisory issued, close contacts notified..."></textarea>
                    </div>
                  </div>
                </div>
              <?php endif; ?>
            </div>

            <?php
            $isGuidanceDisposition = ($enc['disposition'] ?? '') === 'referred_to_guidance';
            $guidanceReferralReasons = $guidanceReferralReasons ?? [];
            ?>
            <div class="mb-4" data-guidance-referral-panel<?= $isGuidanceDisposition ? '' : ' hidden' ?>>
              <?php if (!empty($linkedGuidanceReferral)): ?>
                <div class="ce-notice ce-notice-sky">
                  <div class="ce-notice-body">
                    <i class="bi bi-send-check ce-notice-icon" aria-hidden="true"></i>
                    <div>
                      Guidance referral <strong><?= esc($linkedGuidanceReferral['referral_code']) ?></strong> is already linked to this encounter. Sealing this visit will not create a duplicate referral.
                    </div>
                  </div>
                </div>
              <?php elseif (!empty($canCreateReferral)): ?>
                <div class="p-3 border rounded bg-body-tertiary" data-guidance-referral-fields>
                  <div class="d-flex align-items-center justify-content-between gap-2 mb-2">
                    <h3 class="h6 mb-0"><i class="bi bi-send me-1" aria-hidden="true"></i> Guidance Referral Handoff</h3>
                  </div>
                  <p class="small text-muted mb-3">Completing this encounter submits a referral to Guidance &rarr; Clinic-Guidance Referrals. Only this brief handoff summary is shared—not the patient's full medical chart.</p>
                  <div class="row g-3">
                    <div class="col-md-7">
                      <label for="referral_reason_code" class="form-label">Reason for guidance support</label>
                      <select name="referral_reason_code" id="referral_reason_code" class="form-select" required<?= $isGuidanceDisposition ? '' : ' disabled' ?>>
                        <option value="">Choose a reason</option>
                        <?php foreach ($guidanceReferralReasons as $code => $label): ?>
                          <option value="<?= esc($code, 'attr') ?>"><?= esc($label) ?></option>
                        <?php endforeach; ?>
                      </select>
                    </div>
                    <div class="col-md-5">
                      <label for="referral_priority" class="form-label">Priority</label>
                      <select name="referral_priority" id="referral_priority" class="form-select" required<?= $isGuidanceDisposition ? '' : ' disabled' ?>>
                        <option value="routine">Routine</option>
                        <option value="urgent">Urgent</option>
                        <option value="crisis">Crisis</option>
                      </select>
                    </div>
                    <div class="col-12">
                      <label for="referral_summary" class="form-label">Brief handoff summary</label>
                      <textarea name="referral_summary" id="referral_summary" rows="3" class="form-control" maxlength="2000" required<?= $isGuidanceDisposition ? '' : ' disabled' ?> placeholder="State the concern and support requested for Guidance (do not paste raw medical chart notes)..."></textarea>
                    </div>
                  </div>
                </div>
              <?php endif; ?>
            </div>

            <?php if (!empty($canSeal)): ?>
              <div class="ce-notice ce-notice-emerald">
                <div class="ce-notice-body">
                  <i class="bi bi-shield-check ce-notice-icon" aria-hidden="true"></i>
                  <div>
                    <strong>Closing Clinical Encounter:</strong> Saves your clinical entries and outcome, then seals the visit and completes the queue ticket. Medicine is only dispensed using “Dispense &amp; Deduct Inventory”.
                  </div>
                </div>
              </div>

              <div class="ce-step-footer">
                <div class="d-flex flex-wrap gap-2">
                  <button type="button" class="btn btn-outline-secondary" data-save-draft-manual>
                    <i class="bi bi-save" aria-hidden="true"></i> Save Draft Only
                  </button>
                  <button type="button" class="btn btn-outline-danger"
                          data-cancel-encounter
                          data-cancel-url="<?= esc(site_url('/clinic/encounters/' . $enc['id'] . '/cancel'), 'attr') ?>">
                    <i class="bi bi-x-circle" aria-hidden="true"></i> Cancel Visit
                  </button>
                </div>
                <button type="submit" class="btn btn-success">
                  <i class="bi bi-check-circle-fill" aria-hidden="true"></i> Save &amp; Complete Encounter
                </button>
              </div>
            <?php else: ?>
              <div class="ce-notice ce-notice-sky">
                <div class="ce-notice-body">
                  <i class="bi bi-lock ce-notice-icon" aria-hidden="true"></i>
                  <div>
                    <strong>Attending Signature Required to Seal:</strong> Student nurse / intern accounts cannot finalize or seal encounters. Save your draft to notify attending nurses and physicians so they can review, dispense, and seal this visit.
                  </div>
                </div>
              </div>

              <div class="ce-step-footer">
                <button type="button" class="btn btn-primary" data-save-draft-manual data-request-review="1">
                  <i class="bi bi-bell" aria-hidden="true"></i> Save Clinical Draft for Attending Review
                </button>
              </div>
            <?php endif; ?>
          </form>
        </section>

      </div>
    </div>

    <?php if (!empty($canSeal)): ?>
      <div class="modal fade" id="cancelEncounterModal" tabindex="-1" aria-labelledby="cancelEncounterModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
          <div class="modal-content">
            <div class="modal-header">
              <h5 class="modal-title" id="cancelEncounterModalLabel">Cancel Open Clinical Visit</h5>
              <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
              <p class="small text-muted mb-3">
                Use this only if the visit was started in error or the patient left before examination. Visits with un-reversed medicine dispensations cannot be cancelled.
              </p>
              <div class="alert alert-danger small py-2" data-cancel-error role="alert" hidden></div>
              <label for="cancelEncounterReason" class="form-label">Cancellation Reason <span class="text-danger">*</span></label>
              <textarea id="cancelEncounterReason" class="form-control" rows="3" maxlength="1000" data-cancel-reason placeholder="e.g. Wrong student opened / patient left before triage"></textarea>
            </div>
            <div class="modal-footer">
              <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Keep Visit Open</button>
              <button type="button" class="btn btn-danger btn-sm" data-confirm-cancel-encounter>
                <i class="bi bi-x-circle" aria-hidden="true"></i> Confirm Cancellation
              </button>
            </div>
          </div>
        </div>
      </div>
    <?php endif; ?>
  <?php endif; ?>
</section>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script src="<?= base_url('assets/js/encounter-stepper.js') ?>?v=<?= @filemtime(FCPATH . 'assets/js/encounter-stepper.js') ?: '1' ?>"></script>
<?= $this->endSection() ?>
