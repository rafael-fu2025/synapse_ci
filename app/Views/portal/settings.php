<?= $this->extend('layouts/app') ?>
<?= $this->section('page_actions') ?>
<a class="portal-back-btn" href="<?= esc(site_url('portal')) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i>Back to Dashboard</a>
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
$health = $health ?? [];
$fullName = trim(($person['first_name'] ?? '') . ' ' . ($person['middle_name'] ?? '') . ' ' . ($person['last_name'] ?? ''));
if ($fullName === '') {
    $fullName = (string) ($actor['name'] ?? 'University Member');
}
$misId = (string) ($person['mis_id'] ?? 'Not recorded');
$kindLabel = ucfirst((string) ($person['kind'] ?? 'student'));
$email = ($person['email'] ?? '') !== '' ? (string) $person['email'] : (string) ($actor['email'] ?? 'Not recorded');
$isEmployee = (($person['kind'] ?? 'student') === 'employee');
$student = $student ?? [];
$employee = $employee ?? [];
$program = trim((string) ($student['program'] ?? ($person['program'] ?? '')));
$yearLevel = (string) ($student['year_level'] ?? ($person['year_level'] ?? ''));
$section = trim((string) ($student['section'] ?? ($person['section'] ?? '')));
$department = trim((string) ($isEmployee ? ($employee['department'] ?? ($person['department'] ?? '')) : ($student['department'] ?? ($person['department'] ?? ''))));
$position = trim((string) ($employee['position'] ?? ($person['position'] ?? '')));
$employmentStatus = trim((string) ($employee['employment_status'] ?? ($person['employment_status'] ?? '')));
$avatarUri = \App\Services\ProfileAvatar::dataUri($person);
?>
<div class="ps-shell" data-profile-settings>
  <div class="ps-sheet">

    <!-- Student / Employee Information (Strictly Read-Only, Managed by MIS) -->
    <section class="ps-band" aria-labelledby="profileAccountTitle">
      <div class="ps-band-intro">
        <div class="d-flex align-items-center gap-3 mb-2">
          <img src="<?= esc($avatarUri, 'attr') ?>" alt="<?= esc($fullName, 'attr') ?> initials avatar" width="64" height="64" class="ps-avatar-img">
          <div>
            <div class="ps-band-heading-row">
              <h2 class="ps-band-title" id="profileAccountTitle"><?= $isEmployee ? 'Employee information' : 'Student information' ?></h2>
              <span class="ps-band-scope">Managed by MIS</span>
            </div>
            <p class="ps-band-desc mb-0">Profile details—including photo, contact number, and current residence—are managed by MIS. Contact the university office for corrections.</p>
          </div>
        </div>
      </div>

      <div class="ps-band-content">
        <dl class="ps-ledger">
          <div class="ps-ledger-row">
            <dt>Name</dt>
            <dd class="text-break"><?= esc($fullName) ?></dd>
          </div>
          <div class="ps-ledger-row">
            <dt>University ID</dt>
            <dd class="ps-mono text-break"><?= esc($misId) ?></dd>
          </div>
          <div class="ps-ledger-row">
            <dt>Profile type</dt>
            <dd><?= esc($kindLabel) ?></dd>
          </div>
          <div class="ps-ledger-row">
            <dt>University email</dt>
            <dd class="text-break"><?= esc($email) ?></dd>
          </div>
          <?php if ($isEmployee): ?>
            <div class="ps-ledger-row">
              <dt>Department</dt>
              <dd class="text-break"><?= esc($department !== '' ? $department : 'Not recorded') ?></dd>
            </div>
            <div class="ps-ledger-row">
              <dt>Position</dt>
              <dd class="text-break"><?= esc($position !== '' ? $position : 'Not recorded') ?></dd>
            </div>
            <div class="ps-ledger-row">
              <dt>Employment status</dt>
              <dd><?= esc($employmentStatus !== '' ? ucwords(str_replace('_', ' ', $employmentStatus)) : 'Not recorded') ?></dd>
            </div>
          <?php else: ?>
            <div class="ps-ledger-row">
              <dt>Program / Course</dt>
              <dd class="text-break"><?= esc($program !== '' ? $program : 'Not recorded') ?></dd>
            </div>
            <div class="ps-ledger-row">
              <dt>Year level</dt>
              <dd><?= $yearLevel !== '' && $yearLevel !== '0' ? 'Year ' . esc($yearLevel) : 'Not recorded' ?></dd>
            </div>
            <div class="ps-ledger-row">
              <dt>Section</dt>
              <dd><?= esc($section !== '' ? $section : 'Not recorded') ?></dd>
            </div>
            <div class="ps-ledger-row">
              <dt>Department / College</dt>
              <dd class="text-break"><?= esc($department !== '' ? $department : 'Not recorded') ?></dd>
            </div>
          <?php endif; ?>
          <div class="ps-ledger-row">
            <dt>Blood type</dt>
            <dd><?= !empty($health['blood_type']) ? esc($health['blood_type']) : 'Not recorded' ?></dd>
          </div>
          <div class="ps-ledger-row">
            <dt>Allergies</dt>
            <dd class="text-break<?= !empty($health['allergies']) ? ' text-warning fw-semibold' : '' ?>">
              <?php if (!empty($health['allergies'])): ?>
                <i class="bi bi-exclamation-triangle-fill me-1" aria-hidden="true"></i><?= esc($health['allergies']) ?>
              <?php else: ?>
                None recorded
              <?php endif; ?>
            </dd>
          </div>
        </dl>
      </div>
    </section>

  </div>
</div>
<?= $this->endSection() ?>
