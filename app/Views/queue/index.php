<?= $this->extend('layouts/app') ?>

<?= $this->section('styles') ?>
<link href="<?= base_url('assets/css/queue.css') ?>" rel="stylesheet">
<?= $this->endSection() ?>

<?= $this->section('page_actions') ?>
<div class="q-page-actions">
  <button type="button"
          id="queue-call-next"
          class="btn btn-primary btn-sm"
          <?= empty($summary['waiting']) ? 'disabled' : '' ?>
          hx-post="<?= site_url($unit . '/queue/call-next') ?>"
          hx-include="#queueDateFilter_iso"
          hx-target="#queue-board-container"
          hx-swap="innerHTML">
    <i class="bi bi-megaphone-fill" aria-hidden="true"></i> Call Next Patient
  </button>

  <button type="button" class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#walkinModal">
    <i class="bi bi-person-plus-fill" aria-hidden="true"></i> New Walk-in
  </button>
</div>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-3 queue-board-toolbar">
  <div>
    <h2 class="queue-board-title">
      <?= ($unit === 'clinic') ? 'University Clinic Queue Board' : 'Guidance & Counseling Queue Board' ?>
    </h2>
    <span class="queue-board-subtitle">
      Daily queue · Refreshes automatically
    </span>
  </div>

  <div class="d-flex flex-wrap align-items-center gap-2 queue-board-controls">
    <?= view('queue/no_show_history', ['noShows' => $summary['no_show'] ?? [], 'queueDate' => $queueDate]) ?>
    <div class="d-flex align-items-center gap-2 queue-date-field">
      <label for="queueDateFilter" class="queue-date-label">Date</label>
      <!-- Custom date picker: visible trigger + ISO hidden value.
           The HTMX trigger lives on the hidden input so the request always
           carries the ISO date under its original param name. -->
      <input type="text"
             id="queueDateFilter"
             class="form-control form-control-sm queue-date-input"
             data-datepicker
             data-target="#queueDateFilter_iso">
      <input type="hidden"
             name="date"
             id="queueDateFilter_iso"
             value="<?= esc($queueDate) ?>"
             hx-get="<?= site_url($unit . '/queue/board') ?>"
             hx-target="#queue-board-container"
             hx-trigger="change">
    </div>
  </div>
</div>

<div id="queue-action-error" class="alert" data-banner-dismiss="off" role="alert" hidden></div>

<!-- Queue-only invalidation refresh; 15s fallback / 60s ready reconciliation. -->
<div id="queue-board-container"
     hx-get="<?= site_url($unit . '/queue/board') ?>"
     hx-include="#queueDateFilter_iso"
     data-queue-unit="<?= esc($unit, 'attr') ?>"
     data-refresh-owner="queue.board.<?= esc($unit, 'attr') ?>"
     data-refresh-region="board"
     hx-trigger="queue:refresh"
     hx-swap="innerHTML">
  <?= $this->include('queue/board_partial', ['summary' => $summary, 'unit' => $unit]) ?>
</div>

<!-- Walk-In Patient Registration Modal -->
<div class="modal fade" id="walkinModal" tabindex="-1" aria-labelledby="walkinModalLabel" aria-hidden="true" x-data="walkinSearch()">
  <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
    <div class="modal-content shadow">
      <div class="modal-header">
        <h5 class="modal-title" id="walkinModalLabel">
          <i class="bi bi-ticket-perforated" aria-hidden="true"></i> Register Walk-in Patient
        </h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close" :disabled="submitting"></button>
      </div>

      <form action="<?= site_url($unit . '/queue/walkin') ?>" method="POST" x-ref="form" @submit="submitTicket($event)">
        <?= csrf_field() ?>
        <input type="hidden" name="person_id" :value="selectedPerson?.id">

        <div class="modal-body" :inert="submitting || committed">
          <div class="alert q-walkin-feedback" data-banner-dismiss="off" role="alert" x-show="feedback" x-text="feedback" x-cloak></div>

          <!-- Search box + Floating Results Popover -->
          <div class="mb-3">
            <label for="walkinSearchInput" class="form-label">Search Student or Employee</label>
            <div class="syn-person-lookup" data-person-lookup>
              <div class="input-group" data-person-lookup-anchor>
                <span class="input-group-text"><i class="bi bi-search" aria-hidden="true"></i></span>
                <input type="text"
                       id="walkinSearchInput"
                       class="form-control"
                       placeholder="Type Student ID, Employee ID, or Name..."
                       x-model="searchTerm"
                       autocomplete="off"
                       maxlength="150"
                       @input="cancelSearch()"
                       @input.debounce.300ms="searchPatient()">
              </div>
              <div class="syn-person-lookup-menu"
                   data-person-lookup-menu
                   x-show="!selectedPerson && (loading || searchError || (searchComplete && !loading && !results.length) || results.length > 0)"
                   style="display: none;">
                <div x-show="loading" class="syn-person-lookup-status q-lookup-loading" role="status" x-cloak>
                  <div class="spinner-border spinner-border-sm text-primary" aria-hidden="true"></div>
                  <span>Searching local directory...</span>
                </div>
                <div x-show="searchError" x-text="searchError" class="syn-person-lookup-status text-danger" role="alert" x-cloak></div>
                <div x-show="searchComplete && !loading && !searchError && !results.length && !selectedPerson"
                     class="syn-person-lookup-status" role="status" x-cloak>No matching students or employees found.</div>
                <div x-show="results.length > 0 && !selectedPerson" class="list-group syn-person-lookup-list">
                  <template x-for="p in results" :key="p.id">
                    <button type="button"
                            class="list-group-item list-group-item-action p-2 d-flex justify-content-between align-items-center"
                            @click="selectPerson(p)">
                      <div>
                        <div class="fw-semibold" x-text="p.last_name + ', ' + p.first_name"></div>
                        <small class="text-muted q-mono" x-text="'ID: ' + p.mis_id + ' (' + p.kind.toUpperCase() + ')'"></small>
                      </div>
                      <span class="syn-person-lookup-select">Select</span>
                    </button>
                  </template>
                </div>
              </div>
            </div>
            <div class="form-text">Searches the local student and employee directory. No MIS connection is required.</div>
          </div>

          <!-- Selected Patient Card (.card preserved for queue-walkin.test.cjs) -->
          <div x-show="selectedPerson" style="display: none;" class="card q-selected-patient">
            <div class="d-flex justify-content-between align-items-start gap-2">
              <div style="min-width: 0;">
                <span class="q-selected-kind" x-text="selectedPerson?.kind || ''"></span>
                <h6 class="q-selected-name" x-text="selectedPerson ? (selectedPerson.last_name + ', ' + selectedPerson.first_name) : ''"></h6>
                <div class="q-selected-mis q-mono" x-text="selectedPerson ? ('MIS ID: ' + selectedPerson.mis_id) : ''"></div>
              </div>
              <button type="button" class="btn btn-sm queue-change-person flex-shrink-0" @click="changePerson()">Change</button>
            </div>
          </div>

          <!-- Priority Selection -->
          <div class="mb-1">
            <label class="form-label">Triage Priority</label>
            <div class="q-priority-group">
              <div class="form-check q-priority-option">
                <input class="form-check-input" type="radio" name="priority" id="priRoutine" value="routine" checked>
                <label class="form-check-label" for="priRoutine">Routine</label>
              </div>
              <div class="form-check q-priority-option">
                <input class="form-check-input" type="radio" name="priority" id="priUrgent" value="urgent">
                <label class="form-check-label queue-priority-urgent" for="priUrgent">Urgent</label>
              </div>
              <div class="form-check q-priority-option">
                <input class="form-check-input" type="radio" name="priority" id="priEmergency" value="emergency">
                <label class="form-check-label queue-priority-emergency" for="priEmergency">Emergency</label>
              </div>
            </div>
          </div>
        </div>

        <div class="modal-footer">
          <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal" :disabled="submitting">Cancel</button>
          <button type="submit" class="btn btn-primary btn-sm" :disabled="!selectedPerson || submitting || committed">
            <i class="bi bi-plus-circle" aria-hidden="true"></i> Issue Queue Ticket
          </button>
        </div>
      </form>
    </div>
  </div>
</div>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script>
  document.addEventListener('htmx:responseError', function (event) {
    if (event.detail.target?.id !== 'queue-board-container') return;
    const notice = document.getElementById('queue-action-error');
    if (!notice) return;
    let message = 'Queue action failed. Reload the board before trying again.';
    try {
      const body = JSON.parse(event.detail.xhr.responseText);
      if (typeof body.error === 'string') message = body.error;
    } catch (_) {}
    notice.textContent = message;
    notice.hidden = false;
  });
  document.addEventListener('htmx:afterRequest', function (event) {
    if (event.detail.target?.id !== 'queue-board-container' || !event.detail.successful
        || event.detail.requestConfig?.verb !== 'post') return;
    const notice = document.getElementById('queue-action-error');
    if (notice) notice.hidden = true;
  });

  function walkinSearch() {
    let request = null;
    let sequence = 0;
    let events = null;
    let backgroundPending = false;

    return {
      searchTerm: '',
      results: [],
      selectedPerson: null,
      loading: false,
      searchError: '',
      searchComplete: false,
      submitting: false,
      committed: false,
      feedback: '',

      init() {
        events = new AbortController();
        this.$root.addEventListener('hide.bs.modal', event => {
          if (event.target !== this.$root) return;
          if (this.submitting) event.preventDefault();
          else this.cancelSearch();
        }, { signal: events.signal });
        this.$root.addEventListener('hidden.bs.modal', event => {
          if (event.target === this.$root && !this.committed) this.discardDraft();
        }, { signal: events.signal });
        window.addEventListener('pageshow', () => { this.submitting = false; }, { signal: events.signal });
        document.addEventListener('synapse:before-navigate', event => {
          if (backgroundPending) event.preventDefault();
        }, { signal: events.signal });
        window.addEventListener('beforeunload', event => {
          if (!backgroundPending) return;
          event.preventDefault();
          event.returnValue = '';
        }, { signal: events.signal });
      },

      destroy() {
        this.cancelSearch();
        events?.abort();
      },

      cancelSearch() {
        ++sequence;
        request?.abort();
        request = null;
        this.loading = false;
        this.results = [];
        this.searchError = '';
        this.searchComplete = false;
      },

      discardDraft() {
        this.cancelSearch();
        this.selectedPerson = null;
        this.searchTerm = '';
        this.results = [];
        this.feedback = '';
        // Native reset restores priority and clears only this form's navigation dirty state.
        this.$refs.form.reset();
      },

      async submitTicket(event) {
        if (this.submitting || this.committed || !this.selectedPerson) {
          event.preventDefault();
          return;
        }
        if (event.defaultPrevented) return;
        // Without the shared refresh/feedback helpers, retain the native POST contract.
        if (!window.fetch || !window.SynapseMutations || !window.SynapseToast) {
          this.submitting = true;
          setTimeout(() => {
            if (event.defaultPrevented) this.submitting = false;
          }, 0);
          return;
        }
        event.preventDefault();
        const form = this.$refs.form;
        const submitter = event.submitter;
        const method = submitter?.getAttribute('formmethod') || form.method;
        const target = submitter?.getAttribute('formtarget') || form.target;
        const tell = message => {
          this.feedback = message;
          window.SynapseToast.show(message, { type: 'error', key: 'queue-walkin' });
        };
        let url;
        try {
          url = new URL(submitter?.getAttribute('formaction') || form.action, location.href);
        } catch (_) {
          tell('This action must be submitted to a valid page on this site.');
          return;
        }
        if (method.toUpperCase() !== 'POST' || (target && target !== '_self')
            || url.origin !== location.origin || url.username || url.password) {
          tell('This action must be submitted to a valid page on this site.');
          return;
        }
        const body = submitter ? new FormData(form, submitter) : new FormData(form);
        const controls = [...form.querySelectorAll('button, input, select, textarea')]
          .map(control => [control, control.disabled]);
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 45000);
        this.cancelSearch();
        backgroundPending = true;
        this.submitting = true;
        this.feedback = '';
        form.setAttribute('aria-busy', 'true');
        controls.forEach(([control]) => { control.disabled = true; });
        const unlock = () => {
          backgroundPending = false;
          this.submitting = false;
          form.removeAttribute('aria-busy');
          controls.forEach(([control, disabled]) => { control.disabled = disabled; });
        };
        try {
          const sourceOwner = document.querySelector?.('#main [data-refresh-owner]')?.dataset?.refreshOwner || '';
          const response = await fetch(url.href, {
            method: 'POST', body, credentials: 'same-origin', redirect: 'error', signal: controller.signal,
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest',
              'X-Synapse-Feedback': 'toast', ...window.SynapseCsrf?.headers(),
              ...(sourceOwner ? { 'X-Synapse-Refresh-Owner': sourceOwner } : {}) }
          });
          window.SynapseCsrf?.fromResponse(response);
          if (!(response.headers.get('Content-Type') || '').toLowerCase().includes('application/json')) {
            throw new Error('The response could not be verified. Review the queue before retrying.');
          }
          const payload = await response.json();
          window.SynapseCsrf?.sync(payload.csrf);
          if (!response.ok || payload.success !== true) {
            throw new Error(typeof payload.message === 'string' ? payload.message : 'The ticket could not be issued.');
          }
          this.committed = true;
          unlock();
          await this.$nextTick();
          if (this.$root.classList.contains('show')) {
            await new Promise(resolve => {
              this.$root.addEventListener('hidden.bs.modal', resolve, { once: true });
              bootstrap.Modal.getOrCreateInstance(this.$root).hide();
            });
          }
          await window.SynapseMutations.refresh(location.href, payload.message, { form, descriptor: payload.refresh });
        } catch (error) {
          tell(this.committed
            ? 'Ticket issued, but refreshing failed. Do not submit again; reload to review the queue.'
            : error instanceof TypeError || error.name === 'AbortError'
              ? 'The response was interrupted; a ticket may have been issued. Review the queue before retrying.'
              : error.message);
        } finally {
          clearTimeout(timeout);
          if (!this.committed) unlock();
        }
      },

      async searchPatient() {
        this.cancelSearch();
        this.results = [];
        const term = this.searchTerm.trim();
        if (term.length < 2 || term.length > 150 || this.selectedPerson || this.submitting || this.committed || !this.$root.classList.contains('show')) return;

        const current = sequence;
        const controller = new AbortController();
        const isCurrent = () => current === sequence && !controller.signal.aborted
          && this.searchTerm.trim() === term && !this.selectedPerson
          && !this.submitting && !this.committed && this.$root.classList.contains('show');
        request = controller;
        this.loading = true;
        try {
          const res = await fetch(`<?= site_url(($unit ?? 'clinic') === 'clinic' ? '/api/patients/search?q=' : '/api/guidance/clients/search?q=') ?>${encodeURIComponent(term)}`, { signal: controller.signal });
          if (!isCurrent()) return;
          if (window.SynapseCsrf?.fromResponse(res) || !res.ok) throw new Error();
          const data = await res.json();
          if (!isCurrent()) return;
          if (!data || !Array.isArray(data.results)) throw new Error();
          this.results = data.results;
          this.searchComplete = true;
        } catch (_) {
          if (isCurrent()) this.searchError = 'Unable to search the local directory. Please try again.';
        } finally {
          if (current === sequence) {
            request = null;
            this.loading = false;
          }
        }
      },

      selectPerson(p) {
        if (this.submitting || this.committed) return;
        this.cancelSearch();
        this.selectedPerson = p;
        this.results = [];
      },

      changePerson() {
        if (this.submitting || this.committed) return;
        this.cancelSearch();
        this.selectedPerson = null;
        this.results = [];
      }
    };
  }
</script>
<script src="<?= base_url('assets/js/queue-realtime.js') ?>"></script>
<?= $this->endSection() ?>
