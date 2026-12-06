<?php
$domainKeys = [
    'linguistic' => 'Linguistic', 'logical_mathematical' => 'Logical', 'spatial' => 'Spatial', 'bodily_kinesthetic' => 'Bodily',
    'musical' => 'Musical', 'interpersonal' => 'Interpersonal', 'intrapersonal' => 'Intrapersonal', 'naturalist' => 'Naturalistic',
];
?>
<section class="cp-record-section" aria-labelledby="guidance-client-surveys-title">
  <div class="cp-record-section-head">
    <h4 class="cp-record-section-title" id="guidance-client-surveys-title">
      Surveys &amp; routine interviews
      <span class="cp-card-count"><?= number_format((int) $totals['surveys']) ?></span>
    </h4>
  </div>
  <?php if (!$can['surveys']): ?>
    <div class="cp-notice" role="note">Survey-response and interview histories require survey-response read permission.</div>
  <?php elseif ($surveys === []): ?>
    <div class="cp-empty-pane">
      <i class="bi bi-clipboard-check" aria-hidden="true"></i>
      No identified survey responses have been recorded.
    </div>
  <?php else: ?>
    <div class="cp-visit-list">
      <?php foreach ($surveys as $survey): ?>
        <article class="cp-visit-card">
          <div class="cp-visit-head">
            <div class="cp-visit-title-col">
              <h5 class="cp-visit-title"><?= esc((string) $survey['title']) ?></h5>
              <span class="cp-visit-meta">
                Submitted <span class="cp-mono"><?= esc($formatDate($survey['submitted_at'])) ?></span>
                <?php if (!empty($survey['interviewed_at'])): ?>
                  · <span class="cp-status-inline cp-status-inline--active"><span class="cp-dot" aria-hidden="true"></span>Interview verified by <?= esc((string) ($survey['interviewer_name'] ?? 'Guidance staff')) ?> on <?= esc($formatDate($survey['interviewed_at'])) ?></span>
                <?php else: ?>
                  · <span class="cp-status-inline cp-status-inline--muted"><span class="cp-dot" aria-hidden="true"></span>Staff interview verification pending</span>
                <?php endif; ?>
              </span>
            </div>
            <div class="cp-visit-actions">
              <a href="<?= esc(site_url('/guidance/surveys/' . (int) $survey['survey_id'] . '/responses/' . (int) $survey['response_id'])) ?>" class="btn btn-outline-primary btn-sm">Open Response</a>
            </div>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
  <?php if ($can['surveys']): ?><?= $historyPager('surveys') ?><?php endif; ?>
</section>
