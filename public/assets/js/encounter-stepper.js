/** Clinical drafts and sealing are separate from inventory operations. No patient data is stored in the browser. */
(function () {
  'use strict';
  if (window.SynapseEncounterStepper) return;

  window.encounterStepper = function (initial = {}) {
    const num = (value) => (value !== null && value !== undefined && value !== '' && Number.isFinite(Number(value)) ? Number(value) : null);
    return {
      init() {
        this.$nextTick(() => { this.stopDraftSaving = window.SynapseEncounterStepper.init(this.$el); });
      },
      destroy() { this.stopDraftSaving?.(); },
      bpSys: num(initial.bpSys),
      bpDia: num(initial.bpDia),
      tempC: num(initial.tempC),
      weight: num(initial.weight),
      height: num(initial.height),
      prevBmi: initial.prevBmi !== null && initial.prevBmi !== undefined && initial.prevBmi !== '' ? String(initial.prevBmi) : null,
      calcBmi() {
        if (this.weight && this.height && this.height > 0) {
          const hMeter = this.height / 100;
          return (this.weight / (hMeter * hMeter)).toFixed(2);
        }
        return null;
      },
      bmiCategory() {
        const bmi = parseFloat(this.calcBmi());
        if (!bmi) return '';
        if (bmi < 18.5) return 'Underweight';
        if (bmi < 25) return 'Normal';
        if (bmi < 30) return 'Overweight';
        return 'Obese';
      },
      bmiBadgeClass() {
        const category = this.bmiCategory();
        if (category === 'Normal') return 'bg-success';
        if (category === 'Overweight') return 'bg-warning text-dark';
        if (category === 'Obese' || category === 'Underweight') return 'bg-danger';
        return 'd-none';
      }
    };
  };

  function init(root) {
    const events = new AbortController();
    const on = (element, type, handler, capture = false) => {
      if (!element) return;
      element.addEventListener(type, handler, { signal: events.signal, capture });
    };
    let forms = Array.from(root.querySelectorAll('[data-clinical-form]'));
    let fields = forms.flatMap(form => Array.from(form.querySelectorAll('[name]')))
      .filter(field => field.type !== 'hidden' || ['follow_up_date', 'visited_at'].includes(field.name));
    const status = root.querySelector('[data-encounter-save-status]');
    const retry = root.querySelector('[data-save-draft]');
    const review = root.querySelector('[data-review-completion]');
    const backupBanner = root.querySelector('[data-local-backup-banner]');
    const discardBackupBtn = root.querySelector('[data-discard-local-backup]');
    const saveDraftManualBtn = root.querySelector('[data-save-draft-manual]');
    const reviewRequestedBanner = root.querySelector('[data-review-requested-banner]');
    const cancelTriggerBtn = root.querySelector('[data-cancel-encounter]');
    const cancelModalEl = document.getElementById('cancelEncounterModal');
    const cancelReasonEl = cancelModalEl?.querySelector('[data-cancel-reason]');
    const cancelConfirmBtn = cancelModalEl?.querySelector('[data-confirm-cancel-encounter]');
    const cancelErrorEl = cancelModalEl?.querySelector('[data-cancel-error]');
    let complaintCatalog = {};
    try {
      complaintCatalog = JSON.parse(root.dataset.complaintCatalog || '{}');
    } catch { complaintCatalog = {}; }
    let medicine = root.querySelector('#step-dispense form');
    let medicineFields = medicine ? ['medicine_id', 'quantity', 'instructions'].map(name => medicine.elements.namedItem(name)) : [];
    let medicineDefaults = medicineFields.map(field => field.value);
    function syncGuidanceReferralPanel() {
      const dispEl = root.querySelector('#disposition');
      const refPanel = root.querySelector('[data-guidance-referral-panel]');
      const refFieldsWrap = root.querySelector('[data-guidance-referral-fields]');
      if (!refPanel) return;
      const isGuidance = dispEl?.value === 'referred_to_guidance';
      refPanel.hidden = !isGuidance;
      if (refFieldsWrap) {
        refFieldsWrap.querySelectorAll('input, select, textarea').forEach(control => {
          control.disabled = !isGuidance;
          if (control.tagName === 'SELECT') {
            control.dispatchEvent(new Event('bd-select:sync'));
          }
        });
      }
    }

    function syncIsolationHandoffPanel() {
      const dispEl = root.querySelector('#disposition');
      const isoPanel = root.querySelector('[data-isolation-handoff-panel]');
      const isoFieldsWrap = root.querySelector('[data-isolation-handoff-fields]');
      if (!isoPanel) return;
      const isIso = dispEl?.value === 'sent_home_isolation';
      isoPanel.hidden = !isIso;
      if (isoFieldsWrap) {
        const condEl = isoFieldsWrap.querySelector('[data-iso-handoff-condition]');
        const otherWrap = isoFieldsWrap.querySelector('[data-iso-handoff-other-wrap]');
        const otherInput = otherWrap?.querySelector('input');
        const isOther = Boolean(isIso && condEl?.value === 'other');
        if (otherWrap) otherWrap.hidden = !isOther;
        isoFieldsWrap.querySelectorAll('input, select, textarea').forEach(control => {
          if (control === otherInput) {
            control.disabled = !isOther;
            control.required = isOther;
          } else {
            control.disabled = !isIso;
          }
          if (control.tagName === 'SELECT') {
            control.dispatchEvent(new Event('bd-select:sync'));
          }
        });
      }
    }

    function dispenseEls() {
      if (!medicine) return {};
      return {
        feedback: medicine.querySelector('[data-dispense-feedback]'),
        feedbackText: medicine.querySelector('[data-dispense-feedback-text]'),
        selectedBar: medicine.querySelector('[data-dispense-selected-bar]'),
        selectedStock: medicine.querySelector('[data-dispense-selected-stock]'),
        selectedExp: medicine.querySelector('[data-dispense-selected-exp]'),
        qtyHint: medicine.querySelector('[data-dispense-qty-hint]'),
        qtyError: medicine.querySelector('[data-dispense-qty-error]'),
        submitBtn: medicine.querySelector('[data-dispense-submit]'),
        selectEl: medicine.elements.namedItem('medicine_id'),
        qtyEl: medicine.elements.namedItem('quantity'),
      };
    }

    function clearDispenseFeedback() {
      const { feedback, feedbackText, qtyEl, qtyError } = dispenseEls();
      if (feedback) {
        feedback.hidden = true;
        delete feedback.dataset.tone;
      }
      if (feedbackText) feedbackText.textContent = '';
      if (qtyEl) qtyEl.classList.remove('is-invalid');
      if (qtyError) qtyError.textContent = '';
    }

    function showDispenseFeedback(message, { type = 'error', focusQty = false, toast = true } = {}) {
      const { feedback, feedbackText, qtyEl, qtyError } = dispenseEls();
      if (!feedback || !feedbackText) return false;
      feedbackText.textContent = message;
      feedback.dataset.tone = type;
      feedback.hidden = false;
      const shouldFocusQty = focusQty || /stock|usable|quantity|exceed|available/i.test(message);
      if (shouldFocusQty && qtyEl) {
        qtyEl.classList.add('is-invalid');
        if (qtyError) qtyError.textContent = message;
        qtyEl.focus({ preventScroll: false });
        qtyEl.select?.();
      }
      if (toast) {
        window.SynapseToast?.show(message, { type: type === 'warning' ? 'warning' : 'error', key: 'clinic-dispense' });
      }
      announce(dirty() ? 'Unsaved changes' : 'Saved', false, false);
      return true;
    }

    function syncSelectedMedicineUi() {
      const { selectedBar, selectedStock, selectedExp, qtyHint, qtyError, selectEl, qtyEl } = dispenseEls();
      if (!selectEl) return;
      const opt = selectEl.options?.[selectEl.selectedIndex];
      if (!opt || !opt.value || opt.dataset.usable === undefined) {
        if (selectedBar) selectedBar.hidden = true;
        if (qtyHint) qtyHint.hidden = true;
        if (qtyEl) qtyEl.classList.remove('is-invalid');
        if (qtyError) qtyError.textContent = '';
        return;
      }
      const usable = Number(opt.dataset.usable);
      const unitDisplay = opt.dataset.unitDisplay || opt.dataset.unit || 'unit';
      const expiry = opt.dataset.expiry || '';
      const expiringSoon = opt.dataset.expiringSoon === '1';
      if (selectedBar && selectedStock && selectedExp) {
        selectedStock.textContent = `${usable} ${unitDisplay} usable`;
        selectedStock.classList.toggle('is-low', opt.dataset.bdBadgeTone === 'warn');
        selectedExp.textContent = expiry
          ? (expiringSoon ? `Expiring ${expiry}` : `Earliest batch exp. ${expiry}`)
          : 'FEFO batch allocation';
        selectedExp.classList.toggle('is-warn', expiringSoon);
        selectedBar.hidden = false;
      }
      if (qtyHint) {
        qtyHint.textContent = `Max: ${usable} ${unitDisplay}`;
        qtyHint.hidden = false;
      }
      if (qtyEl) {
        const qtyRaw = qtyEl.value.trim();
        const qty = qtyRaw === '' ? NaN : Number(qtyRaw);
        if (Number.isInteger(qty) && Number.isFinite(usable) && usable >= 0 && qty > usable) {
          qtyEl.classList.add('is-invalid');
          if (qtyError) qtyError.textContent = `Only ${usable} ${unitDisplay} usable in stock (${qty} entered).`;
        } else {
          qtyEl.classList.remove('is-invalid');
          if (qtyError) qtyError.textContent = '';
        }
      }
    }

    let saved = (syncGuidanceReferralPanel(), syncIsolationHandoffPanel(), snapshot()), busy = false, leaving = false, allowedTab = null, dispensed = false;
    let autosaveTimer = null;
    let lastAttemptComplete = false;
    let lastAttemptRequestReview = false;

    // Never persist clinical text in browser localStorage on shared workstations;
    // purge any legacy keys left behind by earlier client versions.
    try {
      const staleKeys = [];
      for (let i = 0; i < window.localStorage.length; i += 1) {
        const key = window.localStorage.key(i);
        if (key && key.startsWith('synapse.encounter.draft.')) staleKeys.push(key);
      }
      staleKeys.forEach(key => window.localStorage.removeItem(key));
    } catch {}
    if (backupBanner) backupBanner.hidden = true;

    function syncQualifierOptions(preserveExisting = true) {
      const catEl = root.querySelector('[data-complaint-category]');
      const qualEl = root.querySelector('[data-complaint-qualifier]');
      const chiefEl = root.querySelector('[data-chief-complaint-input]');
      if (!catEl || !qualEl) return;
      const meta = complaintCatalog[catEl.value] || null;
      const prevValue = preserveExisting ? (qualEl.value || qualEl.dataset.initialValue || '') : '';
      const options = Array.isArray(meta?.qualifiers) ? meta.qualifiers : [];
      qualEl.innerHTML = '';
      const emptyOpt = document.createElement('option');
      emptyOpt.value = '';
      emptyOpt.textContent = '-- Optional qualifier --';
      qualEl.appendChild(emptyOpt);
      for (const label of options) {
        const opt = document.createElement('option');
        opt.value = label;
        opt.textContent = label;
        if (label === prevValue) opt.selected = true;
        qualEl.appendChild(opt);
      }
      if (prevValue && !options.includes(prevValue) && preserveExisting) {
        const extra = document.createElement('option');
        extra.value = prevValue;
        extra.textContent = prevValue;
        extra.selected = true;
        qualEl.appendChild(extra);
      }
      qualEl.dataset.initialValue = '';
      qualEl.dispatchEvent(new Event('bd-select:sync'));
      if (chiefEl && meta && (!chiefEl.value.trim() || chiefEl.dataset.autoComposed === '1')) {
        chiefEl.value = qualEl.value ? `${meta.label} (${qualEl.value})` : meta.label;
        chiefEl.dataset.autoComposed = '1';
      }
    }

    const syncAlpineVitals = () => {
      const alpineData = window.Alpine?.$data?.(root);
      if (!alpineData) return;
      for (const [name, property] of Object.entries({
        bp_systolic: 'bpSys', bp_diastolic: 'bpDia', temp_c: 'tempC', weight_kg: 'weight', height_cm: 'height'
      })) {
        const field = forms.flatMap(form => Array.from(form.elements)).find(control => control.name === name);
        if (field) alpineData[property] = field.value === '' ? null : Number(field.value);
      }
    };
    syncAlpineVitals();
    syncQualifierOptions(true);
    syncGuidanceReferralPanel();
    syncIsolationHandoffPanel();
    syncSelectedMedicineUi();

    function snapshot() {
      return Object.fromEntries(fields.filter(field => !field.disabled).map(field => [field.name, field.value]));
    }
    function patch() {
      return Object.fromEntries(Object.entries(snapshot()).filter(([name, value]) => value !== saved[name]));
    }
    function dirty() { return Object.keys(patch()).length > 0; }
    function pendingMedicine() { return !dispensed && medicineFields.some((field, index) => field.value !== medicineDefaults[index]); }
    function announce(message, error = false, retryDraft = error) {
      status.textContent = message;
      status.classList.toggle('text-danger', error);
      retry.hidden = !retryDraft;
    }
    function showStep(selector) {
      const tab = Array.from(root.querySelectorAll('[data-bs-toggle="tab"]')).find(tab => tab.dataset.bsTarget === selector);
      if (tab) {
        allowedTab = tab;
        window.bootstrap.Tab.getOrCreateInstance(tab).show();
        allowedTab = null;
        return;
      }
      const section = selector ? root.querySelector(selector) : null;
      section?.scrollIntoView?.({ behavior: 'smooth', block: 'start' });
    }
    function medicineReady() {
      if (!pendingMedicine()) return true;
      showStep('#step-dispense');
      const msg = 'Medicine has not been dispensed. Dispense it explicitly or discard the unfinished entry before continuing.';
      if (!showDispenseFeedback(msg, { type: 'warning', focusQty: false, toast: true })) {
        announce(msg, true, false);
      }
      return false;
    }
    function validateAll() {
      for (const field of forms.flatMap(form => Array.from(form.elements))) {
        if (!field.checkValidity()) {
          const container = field.closest('.tab-pane, .ce-section-card');
          if (container?.id) showStep('#' + container.id);
          field.reportValidity();
          return false;
        }
      }
      return true;
    }
    async function post(url, values, background = false) {
      const body = new FormData();
      for (const [name, value] of Object.entries(values)) body.set(name, value);
      const token = forms[0].querySelector('input[type="hidden"]');
      if (token) body.set(token.name, token.value);
      const controller = new AbortController();
      const timer = setTimeout(() => controller.abort(), 20000);
      try {
        const sourceOwner = root.dataset.refreshOwner || root.closest('[data-refresh-owner]')?.dataset.refreshOwner || '';
        const response = await fetch(url, {
          method: 'POST', body, credentials: 'same-origin', signal: controller.signal,
          headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...window.SynapseCsrf?.headers(),
                      ...(background ? { 'X-Synapse-Feedback': 'toast' } : {}),
                      ...(sourceOwner ? { 'X-Synapse-Refresh-Owner': sourceOwner } : {}) }
        });
        window.SynapseCsrf?.fromResponse(response);
        const result = await response.json();
        window.SynapseCsrf?.sync(result.csrf);
        if (!response.ok || !result.success) {
          const err = new Error(result.message || 'Unable to save the encounter.');
          err.status = response.status;
          err.csrfRefreshed = response.status === 403 && Boolean(result.reload && result.csrf?.hash);
          throw err;
        }
        return result;
      } catch (error) {
        if (error.name === 'AbortError') throw new Error('Saving timed out. Your entries are still here; retry saving before leaving.');
        if (error instanceof SyntaxError) throw new Error('The server did not confirm saving. Your entries are still here; please retry.');
        throw error;
      } finally { clearTimeout(timer); }
    }
    async function save(complete = false, requestReview = false) {
      if (busy) return false;
      if (complete && (!medicineReady() || !validateAll())) return false;
      if (!complete) {
        // Drafts may be incomplete, but invalid values must never turn into silent clears.
        for (const field of forms.flatMap(form => Array.from(form.elements))) {
          if (field.validity && !field.validity.valid && !field.validity.valueMissing) {
            const container = field.closest('.tab-pane, .ce-section-card');
            if (container?.id) showStep('#' + container.id);
            field.reportValidity();
            announce('Correct the highlighted field before saving or leaving this step.', true);
            return false;
          }
        }
      }
      const values = complete ? snapshot() : patch();
      if (!complete && !requestReview && !Object.keys(values).length) return true;
      if (!complete && requestReview) {
        values.request_review = '1';
      }
      lastAttemptComplete = complete;
      lastAttemptRequestReview = requestReview;
      clearTimeout(autosaveTimer);
      const originalManualBtnNodes = requestReview && saveDraftManualBtn ? Array.from(saveDraftManualBtn.childNodes) : null;
      if (originalManualBtnNodes && saveDraftManualBtn) {
        const spin = document.createElement('span');
        spin.className = 'spinner-border spinner-border-sm me-2';
        spin.setAttribute('aria-hidden', 'true');
        saveDraftManualBtn.replaceChildren(spin, document.createTextNode('Saving & notifying attending…'));
      }
      busy = true;
      root.inert = true;
      root.setAttribute('aria-busy', 'true');
      announce(complete ? 'Saving and completing encounter…' : (requestReview ? 'Saving draft and notifying attending staff…' : 'Saving…'));
      try {
        const result = await post(complete ? root.querySelector('[data-complete-encounter]').action : root.dataset.draftUrl, values);
        const persisted = { ...values };
        delete persisted.request_review;
        Object.assign(saved, persisted);
        forms.forEach(form => {
          const owned = fields.filter(field => field.form === form);
          if (owned.some(field => Object.hasOwn(persisted, field.name)) && owned.every(field => field.disabled || field.value === saved[field.name])) {
            window.SynapseNavigation?.markSaved(form);
          }
        });
        if (retry) retry.textContent = 'Retry saving draft';
        if (review) review.hidden = true;
        if (result.review_requested && reviewRequestedBanner) {
          reviewRequestedBanner.hidden = false;
        }
        announce(result.review_requested ? 'Draft saved & flagged for attending review' : 'Saved');
        if (requestReview || result.review_requested) {
          window.SynapseToast?.show(
            result.message || 'Clinical draft saved and flagged for attending review.',
            { type: 'success', key: 'clinic-attending-review' }
          );
        }
        if (complete) {
          leaving = true;
          window.location.assign(result.redirect);
        }
        return true;
      } catch (error) {
        const message = error.message || 'Saving failed. Your entries are still here; retry before leaving.';
        if (error.csrfRefreshed) {
          if (retry) retry.textContent = complete ? 'Retry completing encounter' : (requestReview ? 'Retry attending handoff' : 'Retry saving draft');
          announce('Your security token expired and has been refreshed. Your entries are still here—click Retry to continue.', true, true);
          if (requestReview) {
            window.SynapseToast?.show(
              'Your security token expired and has been refreshed. Click again to notify attending staff.',
              { type: 'warning', key: 'clinic-attending-review' }
            );
          }
          if (review) review.hidden = true;
          return false;
        }
        announce(complete ? 'Completion could not be confirmed. Check the saved encounter in a new tab before retrying. ' + message : message, true);
        if (requestReview) {
          window.SynapseToast?.show(message, { type: 'error', key: 'clinic-attending-review' });
        }
        if (complete && review) review.hidden = false;
        if (complete) retry.hidden = true;
        return false;
      } finally {
        if (originalManualBtnNodes && saveDraftManualBtn && saveDraftManualBtn.isConnected) {
          saveDraftManualBtn.replaceChildren(...originalManualBtnNodes);
        }
        busy = false;
        root.inert = false;
        root.removeAttribute('inert');
        root.removeAttribute('aria-busy');
      }
    }

    function scheduleAutosave() {
      clearTimeout(autosaveTimer);
      if (!dirty()) {
        announce('Saved');
        return;
      }
      announce('Unsaved changes (auto-saving…)');
      autosaveTimer = setTimeout(() => {
        if (!busy && dirty()) void save(false);
      }, 3500);
    }

    on(root, 'input', event => {
      if (event.target.matches?.('[data-chief-complaint-input]')) {
        event.target.dataset.autoComposed = '0';
      }
      scheduleAutosave();
    });
    on(root, 'change', event => {
      if (event.target.id === 'disposition') {
        syncGuidanceReferralPanel();
        syncIsolationHandoffPanel();
      } else if (event.target.matches?.('[data-iso-handoff-condition]')) {
        const wrap = root.querySelector('[data-isolation-handoff-fields]');
        if (wrap) {
          let map = {};
          try { map = JSON.parse(wrap.dataset.defaultDays || '{}'); } catch { map = {}; }
          const daysEl = wrap.querySelector('[data-iso-handoff-days]');
          if (daysEl && map[event.target.value]) {
            daysEl.value = String(map[event.target.value]);
          }
        }
        syncIsolationHandoffPanel();
      } else if (event.target.matches?.('[data-complaint-category]')) {
        syncQualifierOptions(false);
      } else if (event.target.matches?.('[data-complaint-qualifier]')) {
        const catEl = root.querySelector('[data-complaint-category]');
        const chiefEl = root.querySelector('[data-chief-complaint-input]');
        const meta = catEl ? complaintCatalog[catEl.value] : null;
        if (chiefEl && meta && (!chiefEl.value.trim() || chiefEl.dataset.autoComposed === '1')) {
          chiefEl.value = event.target.value ? `${meta.label} (${event.target.value})` : meta.label;
          chiefEl.dataset.autoComposed = '1';
        }
      } else if (event.target.id === 'vital_blood_type') {
        const headerBt = document.querySelector('[data-header-blood-type]');
        if (headerBt) headerBt.textContent = event.target.value || 'Unknown';
      } else if (event.target.id === 'vital_allergies') {
        syncHeaderAllergies(event.target.value);
      }
      scheduleAutosave();
    });
    const syncHeaderAllergies = (rawValue) => {
      const value = (rawValue || '').trim();
      const cell = document.querySelector('[data-header-allergies-cell]');
      const label = document.querySelector('[data-header-allergies]');
      if (!cell || !label) return;
      cell.classList.toggle('ce-flag-cell--allergy', value !== '');
      label.classList.toggle('text-muted', value === '');
      label.classList.toggle('fw-normal', value === '');
      label.textContent = value !== '' ? value : 'None recorded';
      const icon = cell.querySelector('.ce-flag-label i');
      if (icon) {
        icon.classList.toggle('bi-exclamation-triangle-fill', value !== '');
        icon.classList.toggle('bi-exclamation-triangle', value === '');
      }
    };
    const prevVitalsBar = root.querySelector('[data-prev-vitals]');
    if (prevVitalsBar) {
      let prevVitals = {};
      try { prevVitals = JSON.parse(prevVitalsBar.dataset.prevVitals || '{}'); } catch { prevVitals = {}; }
      prevVitalsBar.querySelectorAll('[data-fill-prev-vitals]').forEach(btn => {
        on(btn, 'click', () => {
          const mode = btn.dataset.fillPrevVitals;
          const keys = mode === 'anthropometrics'
            ? ['weight_kg', 'height_cm']
            : ['bp_systolic', 'bp_diastolic', 'pulse_bpm', 'temp_c', 'spo2_pct', 'weight_kg', 'height_cm'];
          let changed = false;
          for (const key of keys) {
            if (!Object.hasOwn(prevVitals, key) || prevVitals[key] === '') continue;
            const input = forms.flatMap(form => Array.from(form.elements)).find(control => control.name === key);
            if (!input || input.disabled) continue;
            input.value = String(prevVitals[key]);
            input.dispatchEvent(new Event('input', { bubbles: true }));
            changed = true;
          }
          if (changed) {
            syncAlpineVitals();
            scheduleAutosave();
          }
        });
      });
    }
    const allergyInput = root.querySelector('#vital_allergies');
    if (allergyInput) {
      on(allergyInput, 'input', () => syncHeaderAllergies(allergyInput.value));
    }
    if (discardBackupBtn && backupBanner) {
      on(discardBackupBtn, 'click', () => { backupBanner.hidden = true; });
    }
    if (saveDraftManualBtn) {
      on(saveDraftManualBtn, 'click', () => {
        const requestReview = saveDraftManualBtn.dataset.requestReview === '1';
        void save(false, requestReview);
      });
    }
    if (cancelTriggerBtn && cancelModalEl && cancelConfirmBtn) {
      const showCancelError = (msg) => {
        if (!cancelErrorEl) return;
        cancelErrorEl.textContent = msg || '';
        cancelErrorEl.hidden = !msg;
      };
      on(cancelTriggerBtn, 'click', () => {
        showCancelError('');
        if (cancelReasonEl) cancelReasonEl.value = '';
        window.bootstrap?.Modal.getOrCreateInstance(cancelModalEl).show();
      });
      on(cancelConfirmBtn, 'click', async () => {
        if (busy) return;
        const reason = (cancelReasonEl?.value || '').trim();
        if (!reason) {
          showCancelError('Please enter a brief cancellation reason (for example, wrong patient selected or patient left).');
          cancelReasonEl?.focus();
          return;
        }
        const cancelUrl = cancelTriggerBtn.dataset.cancelUrl || '';
        if (!cancelUrl) return;
        showCancelError('');
        busy = true;
        cancelConfirmBtn.disabled = true;
        try {
          const result = await post(cancelUrl, { cancellation_reason: reason });
          leaving = true;
          window.location.assign(result.redirect || location.href);
        } catch (error) {
          showCancelError(error.message || 'Unable to cancel this encounter.');
        } finally {
          busy = false;
          cancelConfirmBtn.disabled = false;
        }
      });
    }
    on(root, 'show.bs.tab', event => {
      if (event.target === allowedTab) return;
      if (busy) { event.preventDefault(); return; }
      if (!dirty()) return;
      event.preventDefault();
      const target = event.target.dataset.bsTarget;
      void save().then(ok => { if (ok) showStep(target); });
    });
    on(root, 'submit', event => {
      if (!forms.includes(event.target)) return;
      event.preventDefault();
      const form = event.target;
      void save(form.hasAttribute('data-complete-encounter')).then(ok => {
        if (ok && form.dataset.nextStep) showStep(form.dataset.nextStep);
      });
    });
    on(root, 'change', event => {
      if (medicine && event.target === medicine.elements.namedItem('medicine_id')) {
        clearDispenseFeedback();
        syncSelectedMedicineUi();
      }
    });
    on(root, 'input', event => {
      if (medicine && event.target === medicine.elements.namedItem('quantity')) {
        clearDispenseFeedback();
        syncSelectedMedicineUi();
      }
    });
    // Runs after the shared confirmation controller has granted dispensing consent.
    on(root, 'submit', event => {
      if (!medicine || event.target !== medicine) return;
      event.preventDefault();
      if (busy || dispensed) return;
      void save().then(async ok => {
        if (!ok || busy || dispensed) return;
        const mutations = window.SynapseMutations;
        const els = dispenseEls();
        const hasInlineDispenseFeedback = Boolean(els.feedback);
        const submitBtn = els.submitBtn;
        const originalBtnNodes = submitBtn ? Array.from(submitBtn.childNodes) : null;

        clearDispenseFeedback();
        busy = true;
        root.inert = true;
        if (hasInlineDispenseFeedback) {
          if (submitBtn) {
            const spin = document.createElement('span');
            spin.className = 'spinner-border spinner-border-sm me-2';
            spin.setAttribute('aria-hidden', 'true');
            submitBtn.replaceChildren(spin, document.createTextNode('Dispensing…'));
          }
        } else {
          announce('Dispensing medicine…');
        }
        try {
          const values = Object.fromEntries(new FormData(medicine));
          const result = await post(medicine.action, values, Boolean(mutations));
          dispensed = true;
          if (mutations) {
            // Release the private navigation veto only after stock deduction is confirmed.
            busy = false;
            root.inert = false;
            root.removeAttribute('inert');
            medicine.inert = true;
            announce(hasInlineDispenseFeedback ? (dirty() ? 'Unsaved changes' : 'Saved') : 'Medicine dispensed', false, false);
            await mutations.refresh(location.href, result.message, { form: medicine, descriptor: result.refresh });
          } else {
            leaving = true;
            window.location.assign(result.redirect);
          }
        } catch (error) {
          // Inventory feedback is not a clinical draft-save failure and must not offer its retry.
          const msg = dispensed
            ? 'Medicine was dispensed, but refreshing failed. Do not dispense again; reload to review.'
            : error.message;
          if (!showDispenseFeedback(msg, { type: dispensed ? 'warning' : 'error', focusQty: !dispensed, toast: true })) {
            announce(msg, !dispensed, false);
          }
        } finally {
          if (submitBtn && originalBtnNodes && submitBtn.isConnected) {
            submitBtn.replaceChildren(...originalBtnNodes);
          }
          busy = false;
          root.inert = false;
          root.removeAttribute('inert');
        }
      });
    });
    on(retry, 'click', () => { void save(lastAttemptComplete, lastAttemptRequestReview); });
    on(root.querySelector('[data-continue-outcome]'), 'click', () => {
      if (medicineReady()) void save().then(ok => { if (ok) showStep('#step-outcome'); });
    });
    on(root.querySelector('[data-discard-medicine]'), 'click', async () => {
      if (pendingMedicine()) {
        const message = 'Discard this unfinished medicine entry? Already dispensed medicines are not affected.';
        const approved = window.SynapseConfirm && typeof window.SynapseConfirm.confirm === 'function'
          ? await window.SynapseConfirm.confirm({
              title: 'Discard medicine entry',
              message,
              confirmLabel: 'Discard entry',
              tone: 'warning',
            })
          : window.confirm(message);
        if (!approved) return;
      }
      medicineFields.forEach((field, index) => {
        field.value = medicineDefaults[index];
        field.dispatchEvent(new Event('change', { bubbles: true }));
        if (field.tagName === 'SELECT') field.dispatchEvent(new Event('bd-select:sync'));
      });
      clearDispenseFeedback();
      syncSelectedMedicineUi();
      announce(dirty() ? 'Unsaved changes' : 'Saved');
    });
    async function leave(url) {
      if (busy || !medicineReady()) return;
      if (await save()) { leaving = true; window.location.assign(url); }
    }
    on(document, 'synapse:before-region-swap', event => {
      if (event.detail?.root !== root || !event.detail.regions?.includes('dispense-form')) return;
      if (busy && !dispensed) event.preventDefault();
      else { root.inert = false; root.removeAttribute('inert'); }
    });
    on(document, 'synapse:region-load', event => {
      if (event.detail?.root !== root || !event.detail.regions?.includes('dispense-form')) return;
      medicine = root.querySelector('#step-dispense form');
      medicineFields = medicine ? ['medicine_id', 'quantity', 'instructions'].map(name => medicine.elements.namedItem(name)) : [];
      medicineDefaults = medicineFields.map(field => field.value);
      dispensed = false;
      clearDispenseFeedback();
      syncSelectedMedicineUi();
      announce(dispenseEls().feedback ? (dirty() ? 'Unsaved changes' : 'Saved') : 'Medicine dispensed', false, false);
    });
    on(document, 'synapse:before-swap', event => {
      if (!root.isConnected || !event.detail.root.contains(root) || event.detail.url !== location.href) return;
      const next = event.detail.incoming?.querySelector('[data-encounter-stepper]');
      if (!next) return;
      const target = root.querySelector('[data-bs-toggle="tab"].active')?.dataset.bsTarget;
      const tabs = [...next.querySelectorAll('[data-bs-toggle="tab"]')];
      if (!tabs.some(tab => tab.dataset.bsTarget === target)) return;
      tabs.forEach(tab => {
        const active = tab.dataset.bsTarget === target;
        tab.classList.toggle('active', active);
        tab.setAttribute('aria-selected', String(active));
        const pane = next.querySelector(tab.dataset.bsTarget);
        pane?.classList.toggle('active', active);
        pane?.classList.toggle('show', active);
      });
    });
    on(document, 'synapse:before-navigate', event => {
      if (leaving || (!dirty() && !pendingMedicine() && !busy)) return;
      event.preventDefault();
      void leave(event.detail.url);
    });
    on(document, 'click', event => {
      const link = event.target.closest('a[href]');
      if (!link || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey ||
          link.target === '_blank' || link.hasAttribute('download') || link.hasAttribute('data-app-modal-open') || link.getAttribute('href').startsWith('#')) return;
      if (!dirty() && !pendingMedicine() && !busy) return;
      const url = new URL(link.href, location.href);
      if (!/^https?:$/.test(url.protocol)) return;
      event.preventDefault();
      event.stopImmediatePropagation();
      void leave(url.href);
    }, true);
    on(window, 'beforeunload', event => {
      if (!leaving && (dirty() || pendingMedicine() || busy)) { event.preventDefault(); event.returnValue = ''; }
    });
    return () => {
      clearTimeout(autosaveTimer);
      events.abort();
    };
  }
  window.SynapseEncounterStepper = { init };
})();
