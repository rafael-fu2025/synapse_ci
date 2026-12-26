<?php
$upcomingAppointments = is_array($upcomingAppointments ?? null) ? $upcomingAppointments : [];
$upcomingAppointmentsCount = max(0, (int) ($upcomingAppointmentsCount ?? count($upcomingAppointments)));
$recentAnnouncements = is_array($recentAnnouncements ?? null) ? $recentAnnouncements : [];
$activeMiAssignments = is_array($activeMiAssignments ?? null) ? $activeMiAssignments : [];
$pendingEvaluations = is_array($pendingEvaluations ?? null) ? $pendingEvaluations : [];
$activeReferrals = is_array($activeReferrals ?? null) ? $activeReferrals : [];
$portalIsolationNotices = is_array($portalIsolationNotices ?? null) ? $portalIsolationNotices : [];
$callSlipsList = is_array($callSlipsList ?? null) ? $callSlipsList : [];
$pendingOnlySlips = array_values(array_filter(
    $callSlipsList,
    static fn (array $cs): bool => ($cs['attendance_status'] ?? 'pending') === 'pending'
));
$previewAppointments = array_slice($upcomingAppointments, 0, 3);
$previewAnnouncements = array_slice($recentAnnouncements, 0, 3);
?>
<div class="portal-workspace-header pb-2 mb-3 border-bottom">
  <div>
    <h2 class="h5 fw-bold mb-0 portal-workspace-title" id="portal-overview-title">Dashboard</h2>
  </div>
</div>

<div class="pa-workspace pd-workspace" aria-labelledby="portal-overview-title">
  <!-- Summary Stat Strip -->
  <section class="pd-stat-grid mb-3" aria-label="Portal summary">
    <a href="<?= esc(site_url('/portal/appointments')) ?>"
       class="pd-stat-card"
       data-portal-pane-target="appointments">
      <div class="pd-stat-top">
        <span class="pd-stat-label">Upcoming visits</span>
        <i class="bi bi-calendar2-check pd-stat-icon" aria-hidden="true"></i>
      </div>
      <div class="pd-stat-value"><?= $upcomingAppointmentsCount ?></div>
      <div class="pd-stat-meta"><?= $upcomingAppointmentsCount === 1 ? 'Active appointment' : 'Active appointments' ?></div>
    </a>

    <a href="<?= esc(site_url('/portal/announcements')) ?>"
       class="pd-stat-card"
       data-portal-pane-target="announcements">
      <div class="pd-stat-top">
        <span class="pd-stat-label">Announcements</span>
        <i class="bi bi-megaphone pd-stat-icon" aria-hidden="true"></i>
      </div>
      <div class="pd-stat-value<?= $unreadAnnouncementsCount > 0 ? ' is-accent' : '' ?>"><?= $unreadAnnouncementsCount ?></div>
      <div class="pd-stat-meta"><?= $unreadAnnouncementsCount === 1 ? 'Unread notice' : 'Unread notices' ?></div>
    </a>

    <a href="<?= esc(site_url('/portal/surveys')) ?>"
       class="pd-stat-card"
       data-portal-pane-target="surveys">
      <div class="pd-stat-top">
        <span class="pd-stat-label">Surveys</span>
        <i class="bi bi-clipboard2-check pd-stat-icon" aria-hidden="true"></i>
      </div>
      <div class="pd-stat-value<?= $surveysBadgeCount > 0 ? ' is-accent' : '' ?>"><?= $surveysBadgeCount ?></div>
      <div class="pd-stat-meta"><?= $surveysBadgeCount === 1 ? 'Open item' : 'Open items' ?></div>
    </a>

    <a href="<?= esc(site_url('/portal/call-slips')) ?>"
       class="pd-stat-card"
       data-portal-pane-target="callslips">
      <div class="pd-stat-top">
        <span class="pd-stat-label">Call slips</span>
        <i class="bi bi-ticket-perforated pd-stat-icon" aria-hidden="true"></i>
      </div>
      <div class="pd-stat-value<?= $unacknowledgedCallSlipsCount > 0 ? ' is-warning' : '' ?>"><?= $unacknowledgedCallSlipsCount ?></div>
      <div class="pd-stat-meta"><?= $unacknowledgedCallSlipsCount === 1 ? 'Scheduled notice' : 'Scheduled notices' ?></div>
    </a>
  </section>

  <!-- Scheduled Call Slips -->
  <?php if ($unacknowledgedCallSlipsCount > 0): ?>
    <section class="pa-callslip-sheet mb-3 portal-callslip-strip" data-portal-callslips-strip aria-label="Scheduled Guidance Call Slips">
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

  <!-- Neutral Clinic Clearance Status (Zero diagnosis or clinical notes under RA 10173) -->
  <?php if (!empty($portalIsolationNotices)): ?>
    <section class="pa-sheet mb-3" data-portal-clearance-card aria-label="Clinic clearance status">
      <div class="pd-section-head">
        <div>
          <h3 class="pd-section-title">Clinic Clearance Status</h3>
          <p class="pd-section-desc">Current return-to-campus medical monitoring status from the University Clinic. Diagnosis details are omitted here for privacy.</p>
        </div>
      </div>
      <div class="pd-list">
        <?php foreach ($portalIsolationNotices as $isoNotice):
            $nStatus = (string) ($isoNotice['clearance_status'] ?? 'active_isolation');
            $nLabel = match ($nStatus) {
                'cleared'      => 'Cleared to Return to Class / Work',
                'hospitalized' => 'Referred / Hospitalized — clearance pending',
                default        => 'Active Monitoring — clearance pending',
            };
            $nTone = match ($nStatus) {
                'cleared'      => 'is-confirmed',
                'hospitalized' => 'is-requested',
                default        => 'is-queue',
            };
            $fmtIsoDate = static function (string $d): string {
                if ($d === '') {
                    return '—';
                }
                try {
                    return (new \DateTimeImmutable($d, new \DateTimeZone('Asia/Manila')))->format('M j, Y');
                } catch (\Throwable) {
                    return $d;
                }
            };
            $nWindow = $fmtIsoDate((string) ($isoNotice['isolation_start_date'] ?? ''))
                . ' – '
                . $fmtIsoDate((string) ($isoNotice['isolation_end_date'] ?? ''));
        ?>
          <div class="pd-list-row">
            <div class="pd-list-main">
              <div class="pd-list-title">
                <i class="bi bi-shield-check me-1" aria-hidden="true"></i>
                <span>University Clinic Monitoring Window</span>
              </div>
              <div class="pd-list-sub">
                <span><?= esc($nWindow) ?></span>
                <span aria-hidden="true">·</span>
                <span class="pa-status <?= esc($nTone) ?>"><?= esc($nLabel) ?></span>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    </section>
  <?php endif; ?>

  <!-- Neutral Care Coordination Updates (Zero clinical details) -->
  <?php if (!empty($activeReferrals)): ?>
    <section class="pa-sheet mb-3" data-portal-referrals-card aria-label="Care coordination updates">
      <div class="pd-section-head">
        <div>
          <h3 class="pd-section-title">Care Coordination Updates</h3>
          <p class="pd-section-desc">Neutral status of referrals routed between campus offices. The receiving office will contact you via Call Slip or Appointment.</p>
        </div>
      </div>
      <div class="pd-list">
        <?php foreach ($activeReferrals as $ref): ?>
          <?php
          $refTarget = ($ref['target_module'] ?? 'guidance') === 'clinic' ? 'University Clinic' : 'Guidance & Counseling';
          $refStatus = (string) ($ref['status'] ?? 'submitted');
          $refStatusText = match ($refStatus) {
              'submitted' => 'Submitted — awaiting office review',
              'acknowledged' => 'Acknowledged — office preparing next step',
              'under_review' => 'Under review by receiving office',
              'converted_to_case' => 'Active follow-up — watch Call Slips or Appointments',
              'declined' => 'Not scheduled — contact the office if you still need support',
              'closed' => 'Closed',
              default => ucwords(str_replace('_', ' ', $refStatus)),
          };
          $refTone = match ($refStatus) {
              'converted_to_case' => 'is-confirmed',
              'acknowledged', 'under_review' => 'is-queue',
              'submitted' => 'is-requested',
              default => 'is-inactive',
          };
          $refDate = !empty($ref['created_at']) ? \App\Services\Scheduling\SchedulingClock::formatManilaSafe((string) $ref['created_at'], 'M j, Y') : '—';
          ?>
          <div class="pd-list-row">
            <div class="pd-list-main">
              <div class="pd-list-title">
                <?= view('partials/unit_vector_icon', ['unit' => ($ref['target_module'] ?? 'guidance') === 'clinic' ? 'clinic' : 'guidance', 'class' => 'pa-unit-icon me-1']) ?>
                <span>Referral to <?= esc($refTarget) ?></span>
              </div>
              <div class="pd-list-sub">
                <span>Ref: <?= esc((string) ($ref['referral_code'] ?? '—')) ?></span>
                <span aria-hidden="true">·</span>
                <span><?= esc($refDate) ?></span>
                <span aria-hidden="true">·</span>
                <span class="pa-status <?= esc($refTone) ?>"><?= esc($refStatusText) ?></span>
              </div>
            </div>
            <div class="pd-list-action d-flex flex-wrap gap-1">
              <?php if (($ref['target_module'] ?? '') === 'guidance'): ?>
                <a href="<?= esc(site_url('/portal/call-slips'), 'attr') ?>"
                   class="btn btn-outline-primary btn-sm pa-btn pa-btn-sm"
                   data-portal-pane-target="callslips">Call Slips</a>
              <?php else: ?>
                <a href="<?= esc(site_url('/portal/appointments'), 'attr') ?>"
                   class="btn btn-outline-primary btn-sm pa-btn pa-btn-sm"
                   data-portal-pane-target="appointments">Appointments</a>
              <?php endif; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    </section>
  <?php endif; ?>

  <!-- Pending Service Evaluations (Action Required) -->
  <?php if (!empty($pendingEvaluations)): ?>
    <section class="pa-sheet mb-3" aria-label="Pending service evaluations">
      <div class="pd-section-head">
        <div>
          <h3 class="pd-section-title">Evaluate Your Recent Guidance Service</h3>
          <p class="pd-section-desc">Share anonymous feedback on your completed session—no token entry needed.</p>
        </div>
      </div>
      <div class="pd-list">
        <?php foreach (array_slice($pendingEvaluations, 0, 3) as $ev): ?>
          <div class="pd-list-row">
            <div class="pd-list-main">
              <div class="pd-list-title">
                <i class="bi bi-chat-square-heart text-danger me-1" aria-hidden="true"></i>
                <span><?= esc((string) ($ev['title'] ?? 'Psychosocial Support Evaluation')) ?></span>
              </div>
              <div class="pd-list-sub">
                <span>Guidance &amp; Counseling</span>
                <?php if (!empty($ev['issued_at'])): ?>
                  <span aria-hidden="true">·</span>
                  <span>Completed <?= esc(\App\Services\Scheduling\SchedulingClock::formatManilaSafe((string) $ev['issued_at'], 'M j, Y')) ?></span>
                <?php endif; ?>
                <span aria-hidden="true">·</span>
                <span>Anonymous (RA 10173)</span>
              </div>
            </div>
            <div class="pd-list-action">
              <?php if (!empty($ev['token_id'])): ?>
                <form method="POST" action="<?= esc(site_url('/portal/evaluations/open'), 'attr') ?>" class="d-inline" data-navigation-dirty="false">
                  <?= csrf_field() ?>
                  <input type="hidden" name="token_id" value="<?= (int) $ev['token_id'] ?>">
                  <button type="submit" class="btn btn-primary btn-sm pa-btn pa-btn-sm">
                    Evaluate Service
                  </button>
                </form>
              <?php else: ?>
                <a href="<?= esc(site_url('/portal/evaluations/redeem'), 'attr') ?>"
                   class="btn btn-primary btn-sm pa-btn pa-btn-sm"
                   data-portal-pane-target="evaluations">
                  Evaluate Service
                </a>
              <?php endif; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    </section>
  <?php endif; ?>

  <!-- Upcoming Appointments Preview -->
  <section class="pa-sheet mb-3" aria-label="Upcoming appointments">
    <div class="pd-section-head">
      <div>
        <h3 class="pd-section-title">Upcoming Appointments</h3>
        <p class="pd-section-desc">Your next scheduled Clinic and Guidance visits.</p>
      </div>
      <a href="<?= esc(site_url('/portal/appointments')) ?>" class="pd-section-link" data-portal-pane-target="appointments">
        View all appointments <i class="bi bi-arrow-right" aria-hidden="true"></i>
      </a>
    </div>

    <?php if (empty($previewAppointments)): ?>
      <div class="pd-empty">
        <i class="bi bi-calendar2-check" aria-hidden="true"></i>
        <div>
          <div class="pd-empty-title">No upcoming appointments</div>
          <p class="pd-empty-desc mb-0">Use <strong>Request Clinic Visit</strong> or <strong>Request Guidance Session</strong> on the left to book a new visit, or view your <a href="<?= esc(site_url('/portal/visits')) ?>" data-portal-pane-target="visits">appointment history</a>.</p>
        </div>
      </div>
    <?php else: ?>
      <div class="pd-list">
        <?php foreach ($previewAppointments as $appt): ?>
          <?php
          $unit = (string) ($appt['unit'] ?? 'clinic');
          $status = (string) ($appt['status'] ?? 'scheduled');
          $dateSource = !empty($appt['starts_at'])
              ? (string) $appt['starts_at']
              : (!empty($appt['local_date']) ? (string) $appt['local_date'] : (string) ($appt['appointment_date'] ?? ''));
          $dateTs = $dateSource !== '' ? strtotime($dateSource) : false;
          $dateStr = $dateTs !== false ? date('M j, Y', $dateTs) : '—';
          $timeSource = !empty($appt['starts_at'])
              ? (string) $appt['starts_at']
              : (string) ($appt['start_time'] ?? '');
          $timeTs = $timeSource !== '' ? strtotime($timeSource) : false;
          $timeStr = $timeTs !== false ? date('g:i A', $timeTs) : '';
          ?>
          <div class="pd-list-row">
            <div class="pd-list-main">
              <div class="pd-list-title">
                <?= view('partials/unit_vector_icon', ['unit' => $unit, 'class' => 'pa-unit-icon me-1']) ?>
                <span><?= esc($serviceLabel($unit)) ?></span>
              </div>
              <div class="pd-list-sub">
                <span><?= esc($dateStr) ?></span>
                <?php if ($timeStr !== ''): ?>
                  <span aria-hidden="true">·</span>
                  <span><?= esc($timeStr) ?></span>
                <?php endif; ?>
                <span aria-hidden="true">·</span>
                <span><?= esc($typeLabel((string) ($appt['type'] ?? $appt['appointment_type'] ?? 'routine'))) ?></span>
                <span aria-hidden="true">·</span>
                <?php $apptQueueStatus = isset($appt['queue_status']) ? (string) $appt['queue_status'] : null; ?>
                <span class="pa-status <?= esc($statusTone($status, $apptQueueStatus)) ?>"><?= esc($statusLabel($status, $apptQueueStatus)) ?></span>
              </div>
            </div>
            <div class="pd-list-action">
              <a href="<?= esc(site_url('/portal/appointments/' . (int) ($appt['id'] ?? 0)), 'attr') ?>"
                 class="btn btn-outline-secondary btn-sm pa-btn pa-btn-sm"
                 data-app-modal-open>Details</a>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>

  <!-- Recent Campus Announcements -->
  <section class="pa-sheet" aria-label="Recent campus announcements">
    <div class="pd-section-head">
      <div>
        <h3 class="pd-section-title">Recent Announcements</h3>
        <p class="pd-section-desc">Latest health advisories and guidance updates.</p>
      </div>
      <a href="<?= esc(site_url('/portal/announcements')) ?>" class="pd-section-link" data-portal-pane-target="announcements">
        View all announcements <i class="bi bi-arrow-right" aria-hidden="true"></i>
      </a>
    </div>

    <?php if (empty($previewAnnouncements)): ?>
      <div class="pd-empty">
        <i class="bi bi-megaphone" aria-hidden="true"></i>
        <div>
          <div class="pd-empty-title">No announcements right now</div>
          <p class="pd-empty-desc mb-0">Clinic and Guidance notices will appear here when published.</p>
        </div>
      </div>
    <?php else: ?>
      <div class="pd-list">
        <?php foreach ($previewAnnouncements as $ann): ?>
          <?php
          $annId = (int) ($ann['id'] ?? 0);
          $annUnit = (string) ($ann['unit'] ?? 'clinic');
          $isUnread = empty($ann['read_at']);
          $pubDate = !empty($ann['published_at']) ? \App\Services\Scheduling\SchedulingClock::formatManilaSafe((string) $ann['published_at'], 'M j, Y', '') : '';
          ?>
          <a href="<?= esc(site_url('/portal/announcements/' . $annId)) ?>"
             class="pd-list-row pd-list-row-link"
             data-portal-pane-target="announcements">
            <div class="pd-list-main">
              <div class="pd-list-title">
                <?php if ($isUnread): ?>
                  <span class="pd-unread-dot" aria-label="Unread"></span>
                <?php endif; ?>
                <span><?= esc((string) ($ann['title'] ?? 'Campus Notice')) ?></span>
              </div>
              <div class="pd-list-sub">
                <span><?= esc($annUnit === 'clinic' ? 'University Clinic' : 'Guidance & Counseling') ?></span>
                <?php if ($pubDate !== ''): ?>
                  <span aria-hidden="true">·</span>
                  <span><?= esc($pubDate) ?></span>
                <?php endif; ?>
                <?php if ($isUnread): ?>
                  <span aria-hidden="true">·</span>
                  <span class="pd-unread-label">Unread</span>
                <?php endif; ?>
              </div>
            </div>
            <div class="pd-list-action">
              <i class="bi bi-chevron-right text-muted" aria-hidden="true"></i>
            </div>
          </a>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>
</div>
