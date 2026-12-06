<?php
$internUser = $user ?? (session()->get('user') ?? []);
$placement = is_array($internUser) ? synapse_active_intern_placement($internUser) : null;
if ($placement === null) {
    return;
}
$endsLabel = (string) ($placement['ends_at'] ?? '');
try {
    $dt = new \DateTimeImmutable($endsLabel, new \DateTimeZone('Asia/Manila'));
    $endsLabel = $dt->format('M j, Y g:i A') . ' PHT';
} catch (\Throwable $error) {
    // The unparsed label is still rendered, but a malformed placement end date is a data fault
    // rather than a normal state, and must not be invisible (CWE-390).
    \App\Services\Logging\SafeExceptionLogger::log($error, 'portal.intern_supervision_banner.ends_at', [], 'warning');
}
?>
<div class="intern-supervision-banner" role="status" aria-label="Active student internship supervision">
  <span class="intern-supervision-badge"><i class="bi bi-mortarboard" aria-hidden="true"></i> Student Intern Placement</span>
  <span class="intern-supervision-copy">
    Supervised by <strong><?= esc($placement['supervisor_name'] ?? 'Assigned Supervisor') ?></strong>
    <?php if (!empty($placement['academic_term'])): ?>
      · <?= esc($placement['academic_term']) ?>
    <?php endif; ?>
    · Access expires <strong><?= esc($endsLabel) ?></strong>
  </span>
  <span class="intern-supervision-note">Staff workstation actions are supervised and logged; use <a href="<?= esc(\App\Services\PortalContext::urlFor('main', 'portal')) ?>">My Health Portal</a> for personal records.</span>
</div>
