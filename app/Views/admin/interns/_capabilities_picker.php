<?php
/**
 * Shared dynamic intern capability checkboxes for Intern Management create & edit modals.
 *
 * @var array<string, array<string, array{label: string, category: string, description: string, permissions: list<string>}>> $catalogByUnit
 * @var string $activeUnit
 * @var list<string> $grantedCapabilities
 * @var bool $singleUnit
 */
$catalogByUnit = $catalogByUnit ?? \App\Services\Access\InternCapabilities::catalogByUnit();
$activeUnit = (string) ($activeUnit ?? 'clinic');
$grantedCapabilities = is_array($grantedCapabilities ?? null) ? $grantedCapabilities : [];
$singleUnit = (bool) ($singleUnit ?? false);
$unitsToRender = $singleUnit
    ? [$activeUnit => $catalogByUnit[$activeUnit] ?? []]
    : $catalogByUnit;
?>
<div class="adm-field">
  <span class="adm-label d-block">Workstation Access &amp; Optional Capabilities</span>
  <div class="border rounded-3 p-3 bg-light-subtle">
    <div class="small text-muted mb-2">
      <strong class="text-body">Included by default (Front-Desk):</strong> Create walk-in tickets, Call waiting patients, Skip / Recall tickets, and view Queue &amp; Schedules.
    </div>

    <?php foreach ($unitsToRender as $unitKey => $unitCaps): ?>
      <?php $isCurrent = ($unitKey === $activeUnit); ?>
      <div data-intern-capabilities-group data-unit="<?= esc($unitKey, 'attr') ?>" <?= $isCurrent ? '' : 'hidden' ?>>
        <?php if ($unitCaps === []): ?>
          <p class="small text-muted mb-0">No additional optional capabilities for this unit—baseline supervised access applies.</p>
        <?php else: ?>
          <div class="d-flex flex-column gap-2 mt-2">
            <?php foreach ($unitCaps as $capKey => $meta): ?>
              <?php
                $inputId = 'intern-cap-' . $unitKey . '-' . $capKey;
                $checked = $isCurrent && in_array($capKey, $grantedCapabilities, true);
              ?>
              <label class="d-flex align-items-start gap-2 p-2 rounded-2 border bg-white mb-0" for="<?= esc($inputId, 'attr') ?>" style="cursor: pointer;">
                <input class="form-check-input mt-1 flex-shrink-0"
                       type="checkbox"
                       id="<?= esc($inputId, 'attr') ?>"
                       name="capabilities[]"
                       value="<?= esc($capKey, 'attr') ?>"
                       <?= $checked ? 'checked' : '' ?>
                       <?= $isCurrent ? '' : 'disabled' ?>>
                <span class="d-block">
                  <span class="d-flex align-items-center gap-2 flex-wrap">
                    <strong class="small text-body"><?= esc($meta['label']) ?></strong>
                    <span class="badge bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle" style="font-size: 0.65rem;"><?= esc($meta['category']) ?></span>
                  </span>
                  <span class="d-block small text-muted mt-1"><?= esc($meta['description']) ?></span>
                </span>
              </label>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>

        <?php if ($unitKey === 'guidance'): ?>
          <div class="small text-muted mt-2 pt-2 border-top">
            <i class="bi bi-shield-lock me-1" aria-hidden="true"></i>
            <strong>Confidentiality lock (RA 10173):</strong> Guidance interns never have access to counseling cases, notes, intake narratives, referrals, call slips, or clinical forms.
          </div>
        <?php elseif ($unitKey === 'clinic'): ?>
          <div class="small text-muted mt-2 pt-2 border-top">
            <i class="bi bi-shield-lock me-1" aria-hidden="true"></i>
            <strong>Always blocked for interns:</strong> Marking queue tickets complete, sealing encounters, issuing medical certificates, voiding inventory ledger entries, and accessing their own health record.
          </div>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  </div>
</div>
