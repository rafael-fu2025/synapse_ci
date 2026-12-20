<?= $this->extend('layouts/app') ?>
<?= $this->section('page_actions') ?>
<a href="<?= esc(site_url('portal/surveys'), 'attr') ?>" class="portal-back-btn">
  <i class="bi bi-arrow-left" aria-hidden="true"></i>Back to Surveys &amp; Assessments
</a>
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
$externalUrl = trim((string) ($survey['external_url'] ?? ''));
$externalHost = $externalUrl !== '' ? (string) (parse_url($externalUrl, PHP_URL_HOST) ?? '') : '';
$questionCount = is_array($survey['questions'] ?? null) ? count($survey['questions']) : 0;
$endsAtDisplay = '';
if (!empty($survey['ends_at'])) {
    try {
        $endsAtDisplay = (new \DateTimeImmutable((string) $survey['ends_at'], new \DateTimeZone('UTC')))
            ->setTimezone(new \DateTimeZone('Asia/Manila'))
            ->format('d M Y, g:i A') . ' (Manila)';
    } catch (\Throwable) {
        $endsAtDisplay = '';
    }
}
?>
<div class="sv-take">
  <div class="sv-take-sheet">

    <!-- Band 1: Survey Context & Disclosure -->
    <div class="sv-take-band">
      <div class="sv-take-meta">
        <span class="sv-take-meta-unit">
          <?= view('partials/unit_vector_icon', ['unit' => 'guidance']) ?>Guidance Office
        </span>
        <?php if ($externalUrl !== ''): ?>
          <span class="sv-take-meta-sep">External questionnaire<?= $externalHost !== '' ? ' · ' . esc($externalHost) : '' ?></span>
        <?php elseif ($questionCount > 0): ?>
          <span class="sv-take-meta-sep"><?= $questionCount ?> <?= $questionCount === 1 ? 'question' : 'questions' ?></span>
        <?php endif; ?>
        <?php if ($endsAtDisplay !== '' && empty($survey['submitted'])): ?>
          <span class="sv-take-meta-sep">Closes <?= esc($endsAtDisplay) ?></span>
        <?php endif; ?>
      </div>

      <?php if (trim((string) ($survey['description'] ?? '')) !== ''): ?>
        <p class="sv-take-desc"><?= nl2br(esc($survey['description'])) ?></p>
      <?php endif; ?>

      <?php if ($externalUrl !== ''): ?>
        <div class="sv-take-notice">
          <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i>
          <div>
            <span class="sv-take-notice-title">External Survey Link<?= $externalHost !== '' ? ' (' . esc($externalHost) . ')' : '' ?></span>
            This Guidance survey is hosted on an external link or form. Open the link below to complete it, then mark completion here (you may also attach a screenshot or PDF as optional proof of completion).
          </div>
        </div>
      <?php elseif ($survey['submitted']): ?>
        <?php
          $submittedAtDisplay = '';
          if (!empty($survey['submitted_at'])) {
              try {
                  $submittedAtDisplay = (new \DateTimeImmutable((string) $survey['submitted_at'], new \DateTimeZone('UTC')))
                      ->setTimezone(new \DateTimeZone('Asia/Manila'))
                      ->format('d M Y, g:i A') . ' (Manila)';
              } catch (\Throwable) {
                  $submittedAtDisplay = (string) $survey['submitted_at'];
              }
          }
          $submittedAnswers = is_array($survey['submitted_answers'] ?? null) ? $survey['submitted_answers'] : null;
        ?>
        <div class="sv-take-notice is-success">
          <i class="bi bi-check-circle-fill" aria-hidden="true"></i>
          <div>
            <span class="sv-take-notice-title">You have submitted this survey.</span>
            Your identified completion<?= $submittedAtDisplay !== '' ? ' on ' . esc($submittedAtDisplay) : '' ?> has been recorded. Answers cannot be changed after submission.
          </div>
        </div>
      <?php else: ?>
        <div class="sv-take-notice">
          <i class="bi bi-shield-lock" aria-hidden="true"></i>
          <div>This is an identified survey. Your name and answers are available to authorized Guidance administrators and supervisors. You may submit once; answers cannot be changed after submission.</div>
        </div>
      <?php endif; ?>
    </div>

    <!-- Band 2: External Actions, Submitted Receipt, or Active Response Form -->
    <div class="sv-take-band">
      <?php if ($externalUrl !== ''): ?>
        <?php
          $submittedAttachment = is_array($survey['submitted_attachment'] ?? null) ? $survey['submitted_attachment'] : null;
          $portalAttachmentUrl = site_url('portal/surveys/' . (int) $survey['id'] . '/attachment');
          $formatBytes = static function (int $bytes): string {
              if ($bytes >= 1048576) {
                  return number_format($bytes / 1048576, 1) . ' MB';
              }
              if ($bytes >= 1024) {
                  return number_format($bytes / 1024, 1) . ' KB';
              }
              return $bytes . ' B';
          };
        ?>
        <?php if ($survey['submitted']): ?>
          <div class="sv-take-notice is-success mt-0 pt-0 border-0 mb-3">
            <i class="bi bi-check-circle-fill" aria-hidden="true"></i>
            <div><span class="sv-take-notice-title mb-0">You marked this external survey as completed.</span></div>
          </div>

          <?php if ($submittedAttachment !== null): ?>
            <div class="sv-evidence-card mb-3">
              <div class="sv-evidence-head">
                <div>
                  <span class="sv-evidence-title"><i class="bi bi-paperclip me-1" aria-hidden="true"></i>Submitted Completion Evidence</span>
                  <span class="sv-evidence-meta">
                    <?= esc((string) $submittedAttachment['name']) ?>
                    <?php if ((int) ($submittedAttachment['size_bytes'] ?? 0) > 0): ?>
                      · <?= esc($formatBytes((int) $submittedAttachment['size_bytes'])) ?>
                    <?php endif; ?>
                  </span>
                </div>
                <div class="sv-evidence-links">
                  <button type="button" class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#portalEvidenceModal">
                    <i class="bi bi-eye me-1" aria-hidden="true"></i>Preview
                  </button>
                  <a href="<?= esc($portalAttachmentUrl . '?download=1', 'attr') ?>" class="btn btn-outline-secondary btn-sm">
                    <i class="bi bi-download me-1" aria-hidden="true"></i>Download
                  </a>
                </div>
              </div>
              <?php if (!empty($submittedAttachment['is_image'])): ?>
                <div class="sv-evidence-preview">
                  <button type="button" class="btn p-0 border-0 bg-transparent text-start" data-bs-toggle="modal" data-bs-target="#portalEvidenceModal" aria-label="Preview uploaded completion evidence">
                    <img src="<?= esc($portalAttachmentUrl, 'attr') ?>" alt="Uploaded completion evidence: <?= esc((string) $submittedAttachment['name'], 'attr') ?>" class="sv-evidence-img">
                  </button>
                </div>
              <?php endif; ?>
            </div>

            <div class="modal fade" id="portalEvidenceModal" data-evidence-modal tabindex="-1" aria-labelledby="portalEvidenceModalLabel" aria-hidden="true">
              <div class="modal-dialog modal-dialog-centered modal-xl">
                <div class="modal-content">
                  <div class="modal-header gap-2 flex-wrap">
                    <h5 class="modal-title fs-6 fw-bold me-auto" id="portalEvidenceModalLabel">
                      <i class="bi bi-paperclip me-1" aria-hidden="true"></i><?= esc((string) $submittedAttachment['name']) ?>
                    </h5>
                    <?php if (!empty($submittedAttachment['is_image'])): ?>
                      <div class="btn-group btn-group-sm" role="group" aria-label="Image zoom controls">
                        <button type="button" class="btn btn-outline-secondary" data-evidence-zoom-action="out" title="Zoom out" aria-label="Zoom out">
                          <i class="bi bi-zoom-out" aria-hidden="true"></i>
                        </button>
                        <button type="button" class="btn btn-outline-secondary font-monospace" data-evidence-zoom-action="reset" title="Reset zoom to 100%" aria-label="Reset zoom" style="min-width: 3.6rem;" disabled>
                          <span data-evidence-zoom-label>100%</span>
                        </button>
                        <button type="button" class="btn btn-outline-secondary" data-evidence-zoom-action="in" title="Zoom in" aria-label="Zoom in">
                          <i class="bi bi-zoom-in" aria-hidden="true"></i>
                        </button>
                      </div>
                    <?php endif; ?>
                    <button type="button" class="btn-close ms-1" data-bs-dismiss="modal" aria-label="Close"></button>
                  </div>
                  <div class="modal-body bg-body-tertiary p-3" data-evidence-zoom-viewport style="height: 72vh; overflow: auto; user-select: none; -webkit-user-select: none;">
                    <?php if (!empty($submittedAttachment['is_image'])): ?>
                      <div style="min-width: 100%; min-height: 100%; width: max-content; display: flex; align-items: center; justify-content: center;">
                        <img src="<?= esc($portalAttachmentUrl, 'attr') ?>" alt="Uploaded completion evidence: <?= esc((string) $submittedAttachment['name'], 'attr') ?>" draggable="false" class="rounded shadow-sm" data-evidence-zoom-img style="display: block; max-width: 100%; max-height: 100%; object-fit: contain; user-select: none; -webkit-user-drag: none;">
                      </div>
                    <?php else: ?>
                      <iframe src="<?= esc($portalAttachmentUrl, 'attr') ?>" title="<?= esc((string) $submittedAttachment['name'], 'attr') ?>" class="w-100 h-100 rounded border bg-white"></iframe>
                    <?php endif; ?>
                  </div>
                  <div class="modal-footer justify-content-between">
                    <small class="text-muted">
                      <?= esc((string) $submittedAttachment['name']) ?>
                      <?php if ((int) ($submittedAttachment['size_bytes'] ?? 0) > 0): ?>
                        · <?= esc($formatBytes((int) $submittedAttachment['size_bytes'])) ?>
                      <?php endif; ?>
                    </small>
                    <div class="d-flex gap-2">
                      <a href="<?= esc($portalAttachmentUrl . '?download=1', 'attr') ?>" class="btn btn-outline-secondary btn-sm">
                        <i class="bi bi-download me-1" aria-hidden="true"></i>Download
                      </a>
                      <button type="button" class="btn btn-primary btn-sm" data-bs-dismiss="modal">Close</button>
                    </div>
                  </div>
                </div>
              </div>
            </div>
          <?php endif; ?>
        <?php endif; ?>

        <?php if (!$survey['submitted']): ?>
          <form id="survey-response-form" class="sv-external-form" autocomplete="off" method="post" enctype="multipart/form-data" action="<?= esc(site_url('portal/surveys/' . $survey['id'] . '/submit')) ?>" data-success-url="<?= esc(site_url('portal/surveys')) ?>" data-survey-submit data-confirm="Mark this external survey as completed? You should have already submitted the external form before confirming." data-confirm-title="Mark external survey completed" data-confirm-label="Mark completed">
            <?= csrf_field() ?>
            <div class="alert alert-danger d-none sv-take-error" role="alert" data-survey-error></div>

            <?php $requireEvidence = !empty($survey['require_evidence']); ?>
            <div class="sv-evidence-upload">
              <label for="surveyEvidenceAttachment" class="sv-evidence-label">
                Completion Evidence Attachment
                <?php if ($requireEvidence): ?>
                  <span class="badge bg-danger-subtle text-danger border border-danger-subtle ms-1">Required</span>
                <?php else: ?>
                  <span class="sv-optional-tag">(Optional)</span>
                <?php endif; ?>
              </label>
              <p class="sv-evidence-help">
                <?php if ($requireEvidence): ?>
                  Upload a screenshot or PDF proof of completion (JPG, PNG, WebP, or PDF, max 5 MB) before marking this external survey completed.
                <?php else: ?>
                  If the external link is not a tracked form, you can upload a screenshot or PDF proof of completion (JPG, PNG, WebP, or PDF, max 5 MB).
                <?php endif; ?>
              </p>
              <div class="sv-evidence-input-row">
                <input id="surveyEvidenceAttachment"
                       name="evidence_attachment"
                       type="file"
                       class="form-control form-control-sm"
                       accept=".jpg,.jpeg,.png,.webp,.pdf,image/jpeg,image/png,image/webp,application/pdf"
                       <?= $requireEvidence ? 'required' : '' ?>
                       data-evidence-input>
                <button type="button" class="btn btn-outline-secondary btn-sm d-none" data-evidence-clear>Clear</button>
              </div>
              <div class="sv-evidence-live-preview d-none" data-evidence-preview-wrap>
                <img src="" alt="Selected completion evidence preview" class="sv-evidence-img" data-evidence-preview-img>
                <div class="sv-evidence-meta mt-2" data-evidence-preview-name></div>
              </div>
            </div>

            <div class="sv-external-actions">
              <a href="<?= esc($externalUrl, 'attr') ?>" target="_blank" rel="noopener noreferrer" class="btn btn-primary sv-take-btn">
                <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i>Open External Survey
              </a>
              <button type="submit" class="btn btn-outline-secondary sv-take-btn">Mark as completed</button>
              <a href="<?= esc(site_url('portal/surveys')) ?>" class="btn btn-outline-secondary sv-take-btn">Back to surveys</a>
            </div>
          </form>
        <?php else: ?>
          <div class="sv-external-actions">
            <a href="<?= esc($externalUrl, 'attr') ?>" target="_blank" rel="noopener noreferrer" class="btn btn-primary sv-take-btn">
              <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i>Open External Survey
            </a>
            <a href="<?= esc(site_url('portal/surveys')) ?>" class="btn btn-outline-secondary sv-take-btn">Back to surveys</a>
          </div>
        <?php endif; ?>

      <?php elseif ($survey['submitted']): ?>
        <?php if ($submittedAnswers !== null && $submittedAnswers !== []): ?>
          <h2 class="sv-submitted-heading">Your submitted answers</h2>
          <div class="sv-answer-list">
            <?php foreach ($submittedAnswers as $answerIndex => $answer): ?>
              <?php
                $questionMeta = $survey['questions'][$answerIndex] ?? [];
                $answerValue = $answer['value'] ?? null;
                $answerType = (string) ($answer['type'] ?? ($questionMeta['type'] ?? 'text'));
              ?>
              <div class="sv-answer-row">
                <p class="sv-answer-q">
                  <span class="sv-question-num"><?= $answerIndex + 1 ?>.</span><?= esc((string) ($answer['question'] ?? ($questionMeta['label'] ?? 'Question'))) ?>
                </p>
                <div class="sv-answer-val">
                  <?php if ($answerValue === null || $answerValue === '' || $answerValue === []): ?>
                    <span class="sv-answer-empty">Not answered</span>
                  <?php elseif (is_array($answerValue)): ?>
                    <ul>
                      <?php foreach ($answerValue as $item): ?>
                        <li><?= esc((string) $item) ?></li>
                      <?php endforeach; ?>
                    </ul>
                  <?php elseif ($answerType === 'rating'): ?>
                    <?php
                      $ratingVal = (int) $answerValue;
                      $minAnchor = trim((string) ($questionMeta['scale_min_label'] ?? ''));
                      $maxAnchor = trim((string) ($questionMeta['scale_max_label'] ?? ''));
                      $ratingLabel = $ratingVal . ' / 5';
                      if ($ratingVal === 1 && $minAnchor !== '') {
                          $ratingLabel .= ' — ' . $minAnchor;
                      } elseif ($ratingVal === 5 && $maxAnchor !== '') {
                          $ratingLabel .= ' — ' . $maxAnchor;
                      }
                    ?>
                    <div class="sv-rating-readout">
                      <span class="sv-rating-dots" aria-hidden="true">
                        <?php for ($dot = 1; $dot <= 5; $dot++): ?>
                          <span class="sv-rating-dot<?= $dot <= $ratingVal ? ' is-filled' : '' ?>"></span>
                        <?php endfor; ?>
                      </span>
                      <span class="sv-rating-text"><?= esc($ratingLabel) ?></span>
                    </div>
                  <?php else: ?>
                    <div><?= nl2br(esc((string) $answerValue)) ?></div>
                  <?php endif; ?>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        <?php else: ?>
          <p class="text-muted small mb-0">Your recorded submission could not be displayed right now.</p>
        <?php endif; ?>

        <div class="sv-take-actions">
          <a href="<?= esc(site_url('portal/surveys')) ?>" class="btn btn-outline-secondary sv-take-btn">Back to surveys</a>
        </div>

      <?php else: ?>
        <form id="survey-response-form" class="sv-take-form" autocomplete="off" method="post" action="<?= esc(site_url('portal/surveys/' . $survey['id'] . '/submit')) ?>" data-success-url="<?= esc(site_url('portal/surveys')) ?>" data-survey-submit data-confirm="Submit your identified response? You cannot change it afterwards." data-confirm-title="Submit survey" data-confirm-label="Submit response">
          <?= csrf_field() ?>
          <div class="alert alert-danger d-none sv-take-error" role="alert" data-survey-error></div>

          <?php foreach ($survey['questions'] as $index => $question): ?>
            <fieldset class="sv-question">
              <legend class="sv-question-legend">
                <span class="sv-question-num"><?= $index + 1 ?>.</span><?= esc($question['label']) ?><?php if ($question['required']): ?><span class="sv-question-req" aria-hidden="true">*</span><?php endif; ?>
              </legend>

              <?php if ($question['type'] === 'text'): ?>
                <textarea name="answers[<?= $index ?>]" class="form-control sv-textarea" maxlength="2000" rows="4" placeholder="Write your response…" aria-label="<?= esc($question['label']) ?>" <?= $question['required'] ? 'required' : '' ?>></textarea>

              <?php elseif ($question['type'] === 'rating'): ?>
                <?php
                  $minAnchor = trim((string) ($question['scale_min_label'] ?? ''));
                  $maxAnchor = trim((string) ($question['scale_max_label'] ?? ''));
                  $minAnchorId = 'survey-scale-min-' . $index;
                  $maxAnchorId = 'survey-scale-max-' . $index;
                  $hasAnchors = $minAnchor !== '' || $maxAnchor !== '';
                ?>
                <div class="pe-linear-scale<?= $hasAnchors ? ' has-anchors' : '' ?>" data-rating-scale>
                  <?php if ($minAnchor !== ''): ?>
                    <span class="pe-linear-scale-anchor pe-linear-scale-anchor--min" id="<?= $minAnchorId ?>">
                      <span class="pe-linear-scale-anchor-num" aria-hidden="true">1 — </span><?= esc($minAnchor) ?>
                    </span>
                  <?php endif; ?>
                  <div class="pe-linear-scale-options">
                    <?php for ($rating = 1; $rating <= 5; $rating++): ?>
                      <?php
                        $describedBy = '';
                        if ($rating === 1 && $minAnchor !== '') {
                            $describedBy = $minAnchorId;
                        } elseif ($rating === 5 && $maxAnchor !== '') {
                            $describedBy = $maxAnchorId;
                        }
                      ?>
                      <label class="pe-linear-scale-option">
                        <span class="pe-linear-scale-number"><?= $rating ?></span>
                        <span class="pe-linear-scale-control">
                          <input type="radio"
                                 class="pe-linear-scale-radio"
                                 name="answers[<?= $index ?>]"
                                 value="<?= $rating ?>"
                                 <?= $describedBy !== '' ? 'aria-describedby="' . $describedBy . '"' : '' ?>
                                 <?= $question['required'] ? 'required' : '' ?>>
                        </span>
                      </label>
                    <?php endfor; ?>
                  </div>
                  <?php if ($maxAnchor !== ''): ?>
                    <span class="pe-linear-scale-anchor pe-linear-scale-anchor--max" id="<?= $maxAnchorId ?>">
                      <span class="pe-linear-scale-anchor-num" aria-hidden="true">5 — </span><?= esc($maxAnchor) ?>
                    </span>
                  <?php endif; ?>
                </div>

              <?php else: ?>
                <?php
                  $otherIndex = \App\Services\Guidance\SurveyQuestion::otherOptionIndex($question);
                  $hasExplicitOther = !empty($question['allow_other']);
                  $useDedicatedOther = $hasExplicitOther && $otherIndex === null;
                  $hasOtherControl = $useDedicatedOther || $otherIndex !== null;
                  $inputType = $question['type'] === 'single' ? 'radio' : 'checkbox';
                  $inputName = 'answers[' . $index . ']' . ($question['type'] === 'multiple' ? '[]' : '');
                  $reqAttr = $question['required'] && $question['type'] === 'single' ? 'required' : '';
                ?>
                <?php if ($question['type'] === 'multiple'): ?>
                  <p class="sv-question-hint">Select all that apply.</p>
                <?php endif; ?>
                <div class="sv-choice-list" data-choice-question="<?= $index ?>">
                  <?php foreach ($question['options'] as $option => $label): ?>
                    <?php $isOtherOpt = $otherIndex !== null && $option === $otherIndex; ?>
                    <label class="sv-choice">
                      <input class="form-check-input" type="<?= $inputType ?>" name="<?= $inputName ?>" value="<?= $option ?>" <?= $reqAttr ?> <?= $isOtherOpt ? 'data-other-option="1"' : '' ?>>
                      <span class="form-check-label"><?= esc($label) ?></span>
                    </label>
                  <?php endforeach; ?>
                  <?php if ($useDedicatedOther): ?>
                    <label class="sv-choice">
                      <input class="form-check-input" type="<?= $inputType ?>" name="<?= $inputName ?>" value="__other__" <?= $reqAttr ?> data-other-option="1">
                      <span class="form-check-label">Other (please specify)</span>
                    </label>
                  <?php endif; ?>
                  <?php if ($hasOtherControl): ?>
                    <div class="sv-other-wrap d-none" data-other-wrapper="<?= $index ?>">
                      <label class="visually-hidden" for="answerOther-<?= $index ?>">Please specify for <?= esc($question['label']) ?></label>
                      <input type="text"
                             id="answerOther-<?= $index ?>"
                             class="form-control sv-other-input"
                             name="answers_other[<?= $index ?>]"
                             maxlength="500"
                             placeholder="Please specify your answer…"
                             data-other-input="<?= $index ?>"
                             disabled>
                    </div>
                  <?php endif; ?>
                </div>
              <?php endif; ?>
            </fieldset>
          <?php endforeach; ?>

          <div class="sv-take-actions">
            <button type="submit" class="btn btn-primary sv-take-btn">Submit identified response</button>
            <a href="<?= esc(site_url('portal/surveys')) ?>" class="btn btn-outline-secondary sv-take-btn">Back to surveys</a>
            <p class="sv-take-footnote">You’ll confirm once before your response is recorded.</p>
          </div>
        </form>
      <?php endif; ?>
    </div>

  </div>
</div>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?>
<?php if (!$survey['submitted']): ?>
<script>
(() => {
  'use strict';
  const lifecycle = new AbortController();
  const boundForms = window.__synapseSurveyBoundForms || (window.__synapseSurveyBoundForms = new WeakSet());
  let boundForm = null, disposeForm = null, unregister = null;
  const dispose = () => {
    lifecycle.abort();
    disposeForm?.();
    disposeForm = null;
    unregister?.();
    unregister = null;
  };
  unregister = window.SynapseNavigation?.registerCleanup(dispose);
  document.addEventListener('synapse:before-swap', event => {
    const root = event.detail?.root;
    if (boundForm && root && (root === boundForm || root.contains(boundForm))) dispose();
  }, {signal: lifecycle.signal});
  const init = root => {
  const form = root?.querySelector('#survey-response-form');
  if (!form?.isConnected || boundForms.has(form) || lifecycle.signal.aborted) return;
  boundForm = form;
  boundForms.add(form);
  form.dataset.bound = '1';
  const button = form.querySelector('button[type="submit"]');
  const error = form.querySelector('[data-survey-error]');
  const events = new AbortController();
  let request = null, inFlight = false, disposed = false, completed = false;
  const fail = message => { error.textContent = message; error.classList.remove('d-none'); };
  const syncChoiceGroup = (group, shouldFocus = false) => {
    const wrapper = group.querySelector('[data-other-wrapper]');
    const input = group.querySelector('[data-other-input]');
    const otherControl = group.querySelector('[data-other-option]');
    if (!wrapper || !input || !otherControl) return;
    const active = Boolean(otherControl.checked);
    wrapper.classList.toggle('d-none', !active);
    input.disabled = !active;
    input.required = active;
    if (!active) {
      input.value = '';
    } else if (shouldFocus) {
      input.focus();
    }
  };
  const syncAllOtherInputs = () => {
    form.querySelectorAll('[data-choice-question]').forEach(group => syncChoiceGroup(group, false));
  };
  syncAllOtherInputs();
  form.addEventListener('change', event => {
    const group = event.target?.closest?.('[data-choice-question]');
    if (group) {
      syncChoiceGroup(group, Boolean(event.target.matches('[data-other-option]') && event.target.checked));
    }
  }, {signal: events.signal});
  const evidenceInput = form.querySelector('[data-evidence-input]');
  const evidenceClear = form.querySelector('[data-evidence-clear]');
  const evidenceWrap = form.querySelector('[data-evidence-preview-wrap]');
  const evidenceImg = form.querySelector('[data-evidence-preview-img]');
  const evidenceName = form.querySelector('[data-evidence-preview-name]');
  let previewObjectUrl = null;
  const clearEvidencePreview = (resetInput = false) => {
    if (previewObjectUrl) {
      URL.revokeObjectURL(previewObjectUrl);
      previewObjectUrl = null;
    }
    if (resetInput && evidenceInput) evidenceInput.value = '';
    if (evidenceImg) {
      evidenceImg.src = '';
      evidenceImg.classList.add('d-none');
    }
    if (evidenceName) evidenceName.textContent = '';
    evidenceWrap?.classList.add('d-none');
    evidenceClear?.classList.add('d-none');
  };
  const syncEvidencePreview = () => {
    const file = evidenceInput?.files?.[0];
    clearEvidencePreview(false);
    if (!file) return;
    if (file.size > 5242880) {
      clearEvidencePreview(true);
      fail('Evidence attachment exceeds the 5 MB file size limit.');
      return;
    }
    error.classList.add('d-none');
    evidenceClear?.classList.remove('d-none');
    evidenceWrap?.classList.remove('d-none');
    if (evidenceName) {
      const kb = file.size >= 1048576 ? (file.size / 1048576).toFixed(1) + ' MB' : (file.size / 1024).toFixed(1) + ' KB';
      evidenceName.textContent = `${file.name} · ${kb}`;
    }
    if (evidenceImg && /^image\/(jpeg|png|webp)$/i.test(file.type)) {
      previewObjectUrl = URL.createObjectURL(file);
      evidenceImg.src = previewObjectUrl;
      evidenceImg.classList.remove('d-none');
    }
  };
  evidenceInput?.addEventListener('change', syncEvidencePreview, {signal: events.signal});
  evidenceClear?.addEventListener('click', () => clearEvidencePreview(true), {signal: events.signal});
  disposeForm = () => {
    disposed = true;
    request?.abort();
    events.abort();
    clearEvidencePreview(false);
    form.reset();
    syncAllOtherInputs();
    boundForms.delete(form);
    delete form.dataset.bound;
  };
  window.addEventListener('pagehide', () => { request?.abort(); clearEvidencePreview(false); form.reset(); syncAllOtherInputs(); }, {signal: events.signal});
  window.addEventListener('pageshow', event => {
    if (event.persisted) window.location.reload();
  }, {signal: events.signal});
  form.addEventListener('submit', async event => {
    // confirm.js captures the first submit and requestSubmits only after approval.
    if (event.defaultPrevented) return;
    event.preventDefault();
    if (disposed || inFlight || !form.isConnected) return;
    if (!window.SynapseConfirm?.confirm) { fail('Confirmation is unavailable. Reload this page before submitting.'); return; }
    const target = new URL(form.action, window.location.href);
    const successUrl = new URL(form.dataset.successUrl, window.location.href);
    if (target.origin !== window.location.origin || successUrl.origin !== window.location.origin) {
      fail('Invalid survey destination. Reload this page.'); return;
    }
    inFlight = true;
    button.disabled = true;
    error.classList.add('d-none');
    request = new AbortController();
    const timeout = window.setTimeout(() => request?.abort(), 30000);
    try {
      const response = await fetch(target.href, {method:'POST', body:new FormData(form),
        credentials:'same-origin', redirect:'error', cache:'no-store', signal:request.signal,
        headers:{'X-Requested-With':'XMLHttpRequest', 'Accept':'application/json'}});
      if (disposed || !form.isConnected) return;
      window.SynapseCsrf?.fromResponse(response);
      const result = await response.json();
      if (disposed || !form.isConnected) return;
      window.SynapseCsrf?.sync(result.csrf);
      if (!response.ok || result.success !== true) {
        fail(typeof result.message === 'string' ? result.message : 'Unable to submit. Please try again.');
        return;
      }
      form.reset();
      completed = true;
      if (window.SynapsePortalWorkspace?.isActive?.()) {
        void window.SynapsePortalWorkspace.navigate(successUrl.href, { bypassDirtyCheck: true });
      } else {
        window.location.assign(successUrl.href);
      }
    } catch (_) {
      if (!disposed && form.isConnected) fail('Unable to confirm submission. Your answers remain on this page. Check your survey status before retrying.');
    } finally {
      window.clearTimeout(timeout);
      request = null;
      inFlight = completed;
      if (!disposed && !completed && form.isConnected) button.disabled = false;
    }
  }, {signal: events.signal});
  };
  // Soft-navigation scripts run before incoming main is inserted. Bind only after its page-load event.
  document.addEventListener('synapse:page-load', event => init(event.detail?.root), {signal: lifecycle.signal});
  if (document.readyState === 'loading' || !window.SynapseNavigation) init(document.getElementById('main'));
})();
</script>
<?php endif; ?>
<?= $this->endSection() ?>
