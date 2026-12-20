<?= $this->extend('layouts/modal_form') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= esc(base_url('assets/css/pages/guidance-surveys.css'), 'attr') ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
$externalUrl = trim((string) ($survey['external_url'] ?? ''));
$surveyMode = $externalUrl !== '' ? 'external' : 'internal';
$rawQuestions = $survey['questions'] ?? [];
$questions = is_array($rawQuestions) && $rawQuestions !== []
    ? $rawQuestions
    : [['type' => 'text', 'label' => '', 'required' => true, 'options' => []]];
$aiStatus = is_array($aiPrefillStatus ?? null) ? $aiPrefillStatus : ['available' => false, 'reason' => 'AI assistance is currently unavailable for Guidance.'];
$aiAvailable = !empty($aiStatus['available']);
$aiEndpoint = is_string($aiPrefillUrl ?? null) && $aiPrefillUrl !== '' ? $aiPrefillUrl : site_url('guidance/surveys/ai-prefill');
?>
<div class="guidance-ui gs-editor" x-data="SynapseSurveyBuilder(<?= esc(json_encode($questions, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), 'attr') ?>, <?= esc(json_encode($survey['audience'] ?? 'all'), 'attr') ?>, <?= esc(json_encode(site_url('guidance/question-bank/catalog')), 'attr') ?>, <?= esc(json_encode($surveyMode), 'attr') ?>, <?= esc(json_encode($externalUrl), 'attr') ?>, <?= esc(json_encode($aiEndpoint), 'attr') ?>)">
  <div class="gs-editor-intro" role="note">In-app surveys collect encrypted identified responses visible only to authorized Guidance administrators and supervisors. External links (such as Google Forms) open on the external form provider. Publishing permanently freezes the configuration, audience, and availability window.</div>
  <noscript><div class="alert alert-warning">Enable JavaScript to use the question builder.</div></noscript>
  <form action="<?= esc($formAction) ?>" method="post" data-modal-submit>
    <?= csrf_field() ?>
    <?php if ($survey !== null): ?><input type="hidden" name="version" value="<?= (int) $survey['version'] ?>"><?php endif; ?>
    <section class="gs-editor-section" aria-labelledby="surveyDetailsSection">
      <div class="gs-section-head"><span class="gs-section-number" aria-hidden="true">01</span><h2 id="surveyDetailsSection" class="gs-section-title">Survey details</h2></div>
      <div class="gs-field mb-3"><label for="surveyTitle" class="form-label">Title</label><input id="surveyTitle" name="title" class="form-control" maxlength="200" required value="<?= esc($survey['title'] ?? '') ?>"></div>
      <div class="gs-field mb-3"><label for="surveyDescription" class="form-label">Description</label><textarea id="surveyDescription" name="description" class="form-control" maxlength="2000" rows="3"><?= esc($survey['description'] ?? '') ?></textarea></div>
    </section>
    <section class="gs-editor-section" aria-labelledby="surveyAudienceSection">
      <div class="gs-section-head"><span class="gs-section-number" aria-hidden="true">02</span><h2 id="surveyAudienceSection" class="gs-section-title">Audience &amp; availability</h2></div>
      <div class="gs-field mb-3"><label for="surveyAudience" class="form-label">Audience</label><select id="surveyAudience" name="audience" class="form-select" x-model="audience"><?php foreach (['all' => 'Students and employees', 'students' => 'Students', 'employees' => 'Employees'] as $value => $label): ?><option value="<?= esc($value) ?>" <?= ($survey['audience'] ?? 'all') === $value ? 'selected' : '' ?>><?= esc($label) ?></option><?php endforeach; ?></select></div>
      <div class="gs-targeting">
        <?= view('announcements/_targeting', ['targetRecord' => $survey ?? [], 'targetPrefix' => 'survey'], ['saveData' => false]) ?>
      </div>
      <div class="gs-date-fields row g-3 mb-3">
      <div class="col-md-6">
        <label for="surveyStartDisplay" class="form-label fw-semibold">Starts at (Asia/Manila)</label>
        <input type="text"
               id="surveyStartDisplay"
               class="form-control"
               data-datetimepicker
               data-target="#surveyStart"
               data-min="today"
               placeholder="MM/DD/YYYY hh:mm A"
               autocomplete="off">
        <input type="hidden"
               id="surveyStart"
               name="starts_at"
               value="<?= esc($survey['starts_at'] ?? '') ?>">
        <div class="form-text">Leave empty for immediate availability.</div>
      </div>
      <div class="col-md-6">
        <label for="surveyEndDisplay" class="form-label fw-semibold">Ends at (Asia/Manila)</label>
        <input type="text"
               id="surveyEndDisplay"
               class="form-control"
               data-datetimepicker
               data-target="#surveyEnd"
               data-min="today"
               data-default-hours="23"
               data-default-minutes="59"
               placeholder="MM/DD/YYYY hh:mm A"
               autocomplete="off">
        <input type="hidden"
               id="surveyEnd"
               name="ends_at"
               value="<?= esc($survey['ends_at'] ?? '') ?>">
        <div class="form-text">Leave empty for no scheduled end.</div>
      </div>
      </div>
    </section>
    <section class="gs-editor-section" aria-labelledby="surveyDeliverySection">
      <div class="gs-section-head"><span class="gs-section-number" aria-hidden="true">03</span><h2 id="surveyDeliverySection" class="gs-section-title">Delivery mode</h2></div>
    <div class="gs-field mb-3">
      <div class="form-label fw-semibold">Survey Delivery Mode</div>
      <div class="gs-mode-grid row g-2">
        <div class="col-md-6">
          <label class="gs-mode-choice d-flex align-items-start gap-2 h-100">
            <input class="form-check-input mt-1 flex-shrink-0" type="radio" name="survey_mode" value="internal" x-model="surveyMode" @change="setMode('internal')">
            <span class="small">
              <strong class="d-block">In-App Questions (Encrypted)</strong>
              <span class="text-muted">Collect identified responses directly inside Synapse.</span>
            </span>
          </label>
        </div>
        <div class="col-md-6">
          <label class="gs-mode-choice d-flex align-items-start gap-2 h-100">
            <input class="form-check-input mt-1 flex-shrink-0" type="radio" name="survey_mode" value="external" x-model="surveyMode" @change="setMode('external')">
            <span class="small">
              <strong class="d-block">Google Form / External Link</strong>
              <span class="text-muted">Direct respondents to an external Google Form or web questionnaire URL.</span>
            </span>
          </label>
        </div>
      </div>
    </div>

    <div class="gs-external-panel gs-field" x-show="surveyMode === 'external'" x-cloak>
      <label for="surveyExternalUrl" class="form-label fw-semibold">Google Form / External Survey URL</label>
      <input id="surveyExternalUrl"
             name="external_url"
             type="url"
             class="form-control"
             maxlength="2048"
             x-model="externalUrl"
             :required="surveyMode === 'external'"
             :disabled="surveyMode !== 'external'"
             placeholder="https://docs.google.com/forms/d/e/.../viewform or https://forms.gle/..."
             autocomplete="off">
      <div class="form-text">
        Paste a full <code>https://</code> Google Form link (or other institutional form URL). Targeted respondents will be able to launch it in a new tab and upload a screenshot or PDF as proof of completion.
      </div>
      <?php $requireEvidenceChecked = !empty($survey['require_evidence']); ?>
      <div class="mt-3 pt-2 border-top">
        <input type="hidden" name="require_evidence" value="0" :disabled="surveyMode !== 'external'">
        <label class="form-check d-flex align-items-start gap-2 mb-0" for="surveyRequireEvidence">
          <input id="surveyRequireEvidence"
                 class="form-check-input mt-1 flex-shrink-0"
                 type="checkbox"
                 name="require_evidence"
                 value="1"
                 <?= $requireEvidenceChecked ? 'checked' : '' ?>
                 :disabled="surveyMode !== 'external'">
          <span class="small">
            <strong class="d-block">Require proof of completion (screenshot or PDF)</strong>
            <span class="text-muted">When enabled, respondents must attach a screenshot or PDF receipt before marking this external survey as completed. Leave unchecked to keep proof optional.</span>
          </span>
        </label>
      </div>
    </div>

    </section>
    <section class="gs-editor-section" aria-labelledby="surveyQuestionsSection" x-show="surveyMode === 'internal'" x-cloak>
    <div class="gs-section-head"><span class="gs-section-number" aria-hidden="true">04</span><h2 id="surveyQuestionsSection" class="gs-section-title">Question authoring</h2></div>
    <fieldset class="border-0 p-0 m-0" :disabled="surveyMode !== 'internal'">
    <div class="gs-question-toolbar d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
      <div class="gs-question-toolbar-title">
        <h6 class="mb-0 fw-semibold">Questions</h6>
        <span class="gs-question-counter" x-text="questions.length + ' / 20'"></span>
      </div>
      <div class="d-flex flex-wrap gap-2">
        <?php if ($aiAvailable): ?>
          <button type="button" class="btn btn-outline-secondary btn-sm" @click="toggleAi()" :aria-expanded="aiOpen">
            <i class="bi bi-stars me-1" aria-hidden="true"></i>Prefill with AI (Paste / Upload)
          </button>
        <?php endif; ?>
        <button type="button" class="btn btn-outline-primary btn-sm" @click="openBank()" :aria-expanded="bankOpen">
          <i class="bi bi-journal-text me-1" aria-hidden="true"></i>Add from question bank
        </button>
      </div>
    </div>
    <?php if (!$aiAvailable && !empty($aiStatus['reason'])): ?>
      <p class="small text-muted mb-3"><i class="bi bi-stars me-1" aria-hidden="true"></i><?= esc((string) $aiStatus['reason']) ?></p>
    <?php endif; ?>
    <?php if ($aiAvailable): ?>
      <section class="gs-ai-panel" x-show="aiOpen" x-cloak aria-label="AI survey prefill">
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
          <div>
            <strong class="d-block small">Prefill Questions from Text or File (AI)</strong>
            <p class="small text-muted mb-0">Paste survey items or upload <code>.txt</code>, <code>.md</code>, <code>.csv</code>, <code>.docx</code>, or <code>.pdf</code> (max 2 MB). Do not upload student records or counselling notes—AI runs strictly on this input with no access to system data.</p>
          </div>
          <button type="button" class="btn-close btn-sm" aria-label="Close AI prefill panel" @click="toggleAi()"></button>
        </div>

        <div class="mb-2">
          <label class="form-label small fw-semibold mb-1" for="surveyAiSourceText">Paste survey text</label>
          <textarea id="surveyAiSourceText" class="form-control form-control-sm" rows="4" maxlength="24000" x-model="aiText" :disabled="aiBusy" placeholder="Example:&#10;1. How satisfied are you with Guidance orientation? (1-5)&#10;2. Which topics do you need support with? [Time management, Stress, Career]"></textarea>
        </div>

        <div class="mb-3">
          <label class="form-label small fw-semibold mb-1" for="surveyAiSourceFile">Or upload questionnaire file</label>
          <div class="gs-ai-upload">
            <input id="surveyAiSourceFile" type="file" class="form-control" x-ref="aiFileInput" accept=".txt,.md,.csv,.docx,.pdf" @change="onAiFileChange($event)" :disabled="aiBusy">
            <button type="button" class="btn btn-outline-secondary" x-show="aiFileName !== ''" @click="clearAiFile($refs.aiFileInput)" :disabled="aiBusy">Clear file</button>
          </div>
          <div class="form-text" x-show="aiFileName !== ''" x-text="'Selected file: ' + aiFileName"></div>
        </div>

        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
          <div class="d-flex flex-wrap align-items-center gap-3 small w-100 w-sm-auto">
            <div class="btn-group btn-group-sm flex-wrap gc-print-group" role="radiogroup" aria-label="AI question merge mode">
              <button type="button" class="btn" :class="aiMergeMode === 'replace' ? 'btn-primary' : 'btn-outline-secondary'" role="radio" :aria-checked="aiMergeMode === 'replace'" @click="aiMergeMode = 'replace'" :disabled="aiBusy">Replace draft questions</button>
              <button type="button" class="btn" :class="aiMergeMode === 'append' ? 'btn-primary' : 'btn-outline-secondary'" role="radio" :aria-checked="aiMergeMode === 'append'" @click="aiMergeMode = 'append'" :disabled="aiBusy">Append (up to 20 total)</button>
            </div>
            <label class="form-check form-check-inline m-0">
              <input id="surveyAiFillMeta" class="form-check-input" type="checkbox" x-model="aiFillMeta" :disabled="aiBusy">
              <span class="form-check-label">Fill blank title &amp; description</span>
            </label>
          </div>
          <div class="d-flex flex-wrap gap-2 w-100 w-sm-auto justify-content-sm-end">
            <button type="button" class="btn btn-outline-secondary btn-sm" x-show="aiBusy" @click="cancelAiPrefill()">Cancel</button>
            <button type="button" class="btn btn-outline-secondary btn-sm" x-show="aiRawLog.length > 0 || aiBusy" @click="aiShowRawSse = !aiShowRawSse" :aria-expanded="aiShowRawSse">
              <i class="bi bi-terminal me-1" aria-hidden="true"></i><span x-text="aiShowRawSse ? 'Hide Raw SSE' : 'Raw SSE (' + aiRawLog.length + ')'"></span>
            </button>
            <button type="button" class="btn btn-primary btn-sm" @click="runAiPrefill($refs.aiFileInput, document.getElementById('surveyTitle'), document.getElementById('surveyDescription'), false)" :disabled="aiBusy">
              <span x-show="!aiBusy">Extract Questions</span>
              <span x-show="aiBusy" x-cloak x-text="'Working (' + aiElapsedSec + 's)…'">Extracting…</span>
            </button>
          </div>
        </div>

        <div class="border rounded p-2 mb-2 bg-body" x-show="aiBusy || (aiPercent > 0 && aiPercent < 100) || (aiStage === 'done' && aiMessage)" aria-live="polite">
          <div class="d-flex justify-content-between align-items-center small mb-1">
            <span class="fw-semibold" x-text="aiStageLabel || 'Processing…'"></span>
            <span class="text-muted">
              <span x-show="aiTotalSteps > 0" x-text="'Step ' + aiStep + '/' + aiTotalSteps + ' · '"></span>
              <span x-text="aiPercent + '%'"></span>
              <span x-show="aiElapsedSec > 0" x-text="' · ' + aiElapsedSec + 's'"></span>
            </span>
          </div>
          <div class="progress" style="height: 8px;" role="progressbar" :aria-valuenow="aiPercent" aria-valuemin="0" aria-valuemax="100">
            <div class="progress-bar" :class="aiBusy ? 'progress-bar-striped progress-bar-animated' : 'bg-success'" :style="'width: ' + aiPercent + '%'"></div>
          </div>
        </div>

        <div class="border rounded p-2 mb-2 bg-body" x-show="aiShowRawSse" x-cloak>
          <div class="d-flex justify-content-between align-items-center mb-1">
            <span class="small fw-semibold">Raw AI SSE Stream (sanitized completion frames)</span>
            <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none" x-show="!aiBusy && aiRawLog.length > 0" @click="aiRawLog = []">Clear log</button>
          </div>
          <pre class="small mb-0 p-2 rounded border bg-body-tertiary font-monospace" style="max-height: 170px; overflow-y: auto; white-space: pre-wrap; word-break: break-word;" x-text="aiRawLog.length > 0 ? aiRawLog.join('\n') : 'Waiting for AI SSE frames…'"></pre>
        </div>

        <div class="border border-warning-subtle rounded p-2 mb-2 bg-body" x-show="aiClarifications.length > 0" x-cloak>
          <div class="small fw-semibold mb-1"><i class="bi bi-question-circle me-1" aria-hidden="true"></i>AI Clarifications (optional)</div>
          <p class="small text-muted mb-2">Answer any ambiguous scale/question items below and re-extract to refine the prefilled questions.</p>
          <template x-for="(clar, cIdx) in aiClarifications" :key="clar.id || cIdx">
            <div class="mb-2 pb-2 border-bottom">
              <label class="form-label small fw-semibold mb-1 d-block" :for="'aiClar-' + cIdx" x-text="clar.question"></label>
              <div class="d-flex flex-wrap gap-1 mb-1" x-show="clar.suggested_options.length > 0">
                <template x-for="(opt, oIdx) in clar.suggested_options" :key="oIdx">
                  <button type="button" class="btn btn-sm px-2" :class="clar.answer === opt ? 'btn-primary' : 'btn-outline-secondary'" @click="pickClarificationOption(clar, opt)" :disabled="aiBusy" x-text="opt"></button>
                </template>
              </div>
              <input :id="'aiClar-' + cIdx" type="text" class="form-control form-control-sm" maxlength="400" x-model="clar.answer" :disabled="aiBusy" placeholder="Type clarification answer (optional)…">
            </div>
          </template>
          <button type="button" class="btn btn-outline-primary btn-sm" @click="runAiPrefill($refs.aiFileInput, document.getElementById('surveyTitle'), document.getElementById('surveyDescription'), true)" :disabled="aiBusy">Apply Clarifications &amp; Re-extract</button>
        </div>

        <div class="alert alert-danger small py-2 mb-2" role="alert" x-show="aiError" x-text="aiError"></div>
        <div class="alert alert-success small py-2 mb-2" role="status" x-show="aiMessage" x-text="aiMessage"></div>
        <ul class="alert alert-warning small py-2 ps-4 mb-0" role="status" x-show="aiWarnings.length > 0">
          <template x-for="(warning, idx) in aiWarnings" :key="idx">
            <li x-text="warning"></li>
          </template>
        </ul>
      </section>
    <?php endif; ?>
    <section class="gs-bank-picker" x-show="bankOpen" x-cloak aria-label="Question bank picker">
      <p class="small text-muted">Select several questions and add them together, or add one copy at a time. Selections stay checked across pages and searches until added or cleared. Editing a copied question detaches its bank reference. Bank revisions and archiving never alter saved survey copies.</p>
      <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
        <button type="button" class="btn btn-primary btn-sm" @click="addSelectedBankQuestions()" :disabled="bankSelected.length === 0 || bankBusy">Add selected questions</button>
        <button type="button" class="btn btn-outline-primary btn-sm" x-show="bankCategory !== ''" @click="addCurrentBankGroup()" :disabled="bankBusy || bankItems.length === 0">
          <i class="bi bi-collection me-1" aria-hidden="true"></i>Add entire group
        </button>
        <button type="button" class="btn btn-outline-secondary btn-sm" @click="clearBankSelection()" :disabled="bankSelected.length === 0">Clear selection</button>
        <span class="small" role="status" x-text="bankSelected.length + ' selected · ' + remainingQuestionSlots() + ' slots available'"></span>
      </div>
      <p class="alert alert-warning small" role="alert" x-show="bankSelectionError" x-text="bankSelectionError"></p>

      <?php $bankGroups = is_array($bankGroups ?? null) ? $bankGroups : []; ?>
      <div class="row g-2 mb-3"><div class="col-md-4"><label class="form-label" for="surveyBankSearch">Search bank</label><input id="surveyBankSearch" class="form-control" type="search" maxlength="100" x-model="bankQuery" @input="bankFilterInput('bankQuery', $event)" @compositionstart="bankComposition('bankQuery', $event, true)" @compositionend="bankComposition('bankQuery', $event, false)" @keydown.enter="bankSearchEnter($event)"></div>
      <div class="col-md-3"><label class="form-label" for="surveyBankCategory">Question group</label><select id="surveyBankCategory" class="form-select" x-model="bankCategory" @change="bankFilterInput('bankCategory', $event, true)"><option value="">All groups</option><?php foreach ($bankGroups as $bg): ?><option value="<?= esc($bg['name'], 'attr') ?>"><?= esc($bg['name']) ?> (<?= number_format((int) $bg['count']) ?>)</option><?php endforeach; ?></select></div>
      <div class="col-md-3"><label class="form-label" for="surveyBankAudience">Intended audience</label><select id="surveyBankAudience" class="form-select" x-model="bankAudience" @change="bankFilterInput('bankAudience', $event, true)"><option value="">Any audience</option><option value="students">Students + both</option><option value="employees">Employees + both</option><option value="all">Both audiences</option></select></div>
      <div class="col-md-2 d-flex align-items-end"><button class="btn btn-outline-primary w-100" type="button" @click="searchBank(1)" :disabled="bankBusy">Search bank</button></div></div>
      <p class="small" role="status" x-show="bankBusy">Loading bank questions…</p>
      <p class="alert alert-danger small" role="alert" x-show="bankError" x-text="bankError"></p>
      <p class="text-muted small" x-show="!bankBusy && !bankError && bankItems.length === 0">No matching active questions. Adjust the filters or add an entry from the Question Bank page.</p>
      <label class="form-check" x-show="bankItems.length > 0"><input id="surveyBankSelectPage" class="form-check-input" type="checkbox" :checked="bankPageSelected()" x-effect="$el.indeterminate = bankPagePartlySelected()" @change="toggleBankPage($event.target.checked); $event.target.checked = bankPageSelected()" :disabled="bankBusy"><span class="form-check-label">Select this page</span></label>
      <template x-for="item in bankItems" :key="item.id"><article class="border-bottom py-3">
        <label class="form-check"><input :id="'surveyBankItem-' + item.id" class="form-check-input" type="checkbox" :checked="isBankSelected(item)" :disabled="!isBankSelected(item) && bankSelected.length >= 20" @change="toggleBankSelection(item, $event.target.checked); $event.target.checked = isBankSelected(item)"><span class="form-check-label"><span class="visually-hidden">Select question: </span><strong x-text="item.question.label"></strong></span></label><small class="text-muted" x-text="(item.category || 'Ungrouped') + ' · ' + item.audience + ' · revision ' + item.revision + ' · ' + item.question.type"></small>
        <ul class="small mt-2" x-show="item.question.options.length"><template x-for="(option, index) in item.question.options" :key="index"><li x-text="option"></li></template></ul>
        <p class="small text-muted mt-2" x-show="item.review_note" x-text="item.review_note"></p>
        <button class="btn btn-outline-primary btn-sm mt-2" type="button" @click="addBankQuestion(item)" :disabled="questions.length >= 20">Add copy</button>
      </article></template>
      <div class="d-flex flex-wrap gap-2 align-items-center mt-3"><span class="small text-muted me-auto" role="status" aria-live="polite" x-show="bankLoaded && !bankBusy && !bankError" x-text="'Showing ' + bankFrom + '–' + bankTo + ' of ' + bankTotal">Showing 0–0 of 0</span><button class="btn btn-outline-secondary btn-sm" type="button" @click="searchBank(bankPage - 1)" :disabled="bankBusy || bankPage <= 1">Previous</button><span class="small" x-text="'Page ' + bankPage + ' of ' + bankPages"></span><button class="btn btn-outline-secondary btn-sm" type="button" @click="searchBank(bankPage + 1)" :disabled="bankBusy || bankPage >= bankPages">Next</button></div>
    </section>
    <p class="small text-success" role="status" x-show="bankMessage" x-text="bankMessage"></p>
    <template x-for="(question, index) in questions" :key="index">
      <fieldset class="gs-question">
        <div class="gs-question-head">
          <div class="gs-question-head-left">
            <legend class="gs-question-legend" x-text="'Question ' + (index + 1)"></legend>
            <span class="gs-bank-copy-badge" x-show="question.bank_id" x-text="'Bank #' + question.bank_id + ' · rev ' + question.bank_revision"></span>
          </div>
          <div class="gs-question-head-right">
            <input type="hidden" :name="'questions[' + index + '][required]'" :value="question.required ? '1' : '0'">
            <label class="form-check gs-question-required mb-0">
              <input :id="'surveyQuestionRequired-' + index" class="form-check-input" type="checkbox" x-model="question.required" @change="detach(question)">
              <span class="form-check-label">Required</span>
            </label>
            <button class="btn btn-outline-danger btn-sm gs-btn-remove-q" type="button" :disabled="questions.length <= 1" @click="questions.splice(index, 1)">
              <i class="bi bi-trash3" aria-hidden="true"></i>
              <span>Remove question</span>
            </button>
          </div>
        </div>
        <template x-if="question.bank_id"><div><input type="hidden" :name="'questions[' + index + '][bank_id]'" :value="question.bank_id"><input type="hidden" :name="'questions[' + index + '][bank_revision]'" :value="question.bank_revision"></div></template>
        <div class="gs-question-grid">
          <div class="gs-question-field gs-question-field--text">
            <label class="form-label d-block mb-0">
              <span>Question text</span>
              <input class="form-control mt-1" :name="'questions[' + index + '][label]'" x-model="question.label" @input="detach(question)" maxlength="500" placeholder="Enter your question prompt..." required>
            </label>
          </div>
          <div class="gs-question-field gs-question-field--type">
            <label class="form-label d-block mb-0">
              <span>Answer type</span>
              <select class="form-select mt-1" :name="'questions[' + index + '][type]'" x-model="question.type" @change="detach(question); question.options = ['single','multiple'].includes(question.type) ? ['', ''] : []; if (!['single','multiple'].includes(question.type)) { delete question.allow_other; } if (question.type === 'rating') { question.scale_min_label = question.scale_min_label || ''; question.scale_max_label = question.scale_max_label || ''; } else { delete question.scale_min_label; delete question.scale_max_label; }"><option value="text">Text (up to 2,000 characters)</option><option value="single">Single choice</option><option value="multiple">Multiple choice</option><option value="rating">Rating (1–5)</option></select>
            </label>
          </div>
        </div>
        <template x-if="question.type === 'rating'">
          <div class="row g-2 mt-2">
            <div class="col-sm-6">
              <label class="form-label small mb-1" :for="'qMinLabel-' + index">Label for 1 (optional)</label>
              <input class="form-control form-control-sm" :id="'qMinLabel-' + index" :name="'questions[' + index + '][scale_min_label]'" x-model="question.scale_min_label" @input="detach(question)" maxlength="100" placeholder="e.g. Lowest / Strongly disagree">
            </div>
            <div class="col-sm-6">
              <label class="form-label small mb-1" :for="'qMaxLabel-' + index">Label for 5 (optional)</label>
              <input class="form-control form-control-sm" :id="'qMaxLabel-' + index" :name="'questions[' + index + '][scale_max_label]'" x-model="question.scale_max_label" @input="detach(question)" maxlength="100" placeholder="e.g. Highest / Strongly agree">
            </div>
          </div>
        </template>
        <template x-if="['single','multiple'].includes(question.type)">
          <div class="gs-question-options-box">
            <div class="mb-2">
              <input type="hidden" :name="'questions[' + index + '][allow_other]'" :value="question.allow_other ? '1' : '0'">
              <label class="form-check"><input :id="'surveyQuestionAllowOther-' + index" class="form-check-input" type="checkbox" x-model="question.allow_other" @change="detach(question)"><span class="form-check-label small">Allow &ldquo;Other (please specify)&rdquo; custom answer</span></label>
            </div>
            <template x-for="(option, optionIndex) in question.options" :key="optionIndex">
              <div class="input-group input-group-sm mb-2">
                <span class="input-group-text gs-opt-num" x-text="String(optionIndex + 1).padStart(2, '0')"></span>
                <input class="form-control" :aria-label="'Option ' + (optionIndex + 1)" :name="'questions[' + index + '][options][' + optionIndex + ']'" x-model="question.options[optionIndex]" @input="detach(question)" maxlength="200" placeholder="Option text..." required>
                <button class="btn btn-outline-secondary" type="button" :disabled="question.options.length <= 2" @click="detach(question); question.options.splice(optionIndex, 1)" aria-label="Remove option">Remove</button>
              </div>
            </template>
            <button class="btn btn-outline-primary btn-sm mt-1" type="button" :disabled="question.options.length >= 10" @click="detach(question); question.options.push('')">
              <i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Add option
            </button>
          </div>
        </template>
      </fieldset>
    </template>
    <button class="btn btn-outline-primary btn-sm gs-add-question-btn" type="button" :disabled="questions.length >= 20" @click="questions.push({type:'text',label:'',required:true,options:[],scale_min_label:'',scale_max_label:''})">
      <i class="bi bi-plus-circle me-1" aria-hidden="true"></i>Add question
    </button>
    </fieldset>
    </section>
    <div class="form-actions gs-form-actions"><a class="btn btn-outline-secondary" href="<?= esc($cancelUrl) ?>" data-app-modal-close>Cancel</a><button class="btn btn-primary" type="submit">Save draft</button></div>
  </form>
</div>
<?= $this->endSection() ?>
