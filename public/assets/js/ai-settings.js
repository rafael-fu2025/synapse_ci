/** Administrator-owned provider setup. Secrets never enter browser storage, URLs, or feedback. */
(function () {
  'use strict';
  if (window.SynapseAiSettings) return;

  const instances = new Map();

  function mount(root) {
    const events = new AbortController();
    const form = root.querySelector('[data-ai-settings-form="save"]');
    const feedback = root.querySelector('[data-ai-settings-feedback]');
    const state = root.querySelector('[data-ai-settings-state]');
    if (!form || !feedback || !state) return () => events.abort();

    const toastKey = 'ai-settings';
    const connectionFields = ['base_url', 'api_key', 'remove_api_key', 'auth_mode', 'allow_private_network'];
    const allowedDefaultFields = ['max_input_tokens', 'max_output_tokens', 'thinking_mode', 'reasoning_effort', 'token_field', 'structured_output'];
    const unitLabels = { clinic: 'Clinic', guidance: 'Guidance', bmg: 'Facilities (BMG)' };
    const unitShortLabels = { clinic: 'Clinic', guidance: 'Guidance', bmg: 'BMG' };
    const advancedDefaults = {
      reasoning_effort: '', thinking_mode: '', structured_output: 'none',
      max_input_tokens: '8192', max_output_tokens: '2000', token_field: 'max_tokens',
    };
    const advancedFieldLabels = {
      max_input_tokens: 'Input budget', max_output_tokens: 'Output limit', thinking_mode: 'Thinking mode',
      reasoning_effort: 'Reasoning effort', token_field: 'Output token field', structured_output: 'Structured output',
    };
    const modelSelect = root.querySelector('[data-ai-model-select]');
    const inlineModelSelect = root.querySelector('[data-ai-inline-model-select]');
    const inlinePickerWrap = root.querySelector('[data-ai-inline-picker-wrap]');
    const inlineFacts = root.querySelector('[data-ai-inline-model-facts]');
    const recBanner = root.querySelector('[data-ai-model-rec-banner]');
    const recSummary = root.querySelector('[data-ai-model-rec-summary]');
    const recList = root.querySelector('[data-ai-model-rec-list]');
    const recUndo = root.querySelector('[data-ai-model-rec-undo]');
    const previewPanel = root.querySelector('[data-ai-model-preview]');
    const previewList = root.querySelector('[data-ai-model-preview-list]');
    const details = root.querySelector('[data-ai-model-details]');
    const previewSearch = root.querySelector('[data-ai-model-preview-search]');
    const catalogSearch = root.querySelector('[data-ai-model-catalog-search]');
    const modelDrawer = root.querySelector('[data-ai-model-drawer]');
    const modelDrawerOpen = root.querySelector('[data-ai-model-drawer-open]');
    const modelDrawerClose = root.querySelector('[data-ai-model-drawer-close]');
    const consentModal = root.querySelector('[data-ai-consent-modal]');
    const enableOpenButton = root.querySelector('[data-ai-enable-open]');
    const discoveryReady = !!(modelSelect && previewPanel && previewList && details &&
      root.querySelector('[data-ai-model-fetch]') && root.querySelector('[data-ai-model-import-selected]') &&
      root.querySelector('[data-ai-model-import-all]'));

    let owner;
    let busy = false;
    let activeAction = '';
    let dirty = false;
    let baseline = null;
    let pendingMutation = false;
    let stopped = false;
    let saved = false;
    let tested = false;
    let enabled = false;
    let statusKnown = true;
    let accessReady = false;
    let settings = null;
    let access = { ready: false, grants: [] };
    let catalog = { base_url: '', models: [], imported_at: null };
    let preview = null;
    let connectionRevision = 0;
    let discoveryPending = false;
    let drawerTrigger = null;
    let drawerFallbackOpen = false;
    let activeTab = 'provider';
    let lastRecommendation = null;
    const loadingCleanups = new Set();
    const pendingNavigationMessage = 'An AI settings change is still in progress. Wait for it to finish before leaving this page.';

    function toast(message, type) {
      try { window.SynapseToast?.show(message, { type, key: toastKey }); } catch (_) { /* Inline status remains authoritative. */ }
    }

    async function askConfirm(options, fallbackMessage) {
      if (window.SynapseConfirm && typeof window.SynapseConfirm.confirm === 'function') {
        return window.SynapseConfirm.confirm(options);
      }
      return window.confirm(fallbackMessage);
    }

    function setTab(nextTab) {
      activeTab = nextTab === 'access' ? 'access' : 'provider';
      for (const btn of root.querySelectorAll('[data-ai-tab]')) {
        const active = btn.dataset.aiTab === activeTab;
        btn.classList.toggle('active', active);
        btn.setAttribute('aria-selected', String(active));
        if (active) btn.removeAttribute('tabindex');
        else btn.setAttribute('tabindex', '-1');
      }
      for (const panel of root.querySelectorAll('[data-ai-tab-panel]')) {
        panel.hidden = panel.dataset.aiTabPanel !== activeTab;
      }
    }

    function jumpTo(targetTab, anchorId) {
      setTab(targetTab);
      const target = anchorId ? root.querySelector('#' + anchorId) : null;
      if (target) {
        target.scrollIntoView?.({ behavior: 'smooth', block: 'center' });
        target.querySelector('input, select, button')?.focus?.({ preventScroll: true });
      }
    }

    function parseUrlHost(raw) {
      try {
        const u = new URL(String(raw || '').trim());
        return {
          valid: (u.protocol === 'https:' || u.protocol === 'http:') && Boolean(u.hostname),
          protocol: u.protocol === 'https:' ? 'https' : (u.protocol === 'http:' ? 'http' : ''),
          host: u.hostname.toLowerCase(),
          requestUrl: (u.origin + u.pathname).replace(/\/+$/, '') + '/chat/completions',
        };
      } catch (_) {
        return { valid: false, protocol: '', host: '', requestUrl: '' };
      }
    }

    function isPrivateHost(host) {
      return host === 'localhost' || host === '[::1]' || host.endsWith('.local') || host.endsWith('.internal') ||
        /^127\./.test(host) || /^10\./.test(host) || /^192\.168\./.test(host) || /^172\.(1[6-9]|2\d|3[01])\./.test(host);
    }

    function renderUrlPreview() {
      const chip = root.querySelector('[data-ai-url-chip]');
      const target = root.querySelector('[data-ai-url-target]');
      if (!chip || !target) return;
      const raw = form.elements.namedItem('base_url')?.value || '';
      const info = parseUrlHost(raw);
      const allowPrivate = Boolean(form.elements.namedItem('allow_private_network')?.checked);
      const icon = chip.querySelector('i');
      const label = chip.querySelector('span');
      let tone = 'neutral', iconClass = 'bi bi-globe2', chipText = 'Enter base URL', urlText = '…/chat/completions';
      if (info.valid) {
        urlText = info.requestUrl;
        if (isPrivateHost(info.host)) {
          tone = allowPrivate ? 'ok' : 'warn';
          iconClass = 'bi bi-hdd-rack';
          chipText = allowPrivate ? 'Trusted private host' : 'Private host';
        } else if (info.protocol === 'https') {
          tone = 'ok';
          iconClass = 'bi bi-shield-lock-fill';
          chipText = 'HTTPS';
        } else {
          tone = 'danger';
          iconClass = 'bi bi-unlock-fill';
          chipText = 'HTTP blocked';
        }
      } else if (raw.trim() !== '') {
        tone = 'danger';
        iconClass = 'bi bi-exclamation-circle';
        chipText = 'Invalid URL';
        urlText = 'Use a full https:// endpoint base';
      }
      chip.dataset.tone = tone;
      if (icon) icon.className = iconClass;
      if (label) label.textContent = chipText;
      target.textContent = urlText;
    }

    function renderKeyCard() {
      const card = root.querySelector('[data-ai-key-card]');
      if (!card) return;
      const authMode = form.elements.namedItem('auth_mode')?.value || 'bearer';
      const removeKey = Boolean(form.elements.namedItem('remove_api_key')?.checked);
      const hasKey = Boolean(settings?.has_api_key);
      const title = root.querySelector('[data-ai-key-title]');
      const badge = root.querySelector('[data-ai-key-badge]');
      const stateEl = root.querySelector('[data-ai-key-state]');
      card.dataset.hasKey = hasKey ? '1' : '0';
      card.dataset.removing = removeKey ? '1' : '0';
      card.dataset.authMode = authMode;
      if (badge) badge.hidden = !hasKey || removeKey;
      if (title) {
        title.textContent = removeKey
          ? 'Saved API key will be removed on save'
          : (hasKey ? 'API key on file' : (authMode === 'none' ? 'No authentication selected' : 'Provider API key'));
      }
      if (stateEl) {
        if (removeKey) {
          stateEl.textContent = authMode === 'none'
            ? 'The saved key will be deleted when you save.'
            : 'Warning: Bearer and X-API-Key authentication require a key.';
        } else if (hasKey) {
          stateEl.textContent = authMode === 'none'
            ? 'A key is saved. Check "Remove the saved API key" below before saving No authentication.'
            : 'A key is saved. It is never sent back to this page.';
        } else {
          stateEl.textContent = authMode === 'none'
            ? 'No credential will be sent. Use only for trusted local servers.'
            : 'No key is saved. Choose No authentication above for keyless local servers.';
        }
      }
    }

    function renderAdvancedSummary() {
      const chip = root.querySelector('[data-ai-advanced-summary-chip]');
      if (!chip) return;
      let count = 0;
      for (const [key, def] of Object.entries(advancedDefaults)) {
        const el = form.elements.namedItem(key);
        if (el && String(el.value) !== def) ++count;
      }
      chip.dataset.custom = count > 0 ? '1' : '0';
      chip.textContent = count > 0 ? `${count} customized` : 'Defaults';
    }

    function renderSaveBar() {
      const bar = root.querySelector('[data-ai-save-bar]');
      const title = root.querySelector('[data-ai-save-bar-title]');
      const desc = root.querySelector('[data-ai-save-bar-desc]');
      const discardBtn = root.querySelector('[data-ai-discard]');
      const submitBtn = root.querySelector('[data-ai-save-submit]');
      const dirtyDot = root.querySelector('[data-ai-tab-dirty-dot]');
      const tabMeta = root.querySelector('[data-ai-tab-provider-meta]');
      const railWarn = root.querySelector('[data-ai-rail-dirty-warn]');
      if (dirtyDot) dirtyDot.hidden = !dirty;
      if (tabMeta) tabMeta.textContent = dirty ? 'Unsaved changes' : 'Draft · save to apply';
      if (railWarn) railWarn.hidden = !(dirty && enabled);
      if (bar) bar.dataset.dirty = dirty ? 'true' : 'false';
      if (discardBtn) discardBtn.hidden = !dirty;
      if (title) title.textContent = dirty ? 'Unsaved provider changes' : 'Saved configuration';
      if (desc) {
        desc.textContent = dirty && enabled
          ? 'Saving pauses aggregate AI for every department until you re-test and enable it.'
          : (dirty
              ? 'Saving stores changes encrypted and requires a new connection test.'
              : 'Saving pauses analytics and requires a new connection test.');
      }
      if (submitBtn && !(busy && activeAction === 'save')) {
        submitBtn.textContent = dirty && enabled ? 'Save & pause AI' : 'Save connection';
      }
    }

    function endpoint(value, read = false) {
      const url = new URL(value, location.href);
      if (url.origin !== location.origin || !/^https?:$/.test(url.protocol) || url.username || url.password || url.search || url.hash ||
          !(read ? /\/admin\/ai\/status$/ : /\/admin\/ai\/(save|test|enable|disable|access|models\/preview|models\/import)$/).test(url.pathname)) {
        throw new Error('Invalid settings action.');
      }
      return url.href;
    }

    function canonicalBase(value) {
      try {
        const url = new URL(value.trim());
        if (!/^https?:$/.test(url.protocol) || url.username || url.password || url.search || url.hash) return '';
        return url.origin + url.pathname.replace(/\/+$/, '');
      } catch (_) { return ''; }
    }

    function matchingCatalog() {
      const base = canonicalBase(form.elements.namedItem('base_url').value);
      return !!base && base === canonicalBase(catalog.base_url);
    }

    function validPreview() {
      return preview && preview.revision === connectionRevision && preview.expires > Date.now() &&
        canonicalBase(preview.base_url) === canonicalBase(form.elements.namedItem('base_url').value);
    }

    function invalidatePreview() {
      preview = null;
      if (previewPanel) previewPanel.hidden = true;
      previewList?.replaceChildren();
    }

    function setProgressItem(name, value, itemState, title = '') {
      const item = root.querySelector(`[data-ai-progress-item="${name}"]`);
      const output = root.querySelector(`[data-ai-progress-${name}]`);
      if (item) item.dataset.state = itemState;
      if (output) {
        output.textContent = value;
        if (title) output.title = title;
        else output.removeAttribute('title');
      }
    }

    /** The only path that renders the setup summary from reconciled redacted state. */
    function renderProgress() {
      if (!settings) return;
      const grantCount = access.grants.length;
      const modelCount = catalog.models.length;
      const keyReady = settings.has_api_key || settings.auth_mode === 'none';
      const phase = !settings.saved ? 'unconfigured' : (settings.enabled ? 'live' : (settings.connection_tested ? 'ready' : 'untested'));
      const unitsShort = (settings.approved_units || []).map(u => unitShortLabels[u] || u);
      const unitsFull = (settings.approved_units || []).map(u => unitLabels[u] || u);
      const grantedUnitSet = new Set(access.grants.map(g => g.unit));
      const hostText = parseUrlHost(settings.base_url).host || settings.base_url || 'Not configured';

      setProgressItem('endpoint', settings.base_url || 'Not configured', settings.base_url ? 'complete' : 'pending', settings.base_url);
      setProgressItem('model', settings.model || 'Not selected', settings.model ? 'complete' : 'pending', settings.model);
      setProgressItem('key', settings.has_api_key ? 'Saved securely' : (settings.auth_mode === 'none' ? 'Not required' : 'Not saved'), keyReady ? 'complete' : 'pending');
      setProgressItem('imports', `${modelCount} imported`, modelCount ? 'complete' : 'optional');
      setProgressItem('scope', settings.saved ? (unitsShort.join(', ') || 'None') : 'Not set', settings.saved ? 'complete' : 'pending');
      setProgressItem('grants', `${grantCount} active`, grantCount ? 'complete' : 'pending');
      const grantUnitsEl = root.querySelector('[data-ai-progress-grant-units]');
      if (grantUnitsEl) grantUnitsEl.textContent = `· ${grantedUnitSet.size}/3 depts`;

      const launchCount = root.querySelector('[data-ai-model-launch-count]');
      if (launchCount) launchCount.textContent = String(modelCount);
      const catalogOrigin = root.querySelector('[data-ai-model-catalog-origin]');
      if (catalogOrigin) {
        const catalogHost = parseUrlHost(catalog.base_url).host;
        catalogOrigin.textContent = modelCount && catalogHost ? `From ${catalogHost}` : 'Manual model IDs always work.';
      }
      const catalogBadge = root.querySelector('[data-ai-model-catalog-badge]');
      if (catalogBadge) catalogBadge.textContent = `${modelCount} ${modelCount === 1 ? 'model' : 'models'}`;
      const overview = root.querySelector('[data-ai-overview-models]');
      if (overview) overview.textContent = `${modelCount} imported`;
      const tabGrantsMeta = root.querySelector('[data-ai-tab-grants-meta]');
      if (tabGrantsMeta) tabGrantsMeta.textContent = `Applies instantly · ${grantCount} ${grantCount === 1 ? 'grant' : 'grants'}`;

      for (const link of root.querySelectorAll('[data-ai-progress-step]')) {
        const step = link.dataset.aiProgressStep;
        const output = link.querySelector('[data-ai-progress-step-state]');
        let value = 'Pending';
        let stepState = 'pending';
        let isCurrent = false;
        if (step === 'connection') {
          value = dirty ? 'Unsaved changes' : (settings.saved ? 'Saved securely' : 'Endpoint, credentials, model, scope');
          stepState = dirty ? 'attention' : (settings.saved ? 'complete' : 'current');
          isCurrent = !settings.saved || dirty;
        } else if (step === 'verify') {
          if (!statusKnown) { value = 'Status unknown'; stepState = 'blocked'; }
          else if (settings.connection_tested) {
            value = settings.tested_at ? `Passed · ${settings.tested_at}` : 'Passed';
            stepState = 'complete';
          } else if (settings.saved && !dirty) {
            value = 'Tests saved config, no patient data';
            stepState = 'current';
            isCurrent = true;
          } else {
            value = 'Unlocks after you save';
            stepState = 'blocked';
          }
        } else if (step === 'activate') {
          if (!statusKnown) { value = 'Status unknown'; stepState = 'blocked'; }
          else if (settings.enabled) {
            value = `Live for ${unitsShort.join(', ') || 'approved departments'}`;
            stepState = 'complete';
          } else if (settings.connection_tested && !dirty) {
            value = 'Requires your explicit consent';
            stepState = 'current';
            isCurrent = true;
          } else {
            value = settings.saved ? 'Unlocks after a passing test' : 'Unlocks after save and test';
            stepState = 'blocked';
          }
        }
        link.dataset.state = stepState;
        if (output) output.textContent = value;
        if (isCurrent) link.setAttribute('aria-current', 'step');
        else link.removeAttribute('aria-current');
      }

      const unitCounts = new Map();
      for (const grant of access.grants) unitCounts.set(grant.unit, (unitCounts.get(grant.unit) || 0) + 1);
      for (const output of root.querySelectorAll('[data-ai-unit-grant-count]')) {
        const u = output.dataset.aiUnitGrantCount;
        const count = unitCounts.get(u) || 0;
        output.textContent = `${count} active`;
        const scopeBadge = root.querySelector(`[data-ai-scope-grant-count="${u}"]`);
        if (scopeBadge) scopeBadge.textContent = `${count} ${count === 1 ? 'grant' : 'grants'}`;
        const inScope = (settings.approved_units || []).includes(u);
        const scopeChip = root.querySelector(`[data-ai-unit-scope-chip="${u}"]`);
        if (scopeChip) {
          scopeChip.dataset.scopeState = !settings.saved ? 'unconfigured' : (inScope ? 'in' : (count > 0 ? 'warn' : 'out'));
          scopeChip.replaceChildren();
          if (!settings.saved) {
            scopeChip.textContent = 'Provider not set up';
          } else if (inScope) {
            const ic = document.createElement('i');
            ic.className = 'bi bi-check-circle-fill';
            ic.setAttribute('aria-hidden', 'true');
            scopeChip.append(ic, 'In provider data scope');
          } else {
            scopeChip.textContent = 'Not in provider data scope';
          }
        }
        const scopeWarn = root.querySelector(`[data-ai-unit-scope-warning="${u}"]`);
        if (scopeWarn) scopeWarn.hidden = !(settings.saved && !inScope && count > 0);
      }

      const railHeader = root.querySelector('[data-ai-rail-header]');
      if (railHeader) railHeader.dataset.phase = statusKnown ? phase : 'unconfigured';
      const railDesc = root.querySelector('[data-ai-rail-desc]');
      if (railDesc) {
        const descMap = {
          unconfigured: 'Connect a provider to begin. Nothing is sent anywhere yet.',
          untested: 'Run the harmless connection test before analytics can be enabled.',
          ready: 'Ready to enable. Nothing leaves the server while paused.',
          live: `Processing protected aggregates for ${unitsShort.join(', ') || 'approved departments'}.`,
        };
        railDesc.textContent = !statusKnown ? 'Reload saved settings before continuing.' : descMap[phase];
      }
      const actionHeading = root.querySelector('[data-ai-rail-action-heading]');
      if (actionHeading) actionHeading.textContent = statusKnown && settings.enabled ? 'Kill switch' : 'Next step';
      const testHelp = root.querySelector('[data-ai-test-help]');
      if (testHelp) {
        testHelp.textContent = statusKnown && settings.enabled
          ? 'Testing pauses analytics before the probe. It stays paused until you enable it again.'
          : 'Sends one fixed, harmless message, never departmental data. Your provider may charge for it.';
      }

      const consentHost = root.querySelector('[data-ai-consent-host]');
      if (consentHost) consentHost.textContent = hostText;
      const consentModel = root.querySelector('[data-ai-consent-model]');
      if (consentModel) consentModel.textContent = settings.model || 'Not selected';
      const consentUnits = root.querySelector('[data-ai-consent-units]');
      if (consentUnits) consentUnits.textContent = unitsFull.join(', ') || 'None';
      const consentVerified = root.querySelector('[data-ai-consent-verified]');
      if (consentVerified) {
        consentVerified.textContent = settings.connection_tested
          ? (settings.tested_at ? `Test passed · ${settings.tested_at}` : 'Test passed')
          : 'Connection test required';
      }

      const label = !statusKnown ? 'Status unknown · reload required' : (settings.enabled ? 'Aggregate AI enabled' :
        (settings.connection_tested ? 'Connection verified · analytics paused' : (settings.saved ? 'Saved · test connection next' : 'Not configured')));
      state.textContent = label;
      state.classList.toggle('bg-success', statusKnown && settings.enabled);
      state.classList.toggle('bg-secondary', !statusKnown || !settings.enabled);
      renderUrlPreview();
      renderKeyCard();
      renderAdvancedSummary();
      renderSaveBar();
    }

    function controls() {
      const freezeProviderFields = busy && ['save', 'test', 'reload'].includes(activeAction);
      const saveButton = form.querySelector('button[type="submit"]');
      const reloadButton = root.querySelector('[data-ai-settings-reload]');
      const testButton = root.querySelector('[data-ai-settings-test]');
      const enableButton = root.querySelector('[data-ai-settings-enable]');
      const disableButton = root.querySelector('[data-ai-settings-form="disable"] button[type="submit"]');
      const discardButton = root.querySelector('[data-ai-discard]');
      for (const control of form.elements) {
        if (control === modelSelect || control === inlineModelSelect || control.type === 'hidden' || control.matches('button, input[type="submit"], input[type="button"], input[type="reset"]')) continue;
        control.disabled = freezeProviderFields;
      }
      if (saveButton) saveButton.disabled = busy;
      if (discardButton) discardButton.disabled = busy;
      if (reloadButton) reloadButton.disabled = busy;
      if (testButton) {
        testButton.disabled = busy || !saved || dirty || !statusKnown;
        testButton.classList.toggle('btn-primary', Boolean(saved && !tested && !enabled));
        testButton.classList.toggle('btn-outline-primary', !(saved && !tested && !enabled));
        const testLabel = busy && activeAction === 'test'
          ? 'Testing connection…'
          : (enabled ? 'Pause analytics and test connection' : 'Test connection');
        const labelSpan = testButton.querySelector('[data-ai-settings-test-label]');
        if (labelSpan) {
          labelSpan.textContent = testLabel;
        } else {
          const spinner = testButton.querySelector('.app-loading-spinner');
          testButton.textContent = testLabel;
          if (spinner) testButton.prepend(spinner);
        }
      }
      if (enableOpenButton) {
        enableOpenButton.hidden = Boolean(enabled || !tested || !statusKnown);
        enableOpenButton.disabled = Boolean(busy || !tested || dirty || !statusKnown);
      }
      if (enableButton) enableButton.disabled = busy || !tested || dirty || !statusKnown;
      if (disableButton) disableButton.disabled = busy;
      root.querySelectorAll('[data-ai-settings-form="access"] button').forEach(button => {
        button.disabled = busy || !accessReady || button.closest('form').dataset.aiSourceBlocked === 'true';
      });
      if (discoveryReady) {
        modelSelect.disabled = freezeProviderFields || !matchingCatalog() || !catalog.models.length;
        if (inlineModelSelect) inlineModelSelect.disabled = freezeProviderFields || !matchingCatalog() || !catalog.models.length;
        root.querySelector('[data-ai-model-fetch]').disabled = busy;
        root.querySelector('[data-ai-model-import-selected]').disabled = busy || !validPreview() || !previewList.querySelector('input:checked');
        root.querySelector('[data-ai-model-import-all]').disabled = busy || !validPreview() || !preview.models.length;
      }
    }

    function editableEntries() {
      const entries = [];
      for (const control of form.elements) {
        if (!control.name || control.type === 'submit' || control.type === 'button' ||
            control.type === 'reset' || control.type === 'hidden' || control === modelSelect || control === inlineModelSelect) continue;
        if ((control.type === 'checkbox' || control.type === 'radio') && !control.checked) continue;
        entries.push([control.name, control.value]);
      }
      return entries.sort((left, right) => left[0].localeCompare(right[0]) || left[1].localeCompare(right[1]));
    }

    function serializeEditable() {
      return JSON.stringify(editableEntries());
    }

    function markSavedAfterSharedListener() {
      // Run after the bubbling document listener that records changed POST forms.
      setTimeout(() => {
        if (!stopped && !dirty) window.SynapseNavigation?.markSaved(form);
      }, 0);
    }

    function captureBaseline() {
      baseline = serializeEditable();
      dirty = false;
      window.SynapseNavigation?.markSaved(form);
    }

    function updateDirtyState() {
      const wasDirty = dirty;
      dirty = baseline !== null && serializeEditable() !== baseline;
      if (dirty) feedback.textContent = 'Unsaved changes. Save before testing or enabling analytics.';
      else {
        if (wasDirty) feedback.textContent = 'Saved settings restored.';
        // A user gesture can emit both input and change; reassert clean state after each bubbles.
        markSavedAfterSharedListener();
      }
      renderSaveBar();
      renderProgress();
      return dirty;
    }

    function beginLoading(target, button, label) {
      let finish = () => {};
      try { finish = window.SynapseLoading?.begin(target, { label, button }) || finish; } catch (_) { /* Inline status remains authoritative. */ }
      let finished = false;
      const cleanup = () => {
        if (finished) return;
        finished = true;
        loadingCleanups.delete(cleanup);
        try { finish(); } catch (_) { /* Controls are also reconciled below. */ }
      };
      loadingCleanups.add(cleanup);
      return cleanup;
    }

    function finishAllLoading() {
      for (const cleanup of [...loadingCleanups]) cleanup();
    }

    function setBusy(action, value) {
      busy = value;
      activeAction = value ? action : '';
      controls();
    }

    function guardNavigation(event) {
      if (!pendingMutation) return;
      event.preventDefault();
      feedback.textContent = pendingNavigationMessage;
    }

    function guardUnload(event) {
      if (!pendingMutation) return;
      event.preventDefault();
      event.returnValue = pendingNavigationMessage;
      return pendingNavigationMessage;
    }

    document.addEventListener('synapse:before-navigate', guardNavigation, { signal: events.signal });
    window.addEventListener('beforeunload', guardUnload, { signal: events.signal });

    function validateRows(rows) {
      if (!Array.isArray(rows) || rows.length > 200) throw new Error('Invalid model catalog.');
      const ids = new Set();
      for (const row of rows) {
        if (!row || typeof row.id !== 'string' || !row.id.length || row.id.length > 191 ||
            typeof row.name !== 'string' || row.name.length > 191 || ids.has(row.id) ||
            !['context_window', 'max_output_tokens'].every(key => row[key] === null || (Number.isSafeInteger(row[key]) && row[key] > 0 && row[key] <= 1000000000)) ||
            !(row.supports_thinking === null || typeof row.supports_thinking === 'boolean') ||
            !row.sources || typeof row.sources !== 'object' || Array.isArray(row.sources) || Object.keys(row.sources).length > 20 ||
            Object.values(row.sources).some(value => typeof value !== 'string' || value.length > 200) ||
            !Array.isArray(row.warnings) || row.warnings.length > 10 || row.warnings.some(value => typeof value !== 'string' || value.length > 1000)) {
          throw new Error('Invalid model metadata.');
        }
        ids.add(row.id);
        const defaults = row.defaults;
        if (!defaults || !allowedDefaultFields.every(key => {
          const control = form.elements.namedItem(key);
          const value = defaults[key];
          return control.tagName === 'SELECT' ? [...control.options].some(option => option.value === value) :
            Number.isSafeInteger(value) && value >= Number(control.min) && value <= Number(control.max);
        })) throw new Error('Invalid model defaults.');
      }
      return rows;
    }

    function validateSettings(value) {
      if (!value || typeof value.version !== 'string' || typeof value.base_url !== 'string' || typeof value.model !== 'string' ||
          !['', 'disabled', 'enabled'].includes(value.thinking_mode) ||
          !Number.isSafeInteger(value.max_input_tokens) || !Number.isSafeInteger(value.max_output_tokens) ||
          ['saved', 'has_api_key', 'connection_tested', 'enabled', 'allow_private_network'].some(key => typeof value[key] !== 'boolean') ||
          !Array.isArray(value.approved_units) || value.approved_units.length > 3 ||
          value.approved_units.some(unit => !['clinic', 'guidance', 'bmg'].includes(unit)) ||
          Object.hasOwn(value, 'api_key') || Object.hasOwn(value, 'storage_key')) {
        throw new Error('The settings response was incomplete. Reload saved settings before continuing.');
      }
      for (const key of ['base_url', 'model', 'reasoning_effort', 'thinking_mode', 'max_input_tokens', 'max_output_tokens', 'auth_mode', 'token_field', 'structured_output']) {
        if (!['string', 'number'].includes(typeof value[key])) throw new Error('Invalid settings response.');
      }
      return value;
    }

    function validateAccess(value) {
      if (!value || typeof value.ready !== 'boolean' || !Array.isArray(value.grants) || value.grants.length > 40) {
        throw new Error('Invalid access response. Reload saved settings.');
      }
      const forms = [...root.querySelectorAll('[data-ai-settings-form="access"]')];
      const key = row => [row.unit, row.role, row.permission].join(':');
      const known = new Set(forms.map(item => key(Object.fromEntries(new FormData(item)))));
      const seen = new Set();
      for (const row of value.grants) {
        if (!row || !['unit', 'role', 'permission'].every(field => typeof row[field] === 'string') ||
            !known.has(key(row)) || seen.has(key(row))) throw new Error('Invalid access response. Reload saved settings.');
        seen.add(key(row));
      }
      return value;
    }

    function validateCatalog(value) {
      if (!value || typeof value.base_url !== 'string' || value.base_url.length > 2048 ||
          (value.base_url !== '' && !canonicalBase(value.base_url))) throw new Error('Invalid catalog endpoint.');
      return { base_url: value.base_url, models: validateRows(value.models), imported_at: value.imported_at ?? null };
    }

    function sourceLabel(value) {
      if (typeof value !== 'string' || value === 'unknown') return 'Unknown source';
      if (value.startsWith('provider: ')) return `Provider reported (${value.slice(10)})`;
      if (value === 'reviewed preset') return 'Reviewed recommendation (not provider metadata)';
      if (value === 'provider default') return 'Provider default (no explicit override)';
      if (value.startsWith('local safe budget') || value.startsWith('current config')) return `App recommendation (${value})`;
      return 'Unknown source';
    }

    function modelOptionLabel(row) {
      const name = row.name.trim();
      return name === row.id ? row.id : `${name} — ${row.id}`;
    }

    function detailRow(term, value, source) {
      const item = document.createElement('div');
      item.className = 'ai-settings-model-fact';
      const label = document.createElement('dt');
      label.textContent = term;
      const detail = document.createElement('dd');
      const primary = document.createElement('span');
      primary.className = 'ai-settings-model-fact-value';
      primary.textContent = value;
      detail.append(primary);
      if (source) {
        const metadata = document.createElement('small');
        metadata.textContent = source;
        detail.append(metadata);
      }
      item.append(label, detail);
      return item;
    }

    function describe(row, container) {
      container.replaceChildren();
      const heading = document.createElement('p');
      heading.className = 'ai-settings-model-details-title';
      heading.textContent = modelOptionLabel(row);
      const facts = document.createElement('dl');
      facts.className = 'ai-settings-model-facts';
      facts.append(
        detailRow('Context window', row.context_window === null ? 'Unknown' : row.context_window.toLocaleString(), sourceLabel(row.sources.context_window)),
        detailRow('Maximum output', row.max_output_tokens === null ? 'Unknown' : row.max_output_tokens.toLocaleString(), sourceLabel(row.sources.max_output_tokens)),
        detailRow('Thinking support', row.supports_thinking === null ? 'Unknown' : (row.supports_thinking ? 'Supported' : 'Not reported'), sourceLabel(row.sources.supports_thinking)),
      );

      const recommendations = document.createElement('details');
      recommendations.className = 'ai-settings-model-recommendations';
      const summary = document.createElement('summary');
      summary.textContent = 'Recommended configuration';
      const list = document.createElement('dl');
      list.className = 'ai-settings-model-facts mt-2';
      const labels = {
        max_input_tokens: 'Input budget', max_output_tokens: 'Output limit', thinking_mode: 'Thinking mode',
        reasoning_effort: 'Reasoning effort', token_field: 'Output token field', structured_output: 'Structured output',
      };
      for (const key of allowedDefaultFields) {
        const raw = row.defaults[key];
        const value = raw === '' ? 'Provider default' : (typeof raw === 'number' ? raw.toLocaleString() : String(raw));
        list.append(detailRow(labels[key] || key, value, sourceLabel(row.sources['defaults.' + key])));
      }
      recommendations.append(summary, list);
      container.append(heading, facts, recommendations);

      if (row.warnings.length) {
        const warnings = document.createElement('ul');
        warnings.className = 'ai-settings-model-warnings';
        for (const warning of row.warnings) {
          const item = document.createElement('li');
          item.textContent = warning;
          warnings.append(item);
        }
        container.append(warnings);
      }
    }

    function matchesSearch(row, query) {
      return `${row.id}\n${row.name}`.toLowerCase().includes(query.trim().toLowerCase());
    }

    function filterPreview() {
      if (!preview || !previewList) return;
      const rows = [...previewList.children];
      rows.forEach((element, index) => { element.hidden = !matchesSearch(preview.models[index], previewSearch?.value || ''); });
      const count = root.querySelector('[data-ai-model-preview-count]');
      if (count) count.textContent = `${rows.filter(element => !element.hidden).length} of ${rows.length} shown · ${previewList.querySelectorAll('input:checked').length} selected`;
    }

    function filterCatalog() {
      if (!discoveryReady) return;
      const selected = modelSelect.value;
      modelSelect.replaceChildren(new Option('Choose an imported model (optional)', ''));
      if (matchingCatalog()) {
        for (const row of catalog.models) {
          if (matchesSearch(row, catalogSearch?.value || '')) modelSelect.add(new Option(modelOptionLabel(row), row.id));
        }
      }
      if ([...modelSelect.options].some(option => option.value === selected)) modelSelect.value = selected;
      const count = root.querySelector('[data-ai-model-catalog-count]');
      if (count) count.textContent = matchingCatalog() ? `${modelSelect.options.length - 1} of ${catalog.models.length} matching. Filtering does not change active settings.` : '';
    }

    function renderInlineModelState() {
      if (inlineModelSelect) {
        const current = inlineModelSelect.value;
        inlineModelSelect.replaceChildren(new Option('Choose an imported model (optional)', ''));
        const match = matchingCatalog();
        if (match) {
          for (const row of catalog.models) inlineModelSelect.add(new Option(modelOptionLabel(row), row.id));
        }
        const typed = form.elements.namedItem('model')?.value.trim() || '';
        if (match && catalog.models.some(row => row.id === typed)) inlineModelSelect.value = typed;
        else if ([...inlineModelSelect.options].some(o => o.value === current)) inlineModelSelect.value = current;
        if (inlinePickerWrap) inlinePickerWrap.hidden = !catalog.models.length;
      }
      if (inlineFacts) {
        inlineFacts.replaceChildren();
        const typed = form.elements.namedItem('model')?.value.trim() || '';
        const row = matchingCatalog() ? catalog.models.find(item => item.id === typed) : null;
        if (row) {
          const facts = document.createElement('dl');
          facts.className = 'ai-settings-model-facts';
          facts.append(
            detailRow('Context window', row.context_window === null ? 'Unknown' : row.context_window.toLocaleString(), sourceLabel(row.sources.context_window)),
            detailRow('Max output', row.max_output_tokens === null ? 'Unknown' : row.max_output_tokens.toLocaleString(), sourceLabel(row.sources.max_output_tokens)),
            detailRow('Thinking', row.supports_thinking === null ? 'Unknown' : (row.supports_thinking ? 'Supported' : 'Not reported'), sourceLabel(row.sources.supports_thinking)),
          );
          inlineFacts.append(facts);
          if (row.warnings.length) {
            const warnings = document.createElement('ul');
            warnings.className = 'ai-settings-model-warnings';
            for (const warning of row.warnings) {
              const item = document.createElement('li');
              item.textContent = warning;
              warnings.append(item);
            }
            inlineFacts.append(warnings);
          }
        } else if (typed !== '') {
          const note = document.createElement('p');
          note.className = 'form-text mb-0';
          note.textContent = 'Manual ID: capabilities unknown. The connection test confirms the model accepts your options.';
          inlineFacts.append(note);
        }
      }
    }

    function renderCatalog() {
      if (!discoveryReady) return;
      filterCatalog();
      renderInlineModelState();
      details.replaceChildren();
      const matches = matchingCatalog();
      root.querySelector('[data-ai-model-catalog-state]').textContent = !catalog.models.length
        ? 'No imported models yet. Fetch models or keep using a manual exact ID.'
        : (!matches ? 'This catalog belongs to a different endpoint. Fetch models for the current exact API base.'
          : `${catalog.models.length} imported model(s). Applying one fills recommendations but does not save them.`);
    }

    function applySettings(value) {
      settings = validateSettings(value);
      for (const key of ['base_url', 'model', 'reasoning_effort', 'thinking_mode', 'max_input_tokens', 'max_output_tokens', 'auth_mode', 'token_field', 'structured_output']) {
        form.elements.namedItem(key).value = String(settings[key]);
      }
      form.elements.namedItem('allow_private_network').checked = settings.allow_private_network;
      for (const unit of ['clinic', 'guidance', 'bmg']) form.elements.namedItem(`allow_${unit}`).checked = settings.approved_units.includes(unit);
      form.elements.namedItem('api_key').value = '';
      form.elements.namedItem('remove_api_key').checked = false;
      form.elements.namedItem('api_key').placeholder = settings.has_api_key ? 'Saved securely — leave blank to keep it' : 'Enter the provider API key';
      root.querySelectorAll('input[name="version"]').forEach(input => { input.value = settings.version; });
      saved = settings.saved;
      tested = settings.connection_tested;
      enabled = settings.enabled;
      statusKnown = true;
      dirty = false;
      lastRecommendation = null;
      if (recBanner) recBanner.hidden = true;
      root.querySelector('[data-ai-settings-form="disable"]').hidden = !enabled;
      root.querySelector('[name="confirm_analytics"]').checked = false;
      if (enabled && consentModal && window.bootstrap?.Modal) {
        window.bootstrap.Modal.getInstance(consentModal)?.hide();
      }
      invalidatePreview();
      renderCatalog();
      captureBaseline();
    }

    function applyAccess(value) {
      access = validateAccess(value);
      accessReady = access.ready;
      const key = row => [row.unit, row.role, row.permission].join(':');
      const granted = new Set(access.grants.map(key));
      const roleCounts = new Map();
      const roleHasRead = new Set(
        access.grants
          .filter(g => g.permission === 'ai.insights.read')
          .map(g => `${g.unit}:${g.role}`)
      );
      for (const item of root.querySelectorAll('[data-ai-settings-form="access"]')) {
        const row = Object.fromEntries(new FormData(item));
        const isGranted = granted.has(key(row));
        const needsRead = isGranted && row.permission !== 'ai.insights.read' && !roleHasRead.has(`${row.unit}:${row.role}`);
        const roleKey = `${row.unit}:${row.role}`;
        if (isGranted) roleCounts.set(roleKey, (roleCounts.get(roleKey) || 0) + 1);
        const operation = isGranted ? 'revoke' : 'grant';
        const verb = isGranted ? 'Revoke' : 'Grant';
        const permissionLabel = item.dataset.aiPermissionLabel;
        const roleLabel = item.dataset.aiRoleLabel;
        const sourceRestricted = item.dataset.aiSourceRestricted === 'true';
        const sourceBlocked = sourceRestricted && !isGranted;
        const cellState = isGranted ? (sourceRestricted ? 'restricted-granted' : 'granted') : (sourceBlocked ? 'unavailable' : 'not-granted');
        const toggleText = isGranted ? (sourceRestricted ? 'Revoke' : 'Granted') : (sourceBlocked ? 'Locked' : 'Grant');
        item.elements.namedItem('operation').value = operation;
        item.dataset.aiSourceBlocked = String(sourceBlocked);
        const button = item.querySelector('button');
        if (button) {
          button.dataset.state = cellState;
          button.setAttribute('aria-pressed', String(isGranted));
          button.setAttribute('aria-label', `${verb} ${permissionLabel} for ${roleLabel} in ${item.dataset.aiUnitLabel}${needsRead ? ' (needs Read)' : ''}`);
          button.title = sourceBlocked
            ? 'Unavailable: counsellors lack guidance.cases.read_any source access. An AI grant cannot supply it.'
            : (isGranted
              ? (sourceRestricted ? 'Existing grant cannot enable generation; click to revoke.' : (needsRead ? 'Granted, but requires Read to take effect. Click to revoke.' : `Click to revoke ${permissionLabel} access for ${roleLabel}`))
              : `Click to grant ${permissionLabel} access for ${roleLabel}`);
          const labelSpan = button.querySelector('[data-ai-permission-state]');
          if (labelSpan) labelSpan.textContent = toggleText;
          const readDot = button.querySelector('[data-ai-needs-read]');
          if (readDot) readDot.hidden = !needsRead;
        }
        const permissionRow = item.closest('[data-ai-permission-row]');
        if (permissionRow) permissionRow.dataset.state = cellState;
      }
      for (const badge of root.querySelectorAll('[data-ai-role-grant-count]')) {
        const roleKey = badge.dataset.aiRoleGrantCount;
        const rowEl = badge.closest('tr');
        const total = rowEl ? rowEl.querySelectorAll('[data-ai-permission-row]').length : 4;
        badge.textContent = `${roleCounts.get(roleKey) || 0} / ${total}`;
      }
      const sourceReason = root.querySelector('[data-ai-source-reason]');
      if (sourceReason) {
        const hasLegacy = granted.has('guidance:counsellor:ai.insights.generate');
        sourceReason.textContent = hasLegacy
          ? 'Counsellor -> Generate: counsellors lack guidance.cases.read_any source access. This existing grant cannot enable generation and remains revocable.'
          : 'Counsellor -> Generate is locked because counsellors lack guidance.cases.read_any source access. An AI grant cannot supply it.';
      }
      root.querySelector('[data-ai-access-state]').textContent = accessReady
        ? 'Access storage ready. Changes apply on the next authorization check.'
        : 'AI access or audit storage is unavailable. Changes are disabled.';
    }

    function applyCatalog(value) {
      catalog = validateCatalog(value);
      if (catalogSearch) catalogSearch.value = '';
      renderCatalog();
    }

    function reconcile(value) {
      let catalogNeedsRender = false;
      if (Object.hasOwn(value, 'settings')) { applySettings(value.settings); catalogNeedsRender = true; }
      if (Object.hasOwn(value, 'access')) applyAccess(value.access);
      if (Object.hasOwn(value, 'catalog')) { applyCatalog(value.catalog); catalogNeedsRender = false; }
      if (catalogNeedsRender) renderCatalog();
      renderProgress();
      controls();
    }

    function applyModelSelection(modelId, sourceSelect) {
      if (busy || stopped || !matchingCatalog()) return;
      const row = catalog.models.find(item => item.id === modelId);
      details.replaceChildren();
      if (!row) {
        if (recBanner) recBanner.hidden = true;
        lastRecommendation = null;
        renderInlineModelState();
        return;
      }
      const previous = { model: form.elements.namedItem('model').value };
      const applied = [];
      const changed = [];
      const setRecommended = (control, value) => {
        const next = String(value);
        if (control.value === next) return;
        previous[control.name] = control.value;
        applied.push({ key: control.name, from: control.value, to: next });
        control.value = next;
        changed.push(control);
      };
      setRecommended(form.elements.namedItem('model'), row.id);
      for (const key of Object.keys(row.defaults)) {
        if (allowedDefaultFields.includes(key)) setRecommended(form.elements.namedItem(key), row.defaults[key]);
      }
      for (const control of changed) {
        control.dispatchEvent(new Event('input', { bubbles: true }));
        control.dispatchEvent(new Event('change', { bubbles: true }));
      }
      if (sourceSelect !== modelSelect && modelSelect) modelSelect.value = row.id;
      if (sourceSelect !== inlineModelSelect && inlineModelSelect) inlineModelSelect.value = row.id;
      describe(row, details);
      renderInlineModelState();
      if (recBanner && recSummary && recList) {
        recList.replaceChildren();
        const defaultApplied = applied.filter(item => item.key !== 'model');
        if (defaultApplied.length) {
          lastRecommendation = { modelId: row.id, previous };
          recSummary.textContent = `Applied ${defaultApplied.length} recommended ${defaultApplied.length === 1 ? 'setting' : 'settings'} for ${row.name || row.id}`;
          for (const item of defaultApplied) {
            const li = document.createElement('li');
            li.textContent = `${advancedFieldLabels[item.key] || item.key}: ${item.from || 'Provider default'} → ${item.to || 'Provider default'}`;
            recList.append(li);
          }
          if (recUndo) recUndo.hidden = false;
        } else {
          lastRecommendation = null;
          recSummary.textContent = `Selected ${row.name || row.id}; recommended settings already match`;
          if (recUndo) recUndo.hidden = true;
        }
        recBanner.hidden = false;
      }
      updateDirtyState();
      root.querySelector('[data-ai-model-defaults-note]').textContent = 'Recommendations applied to Provider settings. They remain editable and are not saved yet.';
      controls();
    }

    modelSelect?.addEventListener('change', () => applyModelSelection(modelSelect.value, modelSelect), { signal: events.signal });
    inlineModelSelect?.addEventListener('change', () => applyModelSelection(inlineModelSelect.value, inlineModelSelect), { signal: events.signal });
    recUndo?.addEventListener('click', () => {
      if (!lastRecommendation || busy || stopped) return;
      const prev = lastRecommendation.previous;
      lastRecommendation = null;
      if (recBanner) recBanner.hidden = true;
      for (const [key, val] of Object.entries(prev)) {
        const control = form.elements.namedItem(key);
        if (control) {
          control.value = val;
          control.dispatchEvent(new Event('input', { bubbles: true }));
          control.dispatchEvent(new Event('change', { bubbles: true }));
        }
      }
      renderInlineModelState();
      updateDirtyState();
      controls();
    }, { signal: events.signal });

    previewSearch?.addEventListener('input', filterPreview, { signal: events.signal });
    catalogSearch?.addEventListener('input', filterCatalog, { signal: events.signal });
    previewList?.addEventListener('change', () => { filterPreview(); controls(); }, { signal: events.signal });

    function showDrawer(trigger) {
      if (!modelDrawer) return;
      drawerTrigger = trigger || modelDrawerOpen;
      modelDrawerOpen?.setAttribute('aria-expanded', 'true');
      drawerFallbackOpen = true;
      modelDrawer.classList.add('show');
      modelDrawer.style.visibility = 'visible';
      modelDrawer.setAttribute('role', 'dialog');
      modelDrawer.setAttribute('aria-modal', 'true');
      modelDrawer.removeAttribute('aria-hidden');
      document.body.classList.add('ai-settings-drawer-open');
      modelDrawerClose?.focus({ preventScroll: true });
    }

    function hideDrawer() {
      if (!modelDrawer) return;
      modelDrawerOpen?.setAttribute('aria-expanded', 'false');
      drawerFallbackOpen = false;
      modelDrawer.classList.remove('show');
      modelDrawer.style.visibility = 'hidden';
      modelDrawer.removeAttribute('role');
      modelDrawer.removeAttribute('aria-modal');
      modelDrawer.setAttribute('aria-hidden', 'true');
      document.body.classList.remove('ai-settings-drawer-open');
      modelDrawerOpen?.focus({ preventScroll: true });
    }

    modelDrawerOpen?.addEventListener('click', event => {
      event.preventDefault();
      showDrawer(event.currentTarget);
    }, { signal: events.signal });
    modelDrawerClose?.addEventListener('click', event => {
      event.preventDefault();
      hideDrawer();
    }, { signal: events.signal });
    document.addEventListener('keydown', event => {
      if (event.key !== 'Escape' || !drawerFallbackOpen) return;
      event.preventDefault();
      event.stopPropagation();
      hideDrawer();
    }, { capture: true, signal: events.signal });

    async function request(url, body, timeoutMs) {
      const requestOwner = new AbortController();
      owner = requestOwner;
      const timer = setTimeout(() => requestOwner.abort(), timeoutMs);
      try {
        const response = await fetch(endpoint(url, !body), {
          method: body ? 'POST' : 'GET', body, credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal: requestOwner.signal,
          headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...(body ? window.SynapseCsrf?.headers() : {}) },
        });
        if (stopped || requestOwner.signal.aborted) throw new DOMException('Cancelled', 'AbortError');
        if (window.SynapseCsrf?.fromResponse(response)) {
          form.elements.namedItem('api_key').value = '';
          throw new Error('Sign-in navigation is in progress.');
        }
        if (!response.headers.get('Content-Type')?.includes('application/json')) throw new Error('Unexpected settings response. Check saved settings before retrying.');
        const raw = await response.text();
        if (stopped || requestOwner.signal.aborted) throw new DOMException('Cancelled', 'AbortError');
        if (raw.length > 524288) throw new Error('Settings response is too large.');
        const result = JSON.parse(raw);
        window.SynapseCsrf?.sync(result.csrf);
        if (!response.ok || result.success !== true) {
          const error = new Error(typeof result.message === 'string' ? result.message.slice(0, 1500) : 'Settings action failed.');
          error.confirmed = true;
          throw error;
        }
        return result;
      } finally {
        clearTimeout(timer);
        if (owner === requestOwner) owner = null;
      }
    }

    async function discover(all, importing) {
      if (busy || stopped || !discoveryReady) return;
      if (importing && !validPreview()) {
        invalidatePreview();
        renderProgress();
        controls();
        feedback.textContent = 'Preview expired or the connection changed. Fetch models again.';
        return;
      }
      if (importing && !preview.models.length) return;
      const body = new URLSearchParams();
      for (const input of form.querySelectorAll('input[type="hidden"]')) {
        if (input.name !== 'version' && input.name !== 'unit_selection') body.set(input.name, input.value);
      }
      if (importing) {
        const ids = all ? [] : [...previewList.querySelectorAll('input:checked')].map(input => input.value);
        if (!all && !ids.length) return;
        body.set('preview_token', preview.preview_token);
        body.set('model_ids', JSON.stringify(ids));
        body.set('import_all', all ? '1' : '0');
      } else {
        if (!form.elements.namedItem('base_url').reportValidity() || !form.elements.namedItem('api_key').reportValidity()) return;
        for (const key of ['version', ...connectionFields]) {
          const control = form.elements.namedItem(key);
          body.set(key, control.type === 'checkbox' ? (control.checked ? '1' : '0') : control.value);
        }
        invalidatePreview();
      }
      const revision = connectionRevision;
      const button = importing
        ? root.querySelector(all ? '[data-ai-model-import-all]' : '[data-ai-model-import-selected]')
        : root.querySelector('[data-ai-model-fetch]');
      const loadingTarget = importing ? root.querySelector('.ai-settings-preview-panel') : root.querySelector('.ai-settings-drawer-actions');
      const loadingLabel = importing ? (all ? 'Importing all models…' : 'Importing selected models…') : 'Fetching models…';
      const finishLoading = beginLoading(loadingTarget, button, loadingLabel);
      if (importing) pendingMutation = true;
      setBusy(importing ? 'import' : 'fetch', true);
      discoveryPending = true;
      feedback.textContent = importing ? 'Importing models…' : 'Fetching models using the current connection details…';
      try {
        const result = await request(importing ? root.dataset.modelImportUrl : root.dataset.modelPreviewUrl, body, 45000);
        if (stopped || revision !== connectionRevision) return;
        if (importing) {
          reconcile(result);
          invalidatePreview();
          feedback.textContent = 'Models imported. Apply one to fill recommendations, or keep the manual ID. Active settings and credentials are unchanged.';
        } else {
          const value = result.preview;
          const expires = typeof value?.expires_at === 'number' ? value.expires_at * 1000 : Date.parse(value?.expires_at);
          if (!value || typeof value.preview_token !== 'string' || !/^[a-f0-9]{64}$/.test(value.preview_token) ||
              !Number.isFinite(expires) || expires <= Date.now() || typeof value.base_url !== 'string' ||
              !canonicalBase(value.base_url) || canonicalBase(value.base_url) !== canonicalBase(form.elements.namedItem('base_url').value)) {
            throw new Error('Invalid preview.');
          }
          const rows = validateRows(value.models);
          preview = { preview_token: value.preview_token, base_url: value.base_url, models: rows, expires, revision };
          let previewIdx = 0;
          for (const row of rows) {
            const wrapper = document.createElement('div');
            wrapper.className = 'ai-settings-model-option';
            const label = document.createElement('label');
            label.className = 'ai-settings-model-option-label';
            const input = document.createElement('input');
            input.id = `ai-model-preview-opt-${previewIdx++}`;
            input.type = 'checkbox';
            input.value = row.id;
            input.className = 'form-check-input';
            const title = document.createElement('span');
            title.textContent = modelOptionLabel(row);
            const metadata = document.createElement('details');
            metadata.className = 'small mt-2';
            const summary = document.createElement('summary');
            summary.textContent = 'Capabilities and recommended defaults';
            metadata.append(summary);
            metadata.addEventListener('toggle', () => {
              if (metadata.open && metadata.childElementCount === 1) describe(row, metadata);
            }, { signal: events.signal });
            label.append(input, title);
            wrapper.append(label, metadata);
            previewList.append(wrapper);
          }
          if (previewSearch) previewSearch.value = '';
          filterPreview();
          previewPanel.hidden = false;
          const emptyMessage = 'No models compatible with the minimum app budget were returned. No models can be imported from this preview. Enter a manual exact model ID or check the provider endpoint.';
          root.querySelector('[data-ai-model-preview-state]').textContent = rows.length
            ? `${rows.length} model(s). Preview expires at ${new Date(expires).toLocaleTimeString()}. Select models or import all (up to 200).`
            : emptyMessage;
          feedback.textContent = rows.length ? 'Preview ready. Review capabilities before importing.' : emptyMessage;
          renderProgress();
        }
      } catch (error) {
        invalidatePreview();
        renderProgress();
        if (!stopped) feedback.textContent = revision !== connectionRevision ? 'Connection changed. Fetch models again.' :
          (error.confirmed ? error.message : 'Model discovery/import could not be confirmed. No automatic retry was made. Fetch a fresh preview before retrying.');
      } finally {
        discoveryPending = false;
        if (importing) pendingMutation = false;
        finishLoading();
        setBusy('', false);
      }
    }

    root.querySelector('[data-ai-model-fetch]')?.addEventListener('click', () => discover(false, false), { signal: events.signal });
    root.querySelector('[data-ai-model-import-selected]')?.addEventListener('click', () => discover(false, true), { signal: events.signal });
    root.querySelector('[data-ai-model-import-all]')?.addEventListener('click', () => discover(true, true), { signal: events.signal });

    function edited(event) {
      updateDirtyState();
      if (connectionFields.includes(event.target.name)) {
        ++connectionRevision;
        invalidatePreview();
        if (discoveryPending) owner?.abort();
        renderCatalog();
      }
      if (event.target.name === 'model') {
        if (modelSelect) modelSelect.value = '';
        details?.replaceChildren();
        if (lastRecommendation && event.target.value !== lastRecommendation.modelId) {
          lastRecommendation = null;
          if (recBanner) recBanner.hidden = true;
        }
        renderInlineModelState();
      }
      controls();
    }

    form.addEventListener('input', edited, { signal: events.signal });
    form.addEventListener('change', edited, { signal: events.signal });

    root.addEventListener('submit', async event => {
      const submitted = event.target.closest('[data-ai-settings-form]');
      if (!submitted || !root.contains(submitted)) return;
      event.preventDefault();
      const action = submitted.dataset.aiSettingsForm;
      if (busy || stopped || (action === 'access' && (!accessReady || submitted.dataset.aiSourceBlocked === 'true')) ||
          !submitted.reportValidity() || (dirty && ['test', 'enable'].includes(action))) return;
      const body = new URLSearchParams(new FormData(submitted));
      if (action === 'test' && enabled) {
        const ok = await askConfirm({
          title: 'Pause aggregate AI and test?',
          message: 'Testing pauses aggregate analytics before the probe. It stays paused after success or failure until you enable it again.',
          confirmLabel: 'Pause and test',
          tone: 'warning',
        }, 'Pause aggregate analytics and test the saved connection? Analytics will stay paused after success or failure until you explicitly enable it again.');
        if (!ok) return;
        body.set('confirm_pause', '1');
      }
      const submitter = event.submitter || submitted.querySelector('button[type="submit"]');
      const labels = {
        save: 'Saving AI configuration…', test: 'Testing connection…', access: 'Updating department access…',
        enable: 'Enabling aggregate AI…', disable: 'Pausing aggregate AI…',
      };
      const finishLoading = beginLoading(submitted, submitter, labels[action] || 'Updating AI settings…');
      pendingMutation = true;
      setBusy(action, true);
      feedback.textContent = action === 'access' ? 'Updating department AI access…' :
        (action === 'test' ? 'Testing the saved connection with a harmless message…' :
          (action === 'enable' ? 'Enabling protected aggregate analytics…' :
            (action === 'disable' ? 'Pausing aggregate analytics…' : 'Saving AI configuration…')));
      try {
        const result = await request(submitted.action, body, action === 'test' ? 135000 : 15000);
        reconcile(result);
        feedback.textContent = result.message || 'AI configuration updated.';
        const tone = action === 'test' || action === 'enable' ? 'success' : (action === 'disable' ? 'warning' : 'info');
        toast(feedback.textContent, tone);
      } catch (error) {
        if (!stopped) {
          feedback.textContent = error.confirmed ? error.message : 'The result could not be confirmed. No automatic retry was made. Reload saved settings before submitting again.';
          toast(feedback.textContent, 'error');
        }
      } finally {
        if (action === 'test' && !stopped) {
          const message = feedback.textContent;
          try {
            const result = await request(root.dataset.statusUrl, null, 15000);
            reconcile(result);
            feedback.textContent = `${message} ${enabled ? 'Aggregate analytics is currently enabled.' : 'Aggregate analytics is paused; enabling it requires your explicit action.'}`;
          } catch (_) {
            statusKnown = false;
            saved = false;
            tested = false;
            enabled = false;
            renderProgress();
            feedback.textContent = `${message} Current analytics status could not be loaded. Reload saved settings before continuing; no automatic retry or enable was made.`;
          }
        }
        pendingMutation = false;
        finishLoading();
        renderProgress();
        setBusy('', false);
      }
    }, { signal: events.signal });

    root.querySelector('[data-ai-settings-reload]')?.addEventListener('click', async event => {
      if (busy || stopped) return;
      if (dirty) {
        const ok = await askConfirm({
          title: 'Discard unsaved changes?',
          message: 'Discard unsaved settings and reload the saved configuration? The API key remains hidden.',
          confirmLabel: 'Discard and reload',
          tone: 'warning',
        }, 'Discard unsaved settings and reload the saved configuration?');
        if (!ok) return;
      }
      const button = event.currentTarget;
      const finishLoading = beginLoading(button.closest('.ai-settings-intro') || button.parentElement, button, 'Reloading saved settings…');
      setBusy('reload', true);
      try {
        const result = await request(root.dataset.statusUrl, null, 15000);
        reconcile(result);
        feedback.textContent = 'Saved settings loaded. The API key remains hidden.';
      } catch (error) {
        if (!stopped) feedback.textContent = error.message || 'Saved settings could not be loaded.';
      } finally {
        finishLoading();
        renderProgress();
        setBusy('', false);
      }
    }, { signal: events.signal });

    root.querySelector('[data-ai-discard]')?.addEventListener('click', () => {
      if (busy || stopped || !settings) return;
      applySettings(settings);
      renderProgress();
      controls();
      feedback.textContent = 'Saved settings restored.';
    }, { signal: events.signal });

    for (const tabBtn of root.querySelectorAll('[data-ai-tab]')) {
      tabBtn.addEventListener('click', () => setTab(tabBtn.dataset.aiTab), { signal: events.signal });
      tabBtn.addEventListener('keydown', event => {
        if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
        event.preventDefault();
        const next = tabBtn.dataset.aiTab === 'provider' ? 'access' : 'provider';
        setTab(next);
        root.querySelector(`[data-ai-tab="${next}"]`)?.focus();
      }, { signal: events.signal });
    }

    for (const btn of root.querySelectorAll('[data-ai-go-access]')) {
      btn.addEventListener('click', () => setTab('access'), { signal: events.signal });
    }
    for (const btn of root.querySelectorAll('[data-ai-review-scope]')) {
      btn.addEventListener('click', () => jumpTo('provider', 'ai-data-scope'), { signal: events.signal });
    }
    for (const link of root.querySelectorAll('[data-ai-step-link="provider"]')) {
      link.addEventListener('click', event => {
        event.preventDefault();
        jumpTo('provider', 'ai-endpoint');
      }, { signal: events.signal });
    }

    function parseTemplate(selector, attribute, fallback) {
      const raw = root.querySelector(selector)?.dataset[attribute];
      if (typeof raw !== 'string') return fallback;
      if (raw.length > 524288) throw new Error('Initial settings data is too large.');
      return JSON.parse(raw);
    }

    const initial = {};
    try { initial.settings = parseTemplate('[data-ai-settings-data]', 'settings', null); }
    catch (_) { feedback.textContent = 'Saved settings could not be read. Reload before making changes.'; }
    try { initial.access = parseTemplate('[data-ai-access-data]', 'access', { ready: false, grants: [] }); }
    catch (_) { initial.access = { ready: false, grants: [] }; }
    try { initial.catalog = parseTemplate('[data-ai-model-catalog]', 'catalog', { base_url: '', models: [], imported_at: null }); }
    catch (_) { initial.catalog = { base_url: '', models: [], imported_at: null }; }

    try {
      reconcile(initial);
      root.removeAttribute('aria-busy');
    } catch (_) {
      accessReady = false;
      access = { ready: false, grants: [] };
      catalog = { base_url: '', models: [], imported_at: null };
      const accessState = root.querySelector('[data-ai-access-state]');
      if (accessState) accessState.textContent = 'Access state could not be loaded. Access changes are disabled; reload saved settings.';
      const catalogState = root.querySelector('[data-ai-model-catalog-state]');
      if (catalogState) catalogState.textContent = 'Catalog unavailable. Fetch models again or keep using a manual ID.';
      renderProgress();
      controls();
      root.removeAttribute('aria-busy');
    }

    return () => {
      stopped = true;
      pendingMutation = false;
      busy = false;
      activeAction = '';
      discoveryPending = false;
      finishAllLoading();
      invalidatePreview();
      owner?.abort();
      form.elements.namedItem('api_key').value = '';
      if (drawerFallbackOpen) hideDrawer();
      else document.body.classList.remove('ai-settings-drawer-open');
      events.abort();
    };
  }

  function init(scope = document) {
    for (const [root, destroy] of instances) {
      if (!root.isConnected) { destroy(); instances.delete(root); }
    }
    const roots = [...scope.querySelectorAll('[data-ai-settings]')];
    if (scope.matches?.('[data-ai-settings]')) roots.unshift(scope);
    for (const root of roots) if (!instances.has(root)) instances.set(root, mount(root));
  }

  window.SynapseAiSettings = { init };
  document.addEventListener('synapse:page-load', event => init(event.detail?.root || document));
  document.addEventListener('synapse:before-swap', event => {
    for (const [root, destroy] of instances) {
      if (!event.detail?.root || event.detail.root === root || event.detail.root.contains(root)) {
        destroy();
        instances.delete(root);
      }
    }
  });
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', () => init(), { once: true });
  else init();
})();
