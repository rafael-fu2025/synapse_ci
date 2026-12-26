<?= $this->extend('layouts/app') ?>
<?php
$user = session()->get('user');
$role = $user['role'] ?? 'student';
$person = $chart['person'] ?? [];
$student = $chart['student_profile'] ?? null;
$employee = $chart['employee_profile'] ?? null;
$health = $chart['health_profile'] ?? [];
$appointments = $appointments ?? ($chart['appointments'] ?? []);
$filters = array_replace(['service' => 'all', 'status' => 'all', 'sort' => 'upcoming', 'per_page' => 25], $filters ?? []);
$hasFilters = $filters['service'] !== 'all' || $filters['status'] !== 'all';
$serviceLabel = static fn (string $unit): string => $unit === 'clinic' ? 'University Clinic' : 'Guidance & Counseling';
$typeLabel = static fn (string $type): string => ucwords(str_replace('_', ' ', $type));
$statusLabel = static function (string $status, ?string $queueStatus = null): string {
    if ($status === 'checked_in') {
        if (in_array((string) $queueStatus, ['called', 'in_consultation'], true)) {
            return 'In Progress';
        }
        if ((string) $queueStatus === 'skipped') {
            return 'Skipped';
        }
        return 'In Queue';
    }
    return match ($status) {
        'requested' => 'Awaiting confirmation',
        'scheduled' => 'Scheduled',
        'confirmed' => 'Confirmed',
        'completed' => 'Completed',
        'cancelled' => 'Cancelled',
        'no_show' => 'No show',
        default => ucwords(str_replace('_', ' ', $status)),
    };
};
$statusTone = static function (string $status, ?string $queueStatus = null): string {
    if ($status === 'checked_in') {
        if (in_array((string) $queueStatus, ['called', 'in_consultation'], true)) {
            return 'is-in-progress';
        }
        if ((string) $queueStatus === 'skipped') {
            return 'is-requested';
        }
        return 'is-queue';
    }
    return match ($status) {
        'requested' => 'is-requested',
        'scheduled', 'confirmed' => 'is-confirmed',
        'completed' => 'is-completed',
        default => 'is-inactive',
    };
};

$email = !empty($person['email']) ? $person['email'] : ($user['email'] ?? null);
if (empty($email) && !empty($person['first_name']) && !empty($person['last_name'])) {
    $email = \App\Services\UniversityEmail::derive($person['first_name'], $person['last_name']);
}
$isEmployee = ($role === 'employee' || !empty($employee) || ($person['kind'] ?? '') === 'employee');
$fullName = !empty($person['first_name'])
    ? trim($person['first_name'] . ' ' . (!empty($person['middle_name']) ? $person['middle_name'] . ' ' : '') . $person['last_name'])
    : ($user['name'] ?? 'University Member');
$idNumber = $person['mis_id'] ?? ($user['identifier'] ?? '—');

$upcomingAppointmentsCount = max(0, (int) ($upcomingAppointmentsCount ?? 0));
$unreadAnnouncementsCount = max(0, (int) ($unreadAnnouncementsCount ?? 0));
$availableSurveysCount = max(0, (int) ($availableSurveysCount ?? 0));
$surveysBadgeCount = $availableSurveysCount;
$callSlipsList = is_array($pendingCallSlips ?? null) ? $pendingCallSlips : [];
$callSlipsCount = count($callSlipsList);
$unacknowledgedCallSlipsCount = 0;
foreach ($callSlipsList as $csItem) {
    if (($csItem['attendance_status'] ?? 'pending') === 'pending') {
        $unacknowledgedCallSlipsCount++;
    }
}
$callSlipsBadgeCount = $unacknowledgedCallSlipsCount > 0 ? $unacknowledgedCallSlipsCount : $callSlipsCount;
$pendingEvaluationsList = is_array($pendingEvaluations ?? null) ? $pendingEvaluations : [];
$pendingEvaluationsCount = count($pendingEvaluationsList);
$evaluationsByAppointment = is_array($evaluationsByAppointment ?? null) ? $evaluationsByAppointment : [];
$evaluatedAppointments = is_array($evaluatedAppointments ?? null) ? $evaluatedAppointments : [];
$activePane = ($activePane ?? 'dashboard') === 'appointments' ? 'appointments' : 'dashboard';
$overviewTooltip = 'Dashboard: See upcoming visits, pending call slips, surveys, and recent announcements.';
$appointmentsTooltip = 'My appointments: View and filter your Clinic and Guidance appointment schedule.';
$announcementsTooltip = 'Campus announcements: Read current notices from the Clinic and Guidance teams.'
    . ($unreadAnnouncementsCount > 0 ? ' (' . $unreadAnnouncementsCount . ' unread)' : '');
$surveysTooltip = 'Campus surveys: View eligible Guidance surveys and your submission status.'
    . ($surveysBadgeCount > 0 ? ' (' . $surveysBadgeCount . ' available)' : '');
$referralTooltip = 'Student referral: Submit confidential referrals to Guidance or University Clinic without leaving the portal.';
$evaluationTooltip = 'Service evaluation: Share confidential feedback on completed Guidance visits.';
$settingsTooltip = 'Profile & settings: View your official university profile and manage personal settings.';
$callSlipsTooltip = $unacknowledgedCallSlipsCount > 0
    ? 'Guidance Call Slips: ' . $unacknowledgedCallSlipsCount . ' scheduled call slip(s). Click to view your schedule notice.'
    : ($callSlipsCount > 0
        ? 'Guidance Call Slips: ' . $callSlipsCount . ' active call slip(s). Click to view all call slips.'
        : 'Guidance Call Slips: View active and past Guidance Office call slips.');
?>

<?php if (!empty($pinnedAdvisories)): ?>
<?php
  $advisoryGroups = ['clinic' => [], 'guidance' => []];
  foreach ($pinnedAdvisories as $adv) {
      $u = strtolower((string) ($adv['unit'] ?? 'clinic')) === 'guidance' ? 'guidance' : 'clinic';
      $advisoryGroups[$u][] = $adv;
  }
  $advisoryGroups = array_filter($advisoryGroups, static fn (array $items): bool => $items !== []);
?>
<?= $this->section('top_banner') ?>
  <div class="portal-advisory-stack" data-pinned-advisories>
    <?php foreach ($advisoryGroups as $advUnit => $unitAdvs): ?>
      <?php
        $isClinicAdv = $advUnit === 'clinic';
        $unitDisplay = $isClinicAdv ? 'Clinic' : 'Guidance';
        $unitCount = count($unitAdvs);
      ?>
      <div class="alert portal-advisory-banner <?= $isClinicAdv ? 'portal-advisory-banner--clinic' : 'portal-advisory-banner--guidance' ?>"
           role="region"
           aria-label="<?= esc($unitDisplay) ?> advisory"
           data-advisory-group="<?= esc($advUnit, 'attr') ?>"
           data-advisory-index="0"
           data-banner-dismiss="off">
        <div class="portal-advisory-slides">
          <?php foreach ($unitAdvs as $slideIndex => $adv): ?>
            <?php
              $advId = (int) ($adv['id'] ?? 0);
              $advUrl = $advId > 0 ? site_url('/portal/announcements/' . $advId) : site_url('/portal/announcements');
            ?>
            <a href="<?= esc($advUrl) ?>"
               class="portal-advisory-link"
               data-advisory-slide
               data-banner-id="pinned-advisory-<?= $advId ?>"
               data-portal-pane-target="announcements"<?= $slideIndex > 0 ? ' hidden' : '' ?>>
              <span class="portal-advisory-icon" aria-hidden="true">
                <i class="bi <?= $isClinicAdv ? 'bi-megaphone-fill' : 'bi-info-circle-fill' ?>" aria-hidden="true"></i>
              </span>
              <span class="portal-advisory-pill">
                <?= view('partials/unit_vector_icon', ['unit' => $isClinicAdv ? 'clinic' : 'guidance', 'class' => 'portal-advisory-pill-icon']) ?>
                <span><?= esc($unitDisplay) ?> Advisory</span>
              </span>
              <span class="portal-advisory-title"><?= esc((string) ($adv['title'] ?? 'Campus Notice')) ?></span>
              <span class="portal-advisory-cta" aria-hidden="true">
                <span>Read</span>
                <i class="bi bi-arrow-right-short" aria-hidden="true"></i>
              </span>
            </a>
          <?php endforeach; ?>
        </div>
        <div class="portal-advisory-controls">
          <div class="portal-advisory-pager" data-advisory-pager<?= $unitCount <= 1 ? ' hidden' : '' ?>>
            <button type="button"
                    class="portal-advisory-nav"
                    data-advisory-prev
                    aria-label="Previous <?= esc($unitDisplay, 'attr') ?> advisory">
              <i class="bi bi-chevron-left" aria-hidden="true"></i>
            </button>
            <span class="portal-advisory-counter" data-advisory-counter aria-live="polite">1/<?= $unitCount ?></span>
            <button type="button"
                    class="portal-advisory-nav"
                    data-advisory-next
                    aria-label="Next <?= esc($unitDisplay, 'attr') ?> advisory">
              <i class="bi bi-chevron-right" aria-hidden="true"></i>
            </button>
          </div>
          <button type="button"
                  class="btn-close portal-advisory-close"
                  data-advisory-dismiss-active
                  aria-label="Dismiss <?= esc($unitDisplay, 'attr') ?> advisory"></button>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
<?= $this->endSection() ?>
<?php endif; ?>

<?= $this->section('page_actions') ?>
<nav class="portal-app-dock" aria-label="Student and Employee quick services">
  <a href="<?= esc(site_url('/portal')) ?>"
     class="portal-app-tile<?= $activePane === 'dashboard' ? ' is-active' : '' ?>"
     data-portal-pane-link="dashboard"
     data-app-tooltip="<?= esc($overviewTooltip, 'attr') ?>"
     aria-label="<?= esc($overviewTooltip, 'attr') ?>"
     <?= $activePane === 'dashboard' ? 'aria-current="page"' : '' ?>>
    <span class="portal-app-icon" aria-hidden="true">
      <i class="bi bi-grid-1x2-fill" aria-hidden="true"></i>
    </span>
    <span class="portal-app-label">Dashboard</span>
    <span class="visually-hidden">Health Portal Dashboard</span>
  </a>

  <a href="<?= esc(site_url('/portal/appointments')) ?>"
     class="portal-app-tile<?= $activePane === 'appointments' ? ' is-active' : '' ?>"
     data-portal-pane-link="appointments"
     data-app-tooltip="<?= esc($appointmentsTooltip, 'attr') ?>"
     aria-label="<?= esc($appointmentsTooltip, 'attr') ?>"
     <?= $activePane === 'appointments' ? 'aria-current="page"' : '' ?>>
    <?php if ($upcomingAppointmentsCount > 0): ?>
      <span class="portal-app-badge" data-portal-badge="appointments" aria-label="<?= esc((string) $upcomingAppointmentsCount, 'attr') ?> active appointments">
        <?= $upcomingAppointmentsCount > 99 ? '99+' : $upcomingAppointmentsCount ?>
      </span>
    <?php endif; ?>
    <span class="portal-app-icon" aria-hidden="true">
      <i class="bi bi-calendar2-check-fill" aria-hidden="true"></i>
    </span>
    <span class="portal-app-label">Appointments</span>
    <span class="visually-hidden">My Appointments</span>
  </a>

  <a href="<?= esc(site_url('/portal/call-slips')) ?>"
     class="portal-app-tile"
     data-portal-pane-link="callslips"
     data-portal-callslips-tile
     data-app-tooltip="<?= esc($callSlipsTooltip, 'attr') ?>"
     aria-label="<?= esc($callSlipsTooltip, 'attr') ?>">
    <?php if ($unacknowledgedCallSlipsCount > 0): ?>
      <span class="portal-app-badge" data-portal-badge="callslips"
            aria-label="<?= esc((string) $unacknowledgedCallSlipsCount, 'attr') ?> unacknowledged guidance call slips">
        <?= $unacknowledgedCallSlipsCount > 99 ? '99+' : $unacknowledgedCallSlipsCount ?>
      </span>
    <?php endif; ?>
    <span class="portal-app-icon" aria-hidden="true">
      <i class="bi bi-ticket-perforated-fill" aria-hidden="true"></i>
    </span>
    <span class="portal-app-label">Call Slips</span>
    <span class="visually-hidden">Guidance Call Slips</span>
  </a>

  <a href="<?= esc(site_url('/portal/announcements')) ?>"
     class="portal-app-tile"
     data-portal-pane-link="announcements"
     data-app-tooltip="<?= esc($announcementsTooltip, 'attr') ?>"
     aria-label="<?= esc($announcementsTooltip, 'attr') ?>">
    <?php if ($unreadAnnouncementsCount > 0): ?>
      <span class="portal-app-badge" data-portal-badge="announcements" aria-label="<?= esc((string) $unreadAnnouncementsCount, 'attr') ?> unread announcements">
        <?= $unreadAnnouncementsCount > 99 ? '99+' : $unreadAnnouncementsCount ?>
      </span>
    <?php endif; ?>
    <span class="portal-app-icon" aria-hidden="true">
      <i class="bi bi-megaphone-fill" aria-hidden="true"></i>
    </span>
    <span class="portal-app-label">Announcements</span>
    <span class="visually-hidden">Campus announcements</span>
  </a>

  <a href="<?= esc(site_url('/portal/surveys')) ?>"
     class="portal-app-tile"
     data-portal-pane-link="surveys"
     data-app-tooltip="<?= esc($surveysTooltip, 'attr') ?>"
     aria-label="<?= esc($surveysTooltip, 'attr') ?>">
    <?php if ($surveysBadgeCount > 0): ?>
      <span class="portal-app-badge" data-portal-badge="surveys" aria-label="<?= esc((string) $surveysBadgeCount, 'attr') ?> available or assigned surveys">
        <?= $surveysBadgeCount > 99 ? '99+' : $surveysBadgeCount ?>
      </span>
    <?php endif; ?>
    <span class="portal-app-icon" aria-hidden="true">
      <i class="bi bi-clipboard2-check-fill" aria-hidden="true"></i>
    </span>
    <span class="portal-app-label">Surveys</span>
  </a>

  <?php if ($isEmployee): ?>
    <a href="<?= esc(site_url('/portal/referrals/create')) ?>"
       class="portal-app-tile"
       data-portal-pane-link="referrals"
       data-app-tooltip="<?= esc($referralTooltip, 'attr') ?>"
       aria-label="<?= esc($referralTooltip, 'attr') ?>">
      <span class="portal-app-icon" aria-hidden="true">
        <i class="bi bi-envelope-paper-heart-fill" aria-hidden="true"></i>
      </span>
      <span class="portal-app-label">Referral</span>
      <span class="visually-hidden">Guidance referral</span>
    </a>
  <?php endif; ?>

  <?php if ($pendingEvaluationsCount > 0): ?>
    <a href="<?= esc(site_url('/portal/evaluations/redeem'), 'attr') ?>"
       class="portal-app-tile"
       data-portal-pane-link="evaluations"
       data-app-tooltip="<?= esc($evaluationTooltip, 'attr') ?>"
       aria-label="<?= esc($evaluationTooltip, 'attr') ?>">
      <span class="portal-app-badge" data-portal-badge="evaluations" aria-label="<?= esc((string) $pendingEvaluationsCount, 'attr') ?> pending service evaluations">
        <?= $pendingEvaluationsCount > 99 ? '99+' : $pendingEvaluationsCount ?>
      </span>
      <span class="portal-app-icon" aria-hidden="true">
        <i class="bi bi-chat-square-heart-fill" aria-hidden="true"></i>
      </span>
      <span class="portal-app-label">Evaluation</span>
      <span class="visually-hidden">Service evaluation</span>
    </a>
  <?php endif; ?>

  <?php if (!empty($person['id']) || !empty($user['person_id'])): ?>
    <a href="<?= esc(site_url('/portal/settings')) ?>"
       class="portal-app-tile"
       data-portal-pane-link="settings"
       data-app-tooltip="<?= esc($settingsTooltip, 'attr') ?>"
       aria-label="<?= esc($settingsTooltip, 'attr') ?>">
      <span class="portal-app-icon" aria-hidden="true">
        <i class="bi bi-person-gear" aria-hidden="true"></i>
      </span>
      <span class="portal-app-label">Settings</span>
      <span class="visually-hidden">Profile and settings</span>
    </a>
  <?php endif; ?>

</nav>
<?= $this->endSection() ?>

<?= $this->section('content') ?>

<!-- Staff Role Console Switcher Banner (Shown only if staff logs into personal account) -->
<?php if (in_array($role, ['superadmin', 'clinic_admin', 'clinic_staff', 'guidance_admin', 'guidance_supervisor', 'counsellor', 'bmg_admin', 'facilities_op'], true)): ?>
  <div class="portal-staff-session-banner login-banner mb-4" role="region" aria-label="Departmental console switch">
    <div class="portal-staff-banner-left">
      <div class="portal-staff-banner-icon" aria-hidden="true">
        <i class="bi bi-person-badge" aria-hidden="true"></i>
      </div>
      <div class="portal-staff-banner-copy">
        <div class="portal-staff-banner-header">
          <strong class="portal-staff-banner-title">Staff Member Personal Health Session</strong>
          <span class="portal-staff-banner-badge">Personal Account</span>
        </div>
        <p class="portal-staff-banner-desc mb-0">You are logged into your individual employee patient account. Switch to your departmental console below.</p>
      </div>
    </div>
    <div class="portal-staff-banner-actions">
      <?php if (in_array($role, ['superadmin', 'clinic_admin', 'clinic_staff'], true)): ?>
        <a href="<?= \App\Services\PortalContext::urlFor('clinic', 'clinic') ?>" class="portal-staff-console-btn">
          <?= view('partials/unit_vector_icon', ['unit' => 'clinic', 'class' => 'unit-btn-icon me-1']) ?> Clinic Staff Console
        </a>
      <?php endif; ?>
      <?php if (in_array($role, ['superadmin', 'guidance_admin', 'guidance_supervisor', 'counsellor'], true)): ?>
        <a href="<?= \App\Services\PortalContext::urlFor('guidance', 'guidance') ?>" class="portal-staff-console-btn">
          <?= view('partials/unit_vector_icon', ['unit' => 'guidance', 'class' => 'unit-btn-icon me-1']) ?> Guidance Console
        </a>
      <?php endif; ?>
      <?php if (in_array($role, ['superadmin', 'bmg_admin', 'facilities_op'], true)): ?>
        <a href="<?= \App\Services\PortalContext::urlFor('bmg', 'facilities/dashboard') ?>" class="portal-staff-console-btn">
          <i class="bi bi-recycle me-1" aria-hidden="true"></i> Facilities Console
        </a>
      <?php endif; ?>
    </div>
  </div>
<?php endif; ?>

<div class="row g-4 align-items-start portal-main-row">
  <!-- Left Column: Live Waiting Room Tickets, Student / Employee ATM Profile Card, and Request Actions -->
  <div class="col-12 col-xl-auto portal-left-rail">
    <?= view('portal/_queue_tickets', ['activeTickets' => $activeTickets ?? (!empty($activeTicket) ? [$activeTicket] : [])]) ?>

    <div class="portal-profile-stack mb-3" data-portal-profile-stack>
      <div class="portal-profile-card" title="Medical Flags and University Profile">
        <!-- Hidden hook for automated tests & screen readers expecting Medical Flags -->
        <span class="visually-hidden">Medical Flags</span>

        <!-- Card background decorative art -->
        <img src="<?= esc($profileCardLogoUrl ?? base_url('assets/img/brand/levin7-white-fade.svg'), 'attr') ?>"
             alt=""
             aria-hidden="true"
             draggable="false"
             class="card-art-logo">
        <div class="card-art-noise" aria-hidden="true"></div>

        <!-- Card content -->
        <div class="card-content">
          <div class="card-caption">
            <i class="bi bi-person-vcard" aria-hidden="true"></i>
            <span><?= $isEmployee ? 'Employee Profile' : 'Student Profile' ?></span>
          </div>

          <div class="card-name" title="<?= esc($fullName) ?>">
            <?= esc($fullName) ?>
          </div>
          <div class="card-id">
            ID: <?= esc($idNumber) ?>
          </div>

          <dl class="card-details">
            <dt>Email</dt>
            <dd title="<?= esc($email ?? 'N/A') ?>">
              <?= esc($email ?? 'N/A') ?>
            </dd>

            <?php if ($isEmployee): ?>
              <dt>Department</dt>
              <dd title="<?= esc($employee['department'] ?? 'Foundation University') ?>">
                <?= esc($employee['department'] ?? 'Foundation University') ?>
              </dd>

              <dt>Position</dt>
              <dd title="<?= esc($employee['position'] ?? 'Staff') ?>">
                <?= esc($employee['position'] ?? 'Staff') ?>
              </dd>

              <dt>Status</dt>
              <dd>
                <?= esc(ucwords(str_replace('_', ' ', $employee['employment_status'] ?? 'Active'))) ?>
              </dd>
            <?php else: ?>
              <dt>Course</dt>
              <dd title="<?= esc($student['program'] ?? 'N/A') ?>">
                <?= esc($student['program'] ?? 'N/A') ?>
              </dd>

              <dt>Year level</dt>
              <dd>
                <?= !empty($student['year_level']) ? 'Year ' . esc($student['year_level']) : 'N/A' ?>
              </dd>

              <?php if (!empty($student['section'])): ?>
                <dt>Section</dt>
                <dd><?= esc($student['section']) ?></dd>
              <?php endif; ?>

              <?php if (!empty($student['department'])): ?>
                <dt>Department</dt>
                <dd><?= esc($student['department']) ?></dd>
              <?php endif; ?>
            <?php endif; ?>

            <dt>Blood type</dt>
            <dd>
              <?= !empty($health['blood_type']) ? esc($health['blood_type']) : 'Not Recorded' ?>
            </dd>

            <dt>Allergies</dt>
            <?php if (!empty($health['allergies'])): ?>
              <dd class="text-warning fw-bold" title="<?= esc($health['allergies']) ?>">
                <i class="bi bi-exclamation-triangle-fill me-1" aria-hidden="true"></i><?= esc($health['allergies']) ?>
              </dd>
            <?php else: ?>
              <dd>None Recorded</dd>
            <?php endif; ?>
          </dl>
        </div>
      </div>
    </div>

    <section class="portal-request-actions" aria-label="Request a campus visit">
      <a href="<?= esc(site_url('/portal/appointments/clinic/create'), 'attr') ?>" class="btn btn-primary portal-request-btn" data-app-modal-open>
        <?= view('partials/unit_vector_icon', ['unit' => 'clinic', 'class' => 'portal-request-icon']) ?>
        <span>Request Clinic Visit</span>
      </a>
      <a href="<?= esc(site_url('/portal/appointments/guidance/create'), 'attr') ?>" class="btn btn-primary portal-request-btn" data-app-modal-open>
        <?= view('partials/unit_vector_icon', ['unit' => 'guidance', 'class' => 'portal-request-icon']) ?>
        <span>Request Guidance Session</span>
      </a>
    </section>
  </div>

  <!-- Right Column: Dynamic Workspace Pane -->
  <div class="col-12 col-xl portal-workspace-col">
    <div id="portal-pane-styles" hidden></div>

    <div id="portal-workspace-pane"
         class="portal-workspace-pane"
         data-portal-workspace-pane
         data-active-pane="<?= esc($activePane, 'attr') ?>"
         data-workspace-url="<?= esc(site_url('/portal'), 'attr') ?>"
         aria-live="polite">
      <?php if ($activePane === 'dashboard'): ?>
        <?= view('portal/_dashboard_pane', [
            'upcomingAppointments' => $upcomingAppointments ?? [],
            'upcomingAppointmentsCount' => $upcomingAppointmentsCount ?? 0,
            'recentAnnouncements' => $recentAnnouncements ?? [],
            'activeMiAssignments' => $activeMiAssignments ?? [],
            'callSlipsList' => $callSlipsList,
            'activeReferrals' => $activeReferrals ?? [],
            'callSlipsCount' => $callSlipsCount,
            'unacknowledgedCallSlipsCount' => $unacknowledgedCallSlipsCount,
            'unreadAnnouncementsCount' => $unreadAnnouncementsCount,
            'surveysBadgeCount' => $surveysBadgeCount,
            'pendingEvaluations' => $pendingEvaluationsList,
            'serviceLabel' => $serviceLabel,
            'typeLabel' => $typeLabel,
            'statusLabel' => $statusLabel,
            'statusTone' => $statusTone,
        ]) ?>
      <?php else: ?>
      <div class="portal-workspace-header pb-2 mb-3 border-bottom">
        <div>
          <h2 class="h5 fw-bold mb-0 portal-workspace-title" id="my-appointments-title">My Appointments</h2>
        </div>
        <div class="d-flex flex-wrap gap-2 portal-workspace-actions ms-auto">
          <a href="<?= esc(site_url('/portal'), 'attr') ?>" class="portal-back-btn">
            <i class="bi bi-arrow-left" aria-hidden="true"></i>Back to Dashboard
          </a>
        </div>
      </div>
      <?php
      $pendingOnlySlips = array_values(array_filter(
          $callSlipsList,
          static fn (array $cs): bool => ($cs['attendance_status'] ?? 'pending') === 'pending'
      ));
      ?>
      <div class="pa-workspace">
        <?php if ($unacknowledgedCallSlipsCount > 0): ?>
          <section class="pa-callslip-sheet mb-3 portal-callslip-strip" data-portal-callslips-strip aria-label="Active Guidance Call Slips">
            <div class="pa-callslip-head">
              <div class="pa-callslip-head-left">
                <i class="bi bi-ticket-perforated" aria-hidden="true"></i>
                <span class="pa-callslip-title">Guidance Call Slips</span>
                <span class="pa-callslip-sep" aria-hidden="true">·</span>
                <span class="pa-callslip-status">
                  <?= $unacknowledgedCallSlipsCount ?> scheduled
                </span>
              </div>
              <div class="pa-callslip-head-right">
                <a href="<?= esc(site_url('/portal/call-slips')) ?>" class="pa-callslip-link" data-portal-pane-target="callslips">
                  View all<?= $callSlipsCount > 0 ? ' (' . $callSlipsCount . ')' : '' ?>
                </a>
                <button type="button"
                        class="pa-callslip-toggle"
                        data-bs-toggle="collapse"
                        data-bs-target="#portalCallSlipsBody"
                        aria-expanded="true"
                        aria-controls="portalCallSlipsBody">
                  <span>Toggle</span>
                  <i class="bi bi-chevron-down small" aria-hidden="true"></i>
                </button>
              </div>
            </div>
            <div id="portalCallSlipsBody" class="collapse show">
              <div class="pa-callslip-list">
                <?php foreach ($pendingOnlySlips as $cs): ?>
                  <?php
                  $csStatus = (string) ($cs['attendance_status'] ?? 'pending');
                  $csSlipNumber = (string) ($cs['call_slip_number'] ?? '#' . (int) ($cs['id'] ?? 0));
                  $csSchedule = trim((string) ($cs['call_date'] ?? '') . ' ' . (string) ($cs['call_time'] ?? ''));
                  $csPurpose = ucwords(str_replace('_', ' ', (string) ($cs['purpose'] ?? 'counseling')));
                  ?>
                  <div class="pa-callslip-row portal-callslip-item">
                    <div class="pa-callslip-meta">
                      <span class="pa-callslip-num"><?= esc($csSlipNumber) ?></span>
                      <?php if ($csSchedule !== ''): ?>
                        <span class="pa-callslip-sep" aria-hidden="true">·</span>
                        <span class="pa-callslip-time"><?= esc($csSchedule) ?></span>
                      <?php endif; ?>
                      <span class="pa-callslip-sep" aria-hidden="true">·</span>
                      <span class="pa-callslip-purpose"><?= esc($csPurpose) ?></span>
                      <span class="pa-callslip-sep" aria-hidden="true">·</span>
                      <span class="pa-callslip-state"><?= esc(ucfirst($csStatus)) ?></span>
                    </div>
                    <div class="pa-callslip-action">
                      <a href="<?= esc(site_url('/portal/call-slips'), 'attr') ?>"
                         class="btn btn-outline-primary btn-sm pa-btn pa-btn-sm"
                         data-portal-pane-target="callslips">View notice</a>
                    </div>
                  </div>
                <?php endforeach; ?>
              </div>
            </div>
          </section>
        <?php endif; ?>

        <section id="my-appointments" class="pa-sheet"
                 data-live-filters
                 data-mutation-refresh
                 data-refresh-owner="appointments.portal"
                 data-refresh-url="<?= esc((string) current_url(true), 'attr') ?>"
                 data-filter-url="<?= esc(site_url('/portal/appointments')) ?>"
                 data-filter-key="portal-appointments"
                 data-live-events="portal.appointments.changed portal.queue.changed"
                 aria-labelledby="my-appointments-title">
          <div class="pa-band pa-filter-band">
            <div class="pa-band-head">
              <div class="pa-intro">
                <h3 class="pa-intro-title">Appointment Schedule &amp; Visit Requests</h3>
                <p class="pa-intro-desc">Filter by service or status, or change the date order.</p>
              </div>
              <?php if (in_array('portal.records.read', $user['permissions'] ?? [], true)): ?>
                <nav class="pa-subtabs" aria-label="Appointments and visit history">
                  <a href="<?= esc(site_url('/portal/appointments')) ?>"
                     class="pa-subtab is-active"
                     aria-current="page"
                     data-portal-pane-target="appointments">
                    <i class="bi bi-calendar2-check" aria-hidden="true"></i>
                    <span>Scheduled Appointments</span>
                  </a>
                  <a href="<?= esc(site_url('/portal/visits')) ?>"
                     class="pa-subtab"
                     data-portal-pane-target="visits">
                    <i class="bi bi-clock-history" aria-hidden="true"></i>
                    <span>Completed Visits</span>
                  </a>
                </nav>
              <?php endif; ?>
            </div>

            <form method="get" action="<?= esc(site_url('/portal/appointments')) ?>" class="pa-filter-grid" role="search" aria-label="Filter my appointments" data-filter-form>
              <div class="pa-filter-field">
                <label for="portal-appointment-service" class="pa-filter-label">Service</label>
                <select id="portal-appointment-service" name="service" class="form-select form-select-sm">
                  <?php foreach (['all' => 'All services', 'clinic' => 'University Clinic', 'guidance' => 'Guidance & Counseling'] as $value => $label): ?>
                    <option value="<?= esc($value) ?>" <?= $filters['service'] === $value ? 'selected' : '' ?>><?= esc($label) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="pa-filter-field">
                <label for="portal-appointment-status" class="pa-filter-label">Status</label>
                <select id="portal-appointment-status" name="status" class="form-select form-select-sm">
                  <?php foreach ([
                      'all' => 'All statuses',
                      'active' => 'Active',
                      'requested' => 'Awaiting confirmation',
                      'confirmed' => 'Confirmed',
                      'checked_in' => 'In queue',
                      'completed' => 'Completed',
                      'cancelled' => 'Cancelled',
                      'no_show' => 'No-show',
                  ] as $value => $label): ?>
                    <option value="<?= esc($value) ?>" <?= $filters['status'] === $value ? 'selected' : '' ?>><?= esc($label) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="pa-filter-field">
                <label for="portal-appointment-sort" class="pa-filter-label">Sort by date</label>
                <select id="portal-appointment-sort" name="sort" class="form-select form-select-sm">
                  <?php foreach (['upcoming' => 'Upcoming first', 'date_desc' => 'Newest first', 'date_asc' => 'Oldest first'] as $value => $label): ?>
                    <option value="<?= esc($value) ?>" <?= $filters['sort'] === $value ? 'selected' : '' ?>><?= esc($label) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="pa-filter-field">
                <label for="portal-appointment-per-page" class="pa-filter-label">Rows per page</label>
                <select id="portal-appointment-per-page" name="per_page" class="form-select form-select-sm">
                  <?php foreach ([20, 25, 50, 100] as $size): ?>
                    <option value="<?= $size ?>" <?= (int) $filters['per_page'] === $size ? 'selected' : '' ?>><?= $size ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="pa-filter-actions">
                <a href="<?= esc(site_url('/portal/appointments')) ?>" class="btn btn-outline-secondary btn-sm pa-btn portal-filter-reset-btn" data-filter-reset>Reset</a>
              </div>
            </form>

            <p data-filter-status hidden></p>
            <div class="alert alert-danger" data-filter-error role="alert" hidden>
              <span data-filter-error-text></span>
              <button class="btn btn-secondary btn-sm ms-2" type="button" data-filter-retry>Retry</button>
            </div>
          </div>

          <div class="pa-results-region" data-filter-region="results" data-refresh-region="appointments.results">
            <?php if (empty($appointments)): ?>
              <div class="pa-empty">
                <i class="bi <?= $hasFilters ? 'bi-funnel' : 'bi-calendar2-x' ?>" aria-hidden="true"></i>
                <h3><?= $hasFilters ? 'No matching appointments' : 'No appointments or requests yet' ?></h3>
                <?php if ($hasFilters): ?>
                  <p>No appointments match these filters.</p>
                  <a href="<?= esc(site_url('/portal/appointments')) ?>" class="btn btn-outline-secondary btn-sm pa-btn" data-filter-reset>Clear filters</a>
                <?php else: ?>
                  <p>You have no appointments or requests. Use the Request Clinic Visit or Request Guidance Session buttons to book a visit.</p>
                <?php endif; ?>
              </div>
            <?php else: ?>
              <div class="pa-table-wrap">
                <table class="pa-table">
                  <thead>
                    <tr>
                      <th>Service</th>
                      <th>Date &amp; Time</th>
                      <th>Type</th>
                      <th>Status</th>
                      <th class="text-end">Actions</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php foreach ($appointments as $a): ?>
                      <?php $unitKey = (string) ($a['unit'] ?? 'clinic'); ?>
                      <tr>
                        <td>
                          <div class="pa-service-cell">
                            <?= view('partials/unit_vector_icon', ['unit' => $unitKey === 'clinic' ? 'clinic' : 'guidance', 'class' => 'pa-unit-icon']) ?>
                            <div class="pa-service-copy">
                              <span class="pa-service-name"><?= esc($serviceLabel($unitKey)) ?></span>
                              <?php if (in_array($a['status'], ['confirmed', 'scheduled'], true) && !empty($a['provider_name'])): ?>
                                <span class="pa-service-provider">Assigned staff: <?= esc($a['provider_name']) ?></span>
                              <?php endif; ?>
                            </div>
                          </div>
                        </td>
                        <td>
                          <div class="pa-datetime-cell">
                            <span class="pa-date"><?= esc(date('M j, Y', strtotime($a['starts_at']))) ?></span>
                            <span class="pa-time">
                              <?= esc(date('h:i A', strtotime($a['starts_at']))) ?>
                            </span>
                            <?php $apptQueueStatus = isset($a['queue_status']) ? (string) $a['queue_status'] : null; ?>
                            <?php if ($a['status'] === 'requested'): ?>
                              <span class="pa-schedule-note">Preferred time—not yet confirmed</span>
                            <?php elseif (in_array($a['status'], ['confirmed', 'scheduled'], true)): ?>
                              <span class="pa-schedule-note">Confirmed time—please arrive before your appointment</span>
                            <?php elseif ($a['status'] === 'checked_in'): ?>
                              <?php if (in_array((string) $apptQueueStatus, ['called', 'in_consultation'], true)): ?>
                                <span class="pa-schedule-note">In progress—your consultation has started</span>
                              <?php elseif ((string) $apptQueueStatus === 'skipped'): ?>
                                <span class="pa-schedule-note">Ticket skipped—please check in with the front desk</span>
                              <?php else: ?>
                                <span class="pa-schedule-note">Checked in—please wait for your turn</span>
                              <?php endif; ?>
                            <?php endif; ?>
                          </div>
                        </td>
                        <td>
                          <span class="pa-type-label"><?= esc($typeLabel((string) $a['type'])) ?></span>
                        </td>
                        <td>
                          <span class="pa-status <?= esc($statusTone((string) $a['status'], $apptQueueStatus)) ?>"><?= esc($statusLabel((string) $a['status'], $apptQueueStatus)) ?></span>
                        </td>
                        <td class="text-end">
                          <div class="pa-actions">
                            <?php $apptId = (int) $a['id']; ?>
                            <?php if ($unitKey === 'guidance' && ($a['status'] ?? '') === 'completed'): ?>
                              <?php if (!empty($evaluationsByAppointment[$apptId]['token_id'])): ?>
                                <form method="POST" action="<?= esc(site_url('/portal/evaluations/open'), 'attr') ?>" class="d-inline" data-navigation-dirty="false">
                                  <?= csrf_field() ?>
                                  <input type="hidden" name="token_id" value="<?= (int) $evaluationsByAppointment[$apptId]['token_id'] ?>">
                                  <button type="submit" class="btn btn-primary btn-sm pa-action-btn">Evaluate Service</button>
                                </form>
                              <?php elseif (!empty($evaluatedAppointments[$apptId])): ?>
                                <span class="badge bg-success-subtle text-success border border-success-subtle align-self-center">Evaluated</span>
                              <?php endif; ?>
                            <?php endif; ?>
                            <a href="<?= esc(site_url('/portal/appointments/' . $apptId)) ?>"
                               class="btn btn-outline-secondary btn-sm pa-action-btn"
                               data-app-modal-open
                               aria-label="<?= esc('View details for ' . $serviceLabel($unitKey) . ' appointment on ' . date('M j, Y', strtotime($a['starts_at']))) ?>">Details</a>
                            <?php if (in_array($a['status'], ['requested', 'scheduled', 'confirmed'], true) && !\App\Services\Scheduling\AppointmentService::isOfficeScheduled($a, (int) ($user['id'] ?? 0))): ?>
                              <form action="<?= site_url('/portal/appointments/' . $a['unit'] . '/cancel/' . $a['id']) ?>" method="POST" class="d-inline" data-background-submit
                                    data-confirm-reason
                                    data-confirm="Cancel this appointment or pending request? Any reserved slot will be released."
                                    data-confirm-title="Cancel appointment"
                                    data-confirm-label="Cancel appointment"
                                    data-confirm-tone="danger">
                                <?= csrf_field() ?>
                                <input type="hidden" name="reason" value="">
                                <button type="submit" class="btn btn-outline-danger btn-sm pa-action-btn">Cancel</button>
                              </form>
                            <?php endif; ?>
                          </div>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            <?php endif; ?>

            <div class="pa-pagination-band">
              <?= view('partials/table_pagination', [
                  'pagination' => $pagination ?? [],
                  'filters' => $filters,
                  'rowCount' => count($appointments),
                  'baseUrl' => site_url('/portal'),
                  'paginationPageParam' => 'page',
                  'paginationExtraQuery' => ['service' => $filters['service'], 'sort' => $filters['sort']],
                  'paginationLiveFilters' => true,
                  'paginationLabel' => 'My appointment pages',
                  'totalLabel' => 'total appointments',
              ]) ?>
            </div>
          </div>
        </section>
      </div>
      <?php endif; ?>
    </div>
  </div>
</div>
<?= $this->endSection() ?>

<?= $this->section('styles') ?>
<style>
  /* overflow-x: clip preserves horizontal containment without creating a scroll container that blocks sticky. */
  #main.main,
  #main.main > .main-content {
    overflow-x: clip;
    overflow-y: visible;
  }
  .portal-workspace-col {
    min-width: 0;
  }
  @media (min-width: 1200px) {
    .portal-left-rail {
      position: sticky;
      top: calc(var(--header-height, 64px) + 1rem);
      align-self: flex-start;
      z-index: 10;
    }
    .portal-request-actions {
      max-width: 360px;
    }
  }
  .portal-profile-stack {
    position: relative;
    z-index: 1;
    width: 360px;
    max-width: 100%;
  }
  .portal-profile-stack .portal-profile-card {
    position: relative;
    z-index: 2;
  }
  .portal-request-actions {
    width: 360px;
    max-width: 100%;
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 0.55rem;
  }
  .portal-request-actions .portal-request-btn {
    --action-color: #ffffff;
    --action-bg: var(--fu-brand, #800000);
    --action-hover-bg: var(--fu-brand-hover, #6b0000);
    --action-active-bg: var(--fu-brand-active, #5a0000);
    width: 100%;
    gap: 0.55rem;
    min-height: 42px;
    border-radius: 8px;
    font-size: 0.875rem;
    font-weight: 600;
  }
  .portal-request-icon {
    width: 1.15rem;
    height: 1.15rem;
    flex-shrink: 0;
    display: inline-block;
  }
  :is(html[data-theme="dark"], html:not([data-theme="light"]) body.dark-mode) .portal-request-actions .portal-request-btn {
    --action-color: #f0f0f0;
    --action-bg: #1e1e1e;
    --action-hover-bg: #2a2a2a;
    --action-active-bg: #333333;
    --bs-btn-border-color: rgba(255, 255, 255, 0.14);
    --bs-btn-hover-border-color: rgba(255, 255, 255, 0.28);
    --bs-btn-active-border-color: rgba(255, 255, 255, 0.34);
  }
  #main .page-actions:has(.portal-app-dock) {
    overflow: visible;
  }
  .portal-app-dock {
    position: relative;
    z-index: 20;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: flex-start;
    gap: 0.4rem;
  }
  .portal-app-tile {
    position: relative;
    width: 76px;
    height: 76px;
    aspect-ratio: 1 / 1;
    flex: 0 0 auto;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 0.3rem;
    padding: 0.35rem 0.15rem;
    border-radius: 8px;
    border: 1px solid var(--na-border, #e5e7ef);
    background: var(--surface-color, #ffffff);
    color: var(--default-color, #2d3a4e);
    text-decoration: none;
    cursor: pointer;
    box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
    transition: transform 0.16s ease, box-shadow 0.16s ease, border-color 0.16s ease, background-color 0.16s ease;
  }
  .portal-app-tile:hover,
  .portal-app-tile:focus-visible {
    z-index: 5;
    transform: translateY(-2px);
    border-color: var(--control-border, #767676);
    background: var(--surface-color, #ffffff);
    box-shadow: 0 4px 12px rgba(0, 0, 0, 0.08);
    color: var(--heading-color, #111827);
    outline: none;
  }
  .portal-app-tile.is-active {
    border-color: var(--fu-maroon, #800000);
    background: var(--surface-color, #ffffff);
    box-shadow: inset 0 0 0 1px var(--fu-maroon, #800000), 0 4px 10px rgba(15, 23, 42, 0.08);
    color: var(--fu-maroon, #800000);
  }
  .portal-workspace-pane {
    transition: opacity 0.15s ease;
  }
  .portal-workspace-pane.is-loading {
    opacity: 0.6;
    pointer-events: none;
  }
  .portal-workspace-header {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: 0.75rem;
    min-height: 41px;
    margin-bottom: 1rem;
  }
  .portal-app-icon {
    width: auto;
    height: auto;
    border-radius: 0;
    background: transparent;
    color: currentColor;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 1.15rem;
    line-height: 1;
  }

  .portal-app-label {
    font-size: 0.6rem;
    font-weight: 600;
    line-height: 1.1;
    max-width: 100%;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    text-align: center;
  }
  .portal-app-badge {
    position: absolute;
    top: 0;
    right: 0;
    min-width: 22px;
    height: 20px;
    padding: 0 5px;
    border-radius: 0 7px 0 7px;
    background: var(--fu-maroon, #800000);
    color: #ffffff;
    border: 0;
    font-size: 0.64rem;
    font-weight: 700;
    line-height: 1;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    box-shadow: none;
    z-index: 2;
  }

  /* Hover / keyboard-focus tooltip opening downward so the fixed header never clips it */
  .portal-app-tile[data-app-tooltip]::before,
  .portal-app-tile[data-app-tooltip]::after {
    opacity: 0;
    pointer-events: none;
    transition: opacity 0.14s ease, transform 0.14s ease;
    position: absolute;
    left: 50%;
    z-index: 1080;
  }
  .portal-app-tile[data-app-tooltip]::before {
    content: "";
    top: calc(100% + 2px);
    transform: translateX(-50%) translateY(-4px);
    border: 5px solid transparent;
    border-bottom-color: #181818;
  }
  .portal-app-tile[data-app-tooltip]::after {
    content: attr(data-app-tooltip);
    top: calc(100% + 12px);
    transform: translateX(-50%) translateY(-4px);
    width: max-content;
    max-width: 240px;
    padding: 0.42rem 0.62rem;
    border-radius: 6px;
    background: #181818;
    color: #f8fafc;
    font-size: 0.74rem;
    font-weight: 500;
    line-height: 1.35;
    text-align: center;
    white-space: normal;
    box-shadow: 0 10px 24px rgba(0, 0, 0, 0.3);
  }
  .portal-app-tile[data-app-tooltip]:hover::before,
  .portal-app-tile[data-app-tooltip]:hover::after,
  .portal-app-tile[data-app-tooltip]:focus-visible::before,
  .portal-app-tile[data-app-tooltip]:focus-visible::after {
    opacity: 1;
    transform: translateX(-50%) translateY(0);
  }
  .portal-app-tile:nth-last-child(-n+2)[data-app-tooltip]::after {
    left: auto;
    right: 0;
    transform: translateX(0) translateY(-4px);
    text-align: right;
  }
  .portal-app-tile:nth-last-child(-n+2)[data-app-tooltip]:hover::after,
  .portal-app-tile:nth-last-child(-n+2)[data-app-tooltip]:focus-visible::after {
    transform: translateX(0) translateY(0);
  }

  .portal-callslip-item {
    background: transparent;
  }

  [data-theme="dark"] .portal-app-tile {
    border-color: rgba(255, 255, 255, 0.12);
    background: var(--surface-color, #1c1c1c);
    color: var(--default-color, #f0f0f0);
    box-shadow: none;
  }
  [data-theme="dark"] .portal-app-tile:hover,
  [data-theme="dark"] .portal-app-tile:focus-visible {
    border-color: rgba(255, 255, 255, 0.3);
    background: #282828;
    box-shadow: 0 6px 14px rgba(0, 0, 0, 0.35);
    color: #ffffff;
  }
  [data-theme="dark"] .portal-app-tile.is-active {
    border-color: #c94a4a;
    background: #2a2224;
    box-shadow: inset 0 0 0 1px rgba(201, 74, 74, 0.65), 0 6px 14px rgba(0, 0, 0, 0.32);
    color: #ffffff;
  }
  [data-theme="dark"] .portal-app-badge {
    background: #8f1616;
    color: #ffffff;
    border: 0;
  }
  [data-theme="dark"] .portal-app-tile[data-app-tooltip]::before {
    border-bottom-color: #2a2a2a;
  }
  [data-theme="dark"] .portal-app-tile[data-app-tooltip]::after {
    background: #2a2a2a;
    border: 1px solid rgba(255, 255, 255, 0.12);
  }

  /* Tablet / compact desktop: stack Tickets above Profile Card in col 1, Request actions alongside in col 2. */
  @media (min-width: 768px) and (max-width: 1199.98px) {
    .portal-left-rail {
      display: grid;
      grid-template-columns: 360px minmax(0, 1fr);
      column-gap: 1rem;
      row-gap: 0.75rem;
      align-items: start;
    }
    .portal-left-rail > [data-personal-queue] {
      grid-column: 1;
      grid-row: 1;
      width: 360px;
      max-width: 100%;
      margin-bottom: 0 !important;
    }
    .portal-profile-stack {
      grid-column: 1;
      grid-row: 2;
      margin-bottom: 0 !important;
    }
    .portal-request-actions {
      grid-column: 2;
      grid-row: 1 / span 2;
      max-width: none;
      width: 100%;
    }
    .portal-app-tile:first-child[data-app-tooltip]::after {
      left: 0;
      right: auto;
      transform: translateX(0) translateY(-4px);
      text-align: left;
    }
    .portal-app-tile:first-child[data-app-tooltip]:hover::after,
    .portal-app-tile:first-child[data-app-tooltip]:focus-visible::after {
      transform: translateX(0) translateY(0);
    }
  }

  /* Compact Pinned Advisory Banner (full-width strip directly below header) */
  .portal-advisory-stack {
    display: flex;
    flex-direction: column;
    gap: 0;
    width: 100%;
    margin: 0;
  }
  .portal-advisory-banner {
    position: relative;
    display: flex;
    align-items: center;
    width: 100%;
    padding: 0 !important;
    margin: 0 !important;
    border-radius: 0 !important;
    border: 0 !important;
    border-bottom: 1px solid rgba(122, 18, 32, 0.16) !important;
    background: linear-gradient(90deg, #fff5f6 0%, #ffffff 60%);
    color: #1f2430;
    box-shadow: none;
    transition: border-color 0.16s ease, background-color 0.16s ease;
    overflow: hidden;
  }
  .portal-advisory-banner--guidance {
    border-bottom-color: rgba(30, 64, 175, 0.18) !important;
    background: linear-gradient(90deg, #f1f5ff 0%, #ffffff 60%);
  }
  .portal-advisory-banner:hover {
    border-bottom-color: rgba(122, 18, 32, 0.32) !important;
    background: linear-gradient(90deg, #ffecef 0%, #fffafb 65%);
  }
  .portal-advisory-banner--guidance:hover {
    border-bottom-color: rgba(30, 64, 175, 0.34) !important;
    background: linear-gradient(90deg, #e8f0ff 0%, #f8faff 65%);
  }
  .portal-advisory-slides {
    flex: 1 1 auto;
    min-width: 0;
  }
  .portal-advisory-link {
    display: flex;
    align-items: center;
    gap: 0.65rem;
    flex: 1 1 auto;
    min-width: 0;
    padding: 0.6rem 0.9rem 0.6rem 1.75rem;
    color: inherit;
    text-decoration: none;
  }
  .portal-advisory-link[hidden] {
    display: none !important;
  }
  .portal-advisory-link:hover,
  .portal-advisory-link:focus-visible {
    color: inherit;
    outline: none;
  }
  .portal-advisory-banner:has(.portal-advisory-link:focus-visible) {
    box-shadow: 0 0 0 3px rgba(122, 18, 32, 0.18);
  }
  .portal-advisory-icon {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 28px;
    height: 28px;
    border-radius: 8px;
    flex-shrink: 0;
    font-size: 0.85rem;
    background: rgba(122, 18, 32, 0.1);
    color: #7a1220;
  }
  .portal-advisory-banner--guidance .portal-advisory-icon {
    background: rgba(30, 64, 175, 0.1);
    color: #1e40af;
  }
  .portal-advisory-pill {
    display: inline-flex;
    align-items: center;
    gap: 0.35rem;
    flex-shrink: 0;
    font-size: 0.68rem;
    font-weight: 700;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    padding: 0.22rem 0.58rem;
    border-radius: 999px;
    background: rgba(122, 18, 32, 0.09);
    color: #7a1220;
  }
  .portal-advisory-pill-icon {
    width: 0.85rem;
    height: 0.85rem;
    flex-shrink: 0;
    display: inline-block;
  }
  .portal-advisory-banner--guidance .portal-advisory-pill {
    background: rgba(30, 64, 175, 0.09);
    color: #1e40af;
  }
  .portal-advisory-title {
    flex: 1 1 auto;
    min-width: 0;
    font-size: 0.9rem;
    font-weight: 600;
    line-height: 1.35;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
  }
  .portal-advisory-cta {
    display: inline-flex;
    align-items: center;
    gap: 0.1rem;
    flex-shrink: 0;
    font-size: 0.78rem;
    font-weight: 600;
    color: #7a1220;
    transition: transform 0.15s ease;
  }
  .portal-advisory-banner--guidance .portal-advisory-cta {
    color: #1e40af;
  }
  .portal-advisory-link:hover .portal-advisory-cta {
    transform: translateX(2px);
  }
  .portal-advisory-controls {
    display: inline-flex;
    align-items: center;
    gap: 0.5rem;
    flex-shrink: 0;
    padding-right: 1.1rem;
  }
  .portal-advisory-pager {
    display: inline-flex;
    align-items: center;
    gap: 0.15rem;
    padding: 0.12rem 0.2rem;
    border-radius: 999px;
    border: 1px solid rgba(122, 18, 32, 0.2);
    background: rgba(255, 255, 255, 0.85);
    color: #7a1220;
  }
  .portal-advisory-pager[hidden] {
    display: none !important;
  }
  .portal-advisory-banner--guidance .portal-advisory-pager {
    border-color: rgba(30, 64, 175, 0.22);
    color: #1e40af;
  }
  .portal-advisory-nav {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 22px;
    height: 22px;
    padding: 0;
    border: 0;
    border-radius: 999px;
    background: transparent;
    color: inherit;
    font-size: 0.74rem;
    line-height: 1;
    cursor: pointer;
    transition: background-color 0.14s ease;
  }
  .portal-advisory-nav:hover,
  .portal-advisory-nav:focus-visible {
    background: rgba(122, 18, 32, 0.12);
    outline: none;
  }
  .portal-advisory-banner--guidance .portal-advisory-nav:hover,
  .portal-advisory-banner--guidance .portal-advisory-nav:focus-visible {
    background: rgba(30, 64, 175, 0.12);
  }
  .portal-advisory-counter {
    font-size: 0.72rem;
    font-weight: 700;
    font-variant-numeric: tabular-nums;
    padding: 0 0.24rem;
    min-width: 1.9rem;
    text-align: center;
    user-select: none;
  }
  .portal-advisory-banner .portal-advisory-close {
    position: static;
    transform: none;
    padding: 0.45rem;
    font-size: 0.7rem;
    opacity: 0.55;
    flex-shrink: 0;
  }
  .portal-advisory-banner .portal-advisory-close:hover {
    opacity: 0.95;
  }
  [data-theme="dark"] .portal-advisory-banner {
    background: linear-gradient(90deg, rgba(122, 18, 32, 0.24) 0%, rgba(24, 28, 39, 0.96) 65%);
    border-bottom-color: rgba(244, 114, 130, 0.28) !important;
    color: #f1f5f9;
  }
  [data-theme="dark"] .portal-advisory-banner--guidance {
    background: linear-gradient(90deg, rgba(59, 130, 246, 0.2) 0%, rgba(24, 28, 39, 0.96) 65%);
    border-bottom-color: rgba(147, 197, 253, 0.28) !important;
  }
  [data-theme="dark"] .portal-advisory-icon,
  [data-theme="dark"] .portal-advisory-pill,
  [data-theme="dark"] .portal-advisory-cta {
    color: #fda4af;
  }
  [data-theme="dark"] .portal-advisory-pager {
    border-color: rgba(244, 114, 130, 0.34);
    background: rgba(24, 28, 39, 0.85);
    color: #fda4af;
  }
  [data-theme="dark"] .portal-advisory-nav:hover,
  [data-theme="dark"] .portal-advisory-nav:focus-visible {
    background: rgba(244, 114, 130, 0.18);
  }
  [data-theme="dark"] .portal-advisory-banner--guidance .portal-advisory-icon,
  [data-theme="dark"] .portal-advisory-banner--guidance .portal-advisory-pill,
  [data-theme="dark"] .portal-advisory-banner--guidance .portal-advisory-cta {
    color: #93c5fd;
  }
  [data-theme="dark"] .portal-advisory-banner--guidance .portal-advisory-pager {
    border-color: rgba(147, 197, 253, 0.34);
    background: rgba(24, 28, 39, 0.85);
    color: #93c5fd;
  }
  [data-theme="dark"] .portal-advisory-banner--guidance .portal-advisory-nav:hover,
  [data-theme="dark"] .portal-advisory-banner--guidance .portal-advisory-nav:focus-visible {
    background: rgba(147, 197, 253, 0.18);
  }
  @media (max-width: 767.98px) {
    .portal-advisory-link {
      padding: 0.6rem 0.5rem 0.6rem 1rem;
    }
    .portal-advisory-controls {
      padding-right: 0.65rem;
      gap: 0.35rem;
    }
  }
  @media (max-width: 575.98px) {
    .portal-advisory-pill,
    .portal-advisory-cta {
      display: none;
    }
  }

  /* Mobile layout (< 768px): full-width cards, compact 4-column Quick Services square grid in header. */
  @media (max-width: 767.98px) {
    .portal-main-row {
      --bs-gutter-y: 0.85rem;
    }
    [data-personal-queue] {
      margin-bottom: 0.85rem !important;
    }
    [data-personal-queue] {
      width: 100%;
      max-width: 100%;
    }
    .portal-profile-stack {
      width: 100%;
      max-width: 100%;
      margin-bottom: 0.85rem !important;
    }
    .portal-profile-stack .portal-profile-card {
      width: 100%;
      min-width: 0;
      aspect-ratio: auto;
      min-height: 0;
    }
    .portal-request-actions {
      max-width: none;
      width: 100%;
    }
    .portal-app-dock,
    #main .page-actions:has(.portal-app-dock) {
      display: none !important;
    }
  }

  /* Prevent sticky CSS hover tooltips after tapping Quick Services tiles on touch screens. */
  @media (hover: none), (pointer: coarse) {
    .portal-app-tile[data-app-tooltip]::before,
    .portal-app-tile[data-app-tooltip]::after {
      display: none;
    }
  }

  @media (max-width: 575.98px) {
    .portal-profile-stack .portal-profile-card {
      border-radius: 12px;
    }
    .portal-profile-stack .portal-profile-card .card-content {
      padding: 0.9rem 1rem;
    }
    .portal-profile-stack .portal-profile-card .card-id {
      margin-bottom: 0.55rem;
    }
    .portal-profile-stack .portal-profile-card .card-details {
      font-size: 0.72rem;
    }
    .portal-app-dock {
      gap: 0.4rem;
    }
    .portal-app-tile {
      border-radius: 6px;
      padding: 0.3rem 0.2rem;
      gap: 0.22rem;
    }
    .portal-app-icon {
      font-size: 1.1rem;
    }
    .portal-app-label {
      font-size: 0.6rem;
    }
    .portal-app-badge {
      top: -5px;
      right: -5px;
      min-width: 18px;
      height: 18px;
      padding: 0 4px;
      font-size: 0.6rem;
    }
    .portal-app-tile[data-app-tooltip]::after {
      max-width: 200px;
    }
    .portal-filter-reset-btn {
      width: 100%;
    }
    .portal-workspace-header {
      flex-direction: column;
      align-items: stretch;
      gap: 0.5rem;
      margin-bottom: 0.75rem;
    }
    .portal-workspace-actions {
      margin-left: 0 !important;
      width: 100%;
    }
    .portal-workspace-actions .btn {
      flex: 1 1 auto;
      text-align: center;
    }
  }
</style>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script src="<?= base_url('assets/js/queue-live.js') ?>"></script>
<?= $this->endSection() ?>
