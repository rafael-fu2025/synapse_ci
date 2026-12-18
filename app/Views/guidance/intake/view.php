<?= $this->extend('layouts/app') ?>

<?= $this->section('page_actions') ?>
<div class="ce-page-actions">
  <?php if (!empty($referral['linked_case_id'])): ?>
    <a href="<?= esc(site_url('/guidance/cases/' . (int) $referral['linked_case_id'])) ?>" class="btn btn-primary btn-sm">
      <i class="bi bi-folder2-open" aria-hidden="true"></i> Open Linked Case #<?= (int) $referral['linked_case_id'] ?>
    </a>
  <?php endif; ?>
  <a href="<?= esc(site_url('/guidance/intake')) ?>" class="btn btn-outline-secondary btn-sm">
    <i class="bi bi-arrow-left" aria-hidden="true"></i> Intake Queue
  </a>
</div>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<?php
$referral           = $referral ?? [];
$subjectPerson      = $subjectPerson ?? [];
$studentProfile     = $studentProfile ?? null;
$counselors         = $counselors ?? [];
$existingCases      = $existingCases ?? [];
$catalogChecklist   = $catalogChecklist ?? [];
$priorityHints      = $priorityHints ?? ['routine', 'urgent', 'crisis'];
$riskLevels         = $riskLevels ?? ['low', 'moderate', 'high', 'imminent_danger'];
$escalationChannels = $escalationChannels ?? [];
$safetyHistory      = $safetyHistory ?? null;
$safetyDenied       = !empty($safetyDenied);
$isQualifiedSafety       = !empty($isQualifiedSafety);
$canLinkCase             = !empty($canLinkCase);
$canIssueCallSlip        = !empty($canIssueCallSlip);
$issuedCallSlips         = $issuedCallSlips ?? [];
$callSlipPurposeLabels   = $callSlipPurposeLabels ?? [];
$defaultCallDate         = $defaultCallDate ?? date('Y-m-d');
$defaultCallTime         = $defaultCallTime ?? '09:00';
$defaultCallPurpose      = $defaultCallPurpose ?? 'personal_counseling';
$actor                   = $actor ?? [];

$refId  = (int) ($referral['id'] ?? 0);
$status = (string) ($referral['status'] ?? 'submitted');

$rawSelections = $referral['selections'] ?? [];
$concernKeys   = [];
$otherSpecify  = '';
if (isset($rawSelections['items']) && is_array($rawSelections['items'])) {
    $concernKeys  = $rawSelections['items'];
    $otherSpecify = (string) ($rawSelections['other_specify'] ?? '');
} elseif (is_array($rawSelections)) {
    $concernKeys = $rawSelections;
}

$riskDot = static fn (string $level): string => match ($level) {
    'imminent_danger', 'high' => 'ce-status-crimson',
    'moderate'                => 'ce-status-amber',
    default                   => 'ce-status-emerald',
};

$priorityDot = static fn (string $hint): string => match ($hint) {
    'crisis' => 'ce-status-crimson',
    'urgent' => 'ce-status-amber',
    default  => 'ce-status-slate',
};

$statusDot = match ($status) {
    'submitted', 'received'   => 'ce-status-sky',
    'triaged'                 => 'ce-status-amber',
    'accepted', 'case_linked' => 'ce-status-emerald',
    'declined', 'withdrawn'   => 'ce-status-crimson',
    default                   => 'ce-status-slate',
};

$isTerminal = in_array($status, ['declined', 'closed', 'withdrawn', 'external_handoff'], true);
$assessments = $safetyHistory['assessments'] ?? [];
$events      = $safetyHistory['events'] ?? [];
$initials = strtoupper(
    substr((string) ($subjectPerson['first_name'] ?? 'S'), 0, 1) .
    substr((string) ($subjectPerson['last_name'] ?? 'R'), 0, 1)
);
?>

<section class="guidance-ui guidance-intake-workspace ce-encounter"
         data-refresh-owner="guidance.intake.<?= $refId ?>"
         data-refresh-url="<?= esc((string) current_url(true), 'attr') ?>">
  <div class="d-flex flex-column gap-3">

    <!-- Identity & Status Header Card -->
    <div data-refresh-region="header" data-refresh-heading tabindex="-1">
      <div class="ce-patient-card">
      <div class="ce-patient-top">
        <div class="ce-patient-identity">
          <?php
            $irTenantId = (int) (session()->get('user')['branch_id'] ?? 0);
            $irPhotoUrl = synapse_person_photo_url($irTenantId, (int) ($subjectPerson['id'] ?? 0));
            $irInitials = $initials !== '' ? $initials : 'IR';
          ?>
          <div class="ce-avatar" aria-hidden="true"><?= \App\Services\ProfileAvatar::contentHtml($irPhotoUrl, $irInitials, is_array($subjectPerson ?? null) ? $subjectPerson : ['avatar_initials' => $irInitials]) ?></div>
          <div style="min-width: 0;">
            <div class="ce-patient-heading">
              <span class="ce-tag ce-mono fw-bold"><?= esc($referral['referral_number']) ?></span>
              <h2 class="ce-patient-name">
                <?= esc(trim(($subjectPerson['last_name'] ?? 'Subject') . ', ' . ($subjectPerson['first_name'] ?? ''))) ?>
              </h2>
              <span class="ce-tag ce-tag-upper"><?= esc((string) ($subjectPerson['kind'] ?? 'student')) ?></span>
              <span class="ce-tag">
                <span class="ce-status-dot <?= $priorityDot((string) $referral['priority_hint']) ?> text-capitalize">
                  Attention Hint: <?= esc($referral['priority_hint']) ?>
                </span>
              </span>
              <span class="ce-status-dot <?= $statusDot ?> text-capitalize">
                Status: <?= esc(str_replace('_', ' ', $status)) ?>
              </span>
            </div>
            <div class="ce-patient-meta">
              <span>MIS ID: <strong class="ce-mono"><?= esc($subjectPerson['mis_id'] ?? '—') ?></strong></span>
              <?php if ($studentProfile !== null): ?>
                <span class="ce-meta-sep" aria-hidden="true">·</span>
                <span>
                  <?= esc($studentProfile['program'] ?? '') ?> Year <?= esc((string) ($studentProfile['year_level'] ?? '')) ?>
                  <?= !empty($studentProfile['department']) ? ' (' . esc($studentProfile['department']) . ')' : '' ?>
                </span>
              <?php endif; ?>
              <span class="ce-meta-sep" aria-hidden="true">·</span>
              <span>
                Referrer: <strong><?= esc($referral['referrer_name_snapshot']) ?></strong>
                (<?= esc($referral['referrer_designation_snapshot']) ?>, <?= esc($referral['referrer_department_snapshot']) ?>)
              </span>
            </div>
          </div>
        </div>

        <div class="d-flex flex-wrap align-items-center gap-2">
          <span class="ce-tag">
            <i class="bi bi-shield-lock-fill" aria-hidden="true"></i> Decrypted Payload · Audited Read
          </span>
        </div>
      </div>
      </div>
    </div>

    <div class="row g-3">
      <!-- Left Column: Referral Details, Workflow Actions & Chronology -->
      <div class="col-12 col-lg-7 d-flex flex-column gap-3">

        <!-- Decrypted Referral Payload -->
        <div data-refresh-region="payload">
          <div class="ce-card">
          <div class="ce-card-header">
            <h3 class="ce-card-title">
              <i class="bi bi-file-earmark-medical" aria-hidden="true"></i> Reason for Referral &amp; Incident Observed
            </h3>
            <span class="ce-tag ce-mono">Catalog v<?= esc($referral['concern_catalog_version'] ?? '1.0.0') ?></span>
          </div>
          <div class="ce-card-body">
            <?php if (!empty($referral['decryption_failed'])): ?>
              <div class="alert alert-danger border-0 small mb-3" role="alert">
                <i class="bi bi-exclamation-octagon-fill me-1" aria-hidden="true"></i>
                <strong>Encrypted referral payload unreadable:</strong> One or more confidential sections of this intake referral failed AES-256-GCM decryption. Do not treat blank fields as absent; notify the Guidance Supervisor and IT administrator.
              </div>
            <?php endif; ?>
            <div class="mb-3">
              <div class="ce-kv-label mb-2">Reason for Referral Selections</div>
              <?php if ($concernKeys === []): ?>
                <span class="small text-muted">None specified.</span>
              <?php else: ?>
                <div class="d-flex flex-wrap gap-1">
                  <?php foreach ($concernKeys as $k => $v): ?>
                    <?php
                      $code  = is_string($v) ? $v : (string) $k;
                      $label = $catalogChecklist[$code] ?? (is_string($v) ? ucwords(str_replace('_', ' ', $v)) : (string) $k . ': ' . json_encode($v));
                    ?>
                    <span class="ce-tag"><?= esc($label) ?></span>
                  <?php endforeach; ?>
                </div>
              <?php endif; ?>
              <?php if ($otherSpecify !== ''): ?>
                <div class="small mt-2"><strong>Others (Please specify):</strong> <?= esc($otherSpecify) ?></div>
              <?php endif; ?>
            </div>

            <div class="mb-3">
              <div class="ce-kv-label">Description of Behavior / Incident Observed</div>
              <div class="ce-kv-box small" style="white-space: pre-wrap;"><?= esc($referral['narrative'] ?? '') ?></div>
            </div>

            <?php if (!empty($referral['prior_actions'])): ?>
              <div class="mb-3">
                <div class="ce-kv-label">Remarks / Prior Actions</div>
                <div class="ce-kv-box small" style="white-space: pre-wrap;"><?= esc($referral['prior_actions']) ?></div>
              </div>
            <?php endif; ?>

            <?php if (!empty($referral['triage_notes'])): ?>
              <div class="mb-3">
                <div class="ce-kv-label">Guidance Triage Notes</div>
                <div class="ce-kv-box small" style="white-space: pre-wrap;"><?= esc($referral['triage_notes']) ?></div>
              </div>
            <?php endif; ?>

            <?php if (!empty($referral['decline_reason'])): ?>
              <div class="ce-notice ce-notice-crimson">
                <div class="ce-notice-body">
                  <i class="bi bi-x-octagon ce-notice-icon" aria-hidden="true"></i>
                  <span><strong>Decline Reason:</strong> <?= esc($referral['decline_reason']) ?></span>
                </div>
              </div>
            <?php endif; ?>

            <?php if (!empty($referral['external_facility'])): ?>
              <div class="ce-notice mt-2">
                <div class="ce-notice-body">
                  <i class="bi bi-building ce-notice-icon" aria-hidden="true"></i>
                  <span><strong>External Handoff Facility:</strong> <?= esc($referral['external_facility']) ?></span>
                </div>
              </div>
            <?php endif; ?>
          </div>
          </div>
        </div>

        <!-- Intake Lifecycle Actions -->
        <div class="ce-card">
          <div class="ce-card-header">
            <h3 class="ce-card-title">
              <i class="bi bi-sliders" aria-hidden="true"></i> Intake Workflow Actions
            </h3>
          </div>
          <div class="ce-card-body">
            <div data-refresh-region="receive-action">
              <?php if ($status === 'submitted'): ?>
                <div class="mb-3">
                  <form action="<?= esc(site_url('/guidance/intake/' . $refId . '/receive'), 'attr') ?>" method="POST" data-background-submit>
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-primary btn-sm">
                      <i class="bi bi-check2-circle" aria-hidden="true"></i> Mark Received
                    </button>
                  </form>
                </div>
              <?php endif; ?>
            </div>

            <div data-refresh-region="triage-form">
              <?php if (!$isTerminal): ?>
                <!-- Triage Attention Hint -->
                <form action="<?= esc(site_url('/guidance/intake/' . $refId . '/triage'), 'attr') ?>" method="POST" data-background-submit class="ce-dispense-panel mb-3">
                  <?= csrf_field() ?>
                  <h4 class="h6 fw-semibold mb-2">Update Intake Attention Hint &amp; Triage Notes</h4>
                  <div class="row g-2">
                    <div class="col-md-4">
                      <label for="triagePriorityHint" class="form-label">Priority Hint</label>
                      <select id="triagePriorityHint" name="priority_hint" class="form-select form-select-sm" required>
                        <?php foreach ($priorityHints as $hint): ?>
                          <option value="<?= esc($hint, 'attr') ?>" <?= ($referral['priority_hint'] ?? '') === $hint ? 'selected' : '' ?>>
                            <?= esc(ucfirst($hint)) ?>
                          </option>
                        <?php endforeach; ?>
                      </select>
                    </div>
                    <div class="col-md-8">
                      <label for="triageNotes" class="form-label">Triage Notes</label>
                      <input type="text" id="triageNotes" name="triage_notes" class="form-control form-control-sm" value="<?= esc($referral['triage_notes'] ?? '', 'attr') ?>" placeholder="Intake coordination notes">
                    </div>
                  </div>
                  <div class="mt-2 d-flex justify-content-end">
                    <button type="submit" class="btn btn-outline-primary btn-sm">Save Triage</button>
                  </div>
                </form>
              <?php endif; ?>
            </div>

            <div data-refresh-region="workflow-forms">
              <?php if (!$isTerminal): ?>
                <!-- Accept & Assign Counselor (with optional 1-click Case + Call Slip automation) -->
              <form action="<?= esc(site_url('/guidance/intake/' . $refId . '/accept'), 'attr') ?>" method="POST" data-background-submit class="ce-dispense-panel mb-3" id="intakeAcceptForm">
                <?= csrf_field() ?>
                <h4 class="h6 fw-semibold mb-2">Accept Referral &amp; Automate Handoff</h4>
                <div class="row g-2 align-items-end">
                  <div class="col-md-8">
                    <label for="assignCounselorSelect" class="form-label">Assign Counselor</label>
                    <select id="assignCounselorSelect" name="assigned_counsellor_user_id" class="form-select form-select-sm">
                      <option value="">Keep unassigned / decide later</option>
                      <?php if ($counselors !== []): ?>
                        <option value="auto" <?= empty($referral['assigned_counsellor_user_id']) ? 'selected' : '' ?>>Auto-assign (least-loaded counselor)</option>
                      <?php endif; ?>
                      <?php foreach ($counselors as $c): ?>
                        <?php $cName = trim((string) ($c['first_name'] ?? '') . ' ' . (string) ($c['last_name'] ?? '')); ?>
                        <option value="<?= (int) $c['id'] ?>" <?= (int) ($referral['assigned_counsellor_user_id'] ?? 0) === (int) $c['id'] ? 'selected' : '' ?>>
                          <?= esc(($cName !== '' ? $cName : $c['username']) . ' (' . $c['role'] . ')') ?>
                        </option>
                      <?php endforeach; ?>
                    </select>
                  </div>
                  <div class="col-md-4 d-grid">
                    <button type="submit" class="btn btn-success btn-sm">Accept &amp; Process</button>
                  </div>
                </div>

                <?php if (($canLinkCase && empty($referral['linked_case_id'])) || $canIssueCallSlip): ?>
                  <div class="mt-3 pt-2 border-top d-flex flex-column gap-2">
                    <?php if ($canLinkCase && empty($referral['linked_case_id'])): ?>
                      <div>
                        <div class="form-check">
                          <input class="form-check-input"
                                 type="checkbox"
                                 id="acceptAutoOpenCase"
                                 name="auto_open_case"
                                 value="1"
                                 <?= in_array($status, ['submitted', 'received', 'triaged'], true) ? 'checked' : '' ?>>
                          <label class="form-check-label small fw-semibold" for="acceptAutoOpenCase">
                            Automatically open or link a Counseling Case
                          </label>
                        </div>
                        <?php if ($existingCases !== []): ?>
                          <div id="acceptExistingCaseWrap" class="mt-2 ps-4">
                            <label for="acceptExistingCaseSelect" class="form-label small text-muted mb-1">Link to existing case (optional)</label>
                            <select id="acceptExistingCaseSelect" name="existing_case_id" class="form-select form-select-sm">
                              <option value="">Open a brand-new counseling case automatically</option>
                              <?php foreach ($existingCases as $ec): ?>
                                <option value="<?= (int) $ec['id'] ?>">
                                  <?= esc($ec['case_number'] . ' — ' . $ec['title'] . ' (' . $ec['status'] . ')') ?>
                                </option>
                              <?php endforeach; ?>
                            </select>
                          </div>
                        <?php endif; ?>
                      </div>
                    <?php endif; ?>

                    <?php if ($canIssueCallSlip): ?>
                      <div>
                        <div class="form-check">
                          <input class="form-check-input"
                                 type="checkbox"
                                 id="acceptAutoIssueCallSlip"
                                 name="auto_issue_call_slip"
                                 value="1">
                          <label class="form-check-label small fw-semibold" for="acceptAutoIssueCallSlip">
                            Also issue a Guidance Call Slip &amp; notify the student immediately
                          </label>
                        </div>
                        <div id="acceptCallSlipFields" class="mt-2 ps-4 d-none">
                          <div class="row g-2">
                            <div class="col-sm-4">
                              <?php
                                $defaultCallDateDisp = \App\Services\Scheduling\SchedulingClock::formatLocalWallClock((string) $defaultCallDate . ' 00:00:00', 'm/d/Y', date('m/d/Y'));
                                $defaultCallTimeDisp = \App\Services\Scheduling\SchedulingClock::formatLocalWallClock((string) $defaultCallTime, 'h:i A', '09:00 AM');
                              ?>
                              <label for="acceptCallDateDisplay" class="form-label small mb-1">Call Date</label>
                              <input type="text"
                                     id="acceptCallDateDisplay"
                                     class="form-control form-control-sm"
                                     data-datepicker
                                     data-target="#acceptCallDate"
                                     data-min="<?= esc(\App\Services\Scheduling\SchedulingClock::today(), 'attr') ?>"
                                     value="<?= esc($defaultCallDateDisp, 'attr') ?>"
                                     placeholder="MM/DD/YYYY"
                                     autocomplete="off"
                                     disabled
                                     required>
                              <input type="hidden" id="acceptCallDate" name="call_date" value="<?= esc($defaultCallDate, 'attr') ?>" disabled>
                            </div>
                            <div class="col-sm-3">
                              <label for="acceptCallTimeDisplay" class="form-label small mb-1">Time</label>
                              <input type="text"
                                     id="acceptCallTimeDisplay"
                                     class="form-control form-control-sm"
                                     data-timepicker
                                     data-target="#acceptCallTime"
                                     data-default-hours="9"
                                     data-default-minutes="0"
                                     value="<?= esc($defaultCallTimeDisp, 'attr') ?>"
                                     placeholder="hh:mm A"
                                     autocomplete="off"
                                     disabled
                                     required>
                              <input type="hidden" id="acceptCallTime" name="call_time" value="<?= esc($defaultCallTime, 'attr') ?>" disabled>
                            </div>
                            <div class="col-sm-5">
                              <label for="acceptCallPurpose" class="form-label small mb-1">Purpose</label>
                              <select id="acceptCallPurpose" name="call_purpose" class="form-select form-select-sm" disabled required>
                                <?php foreach ($callSlipPurposeLabels as $pKey => $pLabel): ?>
                                  <option value="<?= esc($pKey, 'attr') ?>" <?= $defaultCallPurpose === $pKey ? 'selected' : '' ?>>
                                    <?= esc($pLabel) ?>
                                  </option>
                                <?php endforeach; ?>
                              </select>
                            </div>
                            <div class="col-12 d-none" id="acceptCallPurposeOtherWrap">
                              <label for="acceptCallPurposeOther" class="form-label small mb-1">Specify Purpose</label>
                              <input type="text" id="acceptCallPurposeOther" name="call_purpose_other" class="form-control form-control-sm" maxlength="255" disabled>
                            </div>
                            <div class="col-12">
                              <label for="acceptCallDeliveryNotes" class="form-label small mb-1">Room / Instructions (Optional)</label>
                              <input type="text" id="acceptCallDeliveryNotes" name="call_delivery_notes" class="form-control form-control-sm" maxlength="500" placeholder="e.g., Guidance Counseling Room 2" disabled>
                            </div>
                          </div>
                        </div>
                      </div>
                    <?php endif; ?>
                  </div>
                <?php endif; ?>
              </form>

              <!-- Link or Create Counseling Case -->
              <?php if ($canLinkCase && empty($referral['linked_case_id'])): ?>
                <form action="<?= esc(site_url('/guidance/intake/' . $refId . '/link-case'), 'attr') ?>" method="POST" data-background-submit class="ce-dispense-panel mb-3">
                  <?= csrf_field() ?>
                  <h4 class="h6 fw-semibold mb-2">Link to Counseling Case</h4>
                  <div class="row g-2 align-items-end">
                    <div class="col-md-8">
                      <label for="existingCaseSelect" class="form-label">Target Case</label>
                      <select id="existingCaseSelect" name="existing_case_id" class="form-select form-select-sm">
                        <option value="">Open a brand-new counseling case for this referral</option>
                        <?php foreach ($existingCases as $ec): ?>
                          <option value="<?= (int) $ec['id'] ?>">
                            <?= esc($ec['case_number'] . ' — ' . $ec['title'] . ' (' . $ec['status'] . ')') ?>
                          </option>
                        <?php endforeach; ?>
                      </select>
                    </div>
                    <div class="col-md-4 d-grid">
                      <button type="submit" class="btn btn-primary btn-sm">Link / Create Case</button>
                    </div>
                  </div>
                </form>
              <?php endif; ?>

              <?php if (!empty($subjectPerson['id']) && $issuedCallSlips !== []): ?>
                <div class="ce-notice ce-notice-emerald mb-3" role="status">
                  <div class="ce-notice-body d-flex flex-wrap align-items-center justify-content-between gap-2">
                    <div>
                      <i class="bi bi-ticket-perforated-fill ce-notice-icon" aria-hidden="true"></i>
                      <strong>Student Call Slip Issued:</strong>
                      <?php $latestSlip = $issuedCallSlips[0]; ?>
                      <span class="ce-mono fw-semibold"><?= esc($latestSlip['call_slip_number']) ?></span>
                      (<?= esc(date('M j, Y', strtotime((string) $latestSlip['call_date']))) ?> at <?= esc(date('g:i A', strtotime((string) $latestSlip['call_time']))) ?> · Status: <span class="text-capitalize"><?= esc($latestSlip['attendance_status']) ?></span>)
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                      <a href="<?= esc(site_url('/guidance/call-slips')) ?>" class="btn btn-outline-success btn-sm text-nowrap">
                        <i class="bi bi-ticket-perforated" aria-hidden="true"></i> Manage Call Slips
                      </a>
                    </div>
                  </div>
                </div>
              <?php elseif (!empty($subjectPerson['id']) && in_array($status, ['accepted', 'case_linked'], true)): ?>
                <div class="ce-notice ce-notice-emerald mb-3" role="status">
                  <div class="ce-notice-body d-flex flex-wrap align-items-center justify-content-between gap-2">
                    <div>
                      <i class="bi bi-megaphone ce-notice-icon" aria-hidden="true"></i>
                      <strong>Next step — contact the student:</strong> Opening or linking a case does not schedule a session or notify the student automatically. Issue a Call Slip or schedule an Appointment so the student receives an actionable next step.
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                      <a href="<?= esc(site_url('/guidance/call-slips?' . http_build_query(['person_id' => (int) $subjectPerson['id']]))) ?>" class="btn btn-primary btn-sm text-nowrap">
                        <i class="bi bi-ticket-perforated" aria-hidden="true"></i> Issue Call Slip
                      </a>
                      <a href="<?= esc(site_url('/guidance/appointments?' . http_build_query(['person_id' => (int) $subjectPerson['id']]))) ?>" class="btn btn-outline-primary btn-sm text-nowrap">
                        <i class="bi bi-calendar-plus" aria-hidden="true"></i> Schedule Appointment
                      </a>
                    </div>
                  </div>
                </div>
              <?php endif; ?>

              <!-- Decline or External Handoff -->
              <?php if ($status !== 'case_linked'): ?>
                <div class="accordion gi-terminal-accordion" id="intakeTerminalActions">
                  <div class="accordion-item">
                    <h4 class="accordion-header">
                      <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#collapseDecline">
                        Decline Referral
                      </button>
                    </h4>
                    <div id="collapseDecline" class="accordion-collapse collapse" data-bs-parent="#intakeTerminalActions">
                      <div class="accordion-body">
                        <form action="<?= esc(site_url('/guidance/intake/' . $refId . '/decline'), 'attr') ?>"
                              method="POST"
                              data-background-submit
                              data-confirm="Decline this referral? This closes the intake referral."
                              data-confirm-title="Decline Referral"
                              data-confirm-label="Decline"
                              data-confirm-tone="danger">
                          <?= csrf_field() ?>
                          <input type="hidden" name="confirmed" value="1">
                          <div class="mb-2">
                            <label for="declineReason" class="form-label">Mandatory Decline Reason</label>
                            <textarea id="declineReason" name="decline_reason" rows="2" class="form-control form-control-sm" required placeholder="Provide rationale for declining"></textarea>
                          </div>
                          <button type="submit" class="btn btn-outline-danger btn-sm">Confirm Decline</button>
                        </form>
                      </div>
                    </div>
                  </div>

                  <div class="accordion-item">
                    <h4 class="accordion-header">
                      <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#collapseHandoff">
                        External Facility Handoff
                      </button>
                    </h4>
                    <div id="collapseHandoff" class="accordion-collapse collapse" data-bs-parent="#intakeTerminalActions">
                      <div class="accordion-body">
                        <form action="<?= esc(site_url('/guidance/intake/' . $refId . '/external-handoff'), 'attr') ?>"
                              method="POST"
                              data-background-submit
                              data-confirm="Record external facility handoff and close this intake?"
                              data-confirm-title="External Handoff"
                              data-confirm-label="Record Handoff"
                              data-confirm-tone="warning">
                          <?= csrf_field() ?>
                          <input type="hidden" name="confirmed" value="1">
                          <div class="mb-2">
                            <label for="externalFacility" class="form-label">External Facility / Specialist</label>
                            <input type="text" id="externalFacility" name="external_facility" class="form-control form-control-sm" required placeholder="Hospital, external psychologist, or agency">
                          </div>
                          <div class="mb-2">
                            <label for="handoffNotes" class="form-label">Handoff Notes</label>
                            <textarea id="handoffNotes" name="handoff_notes" rows="2" class="form-control form-control-sm" placeholder="Summary of external referral"></textarea>
                          </div>
                          <button type="submit" class="btn btn-outline-secondary btn-sm">Record External Handoff</button>
                        </form>
                      </div>
                    </div>
                  </div>
                </div>
              <?php endif; ?>
            <?php endif; ?>
            </div>
          </div>
        </div>

        <!-- Chronology -->
        <div data-refresh-region="chronology">
          <div class="ce-card">
          <div class="ce-card-header">
            <h3 class="ce-card-title">
              <i class="bi bi-clock-history" aria-hidden="true"></i> Referral Chronology
            </h3>
          </div>
          <div class="ce-card-body">
            <ul class="gi-chronology-list">
              <?php
              $milestones = [
                  'created_at'   => 'Draft Created',
                  'submitted_at' => 'Submitted by Referrer',
                  'received_at'  => 'Received by Guidance',
                  'triaged_at'   => 'Triaged',
                  'responded_at' => 'Responded / Dispositioned',
                  'closed_at'    => 'Closed / Terminal State',
              ];
              foreach ($milestones as $col => $label):
                  if (!empty($referral[$col])): ?>
                    <li class="gi-chronology-item">
                      <span class="fw-semibold"><?= esc($label) ?></span>
                      <span class="ce-mono text-muted"><?= esc(\App\Services\Scheduling\SchedulingClock::formatManilaSafe((string) $referral[$col], 'M j, Y g:i A')) ?></span>
                    </li>
                  <?php endif;
              endforeach; ?>
            </ul>
          </div>
          </div>
        </div>

      </div>

      <!-- Right Column: Clinical Safety Triage & Escalation Panel -->
      <div class="col-12 col-lg-5 d-flex flex-column gap-3">
        <div data-refresh-region="safety">
          <div class="ce-card">
          <div class="ce-card-header">
            <div>
              <h3 class="ce-card-title">
                <i class="bi bi-shield-plus" aria-hidden="true"></i> Clinical Safety Triage &amp; Escalation
              </h3>
              <div class="small text-muted mt-1">Authoritative practitioner risk determination (separate from referrer hint)</div>
            </div>
          </div>
          <div class="ce-card-body">
            <?php if (!$isQualifiedSafety): ?>
              <div class="ce-notice mb-3">
                <div class="ce-notice-body">
                  <i class="bi bi-person-lock ce-notice-icon" aria-hidden="true"></i>
                  <span>
                    Only users with an active qualified Guidance practitioner profile and <code>guidance.safety.triage</code> permission may record clinical safety assessments or crisis escalations.
                  </span>
                </div>
              </div>
            <?php else: ?>
              <!-- Record Clinical Safety Assessment -->
              <form action="<?= esc(site_url('/guidance/safety/assess'), 'attr') ?>" method="POST" data-background-submit class="ce-dispense-panel mb-3">
                <?= csrf_field() ?>
                <input type="hidden" name="person_id" value="<?= (int) $referral['subject_person_id'] ?>">
                <input type="hidden" name="intake_referral_id" value="<?= $refId ?>">
                <?php if (!empty($referral['linked_case_id'])): ?>
                  <input type="hidden" name="case_id" value="<?= (int) $referral['linked_case_id'] ?>">
                <?php endif; ?>

                <h4 class="h6 fw-semibold mb-2">Record Authoritative Safety Assessment</h4>
                <div class="mb-2">
                  <label for="safetyRiskLevel" class="form-label">Clinical Risk Level</label>
                  <select id="safetyRiskLevel" name="risk_level" class="form-select form-select-sm" required>
                    <?php foreach ($riskLevels as $rl): ?>
                      <option value="<?= esc($rl, 'attr') ?>"><?= esc(ucwords(str_replace('_', ' ', $rl))) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>

                <div class="d-flex flex-wrap gap-2 gap-sm-3 mb-2">
                  <div class="form-check">
                    <input class="form-check-input" type="checkbox" id="selfHarmRisk" name="self_harm_risk" value="1">
                    <label class="form-check-label small" for="selfHarmRisk">Self-harm / suicide risk</label>
                  </div>
                  <div class="form-check">
                    <input class="form-check-input" type="checkbox" id="harmOthersRisk" name="harm_to_others_risk" value="1">
                    <label class="form-check-label small" for="harmOthersRisk">Harm to others risk</label>
                  </div>
                </div>

                <div class="mb-2">
                  <label for="safetyIndicators" class="form-label">Clinical Indicators (one per line or comma-separated, encrypted)</label>
                  <textarea id="safetyIndicators" name="indicators" rows="2" class="form-control form-control-sm" placeholder="E.g., expressed hopelessness, acute panic, recent loss"></textarea>
                </div>

                <div class="mb-2">
                  <label for="immediateActions" class="form-label">Immediate Clinical Actions Taken <span class="text-danger">*</span></label>
                  <textarea id="immediateActions" name="immediate_actions_taken" rows="2" class="form-control form-control-sm" required placeholder="Containment, grounding, or stabilization steps"></textarea>
                </div>

                <div class="mb-3">
                  <label for="safetyPlan" class="form-label">Safety Plan (Optional, encrypted)</label>
                  <textarea id="safetyPlan" name="safety_plan" rows="2" class="form-control form-control-sm" placeholder="Protective contacts, coping strategies, follow-up plan"></textarea>
                </div>

                <button type="submit" class="btn btn-primary btn-sm w-100">
                  <i class="bi bi-shield-check" aria-hidden="true"></i> Record Immutable Safety Assessment
                </button>
              </form>

              <!-- Record Crisis Escalation (Requires existing assessment) -->
              <?php if ($assessments !== []): ?>
                <form action="<?= esc(site_url('/guidance/safety/escalate'), 'attr') ?>"
                      method="POST"
                      data-background-submit
                      data-confirm="Log this crisis safety escalation and alert internal Guidance supervisors? Confirm any required external/offline SOP contact directly."
                      data-confirm-title="Record Crisis Escalation"
                      data-confirm-label="Log &amp; Notify Supervisors"
                      data-confirm-tone="danger"
                      class="ce-dispense-panel mb-3"
                      style="border-left: 3px solid var(--ce-crimson);">
                  <?= csrf_field() ?>
                  <input type="hidden" name="intake_referral_id" value="<?= $refId ?>">
                  <h4 class="h6 fw-semibold mb-2">
                    <i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i> Log Crisis Escalation
                  </h4>

                  <div class="mb-2">
                    <label for="escAssessmentId" class="form-label">Linked Safety Assessment</label>
                    <select id="escAssessmentId" name="safety_assessment_id" class="form-select form-select-sm" required>
                      <?php foreach ($assessments as $a): ?>
                        <option value="<?= (int) $a['id'] ?>">
                          #<?= (int) $a['id'] ?> — <?= esc(ucwords(str_replace('_', ' ', (string) $a['risk_level']))) ?> (<?= esc(\App\Services\Scheduling\SchedulingClock::formatManilaSafe((string) $a['assessed_at'], 'M j, g:i A')) ?>)
                        </option>
                      <?php endforeach; ?>
                    </select>
                  </div>

                  <div class="mb-2">
                    <label for="escChannel" class="form-label">Escalation Channel</label>
                    <select id="escChannel" name="escalation_channel" class="form-select form-select-sm" required>
                      <?php foreach ($escalationChannels as $ch): ?>
                        <option value="<?= esc($ch, 'attr') ?>"><?= esc(ucwords(str_replace('_', ' ', $ch))) ?></option>
                      <?php endforeach; ?>
                    </select>
                    <div class="form-text text-danger">
                      Logs the escalation for internal Guidance supervisor review and acknowledgment only. External channels (Dean, Physician, Emergency, Guardian) are <strong>not</strong> contacted automatically — initiate phone/in-person campus emergency SOP immediately.
                    </div>
                  </div>

                  <div class="mb-2">
                    <label for="escRecipient" class="form-label">Recipient Agency / Official</label>
                    <input type="text" id="escRecipient" name="recipient_agency_or_person" class="form-control form-control-sm" required placeholder="E.g., University Physician / Campus Crisis Team">
                  </div>

                  <div class="mb-3">
                    <label for="escSummary" class="form-label">Handover Summary Notes</label>
                    <textarea id="escSummary" name="summary_notes" rows="2" class="form-control form-control-sm" required placeholder="Brief escalation handover details"></textarea>
                  </div>

                  <button type="submit"
                          class="btn btn-outline-danger btn-sm w-100">
                    <i class="bi bi-broadcast" aria-hidden="true"></i> Record Crisis Escalation
                  </button>
                </form>
              <?php endif; ?>
            <?php endif; ?>

            <!-- Decrypted Safety History -->
            <h4 class="ce-section-heading">
              <i class="bi bi-journal-medical" aria-hidden="true"></i> Subject Safety History
            </h4>
            <?php if ($safetyDenied): ?>
              <p class="small text-muted mb-0">You do not have permission to view safety assessment history.</p>
            <?php elseif ($events === []): ?>
              <p class="small text-muted mb-0">No clinical safety assessments or escalations recorded for this subject yet.</p>
            <?php else: ?>
              <div class="ce-entry-list">
                <?php foreach ($events as $ev): ?>
                  <?php if ($ev['event_type'] === 'safety_assessment'): ?>
                    <?php
                      $evRisk = (string) ($ev['risk_level'] ?? 'low');
                      $evMod = in_array($evRisk, ['imminent_danger', 'high'], true) ? 'ce-entry-card--abnormal' : ($evRisk === 'moderate' ? 'ce-entry-card--pending' : 'ce-entry-card--normal');
                    ?>
                    <div class="ce-entry-card <?= $evMod ?>">
                      <div class="ce-entry-head">
                        <span class="ce-status-dot <?= $riskDot($evRisk) ?> text-capitalize">
                          <?= esc(str_replace('_', ' ', $evRisk)) ?> Risk
                        </span>
                        <span class="ce-mono small text-muted"><?= esc(\App\Services\Scheduling\SchedulingClock::formatManilaSafe((string) $ev['timestamp'], 'M j, Y g:i A')) ?></span>
                      </div>
                      <?php if (!empty($ev['self_harm_risk']) || !empty($ev['harm_to_others_risk'])): ?>
                        <div class="d-flex flex-wrap gap-1 mb-1">
                          <?php if (!empty($ev['self_harm_risk'])): ?><span class="ce-tag">Self-Harm Risk</span><?php endif; ?>
                          <?php if (!empty($ev['harm_to_others_risk'])): ?><span class="ce-tag">Harm-to-Others Risk</span><?php endif; ?>
                        </div>
                      <?php endif; ?>
                      <div class="ce-entry-body"><strong>Immediate Actions:</strong> <?= esc($ev['immediate_actions_taken']) ?></div>
                      <?php if (!empty($ev['decryption_failed'])): ?>
                        <div class="alert alert-danger py-1 px-2 small mt-2 mb-1" role="alert">
                          <i class="bi bi-exclamation-octagon-fill me-1" aria-hidden="true"></i>
                          Encrypted safety indicators, action notes, or safety plan could not be decrypted. Do not assume none exist.
                        </div>
                      <?php endif; ?>
                      <?php if (!empty($ev['indicators'])): ?>
                        <div class="ce-entry-notes"><strong>Indicators:</strong> <?= esc(implode(', ', (array) $ev['indicators'])) ?></div>
                      <?php endif; ?>
                      <?php if (!empty($ev['safety_plan'])): ?>
                        <div class="ce-entry-notes"><strong>Safety Plan:</strong> <?= esc($ev['safety_plan']) ?></div>
                      <?php endif; ?>
                    </div>
                  <?php else: ?>
                    <div class="ce-entry-card ce-entry-card--abnormal">
                      <div class="ce-entry-head">
                        <span class="ce-entry-title">
                          Escalation: <?= esc(ucwords(str_replace('_', ' ', (string) $ev['channel']))) ?>
                        </span>
                        <span class="ce-mono small text-muted"><?= esc(\App\Services\Scheduling\SchedulingClock::formatManilaSafe((string) $ev['timestamp'], 'M j, Y g:i A')) ?></span>
                      </div>
                      <div class="ce-entry-body"><strong>Recipient:</strong> <?= esc($ev['recipient']) ?></div>
                      <?php if (!empty($ev['decryption_failed'])): ?>
                        <div class="alert alert-danger py-1 px-2 small mt-1 mb-1" role="alert">
                          <i class="bi bi-exclamation-octagon-fill me-1" aria-hidden="true"></i>
                          Encrypted handover summary could not be decrypted.
                        </div>
                      <?php else: ?>
                        <div class="ce-entry-notes"><strong>Summary:</strong> <?= esc($ev['summary_notes']) ?></div>
                      <?php endif; ?>
                      <?php if (!empty($ev['acknowledged_at'])): ?>
                        <div class="ce-entry-foot">
                          <span class="ce-status-dot ce-status-emerald">
                            Acknowledged by <?= esc($ev['acknowledged_by']) ?> on <?= esc(\App\Services\Scheduling\SchedulingClock::formatManilaSafe((string) $ev['acknowledged_at'], 'M j, Y g:i A')) ?>
                          </span>
                        </div>
                      <?php elseif ($isQualifiedSafety): ?>
                        <form action="<?= esc(site_url('/guidance/safety/escalations/' . (int) $ev['id'] . '/ack'), 'attr') ?>" method="POST" data-background-submit class="mt-2 d-flex flex-wrap gap-2">
                          <?= csrf_field() ?>
                          <input type="hidden" name="intake_referral_id" value="<?= $refId ?>">
                          <input type="text" name="acknowledged_by" class="form-control form-control-sm" style="flex: 1 1 11rem; min-width: 0;" value="<?= esc($actor['name'] ?? '', 'attr') ?>" placeholder="Acknowledging official" aria-label="Acknowledging official" required>
                          <button type="submit" class="btn btn-success btn-sm flex-shrink-0">Acknowledge</button>
                        </form>
                      <?php endif; ?>
                    </div>
                  <?php endif; ?>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
          </div>
          </div>
        </div>
      </div>
    </div>

  </div>
</section>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?>
<script>
(function () {
  'use strict';

  const bound = window.__synapseIntakeAcceptBound || (window.__synapseIntakeAcceptBound = new WeakSet());

  function bindAcceptAutomation() {
    const form = document.getElementById('intakeAcceptForm');
    if (!form || bound.has(form)) return;
    bound.add(form);

    const caseToggle = document.getElementById('acceptAutoOpenCase');
    const existingCaseWrap = document.getElementById('acceptExistingCaseWrap');
    const existingCaseSelect = document.getElementById('acceptExistingCaseSelect');
    const slipToggle = document.getElementById('acceptAutoIssueCallSlip');
    const slipFields = document.getElementById('acceptCallSlipFields');
    const purposeSelect = document.getElementById('acceptCallPurpose');
    const purposeOtherWrap = document.getElementById('acceptCallPurposeOtherWrap');
    const purposeOtherInput = document.getElementById('acceptCallPurposeOther');

    function syncCaseFields() {
      if (!caseToggle || !existingCaseWrap || !existingCaseSelect) return;
      const on = caseToggle.checked;
      existingCaseWrap.classList.toggle('d-none', !on);
      existingCaseSelect.disabled = !on;
    }

    function syncCallSlipFields() {
      if (!slipToggle || !slipFields) return;
      const on = slipToggle.checked;
      slipFields.classList.toggle('d-none', !on);
      slipFields.querySelectorAll('input, select').forEach(function (el) {
        if (el === purposeOtherInput) return;
        el.disabled = !on;
      });
      const showOther = on && purposeSelect && purposeSelect.value === 'others';
      if (purposeOtherWrap && purposeOtherInput) {
        purposeOtherWrap.classList.toggle('d-none', !showOther);
        purposeOtherInput.disabled = !showOther;
        purposeOtherInput.required = showOther;
      }
    }

    if (caseToggle) {
      caseToggle.addEventListener('change', syncCaseFields);
      syncCaseFields();
    }
    if (slipToggle) {
      slipToggle.addEventListener('change', syncCallSlipFields);
      if (purposeSelect) {
        purposeSelect.addEventListener('change', syncCallSlipFields);
      }
      syncCallSlipFields();
    }
  }

  document.addEventListener('DOMContentLoaded', bindAcceptAutomation);
  document.addEventListener('synapse:page-ready', bindAcceptAutomation);
  document.addEventListener('synapse:page-load', bindAcceptAutomation);
  document.addEventListener('synapse:region-load', bindAcceptAutomation);
  bindAcceptAutomation();
})();
</script>
<?= $this->endSection() ?>
