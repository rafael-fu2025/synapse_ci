<?= $this->extend('layouts/app') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= esc(base_url('assets/css/pages/guidance-surveys.css'), 'attr') ?>">
<?= $this->endSection() ?>
<?= $this->section('page_actions') ?>
<a class="btn btn-outline-secondary btn-sm" href="<?= esc(site_url('guidance/surveys/' . $survey['id'] . '/responses'), 'attr') ?>"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Back to responses</a>
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<section class="guidance-ui gs-workspace gs-response">
  <div class="gs-sheet">
    <header class="gs-band">
      <div class="gs-response-top">
        <div>
          <h2 class="gs-intro-title"><?= esc($survey['title']) ?></h2>
          <p class="gs-respondent"><?= esc(trim($response['first_name'] . ' ' . $response['last_name'])) ?></p>
          <p class="gs-meta gs-timestamp">Submitted <?= esc($response['submitted_at']) ?> UTC</p>
        </div>
        <?php if (!empty($response['person_id'])): ?>
          <a href="<?= esc(site_url('/guidance/students/' . (int) $response['person_id'] . '/cumulative'), 'attr') ?>" class="btn btn-outline-primary btn-sm"><i class="bi bi-person-lines-fill me-1" aria-hidden="true"></i>Cumulative Record</a>
        <?php endif; ?>
      </div>
      <div class="gs-notice" role="note"><i class="bi bi-shield-lock" aria-hidden="true"></i><p>Confidential identified response. This access has been audited. Share only through authorized Guidance processes.</p></div>
    </header>
    <section class="gs-answer-section" aria-labelledby="surveyResponseAnswers">
      <div class="gs-results-head"><h3 class="gs-results-title" id="surveyResponseAnswers">Submitted answers</h3></div>
      <?php if (!empty($answers['_external_link_completed']) || (!empty($survey['external_url']) && !array_is_list($answers))): ?>
        <?php
          $attachment = is_array($response['attachment'] ?? null) ? $response['attachment'] : null;
          $attachmentUrl = site_url('guidance/surveys/' . (int) $survey['id'] . '/responses/' . (int) $response['id'] . '/attachment');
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
        <div class="gs-band gs-external-notice" role="note">
          <p><strong>External Survey Link Completion:</strong> This respondent confirmed completion on the external survey URL<?php if (!empty($survey['external_url'])): ?> (<a href="<?= esc((string) $survey['external_url'], 'attr') ?>" target="_blank" rel="noopener noreferrer"><?= esc((string) $survey['external_url']) ?></a>)<?php endif; ?>. Individual item answers are stored on the external form provider.</p>
          <?php if ($attachment !== null): ?>
            <div class="gs-evidence-card">
              <div class="gs-evidence-head">
                <div>
                  <span class="gs-evidence-title"><i class="bi bi-paperclip me-1" aria-hidden="true"></i>Uploaded Completion Evidence</span>
                  <span class="gs-evidence-meta">
                    <?= esc((string) $attachment['name']) ?>
                    <?php if ((int) ($attachment['size_bytes'] ?? 0) > 0): ?>
                      · <?= esc($formatBytes((int) $attachment['size_bytes'])) ?>
                    <?php endif; ?>
                  </span>
                </div>
                <div class="gs-evidence-actions">
                  <button type="button" class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#staffEvidenceModal">
                    <i class="bi bi-eye me-1" aria-hidden="true"></i>Preview
                  </button>
                  <a href="<?= esc($attachmentUrl . '?download=1', 'attr') ?>" class="btn btn-outline-secondary btn-sm">
                    <i class="bi bi-download me-1" aria-hidden="true"></i>Download
                  </a>
                </div>
              </div>
              <?php if (!empty($attachment['is_image'])): ?>
                <div class="gs-evidence-preview">
                  <button type="button" class="btn p-0 border-0 bg-transparent text-start" data-bs-toggle="modal" data-bs-target="#staffEvidenceModal" aria-label="Preview respondent completion evidence">
                    <img src="<?= esc($attachmentUrl, 'attr') ?>" alt="Respondent completion evidence: <?= esc((string) $attachment['name'], 'attr') ?>" class="gs-evidence-img">
                  </button>
                </div>
              <?php endif; ?>
            </div>

            <div class="modal fade" id="staffEvidenceModal" data-evidence-modal tabindex="-1" aria-labelledby="staffEvidenceModalLabel" aria-hidden="true">
              <div class="modal-dialog modal-dialog-centered modal-xl">
                <div class="modal-content">
                  <div class="modal-header gap-2 flex-wrap">
                    <h5 class="modal-title fs-6 fw-bold me-auto" id="staffEvidenceModalLabel">
                      <i class="bi bi-paperclip me-1" aria-hidden="true"></i><?= esc((string) $attachment['name']) ?>
                    </h5>
                    <?php if (!empty($attachment['is_image'])): ?>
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
                    <?php if (!empty($attachment['is_image'])): ?>
                      <div style="min-width: 100%; min-height: 100%; width: max-content; display: flex; align-items: center; justify-content: center;">
                        <img src="<?= esc($attachmentUrl, 'attr') ?>" alt="Respondent completion evidence: <?= esc((string) $attachment['name'], 'attr') ?>" draggable="false" class="rounded shadow-sm" data-evidence-zoom-img style="display: block; max-width: 100%; max-height: 100%; object-fit: contain; user-select: none; -webkit-user-drag: none;">
                      </div>
                    <?php else: ?>
                      <iframe src="<?= esc($attachmentUrl, 'attr') ?>" title="<?= esc((string) $attachment['name'], 'attr') ?>" class="w-100 h-100 rounded border bg-white"></iframe>
                    <?php endif; ?>
                  </div>
                  <div class="modal-footer justify-content-between">
                    <small class="text-muted">
                      <?= esc((string) $attachment['name']) ?>
                      <?php if ((int) ($attachment['size_bytes'] ?? 0) > 0): ?>
                        · <?= esc($formatBytes((int) $attachment['size_bytes'])) ?>
                      <?php endif; ?>
                    </small>
                    <div class="d-flex gap-2">
                      <a href="<?= esc($attachmentUrl . '?download=1', 'attr') ?>" class="btn btn-outline-secondary btn-sm">
                        <i class="bi bi-download me-1" aria-hidden="true"></i>Download
                      </a>
                      <button type="button" class="btn btn-primary btn-sm" data-bs-dismiss="modal">Close</button>
                    </div>
                  </div>
                </div>
              </div>
            </div>
          <?php else: ?>
            <p class="gs-muted mt-2 mb-0">No optional evidence attachment was uploaded with this completion confirmation.</p>
          <?php endif; ?>
        </div>
      <?php else: ?>
        <dl class="gs-answer-ledger">
          <?php foreach ($answers as $answer): ?>
            <div class="gs-answer-row">
              <dt><?= esc($answer['question']) ?></dt>
              <dd><?php if ($answer['value'] === null): ?><span class="gs-muted">Not answered</span><?php elseif (is_array($answer['value'])): ?><ul><?php foreach ($answer['value'] as $value): ?><li><?= esc($value) ?></li><?php endforeach; ?></ul><?php else: ?><?= nl2br(esc((string) $answer['value'])) ?><?php endif; ?></dd>
            </div>
          <?php endforeach; ?>
        </dl>
      <?php endif; ?>
    </section>
    <section class="gs-interview-section" aria-labelledby="surveyInterviewHeading">
      <div class="gs-results-head gs-interview-head">
        <h3 class="gs-results-title" id="surveyInterviewHeading">Staff-Only Interview Attribution &amp; Personnel Remarks</h3>
        <?php if (!empty($response['interviewed_by_user_id'])): ?>
          <span class="gs-status is-completed">Interviewed by <?= esc((string) ($response['interviewer_name'] ?? 'Guidance Staff')) ?><?php if (!empty($response['interviewer_tier'])): ?> (<?= esc((string) $response['interviewer_tier']) ?>)<?php endif; ?> · <?= esc(\App\Services\Scheduling\SchedulingClock::formatManilaSafe((string) ($response['interviewed_at'] ?? ''), 'M j, Y')) ?></span>
        <?php else: ?>
          <span class="gs-status is-pending">Pending Staff Interview</span>
        <?php endif; ?>
      </div>
      <div class="gs-band">
        <p class="gs-intro-desc">Guidance personnel only: confirm whether this routine/intake response was reviewed during an interview and store encrypted staff remarks. Students never see this section.</p>
        <form action="<?= esc(site_url('guidance/surveys/' . $survey['id'] . '/responses/' . $response['id'] . '/interview'), 'attr') ?>" method="post" data-background-submit class="gs-interview-form">
          <?= csrf_field() ?>
          <?php
            $interviewIso = date('Y-m-d');
            if (!empty($response['interviewed_at'])) {
                try {
                    $interviewIso = (new DateTimeImmutable((string) $response['interviewed_at'], new DateTimeZone('UTC')))
                        ->setTimezone(new DateTimeZone('Asia/Manila'))
                        ->format('Y-m-d');
                } catch (Throwable) {
                    $interviewIso = date('Y-m-d');
                }
            }
          ?>
          <div class="gs-interview-grid">
            <div class="gs-field">
              <label class="form-label" for="survey-interview-date-display">Interview Date (Asia/Manila)</label>
              <input id="survey-interview-date-display" type="text" class="form-control" data-datepicker data-target="#survey-interview-date" value="<?= esc(date('m/d/Y', strtotime($interviewIso)), 'attr') ?>" autocomplete="off" required>
              <input id="survey-interview-date" type="hidden" name="interview_date" value="<?= esc($interviewIso, 'attr') ?>">
            </div>
            <div class="gs-field">
              <label class="form-label" for="survey-staff-remarks">Confidential Personnel Remarks (Encrypted)</label>
              <textarea id="survey-staff-remarks" name="staff_remarks" rows="3" maxlength="2000" class="form-control" placeholder="Record interview observations, follow-up needs, or referral notes..."><?= esc((string) ($response['staff_remarks'] ?? '')) ?></textarea>
            </div>
          </div>
          <button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-shield-check me-1" aria-hidden="true"></i>Save Interview Attribution &amp; Remarks</button>
        </form>
      </div>
    </section>
  </div>
</section>
<?= $this->endSection() ?>
