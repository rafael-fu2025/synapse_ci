<?= $this->extend('layouts/app') ?>

<?= $this->section('page_actions') ?>
<div class="gc-page-links ce-page-actions d-flex flex-wrap align-items-center gap-2">
  <?php
    $referralActor = session()->get('user') ?? [];
    $isCaseOpenForActions = ($case['status'] ?? '') !== 'closed';
    $canIssueCallSlip = $isCaseOpenForActions && (($referralActor['role'] ?? '') === 'superadmin' || in_array('guidance.call_slips.issue', $referralActor['permissions'] ?? [], true));
    $canScheduleAppt = $isCaseOpenForActions && (($referralActor['role'] ?? '') === 'superadmin' || in_array('guidance.schedule.manage', $referralActor['permissions'] ?? [], true));
    $canReferToClinic = empty($activeSession) && ($referralActor['role'] ?? '') !== 'superadmin' && in_array('referrals.create', $referralActor['permissions'] ?? [], true);
  ?>
  <?php if ($canIssueCallSlip): ?>
    <a href="<?= esc(site_url('/guidance/call-slips?' . http_build_query(['person_id' => (int) $case['person_id']]))) ?>" class="btn btn-primary btn-sm">
      <i class="bi bi-ticket-perforated" aria-hidden="true"></i> Issue Call Slip
    </a>
  <?php endif; ?>
  <div class="dropdown gc-actions-dropdown">
    <button type="button" class="btn btn-outline-secondary btn-sm gc-actions-toggle" data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' aria-expanded="false">
      <i class="bi bi-sliders2" aria-hidden="true"></i>
      <span>Case Actions</span>
      <i class="bi bi-chevron-down gc-actions-chevron" aria-hidden="true"></i>
    </button>
    <ul class="dropdown-menu dropdown-menu-end bd-select-menu gc-actions-menu">
      <?php if ($canScheduleAppt): ?>
        <li>
          <a class="dropdown-item" href="<?= esc(site_url('/guidance/appointments?' . http_build_query(['person_id' => (int) $case['person_id']]))) ?>">
            <i class="bi bi-calendar-plus" aria-hidden="true"></i>
            <span>Schedule Appointment</span>
          </a>
        </li>
      <?php endif; ?>
      <?php if ($canReferToClinic): ?>
        <li>
          <a class="dropdown-item" href="<?= esc(site_url('/guidance/referrals/create?' . http_build_query(['person_id' => $case['person_id']]))) ?>" data-app-modal-open>
            <i class="bi bi-send" aria-hidden="true"></i>
            <span>Refer to Clinic</span>
          </a>
        </li>
      <?php endif; ?>
      <?php if ($canScheduleAppt || $canReferToClinic): ?>
        <li><hr class="dropdown-divider my-1"></li>
      <?php endif; ?>
      <li>
        <a class="dropdown-item" href="<?= esc(site_url('/guidance/students/' . (int) $case['person_id'] . '/cumulative')) ?>">
          <i class="bi bi-person-lines-fill" aria-hidden="true"></i>
          <span>Cumulative Record</span>
        </a>
      </li>
    </ul>
  </div>
  <a href="<?= site_url('/guidance/cases') ?>" class="btn btn-outline-secondary btn-sm">
    <i class="bi bi-arrow-left" aria-hidden="true"></i> Cases List
  </a>
</div>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<?php
$student = $package['student'];
$employee = $package['employee'] ?? null;
$patient = $package['patient'];
$sessions = $package['sessions'] ?? [];
$followups = $package['followups'] ?? [];
$actor = $actor ?? ($referralActor ?? []);
$actorId = (int) ($actor['id'] ?? 0);
$actorPerms = $actor['permissions'] ?? [];
$clinicalHistory = $clinicalHistory ?? ['controlled_forms' => [], 'interviews' => [], 'contact_forms' => [], 'contact_sheets' => []];
$controlledForms = $clinicalHistory['controlled_forms'] ?? [];
$formsPagination = $clinicalHistory['formsPagination'] ?? null;
$controlledFormsTotal = (int) ($formsPagination['total'] ?? count($controlledForms));
$caseTab = $caseTab ?? (!empty($activeSession) ? 'session' : 'timeline');
if (!in_array($caseTab, ['session', 'timeline', 'clinical-forms', 'transfers', 'status'], true)
    || ($caseTab === 'session' && empty($activeSession))) {
    $caseTab = !empty($activeSession) ? 'session' : 'timeline';
}
$assignments = $assignments ?? [];
$transfers = $transfers ?? [];
$counselors = $counselors ?? [];
$userDirectory = $userDirectory ?? [];
$practitionerDirectory = $practitionerDirectory ?? [];
$ownerId = (int) ($case['counsellor_user_id'] ?? 0);
$ownerInfo = $practitionerDirectory[$ownerId] ?? null;
$isConsultationPartner = !empty($isConsultationPartner);
$isOversightReader = !empty($oversightMode) || ($ownerId > 0 && $actorId > 0 && $ownerId !== $actorId);
$caseStatus = (string) ($case['status'] ?? 'open');
$isCaseClosed = $caseStatus === 'closed';
$canWriteCase = isset($canWriteCasePolicy)
    ? ((bool) $canWriteCasePolicy && !$isCaseClosed)
    : (!$isConsultationPartner
        && !$isOversightReader
        && !$isCaseClosed
        && ($ownerId === 0 || in_array('guidance.cases.write', $actorPerms, true)));
$safetyAssessments = $safetyHistory['assessments'] ?? [];
$latestSafety = $safetyAssessments[0] ?? null;
$safetyHistoryUnavailable = !empty($safetyHistoryUnavailable);
$safetyDecryptionFailed = $latestSafety !== null && !empty($latestSafety['decryption_failed']);
$pendingIncomingTransfers = array_values(array_filter(
    $transfers,
    static fn (array $t): bool => ($t['status'] ?? '') === 'pending' && (int) ($t['to_counsellor_user_id'] ?? 0) === $actorId
));
$canRequestTransfer = (int) ($case['counsellor_user_id'] ?? 0) === $actorId
    && !$isCaseClosed
    && (in_array('guidance.cases.transfer', $actorPerms, true) || in_array('guidance.cases.write', $actorPerms, true) || ($actor['role'] ?? '') === 'superadmin');
$canReassign = in_array('guidance.cases.reassign', $actorPerms, true) || ($actor['role'] ?? '') === 'superadmin';
$hasClinicalAuthorPerm = in_array('guidance.clinical.author', $actorPerms, true)
    || in_array('guidance.counseling.author', $actorPerms, true)
    || in_array('guidance.psychosocial.author', $actorPerms, true);
$hasEligibleClinicalProfile = isset($hasEligibleClinicalProfile) ? (bool) $hasEligibleClinicalProfile : true;
$canAuthorClinical = $hasClinicalAuthorPerm && $hasEligibleClinicalProfile && $canWriteCase;
// Outcome plaintext is optional: only the authorized, audited read supplies it.
$outcomes = $outcomes ?? ['closure_disposition' => null, 'completion_notes' => []];
$statusDotClass = match ($caseStatus) {
    'closed'     => 'ce-status-slate',
    'monitoring' => 'ce-status-amber',
    'open'       => 'ce-status-sky',
    default      => 'ce-status-emerald',
};
?>

<section class="guidance-case-workspace ce-encounter"
         data-guidance-case="<?= (int) $case['id'] ?>"
         data-refresh-owner="guidance.case.<?= (int) $case['id'] ?>"
         data-refresh-url="<?= esc((string) current_url(true), 'attr') ?>">
  <div class="d-flex flex-column gap-3">

    <div class="d-flex flex-column gap-3" data-refresh-region="case-header" data-refresh-heading tabindex="-1">
      <?php if ($isConsultationPartner): ?>
      <div class="alert ce-notice ce-notice-sky">
        <div class="ce-notice-body">
          <i class="bi bi-eye ce-notice-icon" aria-hidden="true"></i>
          <span><strong>Consultation Mode (Read-Only)</strong> · Shared clinical history from <?= esc($ownerInfo['name'] ?? 'primary practitioner') ?>. This access has been audited.</span>
        </div>
      </div>
    <?php elseif (!empty($oversightMode)): ?>
      <div class="alert ce-notice ce-notice-sky">
        <div class="ce-notice-body">
          <i class="bi bi-shield-check ce-notice-icon" aria-hidden="true"></i>
          <span><strong>Oversight mode</strong> · This access has been audited.</span>
        </div>
      </div>
    <?php elseif ($decryptedNote !== null && !empty($noteReadAudited)): ?>
      <div class="alert ce-notice ce-notice-sky">
        <div class="ce-notice-body">
          <i class="bi bi-shield-lock ce-notice-icon" aria-hidden="true"></i>
          <span>This access has been audited.</span>
        </div>
      </div>
    <?php endif; ?>

    <!-- Case Identity Context Card -->
    <?php
      $clientAffiliation = !empty($student)
          ? trim((string) ($student['program'] ?? '') . (!empty($student['year_level']) ? ' · Year ' . $student['year_level'] : ''))
          : trim((string) ($employee['department'] ?? 'University Member'));
      $clientDept = !empty($student)
          ? (string) ($student['department'] ?? 'Campus Directory')
          : (string) ($employee['position'] ?? 'Employee');
      $assignedName = (string) ($ownerInfo['name'] ?? ($userDirectory[$ownerId] ?? 'Staff #' . $ownerId));
      $assignedTier = (string) ($ownerInfo['tier_label'] ?? 'Guidance Staff');
      $serviceLabel = (string) ($ownerInfo['service_label'] ?? 'Counseling');
      $openedLabel = \App\Services\Scheduling\SchedulingClock::formatManilaSafe((string) ($case['opened_at'] ?? ''), 'M j, Y');
    ?>
    <div class="ce-patient-card">
      <div class="ce-patient-top">
        <div class="ce-patient-identity gc-patient-identity">
          <div class="gc-person-icon" aria-hidden="true">
            <img src="<?= esc(site_url('/guidance/cases/' . (int) $case['id'] . '/photo'), 'attr') ?>"
                 alt="" width="48" height="48"
                 data-avatar-fallback="<?= esc(\App\Services\ProfileAvatar::dataUri($patient), 'attr') ?>">
          </div>
          <div class="gc-identity-copy">
            <div class="ce-patient-heading gc-case-heading">
              <h2 class="h5 mb-0 fw-bold ce-patient-name"><?= esc($patient['last_name'] . ', ' . $patient['first_name']) ?></h2>
              <span class="ce-tag ce-mono fw-bold"><?= esc($case['case_number']) ?></span>
              <span class="ce-tag text-capitalize"><?= esc($case['category']) ?></span>
              <span class="ce-status-dot <?= $statusDotClass ?> text-capitalize"><?= esc($caseStatus) ?></span>
            </div>
            <div class="ce-patient-meta">
              <span><?= ($patient['kind'] ?? 'student') === 'employee' ? 'Employee' : 'Student' ?> · ID: <strong class="ce-mono"><?= esc($patient['mis_id']) ?></strong></span>
              <span class="ce-meta-sep" aria-hidden="true">·</span>
              <span><?= esc($serviceLabel) ?></span>
            </div>
          </div>
        </div>

        <div class="d-flex flex-wrap align-items-center gap-2">
          <?php if ($safetyHistoryUnavailable || $safetyDecryptionFailed): ?>
            <span class="ce-tag text-danger border-danger" role="alert">
              <i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i>
              <?= $safetyHistoryUnavailable ? 'Safety history unavailable — do not assume no risk' : 'Safety record decryption warning — verify with supervisor' ?>
            </span>
          <?php elseif ($latestSafety !== null): ?>
            <?php
              $risk = (string) ($latestSafety['risk_level'] ?? 'low');
              $riskDotClass = match ($risk) {
                  'imminent_danger', 'high' => 'ce-status-crimson',
                  'moderate' => 'ce-status-amber',
                  default => 'ce-status-sky',
              };
            ?>
            <span class="ce-tag">
              <span class="ce-status-dot <?= $riskDotClass ?>">Safety Triage: <?= esc(ucwords(str_replace('_', ' ', $risk))) ?></span>
            </span>
          <?php endif; ?>
          <span class="ce-tag">
            <i class="bi bi-shield-lock-fill" aria-hidden="true"></i> AES-256-GCM Encrypted
          </span>
        </div>
      </div>

      <div class="ce-flags-bar">
        <div class="ce-flag-cell ce-flag-cell--wide">
          <span class="ce-flag-label"><i class="bi bi-mortarboard" aria-hidden="true"></i> Affiliation</span>
          <span class="ce-flag-value"><?= esc($clientAffiliation !== '' ? $clientAffiliation : 'Not recorded') ?></span>
          <span class="small text-muted"><?= esc($clientDept) ?></span>
        </div>
        <div class="ce-flag-cell ce-flag-cell--wide">
          <span class="ce-flag-label"><i class="bi bi-person-badge" aria-hidden="true"></i> Assigned Counselor</span>
          <span class="ce-flag-value"><?= esc($assignedName) ?></span>
          <span class="small text-muted"><?= esc($assignedTier) ?></span>
        </div>
        <div class="ce-flag-cell">
          <span class="ce-flag-label"><i class="bi bi-calendar2-event" aria-hidden="true"></i> Opened</span>
          <span class="ce-flag-value ce-mono"><?= esc($openedLabel) ?></span>
          <span class="small text-muted"><?= esc($serviceLabel) ?></span>
        </div>
        <div class="ce-flag-cell">
          <span class="ce-flag-label"><i class="bi bi-layers" aria-hidden="true"></i> Records</span>
          <span class="ce-flag-value ce-mono"><?= count($sessions) ?> session<?= count($sessions) === 1 ? '' : 's' ?> · <?= number_format($controlledFormsTotal) ?> form<?= $controlledFormsTotal === 1 ? '' : 's' ?></span>
          <span class="small text-muted"><?= !empty($activeSession) ? 'Active session open' : 'No active session' ?></span>
        </div>
      </div>
    </div>

    <?php if (!empty($pendingIncomingTransfers)): ?>
      <div class="alert ce-notice ce-notice-amber">
        <div class="ce-notice-body">
          <i class="bi bi-arrow-left-right ce-notice-icon" aria-hidden="true"></i>
          <span><strong>Pending Transfer Offer:</strong> You have <?= count($pendingIncomingTransfers) ?> incoming transfer/consultation request(s) for this case.</span>
        </div>
        <button type="button" class="btn btn-outline-secondary btn-sm flex-shrink-0" data-bs-toggle="tab" data-bs-target="#tab-transfers">
          Review Transfer Offer
        </button>
      </div>
    <?php endif; ?>

    <?php if ($caseStatus === 'closed' || !$canWriteCase): ?>
      <div class="alert ce-notice ce-notice-sky">
        <div class="ce-notice-body">
          <i class="bi bi-lock ce-notice-icon" aria-hidden="true"></i>
          <div>
            <span><?= $caseStatus === 'closed' ? 'This case is closed. Review its sessions, clinical forms, and transfer history below.' : 'Read-only case access. Review sessions and encrypted history below.' ?></span>
            <?php if (isset($outcomes['closure_disposition'])): ?>
              <div class="small mt-1"><strong>Closure disposition:</strong> <?= esc($outcomes['closure_disposition']) ?></div>
            <?php endif; ?>
          </div>
        </div>
      </div>
    <?php endif; ?>
    </div>

    <?php $showCaseStatusTab = ($caseStatus !== 'closed' && $canWriteCase && empty($activeSession)); ?>

    <!-- Case Workspace Tabs Card -->
    <div class="ce-card gc-workspace-card" x-data="{ currentTab: '<?= esc($caseTab, 'attr') ?>' }">
      <div class="gc-tabs-bar" data-refresh-region="case-tabs-nav">
        <ul class="nav nav-tabs gc-workspace-tabs" role="tablist">
          <?php if (!empty($activeSession)): ?>
            <li class="nav-item">
              <button id="case-active-tab"
                      type="button"
                      role="tab"
                      aria-selected="<?= $caseTab === 'session' ? 'true' : 'false' ?>"
                      aria-controls="tab-active-session"
                      class="nav-link <?= $caseTab === 'session' ? 'active' : '' ?>"
                      data-bs-toggle="tab"
                      data-bs-target="#tab-active-session">
                <i class="bi bi-pencil-square" aria-hidden="true"></i>
                <span>Active Session #<?= esc($activeSession['session_number']) ?></span>
              </button>
            </li>
          <?php endif; ?>
          <?php if (count($sessions) > 1 || empty($activeSession)): ?>
          <li class="nav-item">
            <button id="case-history-tab"
                    type="button"
                    role="tab"
                    aria-selected="<?= $caseTab === 'timeline' ? 'true' : 'false' ?>"
                    aria-controls="tab-timeline"
                    class="nav-link <?= $caseTab === 'timeline' ? 'active' : '' ?>"
                    data-bs-toggle="tab"
                    data-bs-target="#tab-timeline">
              <i class="bi bi-clock-history" aria-hidden="true"></i>
              <span>Session History</span>
              <span class="gc-tab-count"><?= count($sessions) ?></span>
            </button>
          </li>
          <?php endif; ?>
          <li class="nav-item">
            <button id="case-clinical-forms-tab"
                    type="button"
                    role="tab"
                    aria-selected="<?= $caseTab === 'clinical-forms' ? 'true' : 'false' ?>"
                    aria-controls="tab-clinical-forms"
                    class="nav-link <?= $caseTab === 'clinical-forms' ? 'active' : '' ?>"
                    data-bs-toggle="tab"
                    data-bs-target="#tab-clinical-forms">
              <i class="bi bi-file-earmark-medical" aria-hidden="true"></i>
              <span>Clinical Forms</span>
              <span class="gc-tab-count"><?= number_format($controlledFormsTotal) ?></span>
            </button>
          </li>
          <li class="nav-item">
            <button id="case-transfers-tab"
                    type="button"
                    role="tab"
                    aria-selected="<?= $caseTab === 'transfers' ? 'true' : 'false' ?>"
                    aria-controls="tab-transfers"
                    class="nav-link <?= $caseTab === 'transfers' ? 'active' : '' ?>"
                    data-bs-toggle="tab"
                    data-bs-target="#tab-transfers">
              <i class="bi bi-people" aria-hidden="true"></i>
              <span>Transfers &amp; Supervision</span>
              <?php if (!empty($pendingIncomingTransfers)): ?>
                <span class="badge text-bg-warning ms-1"><?= count($pendingIncomingTransfers) ?></span>
              <?php endif; ?>
            </button>
          </li>
          <?php if ($showCaseStatusTab): ?>
            <li class="nav-item">
              <button id="case-status-tab"
                      type="button"
                      role="tab"
                      aria-selected="<?= $caseTab === 'status' ? 'true' : 'false' ?>"
                      aria-controls="tab-case-status"
                      class="nav-link <?= $caseTab === 'status' ? 'active' : '' ?>"
                      data-bs-toggle="tab"
                      data-bs-target="#tab-case-status">
                <i class="bi bi-sliders" aria-hidden="true"></i>
                <span>Case Status</span>
              </button>
            </li>
          <?php endif; ?>
        </ul>
      </div>

      <div class="ce-stepper-body tab-content">

        <!-- TAB 1: ACTIVE SESSION EDITOR (if open) -->
        <div class="tab-pane fade <?= (!empty($activeSession) && $caseTab === 'session') ? 'show active' : '' ?>" id="tab-active-session" role="tabpanel" aria-labelledby="case-active-tab" data-refresh-region="session-pane">
          <?php if (!empty($activeSession)): ?>
            <?php
              $actOwnerId = (int) ($activeSession['counsellor_user_id'] ?? $ownerId);
              $actInfo = $practitionerDirectory[$actOwnerId] ?? $ownerInfo;
              $actServiceLabel = $actInfo['service_label'] ?? 'Counseling';
            ?>
            <div class="d-flex flex-wrap gap-3 justify-content-between align-items-start mb-3 pb-3 border-bottom gc-session-heading">
              <div>
                <h6 class="fw-bold mb-1"><?= esc($actServiceLabel) ?> Session #<?= esc($activeSession['session_number']) ?> (<?= esc(ucwords(str_replace('_', ' ', (string) $activeSession['session_type']))) ?>)</h6>
                <small class="text-muted">Started: <?= esc(\App\Services\Scheduling\SchedulingClock::formatManilaSafe((string) ($activeSession['started_at'] ?? ''), 'h:i A · M j, Y')) ?> · Handled by: <?= esc($actInfo['name'] ?? ($userDirectory[$actOwnerId] ?? 'Staff')) ?> (<?= esc($actInfo['tier_label'] ?? 'Guidance Staff') ?>)</small>
              </div>
              <?php if ($canWriteCase): ?>
                <div class="d-flex flex-wrap gap-2 align-items-center">
                  <span class="ce-status-dot ce-status-amber">Session In Progress</span>
                  <?php if ($canAuthorClinical): ?>
                    <button type="button" class="btn btn-outline-primary btn-sm" data-bs-toggle="collapse" data-bs-target="#close-with-ccf-panel" aria-expanded="false">
                      <i class="bi bi-file-earmark-check" aria-hidden="true"></i> Close &amp; Attach CCF-009
                    </button>
                  <?php endif; ?>
                  <button type="button" class="btn btn-success btn-sm" data-bs-toggle="modal" data-bs-target="#closeSessionModal">
                    <i class="bi bi-check-circle" aria-hidden="true"></i> Close Session
                  </button>
                </div>
              <?php else: ?>
                <span class="ce-status-dot ce-status-amber">Session In Progress (Read-Only Consultation View)</span>
              <?php endif; ?>
            </div>

            <?php if ($canWriteCase): ?>
              <?php
                $canReferOnClose = ($actor['role'] ?? '') !== 'superadmin' && in_array('referrals.create', $actorPerms, true);
                $clinicReasons = is_array($clinicReferralReasons ?? null) ? $clinicReferralReasons : [];
                $todayManila = \App\Services\Scheduling\SchedulingClock::today();
                $tomorrowManila = \App\Services\Scheduling\SchedulingClock::now()->modify('+1 day')->format('Y-m-d');
                $tomorrowDisplay = \App\Services\Scheduling\SchedulingClock::formatLocalWallClock($tomorrowManila . ' 00:00:00', 'm/d/Y', date('m/d/Y'));
              ?>
              <div class="modal" id="closeSessionModal" tabindex="-1" aria-labelledby="closeSessionModalLabel" aria-hidden="true" x-data="{ referClinic: false, rescheduleNext: false }">
                <div class="modal-dialog modal-dialog-centered modal-lg">
                  <div class="modal-content">
                    <form action="<?= site_url('/guidance/sessions/' . $activeSession['id'] . '/close') ?>"
                          method="POST"
                          data-background-submit
                          @submit="bootstrap.Modal.getOrCreateInstance(document.getElementById('closeSessionModal')).hide()">
                      <?= csrf_field() ?>
                      <div class="modal-header">
                        <h5 class="modal-title fw-bold" id="closeSessionModalLabel">
                          <i class="bi bi-check2-circle me-1 text-success" aria-hidden="true"></i>
                          Close Counseling Session #<?= esc($activeSession['session_number']) ?>
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                      </div>
                      <div class="modal-body">
                        <p class="small text-muted mb-3">
                          Choose the service evaluation form for the student, and optionally refer the student to the University Clinic or reschedule a follow-up session.
                        </p>

                        <?php
                          $isAssociateProvider = !empty($actInfo['is_associate']);
                          $defaultEvalType = $isAssociateProvider
                              ? \App\Services\Guidance\GuidanceServiceEvaluationService::TYPE_PSYCHOSOCIAL
                              : \App\Services\Guidance\GuidanceServiceEvaluationService::TYPE_COUNSELING;
                        ?>
                        <div class="border rounded p-3 mb-3">
                          <label class="form-label small fw-semibold mb-1" for="closeEvalType">Student Service Evaluation Form</label>
                          <?php if ($isAssociateProvider): ?>
                            <input type="hidden" name="evaluation_type" value="<?= esc(\App\Services\Guidance\GuidanceServiceEvaluationService::TYPE_PSYCHOSOCIAL, 'attr') ?>">
                            <div class="form-control form-control-sm bg-body-secondary">Psychosocial Support Evaluation (F-OGC-GPS-PEF-008-00)</div>
                            <div class="form-text">Counselor Associates automatically issue the Psychosocial Support Evaluation form.</div>
                          <?php else: ?>
                            <select id="closeEvalType" name="evaluation_type" class="form-select form-select-sm">
                              <option value="<?= esc(\App\Services\Guidance\GuidanceServiceEvaluationService::TYPE_COUNSELING, 'attr') ?>" <?= $defaultEvalType === \App\Services\Guidance\GuidanceServiceEvaluationService::TYPE_COUNSELING ? 'selected' : '' ?>>
                                Counseling Service Evaluation (F-OGC-GCS-CEF-009-00)
                              </option>
                              <option value="<?= esc(\App\Services\Guidance\GuidanceServiceEvaluationService::TYPE_PSYCHOSOCIAL, 'attr') ?>" <?= $defaultEvalType === \App\Services\Guidance\GuidanceServiceEvaluationService::TYPE_PSYCHOSOCIAL ? 'selected' : '' ?>>
                                Psychosocial Support Evaluation (F-OGC-GPS-PEF-008-00)
                              </option>
                            </select>
                            <div class="form-text">Determines which evaluation form appears automatically in the student's Completed Visits.</div>
                          <?php endif; ?>
                        </div>

                        <?php if ($canReferOnClose && $clinicReasons !== []): ?>
                          <div class="border rounded p-3 mb-3">
                            <div class="form-check">
                              <input class="form-check-input" type="checkbox" id="closeReferClinic" name="refer_to_clinic" value="1" x-model="referClinic">
                              <label class="form-check-label fw-semibold" for="closeReferClinic">Refer student to University Clinic</label>
                            </div>
                            <div class="mt-3" x-show="referClinic" x-cloak>
                              <div class="row g-2">
                                <div class="col-md-7">
                                  <label class="form-label small mb-1" for="closeRefReason">Reason for clinic referral</label>
                                  <select id="closeRefReason" name="referral_reason_code" class="form-select form-select-sm" :required="referClinic" :disabled="!referClinic">
                                    <option value="">Select reason</option>
                                    <?php foreach ($clinicReasons as $rCode => $rLabel): ?>
                                      <option value="<?= esc($rCode, 'attr') ?>"><?= esc($rLabel) ?></option>
                                    <?php endforeach; ?>
                                  </select>
                                </div>
                                <div class="col-md-5">
                                  <label class="form-label small mb-1" for="closeRefPriority">Priority</label>
                                  <select id="closeRefPriority" name="referral_priority" class="form-select form-select-sm" :disabled="!referClinic">
                                    <option value="routine">Routine</option>
                                    <option value="urgent">Urgent</option>
                                    <option value="crisis">Crisis</option>
                                  </select>
                                </div>
                                <div class="col-12">
                                  <label class="form-label small mb-1" for="closeRefSummary">Brief handoff summary (non-confidential)</label>
                                  <textarea id="closeRefSummary" name="referral_summary" rows="2" maxlength="2000" class="form-control form-control-sm" placeholder="State the medical concern for Clinic (do not paste raw counseling notes)..." :required="referClinic" :disabled="!referClinic"></textarea>
                                </div>
                              </div>
                            </div>
                          </div>
                        <?php endif; ?>

                        <div class="border rounded p-3">
                          <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="closeRescheduleNext" name="reschedule_next" value="1" x-model="rescheduleNext">
                            <label class="form-check-label fw-semibold" for="closeRescheduleNext">Reschedule another counseling session (follow-up)</label>
                          </div>
                          <div class="mt-3" x-show="rescheduleNext" x-cloak>
                            <div class="row g-2">
                              <div class="col-md-4">
                                <label class="form-label small mb-1" for="closeNextDateDisplay">Next Session Date</label>
                                <input id="closeNextDateDisplay" type="text" class="form-control form-control-sm" data-datepicker data-target="#closeNextDate" data-min="<?= esc($todayManila, 'attr') ?>" value="<?= esc($tomorrowDisplay, 'attr') ?>" placeholder="MM/DD/YYYY" autocomplete="off" :required="rescheduleNext" :disabled="!rescheduleNext">
                                <input id="closeNextDate" type="hidden" name="next_date" value="<?= esc($tomorrowManila, 'attr') ?>" :disabled="!rescheduleNext">
                              </div>
                              <div class="col-md-3">
                                <label class="form-label small mb-1" for="closeNextTimeDisplay">Time (Manila)</label>
                                <input id="closeNextTimeDisplay" type="text" class="form-control form-control-sm" data-timepicker data-target="#closeNextTime" data-default-hours="10" data-default-minutes="0" value="10:00 AM" placeholder="hh:mm A" autocomplete="off" :required="rescheduleNext" :disabled="!rescheduleNext">
                                <input id="closeNextTime" type="hidden" name="next_time" value="10:00" :disabled="!rescheduleNext">
                              </div>
                              <div class="col-md-5">
                                <label class="form-label small mb-1" for="closeNextReason">Follow-up Note (shown to student)</label>
                                <input id="closeNextReason" type="text" name="next_reason" maxlength="255" class="form-control form-control-sm" value="Follow-up counseling session" :disabled="!rescheduleNext">
                              </div>
                            </div>
                            <div class="form-text">Must be a future date/time in Asia/Manila (past dates and past hours today are blocked). Appears immediately in the student's portal.</div>
                          </div>
                        </div>
                      </div>
                      <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-success btn-sm">
                          <i class="bi bi-check-circle me-1" aria-hidden="true"></i>
                          <span x-text="(referClinic || rescheduleNext) ? 'Apply & Close Session' : 'Close Session Only'">Close Session Only</span>
                        </button>
                      </div>
                    </form>
                  </div>
                </div>
              </div>
            <?php endif; ?>

            <?php if ($canAuthorClinical): ?>
              <div class="collapse mb-3" id="close-with-ccf-panel">
                <div class="ce-dispense-panel">
                  <h6 class="fw-bold mb-1">Close Session &amp; Attach Counseling Contact Form (F-OGC-GCS-CCF-009-00)</h6>
                  <p class="small text-muted mb-3">
                    Attaches the controlled Counseling Contact Form directly to Session #<?= esc($activeSession['session_number']) ?>.
                    Leave <em>Presenting Concern/s</em> blank to automatically reuse your saved session notes without duplicate entry.
                  </p>
                  <form action="<?= site_url('/guidance/sessions/' . $activeSession['id'] . '/close') ?>" method="POST" data-background-submit>
                    <?= csrf_field() ?>
                    <input type="hidden" name="attach_contact_sheet" value="1">
                    <div class="row g-2 mb-2">
                      <div class="col-md-3">
                        <label class="form-label" for="ccf-time-start-display">Time Started</label>
                        <input id="ccf-time-start-display" type="text" class="form-control form-control-sm" data-timepicker data-target="#ccf-time-start" placeholder="hh:mm A" autocomplete="off">
                        <input id="ccf-time-start" type="hidden" name="time_started" value="<?= esc(\App\Services\Scheduling\SchedulingClock::formatManilaSafe((string) ($activeSession['started_at'] ?? ''), 'H:i', '')) ?>">
                      </div>
                      <div class="col-md-3">
                        <label class="form-label" for="ccf-time-end-display">Time Ended</label>
                        <input id="ccf-time-end-display" type="text" class="form-control form-control-sm" data-timepicker data-target="#ccf-time-end" placeholder="hh:mm A" autocomplete="off">
                        <input id="ccf-time-end" type="hidden" name="time_ended" value="<?= esc(\App\Services\Scheduling\SchedulingClock::now()->format('H:i')) ?>">
                      </div>
                      <div class="col-md-3">
                        <label class="form-label" for="ccf-referral-source">Contact Source</label>
                        <select id="ccf-referral-source" name="referral_source" class="form-select form-select-sm" required>
                          <option value="walk_in">Walk in</option>
                          <option value="counselor_initiated" selected>Counselor-initiated</option>
                          <option value="referral">Referral</option>
                          <option value="follow_up">Follow-up</option>
                        </select>
                      </div>
                      <div class="col-md-3">
                        <label class="form-label" for="ccf-session-type">Type of Session</label>
                        <select id="ccf-session-type" name="session_type" class="form-select form-select-sm" required>
                          <option value="intake">Intake</option>
                          <option value="follow_up">Follow-up</option>
                          <option value="crisis">Crisis</option>
                          <option value="individual" selected>Individual</option>
                          <option value="group">Group</option>
                        </select>
                      </div>
                    </div>
                    <div class="mb-2">
                      <label class="form-label" for="ccf-concerns">Presenting Concern/s (Optional — reuses saved note if blank)</label>
                      <textarea id="ccf-concerns" name="presenting_concerns" rows="2" class="form-control form-control-sm" placeholder="Leave blank to import saved session note automatically"></textarea>
                    </div>
                    <div class="row g-2 mb-2">
                      <div class="col-md-6">
                        <label class="form-label" for="ccf-intervention">Intervention Plan</label>
                        <textarea id="ccf-intervention" name="intervention_plan" rows="2" class="form-control form-control-sm" required placeholder="Counseling intervention and approach"></textarea>
                      </div>
                      <div class="col-md-6">
                        <label class="form-label" for="ccf-followup">Follow up Plan (Optional)</label>
                        <textarea id="ccf-followup" name="follow_up_plan" rows="2" class="form-control form-control-sm" placeholder="Planned follow-up actions"></textarea>
                      </div>
                    </div>
                    <div class="row g-2 mb-2 align-items-center">
                      <div class="col-md-6">
                        <label class="form-label" for="ccf-next-schedule">Schedule for Next Session (Optional)</label>
                        <input id="ccf-next-schedule" type="text" name="next_session_schedule" class="form-control form-control-sm" placeholder="YYYY-MM-DD HH:MM:SS">
                      </div>
                      <div class="col-md-6 pt-md-4">
                        <div class="form-check">
                          <input class="form-check-input" type="checkbox" name="privacy_consent_acknowledged" value="1" id="ccf-privacy-consent" required>
                          <label class="form-check-label small" for="ccf-privacy-consent">
                            RA 10173 Privacy Notice &amp; Consent acknowledged
                          </label>
                        </div>
                      </div>
                    </div>
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 pt-2">
                      <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="finalize" value="1" id="ccf-finalize-check">
                        <label class="form-check-label small" for="ccf-finalize-check">
                          <?= !empty($canFinalizeDirectly) ? 'Digitally attest &amp; finalize CCF-009 immediately' : 'Submit CCF-009 for supervisor co-sign immediately' ?>
                        </label>
                      </div>
                      <button type="submit" class="btn btn-success btn-sm">
                        <i class="bi bi-check2-all" aria-hidden="true"></i> Close Session &amp; Attach CCF-009
                      </button>
                    </div>
                  </form>
                </div>
              </div>
            <?php endif; ?>

            <?php if ($canWriteCase): ?>
              <!-- Notes editor form -->
              <form action="<?= site_url('/guidance/sessions/' . $activeSession['id'] . '/notes') ?>" method="POST" data-background-submit>
                <?= csrf_field() ?>
                <div class="mb-3">
                  <div class="d-flex justify-content-between align-items-center">
                    <label for="sessionNotes" class="form-label mb-1">Confidential Session Notes</label>
                    <small id="sessionNotesByteCount" class="text-muted font-monospace" aria-live="polite">0 / 8,192 bytes</small>
                  </div>
                  <textarea name="notes"
                            id="sessionNotes"
                            rows="8"
                            class="form-control"
                            data-max-utf8-bytes="8192"
                            placeholder="Type counselor observations, client reflection, discussion points..."
                            required><?= esc($decryptedNote['text'] ?? '') ?></textarea>
                  <div class="form-text">
                    Notes are encrypted with AES-256-GCM before database write (8,192 UTF-8 byte maximum). For privacy, failed non-JS form posts do not echo plaintext back via session flash.
                  </div>
                </div>

                <div class="d-flex flex-wrap gap-3 justify-content-between align-items-center pt-3 border-top">
                  <div class="text-muted small">
                    <?php if (!empty($decryptedNote)): ?>
                      Last saved version: <strong>v<?= esc($decryptedNote['version']) ?></strong> (<?= esc(\App\Services\Scheduling\SchedulingClock::formatManilaSafe((string) ($decryptedNote['created_at'] ?? ''), 'M j, h:i A')) ?>)
                    <?php endif; ?>
                  </div>
                  <div class="d-flex flex-wrap gap-2 gc-editor-buttons">
                    <button type="submit" name="action" value="draft" formaction="<?= site_url('/guidance/sessions/' . $activeSession['id'] . '/notes') ?>" class="btn btn-outline-secondary">
                      <i class="bi bi-cloud-arrow-up" aria-hidden="true"></i> Save Draft
                    </button>
                    <button type="submit" name="action" value="finalize" formaction="<?= site_url('/guidance/sessions/' . $activeSession['id'] . '/notes') ?>" class="btn btn-primary">
                      <i class="bi bi-plus-circle" aria-hidden="true"></i> Save Note to History
                    </button>
                  </div>
                </div>
              </form>

              <?php $sessionNotesHistory = is_array($activeSessionNotes ?? null) ? $activeSessionNotes : []; ?>
              <div class="mt-4 pt-3 border-top">
                <div class="d-flex align-items-center justify-content-between mb-2">
                  <h6 class="ce-section-heading mb-0">
                    <i class="bi bi-journal-text" aria-hidden="true"></i> Notes History (<?= count($sessionNotesHistory) ?>)
                  </h6>
                  <small class="text-muted">Edit or remove entries while this session is open.</small>
                </div>
                <?php if ($sessionNotesHistory === []): ?>
                  <p class="small text-muted mb-0">No notes saved to this session yet. Type above and click <strong>Save Note to History</strong>.</p>
                <?php else: ?>
                  <div class="d-flex flex-column gap-2">
                    <?php foreach (array_reverse($sessionNotesHistory) as $noteEntry): ?>
                      <?php $noteId = (int) ($noteEntry['id'] ?? 0); ?>
                      <div class="ce-entry-card">
                        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-1">
                          <div class="small text-muted">
                            <strong>Note #<?= esc((string) ($noteEntry['version'] ?? '')) ?></strong>
                            · <?= esc(\App\Services\Scheduling\SchedulingClock::formatManilaSafe((string) ($noteEntry['created_at'] ?? ''), 'M j, Y g:i A')) ?>
                            <?php if (!empty($noteEntry['author_name'])): ?>
                              · <?= esc((string) $noteEntry['author_name']) ?>
                            <?php endif; ?>
                          </div>
                          <?php if ($noteId > 0): ?>
                            <div class="d-flex gap-1">
                              <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2" data-bs-toggle="collapse" data-bs-target="#edit-note-<?= $noteId ?>">
                                <i class="bi bi-pencil" aria-hidden="true"></i> Edit
                              </button>
                              <form action="<?= site_url('/guidance/sessions/' . $activeSession['id'] . '/notes/' . $noteId . '/delete') ?>" method="POST" data-background-submit class="d-inline" data-confirm="Delete this note entry from the session?" data-confirm-title="Delete session note" data-confirm-label="Delete note" data-confirm-tone="danger">
                                <?= csrf_field() ?>
                                <button type="submit" class="btn btn-outline-danger btn-sm py-0 px-2">
                                  <i class="bi bi-trash" aria-hidden="true"></i> Delete
                                </button>
                              </form>
                            </div>
                          <?php endif; ?>
                        </div>
                        <div class="small" style="white-space: pre-wrap;"><?= esc((string) ($noteEntry['text'] ?? '')) ?></div>
                        <?php if ($noteId > 0): ?>
                          <div class="collapse mt-2 pt-2 border-top" id="edit-note-<?= $noteId ?>">
                            <form action="<?= site_url('/guidance/sessions/' . $activeSession['id'] . '/notes/' . $noteId . '/update') ?>" method="POST" data-background-submit>
                              <?= csrf_field() ?>
                              <textarea name="notes" rows="3" class="form-control form-control-sm mb-2" required><?= esc((string) ($noteEntry['text'] ?? '')) ?></textarea>
                              <div class="d-flex justify-content-end gap-2">
                                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-toggle="collapse" data-bs-target="#edit-note-<?= $noteId ?>">Cancel</button>
                                <button type="submit" class="btn btn-primary btn-sm">Save Changes</button>
                              </div>
                            </form>
                          </div>
                        <?php endif; ?>
                      </div>
                    <?php endforeach; ?>
                  </div>
                <?php endif; ?>
              </div>
            <?php else: ?>
              <div class="alert alert-light border small mb-0">
                <i class="bi bi-lock me-1" aria-hidden="true"></i>
                <strong>Read-only view:</strong> Session notes cannot be edited in oversight, consultation, or closed-case mode.
                <?php if (!empty($decryptedNote['text'])): ?>
                  <div class="mt-2 p-2 rounded bg-body-tertiary font-monospace" style="white-space: pre-wrap;"><?= esc($decryptedNote['text']) ?></div>
                <?php endif; ?>
              </div>
            <?php endif; ?>
          <?php endif; ?>
        </div>

        <!-- TAB 2: SESSIONS & NOTES TIMELINE -->
        <div class="tab-pane fade <?= $caseTab === 'timeline' ? 'show active' : '' ?>" id="tab-timeline" role="tabpanel" aria-labelledby="case-history-tab" data-refresh-region="timeline-pane">
          <?php if (empty($sessions)): ?>
            <div class="ce-empty-row">
              <i class="bi bi-calendar-x" aria-hidden="true"></i>
              No counseling sessions recorded under this case yet. Sessions start automatically when a student's queue ticket is opened.
            </div>
          <?php else: ?>
            <div class="gc-session-list">
              <?php foreach ($sessions as $s): ?>
                <?php
                  $sOwnerId = (int) ($s['counsellor_user_id'] ?? 0);
                  $sInfo = $practitionerDirectory[$sOwnerId] ?? null;
                  $sServiceLabel = $sInfo['service_label'] ?? 'Counseling';
                  $sHandlerName = $sInfo['name'] ?? (string) ($s['counsellor_name'] ?? 'Staff');
                  $sHandlerTier = $sInfo['tier_label'] ?? '';
                  $sStatus = (string) ($s['status'] ?? '');
                  $sTone = $sStatus === 'completed' ? 'is-completed' : ($sStatus === 'in_progress' ? 'is-active' : 'is-neutral');
                  $sStarted = \App\Services\Scheduling\SchedulingClock::formatManilaSafe((string) ($s['started_at'] ?? ''), 'M j, Y · g:i A');
                  $sEnded = !empty($s['ended_at'])
                      ? \App\Services\Scheduling\SchedulingClock::formatManilaSafe((string) $s['ended_at'], 'g:i A')
                      : '';
                ?>
                <article class="gc-session-card <?= $sTone ?>">
                  <div class="gc-session-card-main">
                    <div class="gc-session-num" aria-hidden="true">
                      <span>#<?= (int) ($s['session_number'] ?? 1) ?></span>
                    </div>
                    <div class="gc-session-copy">
                      <div class="gc-session-title-row">
                        <h6 class="gc-session-title mb-0">
                          <?= esc($sServiceLabel) ?>
                          <span class="gc-session-type-pill"><?= esc(ucwords(str_replace('_', ' ', (string) $s['session_type']))) ?></span>
                        </h6>
                        <?php if ($sStatus === 'in_progress'): ?>
                          <span class="ce-status-dot ce-status-amber">In Progress</span>
                        <?php elseif ($sStatus === 'completed'): ?>
                          <span class="ce-status-dot ce-status-emerald">Completed</span>
                        <?php else: ?>
                          <span class="ce-status-dot ce-status-slate"><?= esc(ucwords(str_replace('_', ' ', $sStatus))) ?></span>
                        <?php endif; ?>
                      </div>
                      <div class="gc-session-meta">
                        <span>
                          <i class="bi bi-calendar3" aria-hidden="true"></i>
                          <?= esc($sStarted) ?><?= $sEnded !== '' ? ' – ' . esc($sEnded) : '' ?>
                        </span>
                        <span>
                          <i class="bi bi-person-badge" aria-hidden="true"></i>
                          <?= esc($sHandlerName) ?><?= $sHandlerTier !== '' ? ' · ' . esc($sHandlerTier) : '' ?>
                        </span>
                        <span>
                          <i class="bi bi-shield-lock" aria-hidden="true"></i>
                          Encrypted notes
                        </span>
                      </div>
                    </div>
                  </div>
                  <div class="gc-session-card-action">
                    <a href="<?= site_url('/guidance/sessions/' . $s['id'] . '/read') ?>" class="btn btn-outline-primary btn-sm text-nowrap" data-app-modal-open>
                      <i class="bi bi-journal-text me-1" aria-hidden="true"></i>View Decrypted Notes
                    </a>
                  </div>
                </article>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </div>

        <!-- TAB 3: CLINICAL FORMS & ATTESTATIONS -->
        <div class="tab-pane fade <?= $caseTab === 'clinical-forms' ? 'show active' : '' ?>" id="tab-clinical-forms" role="tabpanel" aria-labelledby="case-clinical-forms-tab" data-refresh-region="clinical-forms-pane">
          <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <div>
              <h6 class="ce-section-heading mb-1">
                <i class="bi bi-file-earmark-medical" aria-hidden="true"></i> Controlled Clinical Forms &amp; Attestations
              </h6>
              <small class="text-muted">AES-256-GCM encrypted clinical records with supervisor co-sign and digital attestation binding.</small>
            </div>
            <?php if ($canAuthorClinical): ?>
              <div class="d-flex flex-wrap gap-2">
                <?php
                  $qs = http_build_query(array_filter([
                      'case_id'    => (int) $case['id'],
                      'person_id'  => (int) $case['person_id'],
                      'episode_id' => !empty($episode['id']) ? (int) $episode['id'] : null,
                      'session_id' => !empty($activeSession['id']) ? (int) $activeSession['id'] : null,
                  ]));
                ?>
                <a href="<?= esc(site_url('/guidance/clinical/forms/new/psychosocial_support_interview?' . $qs)) ?>" class="btn btn-outline-primary btn-sm">
                  <i class="bi bi-plus-circle" aria-hidden="true"></i> New PIF-008
                </a>
                <a href="<?= esc(site_url('/guidance/clinical/forms/new/psychosocial_support_contact?' . $qs)) ?>" class="btn btn-outline-primary btn-sm">
                  <i class="bi bi-plus-circle" aria-hidden="true"></i> New PCF-008
                </a>
                <a href="<?= esc(site_url('/guidance/clinical/forms/new/counseling_contact_sheet?' . $qs)) ?>" class="btn btn-outline-primary btn-sm">
                  <i class="bi bi-plus-circle" aria-hidden="true"></i> New CCF-009
                </a>
              </div>
            <?php elseif ($hasClinicalAuthorPerm && !$hasEligibleClinicalProfile && !$isCaseClosed): ?>
              <span class="badge bg-light text-muted border">Active practitioner credential required to author controlled forms</span>
            <?php endif; ?>
          </div>

          <?php if (empty($controlledForms)): ?>
            <div class="ce-empty-row">
              <i class="bi bi-file-earmark-medical" aria-hidden="true"></i>
              No controlled clinical forms (PIF-008, PCF-008, or CCF-009) have been recorded for this case yet.
            </div>
          <?php else: ?>
            <div class="ce-dispense-table-wrap">
              <div class="table-responsive">
                <table class="table table-hover align-middle ce-table ce-table-mobile" data-mobile-cards="false">
                  <thead>
                    <tr>
                      <th>Form &amp; Instance</th>
                      <th>Status</th>
                      <th>Author &amp; Co-Signer Attribution</th>
                      <th>Updated</th>
                      <th class="text-end">Actions</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php foreach ($controlledForms as $cf): ?>
                      <?php
                        $cfStatus = (string) ($cf['status'] ?? 'draft');
                        $cfDotClass = match ($cfStatus) {
                            'finalized'      => 'ce-status-emerald',
                            'pending_cosign' => 'ce-status-sky',
                            default          => 'ce-status-amber',
                        };
                        $authorName = $userDirectory[(int) ($cf['created_by_user_id'] ?? 0)] ?? ('Staff #' . (int) ($cf['created_by_user_id'] ?? 0));
                        $supervisorName = !empty($cf['assigned_supervisor_user_id'])
                            ? ($userDirectory[(int) $cf['assigned_supervisor_user_id']] ?? ('Supervisor #' . (int) $cf['assigned_supervisor_user_id']))
                            : null;
                        $finalizerName = !empty($cf['finalized_by_user_id'])
                            ? ($userDirectory[(int) $cf['finalized_by_user_id']] ?? ('Staff #' . (int) $cf['finalized_by_user_id']))
                            : null;
                        $attestations = $cf['attestations'] ?? [];
                      ?>
                      <tr>
                        <td data-label="Form &amp; Instance">
                          <div class="fw-semibold"><?= esc($cf['canonical_title'] ?: $cf['internal_key']) ?></div>
                          <div class="ce-patient-sub">
                            <span class="ce-tag"><?= esc($cf['form_code']) ?></span>
                            <span class="ce-mono"><?= esc($cf['instance_number']) ?></span>
                          </div>
                        </td>
                        <td data-label="Status">
                          <span class="ce-status-dot <?= $cfDotClass ?>"><?= esc(ucwords(str_replace('_', ' ', $cfStatus))) ?></span>
                        </td>
                        <td data-label="Author &amp; Co-Signer Attribution" class="small">
                          <div>Author: <strong><?= esc($authorName) ?></strong></div>
                          <?php if ($cfStatus === 'pending_cosign' && $supervisorName !== null): ?>
                            <div class="text-muted">Awaiting co-sign: <strong><?= esc($supervisorName) ?></strong></div>
                          <?php elseif ($cfStatus === 'finalized'): ?>
                            <?php if (!empty($attestations)): ?>
                              <?php foreach ($attestations as $att): ?>
                                <?php $signerName = $userDirectory[(int) ($att['signer_user_id'] ?? 0)] ?? ($finalizerName ?? 'Signer'); ?>
                                <div class="text-success">
                                  <?= esc(ucwords(str_replace('_', ' ', (string) ($att['signer_role'] ?? 'signer')))) ?>:
                                  <strong><?= esc($signerName) ?></strong>
                                  <?php if (!empty($att['attested_at'])): ?>
                                    · <?= esc(\App\Services\Scheduling\SchedulingClock::formatManilaSafe((string) $att['attested_at'], 'M j, Y g:i A')) ?>
                                  <?php endif; ?>
                                </div>
                              <?php endforeach; ?>
                            <?php elseif ($finalizerName !== null): ?>
                              <div class="text-success">Attested by <strong><?= esc($finalizerName) ?></strong></div>
                            <?php endif; ?>
                          <?php endif; ?>
                        </td>
                        <td data-label="Updated">
                          <span class="ce-mono small text-muted">
                            <?= !empty($cf['updated_at']) ? esc(\App\Services\Scheduling\SchedulingClock::formatManilaSafe((string) $cf['updated_at'], 'M j, Y g:i A')) : '—' ?>
                          </span>
                        </td>
                        <td data-label="Actions" class="text-end">
                          <div class="d-flex flex-wrap justify-content-md-end gap-2 gc-print-group">
                            <a href="<?= esc(site_url('/guidance/clinical/forms/' . (int) $cf['id'])) ?>" class="btn btn-outline-primary btn-sm">
                              <?= $cfStatus === 'finalized' ? 'View' : ($cfStatus === 'pending_cosign' ? 'Review / Co-Sign' : 'Edit') ?>
                            </a>
                            <a href="<?= esc(site_url('/guidance/clinical/forms/' . (int) $cf['id'] . '/pdf?mode=preview')) ?>" target="_blank" rel="noopener" class="btn btn-outline-secondary btn-sm">
                              <i class="bi bi-file-earmark-pdf" aria-hidden="true"></i> PDF
                            </a>
                          </div>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            </div>
          <?php endif; ?>
          <?php if ($formsPagination !== null): ?>
            <?= view('partials/table_pagination', [
                'pagination' => $formsPagination,
                'baseUrl' => site_url('/guidance/cases/' . (int) $case['id']),
                'paginationPageParam' => 'forms_page',
                'paginationPerPageParam' => 'per_page',
                'paginationExtraQuery' => ['tab' => 'clinical-forms'],
                'paginationFragment' => 'tab-clinical-forms',
                'paginationLabel' => 'Case clinical form pages',
                'paginationNavigation' => true,
            ], ['saveData' => false]) ?>
          <?php endif; ?>
        </div>

        <!-- TAB 4: TRANSFERS & SUPERVISION -->
        <div class="tab-pane fade <?= $caseTab === 'transfers' ? 'show active' : '' ?>" id="tab-transfers" role="tabpanel" aria-labelledby="case-transfers-tab" data-refresh-region="case-actions">
          <div class="row g-4">
            <div class="col-lg-6">
              <h3 class="ce-section-heading">Pending &amp; Actionable Transfers</h3>
              <?php if (!empty($pendingIncomingTransfers)): ?>
                <?php foreach ($pendingIncomingTransfers as $pt): ?>
                  <div class="ce-dispense-panel mb-3" style="border-left: 3px solid var(--ce-amber);">
                    <div class="small fw-semibold mb-1">
                      <?= esc(ucwords(str_replace('_', ' ', (string) $pt['transfer_type']))) ?> from
                      <?= esc($userDirectory[(int) $pt['from_counsellor_user_id']] ?? ('Staff #' . (int) $pt['from_counsellor_user_id'])) ?>
                    </div>
                    <p class="small mb-2"><?= esc($pt['reason']) ?></p>
                    <form action="<?= site_url('/guidance/clinical/transfers/' . (int) $pt['id'] . '/respond') ?>" method="POST" data-background-submit>
                      <?= csrf_field() ?>
                      <input type="text" name="response_notes" class="form-control form-control-sm mb-2" maxlength="500" placeholder="Optional response notes" aria-label="Optional response notes">
                      <div class="d-flex flex-wrap gap-2">
                        <button type="submit" name="decision" value="accept" class="btn btn-success btn-sm">Accept</button>
                        <button type="submit" name="decision" value="decline" class="btn btn-outline-danger btn-sm">Decline</button>
                      </div>
                    </form>
                  </div>
                <?php endforeach; ?>
              <?php endif; ?>

              <?php if ($canRequestTransfer): ?>
                <div class="ce-dispense-panel mb-3">
                  <h4 class="h6 fw-semibold mb-2">Request Case Transfer / Consultation</h4>
                  <form action="<?= site_url('/guidance/clinical/cases/' . (int) $case['id'] . '/transfer/request') ?>" method="POST" data-background-submit>
                    <?= csrf_field() ?>
                    <div class="mb-2">
                      <label class="form-label" for="transfer-to-user">Target Counselor</label>
                      <select id="transfer-to-user" name="to_counsellor_user_id" class="form-select form-select-sm" required>
                        <option value="">Select counselor...</option>
                        <?php foreach ($counselors as $cRow): ?>
                          <?php if ((int) $cRow['id'] !== (int) ($case['counsellor_user_id'] ?? 0)): ?>
                            <?php $cName = trim(($cRow['first_name'] ?? '') . ' ' . ($cRow['last_name'] ?? '')); ?>
                            <option value="<?= (int) $cRow['id'] ?>">
                              <?= esc($cName !== '' ? $cName : $cRow['username']) ?> (<?= esc(ucwords(str_replace('_', ' ', (string) $cRow['role']))) ?>)
                            </option>
                          <?php endif; ?>
                        <?php endforeach; ?>
                      </select>
                    </div>
                    <div class="mb-2">
                      <label class="form-label" for="transfer-type">Transfer Type</label>
                      <select id="transfer-type" name="transfer_type" class="form-select form-select-sm" required>
                        <option value="consultation">Consultation (Read-Only)</option>
                        <option value="full_transfer">Full Case Transfer</option>
                      </select>
                    </div>
                    <div class="mb-2">
                      <label class="form-label" for="transfer-reason">Reason</label>
                      <textarea id="transfer-reason" name="reason" rows="2" maxlength="500" class="form-control form-control-sm" required placeholder="Clinical handover or consultation reason"></textarea>
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm">Send Transfer Request</button>
                  </form>
                </div>
              <?php endif; ?>

              <?php if ($canReassign): ?>
                <div class="ce-dispense-panel">
                  <h4 class="h6 fw-semibold mb-2">Supervisor Reassignment</h4>
                  <form action="<?= site_url('/guidance/clinical/cases/' . (int) $case['id'] . '/reassign') ?>"
                        method="POST"
                        data-background-submit
                        data-confirm="Reassign ownership of this counseling case to the selected counselor? This change is logged in the assignment ledger."
                        data-confirm-title="Reassign Case"
                        data-confirm-label="Yes, Reassign"
                        data-confirm-tone="danger">
                    <?= csrf_field() ?>
                    <div class="mb-2">
                      <label class="form-label" for="reassign-to-user">Assign Counselor</label>
                      <select id="reassign-to-user" name="new_counsellor_user_id" class="form-select form-select-sm" required>
                        <option value="">Select counselor...</option>
                        <?php foreach ($counselors as $cRow): ?>
                          <?php $cName = trim(($cRow['first_name'] ?? '') . ' ' . ($cRow['last_name'] ?? '')); ?>
                          <option value="<?= (int) $cRow['id'] ?>" <?= (int) $cRow['id'] === (int) ($case['counsellor_user_id'] ?? 0) ? 'selected' : '' ?>>
                            <?= esc($cName !== '' ? $cName : $cRow['username']) ?>
                          </option>
                        <?php endforeach; ?>
                      </select>
                    </div>
                    <div class="mb-2">
                      <label class="form-label" for="reassign-reason">Audit Reason</label>
                      <textarea id="reassign-reason" name="reason" rows="2" maxlength="500" class="form-control form-control-sm" required placeholder="Supervisor reassignment justification"></textarea>
                    </div>
                    <button type="submit" class="btn btn-outline-danger btn-sm">Reassign Case</button>
                  </form>
                </div>
              <?php endif; ?>

              <?php if (empty($pendingIncomingTransfers) && !$canRequestTransfer && !$canReassign): ?>
                <p class="small text-muted">No transfer actions are available for your current role on this case.</p>
              <?php endif; ?>
            </div>

            <div class="col-lg-6">
              <h3 class="ce-section-heading">Assignment &amp; Transfer History</h3>
              <?php if (empty($assignments) && empty($transfers)): ?>
                <p class="small text-muted">No assignment changes or transfers recorded yet.</p>
              <?php else: ?>
                <?php if (!empty($assignments)): ?>
                  <div class="mb-3">
                    <div class="ce-kv-label mb-2">Counselor Assignments</div>
                    <div class="ce-entry-list">
                      <?php foreach ($assignments as $a): ?>
                        <div class="ce-entry-card">
                          <div class="ce-entry-head">
                            <strong><?= esc($userDirectory[(int) $a['counsellor_user_id']] ?? ('Staff #' . (int) $a['counsellor_user_id'])) ?></strong>
                            <span class="ce-tag"><?= esc(ucwords(str_replace('_', ' ', (string) $a['assignment_type']))) ?></span>
                          </div>
                          <div class="ce-entry-notes mt-0">
                            Assigned: <?= esc(\App\Services\Scheduling\SchedulingClock::formatManilaSafe((string) ($a['assigned_at'] ?? ''), 'M j, Y g:i A')) ?>
                            <?php if (!empty($a['relinquished_at'])): ?>
                              · Ended: <?= esc(\App\Services\Scheduling\SchedulingClock::formatManilaSafe((string) $a['relinquished_at'], 'M j, Y g:i A')) ?>
                            <?php endif; ?>
                          </div>
                          <?php if (!empty($a['reason'])): ?>
                            <div class="ce-entry-notes"><?= esc($a['reason']) ?></div>
                          <?php endif; ?>
                        </div>
                      <?php endforeach; ?>
                    </div>
                  </div>
                <?php endif; ?>

                <?php if (!empty($transfers)): ?>
                  <div>
                    <div class="ce-kv-label mb-2">Transfer Requests</div>
                    <div class="ce-entry-list">
                      <?php foreach ($transfers as $t): ?>
                        <?php
                          $tStatus = (string) ($t['status'] ?? 'pending');
                          $tCardMod = $tStatus === 'accepted' ? 'ce-entry-card--normal' : ($tStatus === 'declined' ? 'ce-entry-card--abnormal' : 'ce-entry-card--pending');
                          $tDotMod = $tStatus === 'accepted' ? 'ce-status-emerald' : ($tStatus === 'declined' ? 'ce-status-crimson' : 'ce-status-amber');
                        ?>
                        <div class="ce-entry-card <?= $tCardMod ?>">
                          <div class="ce-entry-head">
                            <span>
                              <?= esc($userDirectory[(int) $t['from_counsellor_user_id']] ?? ('#' . (int) $t['from_counsellor_user_id'])) ?>
                              <i class="bi bi-arrow-right mx-1" aria-hidden="true"></i>
                              <?= esc($userDirectory[(int) $t['to_counsellor_user_id']] ?? ('#' . (int) $t['to_counsellor_user_id'])) ?>
                            </span>
                            <span class="ce-status-dot <?= $tDotMod ?>"><?= esc(ucfirst($tStatus)) ?></span>
                          </div>
                          <div class="ce-entry-notes mt-0"><?= esc(ucwords(str_replace('_', ' ', (string) $t['transfer_type']))) ?> · <?= esc($t['reason']) ?></div>
                        </div>
                      <?php endforeach; ?>
                    </div>
                  </div>
                <?php endif; ?>
              <?php endif; ?>
            </div>
          </div>
        </div>

        <!-- TAB 5: CASE STATUS -->
        <?php if ($showCaseStatusTab): ?>
          <div class="tab-pane fade <?= $caseTab === 'status' ? 'show active' : '' ?>" id="tab-case-status" role="tabpanel" aria-labelledby="case-status-tab">
            <div class="gc-status-panel gc-status-panel--tab">
              <p class="small text-muted mb-3">Status changes require your explicit confirmation. Closing a session does not close the case.</p>
              <?php if (in_array($caseStatus, ['open', 'active'], true)): ?>
                <form action="<?= site_url('/guidance/cases/' . (int) $case['id'] . '/monitor') ?>"
                      method="POST"
                      data-background-submit
                      class="gc-status-row"
                      data-confirm="Move this case to monitoring? This is an explicit staff decision, not an inferred outcome."
                      data-confirm-title="Monitor case"
                      data-confirm-label="Move to monitoring"
                      data-confirm-tone="warning">
                  <?= csrf_field() ?>
                  <div>
                    <h3 class="h6 fw-semibold mb-1">Move to monitoring</h3>
                    <p class="small text-muted mb-2">Keep the case open for ongoing observation and follow-up.</p>
                    <label class="gc-confirm-label">
                      <input type="checkbox" name="confirmed" value="1" required> Confirm monitoring
                    </label>
                  </div>
                  <button type="submit" class="btn btn-outline-primary">
                    <i class="bi bi-eye" aria-hidden="true"></i> Move to Monitoring
                  </button>
                </form>
              <?php endif; ?>

              <form action="<?= site_url('/guidance/cases/' . (int) $case['id'] . '/close') ?>"
                    method="POST"
                    data-background-submit
                    class="gc-status-row"
                    data-confirm="Close this counseling case? No new sessions can be opened after closure."
                    data-confirm-title="Close case"
                    data-confirm-label="Close case"
                    data-confirm-tone="warning">
                <?= csrf_field() ?>
                <div>
                  <h3 class="h6 fw-semibold mb-1">Close this case</h3>
                  <p class="small text-muted mb-2">No new sessions can be opened after closure.</p>
                  <label class="form-label" for="closure-disposition">Closure disposition</label>
                  <textarea id="closure-disposition"
                            name="closure_disposition"
                            class="form-control form-control-sm mb-2"
                            rows="2"
                            maxlength="2000"
                            required
                            placeholder="Record the case outcome and closure reason"></textarea>
                  <label class="gc-confirm-label">
                    <input type="checkbox" name="confirmed" value="1" required> Confirm case closure
                  </label>
                </div>
                <button type="submit" class="btn btn-outline-danger">
                  <i class="bi bi-folder-x" aria-hidden="true"></i> Close Case
                </button>
              </form>
            </div>
          </div>
        <?php endif; ?>

      </div>
    </div>
  </div>
</section>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script>
(function () {
  if (window.synapseGuidanceTabs) return;
  window.synapseGuidanceTabs = true;
  // Copy only tab presentation into the detached server main, never note contents.
  document.addEventListener('synapse:before-swap', event => {
    const old = event.detail.root.querySelector('[data-guidance-case]');
    const next = event.detail.incoming?.querySelector('[data-guidance-case]');
    if (!old || !next || old.dataset.guidanceCase !== next.dataset.guidanceCase) return;
    const target = old.querySelector('[data-bs-toggle="tab"].active')?.dataset.bsTarget;
    const tabs = [...next.querySelectorAll('[data-bs-toggle="tab"]')];
    if (!tabs.some(tab => tab.dataset.bsTarget === target)) return;
    tabs.forEach(tab => {
      const active = tab.dataset.bsTarget === target;
      tab.classList.toggle('active', active);
      tab.setAttribute('aria-selected', String(active));
      const pane = next.querySelector(tab.dataset.bsTarget);
      pane?.classList.toggle('active', active);
      pane?.classList.toggle('show', active);
    });
  });
  const bindByteCounter = () => {
    const textarea = document.getElementById('sessionNotes');
    const counter = document.getElementById('sessionNotesByteCount');
    if (!textarea || !counter || textarea.dataset.byteCounterBound) return;
    textarea.dataset.byteCounterBound = '1';
    const maxBytes = parseInt(textarea.dataset.maxUtf8Bytes || '8192', 10);
    const encoder = typeof TextEncoder !== 'undefined' ? new TextEncoder() : null;
    const update = () => {
      const bytes = encoder ? encoder.encode(textarea.value).length : textarea.value.length;
      counter.textContent = bytes.toLocaleString() + ' / ' + maxBytes.toLocaleString() + ' bytes';
      counter.classList.toggle('text-danger', bytes > maxBytes);
      counter.classList.toggle('fw-bold', bytes > maxBytes);
      counter.classList.toggle('text-muted', bytes <= maxBytes);
      if (bytes > maxBytes) {
        textarea.setCustomValidity('Session notes exceed the ' + maxBytes.toLocaleString() + '-byte UTF-8 limit.');
      } else {
        textarea.setCustomValidity('');
      }
    };
    textarea.addEventListener('input', update);
    update();
  };
  bindByteCounter();
  document.addEventListener('synapse:after-swap', bindByteCounter);
  document.addEventListener('synapse:region-load', bindByteCounter);
})();
</script>
<?= $this->endSection() ?>
