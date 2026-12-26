/** Real modal forms over the current screen; only X/Cancel dismiss unsaved work. */
(function () {
  'use strict';
  let active = null;
  let styleOwnerSequence = 0;
  const committed = new WeakSet();

  /** Only explicitly marked, inert modal metadata can contribute page-owned CSS. */
  async function stageModalStyles(doc, baseUrl, signal) {
    const metadata = Array.from(doc.querySelectorAll('[data-modal-styles]'));
    if (metadata.length > 1 || metadata.some(node => !node.matches('template') || node.closest('.modal-content'))) {
      throw new Error('The form styles could not be loaded.');
    }
    const owner = metadata[0];
    const helper = window.SynapsePageStyles;
    if (helper?.collect && helper?.stage) {
      return await helper.stage(owner ? helper.collect(owner) : document.createDocumentFragment(), { signal, baseUrl });
    }
    // Existing inline-only fixtures remain supported. Never mount an unready
    // stylesheet link or imported CSS when the production helper is missing.
    const fragment = document.createDocumentFragment();
    for (const node of Array.from(owner?.content.childNodes || [])) {
      if (node.nodeType === Node.COMMENT_NODE || (node.nodeType === Node.TEXT_NODE && !node.textContent.trim())) continue;
      if (node.nodeType !== Node.ELEMENT_NODE || node.tagName !== 'STYLE' || /@import\b/i.test(node.textContent)) {
        throw new Error('The form styles could not be loaded.');
      }
      const style = document.createElement('style');
      style.textContent = node.textContent;
      if (node.hasAttribute('media')) style.setAttribute('media', node.getAttribute('media'));
      fragment.append(style);
    }
    let disposed = false;
    return {
      commit(target) {
        if (disposed || signal.aborted) throw new DOMException('The dialog was closed.', 'AbortError');
        target.replaceChildren(fragment);
        disposed = true;
      },
      dispose() { disposed = true; fragment.replaceChildren(); },
    };
  }

  function commitModalStyles(record, styles) {
    if (!record.styleSlot) {
      const slot = document.createElement('div');
      slot.id = 'app-modal-styles-' + ++styleOwnerSequence;
      slot.setAttribute('data-modal-style-owner', '');
      slot.hidden = true;
      document.body.append(slot);
      record.styleSlot = slot;
    }
    styles.commit(record.styleSlot);
  }

  function clearModalStyles(record) {
    if (record.styleSlot) window.SynapsePageStyles?.clear?.(record.styleSlot);
    record.styleSlot?.remove();
    record.styleSlot = null;
  }

  function lockSavedForm(form) {
    committed.add(form);
    Array.from(form.elements).forEach(control => {
      if ('disabled' in control) control.disabled = true;
    });
  }

  if (!window.SynapseMutations) {
    const markedSaved = new WeakSet();
    function canRefresh(form) {
      return Boolean(window.SynapseNavigation &&
        !window.SynapseNavigation.hasUnsavedChanges(form));
    }
    async function refresh(value, message, { form, scroll = [window.scrollX, window.scrollY], key = 'mutation-refresh' } = {}) {
      if (form && !markedSaved.has(form)) {
        lockSavedForm(form);
        markedSaved.add(form);
        window.SynapseNavigation?.markSaved(form);
      }
      let target;
      try {
        if (typeof value !== 'string' || !value.trim()) throw new Error('Missing return address');
        target = new URL(value, location.href);
        if (!/^https?:$/.test(target.protocol) || target.username || target.password || target.origin !== location.origin) {
          target = null;
          throw new Error('Invalid return address');
        }
        if (!canRefresh(form)) throw new Error('Another editor has unsaved changes');
        const regional = await window.SynapseLiveFilters?.refresh(target.href);
        if (regional === false) throw new Error('Region refresh failed');
        // Opted-in workspaces replace only their results; other screens keep the navigation owner.
        if (regional === true || await window.SynapseNavigation.navigate(target.href, { history: 'replace', scroll, fallback: false })) {
          window.SynapseToast?.show(message || 'Saved successfully.', { type: 'success', key });
          return true;
        }
      } catch (_) { /* The write is already confirmed. Never offer to repeat it. */ }
      window.SynapseToast?.show('Saved, but the page could not be refreshed. Do not submit again. Finish any other edits, then retry the page refresh.', {
        type: 'warning', key, duration: 0,
        action: target ? { label: 'Retry refresh', run: () => refresh(target.href, message, { form, scroll, key }) } : undefined
      });
      return false;
    }
    window.SynapseMutations = { canRefresh, refresh };
  }
  document.addEventListener('submit', event => {
    if (committed.has(event.target)) { event.preventDefault(); event.stopImmediatePropagation(); }
  }, true);

  async function closeSaved(record) {
    record.saved = true;
    record.closeRequested = true;
    const hidden = new Promise(resolve => record.root.addEventListener('hidden.bs.modal', resolve, { once: true }));
    record.modal.hide();
    await hidden;
  }
  // Uploads retain their dedicated XHR owner, but share the modal's teardown.
  document.addEventListener('synapse:modal-saved', event => {
    const { form, done } = event.detail;
    if (active?.root.contains(form)) done(closeSaved(active));
  });

  // This includes the loading shell and in-flight writes. A write may commit
  // server-side even if its fetch is aborted, so only X/Cancel can leave here.
  document.addEventListener('synapse:before-navigate', event => {
    if (active) event.preventDefault();
  });

  function initCatalogComboboxes(root) {
    const form = root.querySelector('form[data-inventory-catalog-form]');
    if (!form || form.dataset.comboboxReady === 'true') return;
    form.dataset.comboboxReady = 'true';

    let templates = [];
    try {
      templates = JSON.parse(form.dataset.catalogTemplates || '[]') || [];
    } catch (_) {
      templates = [];
    }

      const unitByDosageForm = {
      tablet: 'tablet',
      'chewable tablet': 'tablet',
      capsule: 'capsule',
      lozenge: 'piece',
      syrup: 'bottle',
      suspension: 'bottle',
      solution: 'bottle',
      drops: 'bottle',
      spray: 'bottle',
      sachet: 'sachet',
      ointment: 'tube',
      cream: 'tube',
      nebule: 'nebule',
      ampoule: 'ampoule',
      vial: 'vial'
    };

    function hideMenu(menu) {
      const toggle = menu?.parentElement?.querySelector('[data-combobox-toggle]');
      menu?.classList.remove('show');
      if (toggle) toggle.setAttribute('aria-expanded', 'false');
    }

    function showMenu(wrap, showAll) {
      const input = wrap.querySelector('[data-combobox-input]');
      const toggle = wrap.querySelector('[data-combobox-toggle]');
      const menu = wrap.querySelector('[data-combobox-menu]');
      if (!input || !toggle || !menu) return;
      closeAllMenus(menu);
      filterMenu(wrap, input.value, showAll);
      menu.classList.add('show');
      toggle.setAttribute('aria-expanded', 'true');
    }

    function closeAllMenus(exceptMenu) {
      form.querySelectorAll('[data-combobox-menu].show').forEach(menu => {
        if (menu === exceptMenu) return;
        hideMenu(menu);
      });
    }

    function updateExistingNotice() {
      const notice = form.querySelector('[data-existing-medicine-notice]');
      if (!notice) return;
      const getVal = name => (form.querySelector(`[name="${name}"]`)?.value || '').trim().toLowerCase();
      const nameVal = getVal('name');
      const genVal = getVal('generic_name');
      const formVal = getVal('dosage_form');
      const strVal = getVal('strength');
      const unitVal = getVal('unit_of_measure');
      const match = templates.find(t =>
        t.existing &&
        String(t.name || '').trim().toLowerCase() === nameVal &&
        String(t.generic_name || '').trim().toLowerCase() === genVal &&
        String(t.dosage_form || '').trim().toLowerCase() === formVal &&
        String(t.strength || '').trim().toLowerCase() === strVal &&
        String(t.unit_of_measure || '').trim().toLowerCase() === unitVal
      );
      if (match) {
        const expInfo = match.next_expiration_date ? ` · Earliest expiry: ${match.next_expiration_date}` : '';
        notice.textContent = `Matches existing catalog item "${match.name}" (Usable: ${match.usable_stock ?? 0} ${match.unit_of_measure}${expInfo}). Enter the new batch lot, expiry date, and opening quantity below to add stock directly to this medicine without creating a duplicate row.`;
        notice.classList.remove('d-none');
      } else {
        notice.textContent = '';
        notice.classList.add('d-none');
      }
    }

    function filterMenu(wrap, rawQuery, showAll) {
      const menu = wrap.querySelector('[data-combobox-menu]');
      const customBtn = menu?.querySelector('[data-combobox-custom]');
      if (!menu) return;
      const query = (rawQuery || '').trim();
      const qLower = query.toLowerCase();
      let exactMatch = false;
      menu.querySelectorAll('[data-combobox-value]').forEach(item => {
        const val = (item.dataset.comboboxValue || '').trim();
        const text = (item.textContent || '').trim().toLowerCase();
        if (val.toLowerCase() === qLower) exactMatch = true;
        const visible = showAll || !qLower || val.toLowerCase().includes(qLower) || text.includes(qLower);
        item.hidden = !visible;
      });
      if (customBtn) {
        if (query && !exactMatch) {
          customBtn.dataset.customValue = query;
          customBtn.textContent = `+ Use "${query}" (auto-saved to dropdown on submit)`;
          customBtn.hidden = false;
        } else {
          customBtn.hidden = true;
        }
      }
    }

    form.querySelectorAll('[data-catalog-combobox]').forEach(wrap => {
      const field = wrap.dataset.catalogCombobox;
      const input = wrap.querySelector('[data-combobox-input]');
      const toggle = wrap.querySelector('[data-combobox-toggle]');
      const menu = wrap.querySelector('[data-combobox-menu]');
      if (!input || !toggle || !menu) return;

      toggle.addEventListener('mousedown', event => {
        // Prevent button from stealing focus from the text input.
        event.preventDefault();
      });

      toggle.addEventListener('click', event => {
        event.preventDefault();
        if (menu.classList.contains('show')) {
          hideMenu(menu);
        } else {
          input.focus();
          showMenu(wrap, true);
        }
      });

      input.addEventListener('click', event => {
        if (!event.isTrusted) return;
        showMenu(wrap, true);
      });

      input.addEventListener('input', event => {
        updateExistingNotice();
        if (!event.isTrusted) return;
        showMenu(wrap, false);
      });

      input.addEventListener('keydown', event => {
        if (event.key === 'ArrowDown' && !menu.classList.contains('show')) {
          showMenu(wrap, true);
        } else if (event.key === 'Escape' || event.key === 'Tab') {
          hideMenu(menu);
        }
      });

      menu.addEventListener('mousedown', event => {
        // Keep focus on the input when clicking a suggestion item so focusout doesn't close before click fires.
        event.preventDefault();
      });

      menu.addEventListener('click', event => {
        const option = event.target.closest('[data-combobox-value], [data-combobox-custom]');
        if (!option) return;
        const chosen = option.hasAttribute('data-combobox-custom')
          ? (option.dataset.customValue || '')
          : (option.dataset.comboboxValue || '');
        const isEdit = Boolean(form.querySelector('[name="version"]'));
        const setFieldValue = (target, val) => {
          if (!target || target.disabled) return;
          target.value = val;
          target.dispatchEvent(new Event('input', { bubbles: true }));
          target.dispatchEvent(new Event('change', { bubbles: true }));
        };
        setFieldValue(input, chosen);
        if (option.hasAttribute('data-template-index')) {
          const tpl = templates[Number(option.dataset.templateIndex)];
          if (tpl) {
            if (!isEdit) {
              ['generic_name', 'category', 'dosage_form', 'strength', 'unit_of_measure'].forEach(key => {
                const target = form.querySelector(`[name="${key}"]`);
                if (target && tpl[key] !== undefined) {
                  setFieldValue(target, tpl[key] || '');
                }
              });
              const reorder = form.querySelector('[name="minimum_stock_level"]');
              if (reorder && (!reorder.value || reorder.value === '0') && tpl.minimum_stock_level) {
                setFieldValue(reorder, String(tpl.minimum_stock_level));
              }
            } else {
              const catTarget = form.querySelector('[name="category"]');
              if (catTarget && !catTarget.value.trim() && tpl.category) {
                setFieldValue(catTarget, tpl.category);
              }
            }
          }
        } else if (field === 'dosage_form' && !isEdit) {
          const unitInput = form.querySelector('[name="unit_of_measure"]');
          const mappedUnit = unitByDosageForm[chosen.toLowerCase()];
          if (unitInput && !unitInput.value.trim() && mappedUnit) {
            setFieldValue(unitInput, mappedUnit);
          }
        }
        closeAllMenus();
        updateExistingNotice();
        input.focus();
      });
    });

    root.addEventListener('pointerdown', event => {
      const activeCombo = event.target.closest('[data-catalog-combobox]');
      const activeMenu = activeCombo?.querySelector('[data-combobox-menu]');
      closeAllMenus(activeMenu || null);
    });
    form.addEventListener('focusin', event => {
      const activeCombo = event.target.closest('[data-catalog-combobox]');
      const activeMenu = activeCombo?.querySelector('[data-combobox-menu]');
      closeAllMenus(activeMenu || null);
    });
    form.addEventListener('submit', () => closeAllMenus());
  }

  function initialize(root) {
    // Direct-route forms were initialized by Alpine's document startup already.
    // Reinitializing x-for templates registers duplicate destructors in Alpine.
    if (window.Alpine && root.dataset.modalDirect !== 'true') Alpine.mutateDom(() => Alpine.initTree(root));
    window.BalaySelect?.init(root);
    window.BalayDatepicker?.init(root);
    window.BalayDateTimePicker?.init(root);
    window.BalayDateRangePicker?.init(root);
    window.SynapseCarouselForm?.init(root);
    window.SynapseAnnouncementEditor?.init(root);
    initCatalogComboboxes(root);
  }
  function focusField(root) {
    const field = root.querySelector('.modal-body input:not([type="hidden"]):not([type="file"]):not(:disabled), .modal-body textarea, .modal-body .bd-select-toggle');
    (field || root.querySelector('[data-app-modal-close]'))?.focus({ preventScroll: true });
  }
  function error(root, message) {
    const box = root.querySelector('[data-modal-error]');
    box.textContent = message;
    box.classList.remove('d-none');
    box.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  }
  function separateActions(root) {
    const content = root.querySelector('.modal-content');
    const actions = content?.querySelector('.modal-body .form-actions');
    if (!actions) return;
    const form = actions.closest('form');
    if (form) {
      if (!form.id) form.id = 'appModalEditor';
      actions.querySelectorAll('button, input, select, textarea').forEach(control => {
        if (!control.hasAttribute('form')) control.setAttribute('form', form.id);
      });
    }
    // Retain the original reactive scope when moving outside an x-data subtree.
    window.Alpine?.addScopeToNode(actions, {}, actions.parentElement);
    const footer = document.createElement('div');
    footer.className = 'modal-footer';
    actions.classList.add('modal-footer-actions');
    const move = () => { footer.append(actions); content.append(footer); };
    if (window.Alpine) Alpine.mutateDom(move); else move();
  }
  function busy(root) { return root.dataset.modalPaging === 'true' || Boolean(root.querySelector('form[aria-busy="true"]')); }
  function updateCsrf(csrf) {
    if (!csrf) return;
    if (window.SynapseCsrf) { window.SynapseCsrf.sync(csrf); return; }
    document.querySelectorAll('input[type="hidden"]').forEach(input => {
      if (input.name === csrf.name) input.value = csrf.hash;
    });
    const meta = document.querySelector('meta[name="csrf-token"]');
    if (meta) meta.content = csrf.hash;
  }
  function attach(root, opener) {
    const record = { root, opener, controller: new AbortController(), pageSequence: 0, editVersion: 0, dirty: false, styleSlot: null };
    active = record;
    for (const type of ['input', 'change']) root.addEventListener(type, event => {
      if (event.target.isContentEditable || event.target.form?.method.toLowerCase() === 'post') {
        record.dirty = true;
        ++record.editVersion;
      }
    });
    const modal = bootstrap.Modal.getOrCreateInstance(root, { backdrop: 'static', keyboard: false });
    record.modal = modal;
    root.addEventListener('keydown', event => {
      if (event.key !== 'Tab') return;
      const fields = [...root.querySelectorAll('a[href], button, input, select, textarea, [tabindex]')]
        .filter(field => field.tabIndex >= 0 && !field.matches(':disabled') && field.getClientRects().length &&
          getComputedStyle(field).visibility !== 'hidden');
      if (!fields.length) { event.preventDefault(); root.focus(); return; }
      const first = fields[0], last = fields[fields.length - 1];
      // Trap the boundary explicitly: tabbing after a body-end dialog can move
      // focus into browser chrome without firing Bootstrap's focusin handler.
      if ((event.shiftKey && document.activeElement === first) ||
          (!event.shiftKey && document.activeElement === last) || document.activeElement === root) {
        event.preventDefault();
        (event.shiftKey ? last : first).focus();
      }
    });
    root.addEventListener('shown.bs.modal', () => {
      if (record.closeRequested) modal.hide(); else focusField(root);
    });
    root.addEventListener('hide.bs.modal', event => {
      // Do not imply that an in-flight write was cancelled when it may commit.
      if (busy(root)) event.preventDefault();
      else if (record.closeRequested) record.controller.abort();
    });
    root.addEventListener('hidden.bs.modal', () => {
      record.controller.abort();
      clearModalStyles(record);
      window.SynapseCarouselForm?.destroy(root);
      window.SynapseAnnouncementEditor?.destroy(root);
      window.BalayDateRangePicker?.destroy(root);
      window.BalaySelect?.destroy(root);
      if (window.Alpine) Alpine.mutateDom(() => Alpine.destroyTree(root));
      modal.dispose();
      root.remove(); // Datepicker's lifecycle observer disposes its removed fields.
      if (active === record) active = null;
      if (!record.saved && root.dataset.modalDirect === 'true') location.assign(root.dataset.returnUrl);
      else if (opener?.isConnected) {
        const target = opener.getClientRects().length ? opener : opener.closest('.user-dropdown')?.querySelector('.user-trigger');
        target?.focus({ preventScroll: true });
      }
    }, { once: true });
    initialize(root);
    separateActions(root);
    modal.show(opener);
    return record;
  }
  function loadingRoot() {
    const root = document.createElement('div');
    root.className = 'modal fade';
    root.id = 'appFormModal';
    root.tabIndex = -1;
    root.setAttribute('aria-labelledby', 'appFormModalTitle');
    root.innerHTML = '<div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable"><div class="modal-content">' +
      '<div class="modal-header"><h5 id="appFormModalTitle" class="modal-title fs-6 fw-bold"><span class="app-loading-label visually-hidden">Loading form…</span></h5>' +
      '<button type="button" class="btn-close" aria-label="Close" data-app-modal-close></button></div>' +
      '<div class="modal-body"><div class="alert alert-danger d-none" role="alert" data-modal-error></div>' +
      '<div data-modal-loading><p role="status"><span class="app-loading-spinner" aria-hidden="true"></span><span class="app-loading-label visually-hidden">Loading form…</span></p>' +
      '</div></div>' +
      '<div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-app-modal-close>Cancel</button></div></div></div>';
    document.body.appendChild(root);
    return root;
  }
  async function open(link) {
    if (active || document.body.classList.contains('is-navigating')) return;
    const url = new URL(link.href, location.href);
    if (url.origin !== location.origin) { location.assign(url); return; }
    url.searchParams.set('fragment', '1');
    const record = attach(loadingRoot(), link);
    record.pageUrl = new URL(url); record.pageUrl.searchParams.delete('fragment'); record.pageUrl.hash = '';
    record.sourceOwner = link.closest('[data-refresh-owner]')?.dataset.refreshOwner
      || (document.querySelectorAll('#main [data-refresh-owner]').length === 1
        ? document.querySelector('#main [data-refresh-owner]').dataset.refreshOwner : null);
    let timedOut = false, styles = null;
    const timeout = window.setTimeout(() => { timedOut = true; record.controller.abort(); }, 20000);
    try {
      const response = await fetch(url, { credentials: 'same-origin', signal: record.controller.signal,
        headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' } });
      window.SynapseCsrf?.fromResponse(response);
      if (!response.ok || response.redirected || !/\btext\/html\b/i.test(response.headers.get('Content-Type') || '')) {
        throw new Error('Unable to open the form. Check your access or sign in again.');
      }
      const html = await response.text();
      if (active !== record || record.closeRequested || record.controller.signal.aborted) return;
      const doc = new DOMParser().parseFromString(html, 'text/html');
      const source = doc.querySelector('[data-app-form-modal]');
      if (!source?.querySelector('.modal-content .modal-body')) throw new Error('The form response could not be loaded.');
      const sourceContent = source.querySelector('.modal-content');
      if (sourceContent.querySelector('iframe, object, embed, base, link, style, [data-modal-styles]')) {
        throw new Error('The form response could not be loaded.');
      }
      // Strip scripts while detached; no fetched script is ever inserted or run.
      const incoming = document.importNode(sourceContent, true);
      incoming.querySelectorAll('script').forEach(script => script.remove());
      styles = await stageModalStyles(doc, response.url || url.href, record.controller.signal);
      if (active !== record || record.closeRequested || record.controller.signal.aborted) return;
      const target = record.root.querySelector('.modal-content');
      const insert = () => {
        commitModalStyles(record, styles);
        target.replaceChildren(...Array.from(incoming.childNodes));
        if (window.Alpine) Alpine.initTree(target);
      };
      if (window.Alpine) Alpine.mutateDom(insert); else insert();
      separateActions(record.root);
      record.root.dataset.returnUrl = source.dataset.returnUrl;
      const dialog = record.root.querySelector('.modal-dialog');
      for (const size of ['modal-lg', 'modal-xl']) dialog.classList.toggle(size, source.querySelector('.modal-dialog').classList.contains(size));
      window.BalaySelect?.init(record.root);
      window.BalayDatepicker?.init(record.root);
      window.BalayDateTimePicker?.init(record.root);
      window.BalayDateRangePicker?.init(record.root);
      window.SynapseCarouselForm?.init(record.root);
      window.SynapseAnnouncementEditor?.init(record.root);
      initCatalogComboboxes(record.root);
      if (record.root.classList.contains('show')) focusField(record.root);
    } catch (failure) {
      if (active === record && !record.closeRequested && (failure.name !== 'AbortError' || timedOut)) {
        clearModalStyles(record);
        record.root.querySelector('[data-modal-loading]')?.remove();
        error(record.root, timedOut ? 'Loading the form timed out. Close the dialog and try again.' : failure.message);
      }
    } finally {
      clearTimeout(timeout);
      styles?.dispose();
    }
  }

  async function pageModal(link) {
    const record = active;
    if (!record || busy(record.root)) return;
    let url;
    try { url = new URL(link.href, location.href); } catch (_) { return; }
    if (url.origin !== location.origin || url.username || url.password || !record.pageUrl || url.pathname !== record.pageUrl.pathname) return;
    const params = new Set();
    record.root.querySelectorAll('[data-table-pagination]').forEach(meta => {
      for (const name of [meta.dataset.pageParam, meta.dataset.perPageParam]) {
        if (name && /^[a-z][a-z0-9_]{0,63}$/.test(name)) params.add(name);
      }
    });
    for (const name of new Set([...record.pageUrl.searchParams.keys(), ...url.searchParams.keys()])) {
      if (!params.has(name) && name !== 'fragment' && JSON.stringify(url.searchParams.getAll(name)) !== JSON.stringify(record.pageUrl.searchParams.getAll(name))) return;
    }
    if (record.dirty || window.SynapseNavigation?.hasUnsavedChanges(null, { within: [record.root] })) {
      const approved = await window.SynapseConfirm?.confirm({ title: 'Unsaved changes',
        message: 'Changing history pages will discard your unsaved edits in this dialog. Continue?',
        confirmLabel: 'Discard and change page', cancelLabel: 'Keep edits', tone: 'warning' });
      if (!approved || active !== record || busy(record.root)) return;
    }
    const approvedEdits = record.editVersion;
    const token = ++record.pageSequence;
    const controller = new AbortController();
    const abort = () => controller.abort();
    record.controller.signal.addEventListener('abort', abort, { once: true });
    let timedOut = false, styles = null;
    const timeout = setTimeout(() => { timedOut = true; controller.abort(); }, 20000);
    url.searchParams.set('fragment', '1');
    record.root.dataset.modalPaging = 'true';
    const content = record.root.querySelector('.modal-content');
    content.inert = true;
    const finish = window.SynapseLoading?.begin(content, { label: 'Loading history…' }) || (() => {});
    try {
      const response = await fetch(url.href, { credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal: controller.signal,
        headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' } });
      window.SynapseCsrf?.fromResponse(response);
      if (!response.ok || response.redirected || !response.headers.get('Content-Type')?.includes('text/html')) throw new Error('Unable to load history. Your current page and edits have been kept.');
      const html = await response.text();
      if (active !== record || token !== record.pageSequence || controller.signal.aborted) return;
      const doc = new DOMParser().parseFromString(html, 'text/html');
      const source = doc.querySelector('[data-app-form-modal]');
      const incoming = source?.querySelector('.modal-content');
      if (!incoming?.querySelector('.modal-body') || incoming.querySelector('script, iframe, object, embed, base, link, style, [data-modal-styles]')) {
        throw new Error('The history response could not be loaded. Your current page has been kept.');
      }
      styles = await stageModalStyles(doc, response.url || url.href, controller.signal);
      if (active !== record || record.closeRequested || token !== record.pageSequence || controller.signal.aborted) return;
      if (record.editVersion !== approvedEdits) throw new Error('Your edits changed while history was loading. Your current page and edits have been kept.');
      finish();
      window.SynapsePageLifecycle?.destroy(content);
      window.BalaySelect?.destroy(content);
      const insert = () => {
        window.Alpine?.destroyTree(content);
        commitModalStyles(record, styles);
        content.replaceChildren(...Array.from(incoming.childNodes, node => document.importNode(node, true)));
        window.Alpine?.initTree(content);
      };
      if (window.Alpine) Alpine.mutateDom(insert); else insert();
      record.root.dataset.returnUrl = source.dataset.returnUrl;
      record.pageUrl = new URL(url); record.pageUrl.searchParams.delete('fragment'); record.pageUrl.hash = '';
      record.dirty = false;
      record.root.querySelectorAll('form').forEach(form => window.SynapseNavigation?.markSaved(form));
      separateActions(record.root);
      window.SynapsePageLifecycle?.init(content);
      initCatalogComboboxes(record.root);
      content.inert = false;
      const heading = record.root.querySelector('[data-table-pagination] [aria-current="page"]');
      if (heading) { heading.tabIndex = -1; heading.focus(); } else focusField(record.root);
    } catch (failure) {
      if (active === record && !record.closeRequested && (failure.name !== 'AbortError' || timedOut)) error(record.root, timedOut
        ? 'Loading history timed out. Your current page and edits have been kept.'
        : failure.message || 'Unable to load history. Your current page has been kept.');
    } finally {
      clearTimeout(timeout);
      styles?.dispose();
      record.controller.signal.removeEventListener('abort', abort);
      finish();
      content.inert = false;
      delete record.root.dataset.modalPaging;
    }
  }

  async function reloadModalAfterSave(record, targetUrl) {
    if (!record || active !== record || record.closeRequested) return false;
    let url;
    try { url = new URL(targetUrl, location.href); } catch (_) { return false; }
    if (url.origin !== location.origin || url.username || url.password) return false;
    url.searchParams.set('fragment', '1');
    const token = ++record.pageSequence;
    const controller = new AbortController();
    const abort = () => controller.abort();
    record.controller.signal.addEventListener('abort', abort, { once: true });
    let timedOut = false, styles = null;
    const timeout = setTimeout(() => { timedOut = true; controller.abort(); }, 20000);
    record.root.dataset.modalPaging = 'true';
    const content = record.root.querySelector('.modal-content');
    content.inert = true;
    const finish = window.SynapseLoading?.begin(content, { label: 'Updating…' }) || (() => {});
    try {
      const response = await fetch(url.href, { credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal: controller.signal,
        headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' } });
      window.SynapseCsrf?.fromResponse(response);
      if (!response.ok || response.redirected || !response.headers.get('Content-Type')?.includes('text/html')) return false;
      const html = await response.text();
      if (active !== record || token !== record.pageSequence || controller.signal.aborted || record.closeRequested) return false;
      const doc = new DOMParser().parseFromString(html, 'text/html');
      const source = doc.querySelector('[data-app-form-modal]');
      const incoming = source?.querySelector('.modal-content');
      if (!incoming?.querySelector('.modal-body') || incoming.querySelector('script, iframe, object, embed, base, link, style, [data-modal-styles]')) {
        return false;
      }
      styles = await stageModalStyles(doc, response.url || url.href, controller.signal);
      if (active !== record || token !== record.pageSequence || controller.signal.aborted || record.closeRequested) return false;
      finish();
      window.SynapsePageLifecycle?.destroy(content);
      window.BalaySelect?.destroy(content);
      const insert = () => {
        window.Alpine?.destroyTree(content);
        commitModalStyles(record, styles);
        content.replaceChildren(...Array.from(incoming.childNodes, node => document.importNode(node, true)));
        window.Alpine?.initTree(content);
      };
      if (window.Alpine) Alpine.mutateDom(insert); else insert();
      record.root.dataset.returnUrl = source.dataset.returnUrl;
      record.pageUrl = new URL(url); record.pageUrl.searchParams.delete('fragment'); record.pageUrl.hash = '';
      record.dirty = false;
      record.root.querySelectorAll('form').forEach(form => window.SynapseNavigation?.markSaved(form));
      separateActions(record.root);
      window.SynapsePageLifecycle?.init(content);
      initCatalogComboboxes(record.root);
      content.inert = false;
      focusField(record.root);
      return true;
    } catch (_) {
      return false;
    } finally {
      clearTimeout(timeout);
      styles?.dispose();
      record.controller.signal.removeEventListener('abort', abort);
      finish();
      content.inert = false;
      delete record.root.dataset.modalPaging;
      if (timedOut) {
        // Timed-out reload falls back to caller's standard navigation refresh.
      }
    }
  }

  // Read-only detail dialogs may explicitly link to a different modal route.
  // Ordinary navigation remains blocked, especially during an in-flight write.
  document.addEventListener('click', event => {
    const pageLink = event.target.closest('a[data-app-modal-page]');
    if (pageLink && active?.root.contains(pageLink) && event.button === 0 &&
        !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey) {
      event.preventDefault();
      void pageModal(pageLink);
      return;
    }
    const route = event.target.closest('a[data-app-modal-route]');
    if (route && active?.root.contains(route) && event.button === 0 &&
        !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey) {
      event.preventDefault();
      const url = new URL(route.href, location.href);
      if (!busy(active.root) && url.origin === location.origin) location.assign(url.href);
      return;
    }
    const close = event.target.closest('[data-app-modal-close]');
    if (close && active?.root.contains(close)) {
      event.preventDefault();
      if (!busy(active.root)) {
        active.closeRequested = true;
        active.controller.abort();
        active.modal.hide();
      }
      return;
    }
    const link = event.target.closest('a[data-app-modal-open]');
    if (!link || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    open(link);
  });

  document.addEventListener('submit', async event => {
    const form = event.target;
    if (!active || !form.matches('form[data-modal-submit]') || form.id === 'slideForm' || !active.root.contains(form)) return;
    event.preventDefault();
    const record = active;
    if (busy(record.root)) return;
    const mutations = window.SynapseMutations;

    const data = new FormData(form);
    if (event.submitter?.name) data.append(event.submitter.name, event.submitter.value);
    const controls = Array.from(form.elements).filter(control => 'disabled' in control);
    const disabled = controls.map(control => control.disabled);
    const inert = form.inert;
    let saved = false;
    const finish = window.SynapseLoading?.begin(form, { label: 'Saving…', button: event.submitter }) || (() => {});
    form.setAttribute('aria-busy', 'true');
    form.inert = true;
    controls.forEach(control => { control.disabled = true; });
    record.root.querySelector('[data-modal-error]').classList.add('d-none');
    const actionUrl = form.getAttribute('action') || window.location.href;
    try {
      const response = await fetch(actionUrl, { method: 'POST', body: data, credentials: 'same-origin',
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...window.SynapseCsrf?.headers(), ...(mutations ? { 'X-Synapse-Feedback': 'toast' } : {}),
          ...(record.sourceOwner ? { 'X-Synapse-Refresh-Owner': record.sourceOwner } : {}) } });
      window.SynapseCsrf?.fromResponse(response);
      const payload = await response.json();
      updateCsrf(payload.csrf);
      if (response.ok && payload.success === true) {
        saved = true;
        committed.add(form);
        finish();
        form.removeAttribute('aria-busy');
        const destination = new URL(payload.redirect, location.href);
        const regional = window.SynapseRefreshRegions?.descriptor(payload.refresh, payload.redirect);
        const mountedOwner = regional?.mode === 'regions' && document.querySelector('[data-refresh-owner="' + CSS.escape(regional.owner) + '"]');
        const stayInModal = Boolean(
          mutations
          && !mountedOwner
          && record.pageUrl
          && destination.origin === location.origin
          && destination.pathname === record.pageUrl.pathname
        );
        if (stayInModal) {
          window.SynapseNavigation?.markSaved(form);
          const reloaded = await reloadModalAfterSave(record, destination);
          if (reloaded) {
            window.SynapseToast?.show(payload.message || 'Saved successfully.', { type: 'success' });
            return;
          }
        }
        lockSavedForm(form);
        await closeSaved(record);
        const workspace = document.querySelector('[data-live-filters][data-mutation-refresh]');
        const scoped = workspace && new URL(workspace.dataset.filterUrl, location.href);
        const returnUrl = mountedOwner && !payload.refresh.url ? location.href
          : scoped && destination.origin === scoped.origin && destination.pathname === scoped.pathname ? location.href : payload.redirect;
        if (mutations) await mutations.refresh(returnUrl, payload.message, { form, descriptor: payload.refresh });
        else location.assign(payload.redirect);
      } else {
        error(record.root, payload.message || 'The form could not be saved.');
      }
    } catch (_) {
      error(record.root, 'The save response could not be received. Check your connection or sign-in session.');
    } finally {
      if (!saved) {
        finish();
        form.removeAttribute('aria-busy');
        controls.forEach((control, i) => { control.disabled = disabled[i]; });
        form.inert = inert;
      }
    }
  });

  // A secondary confirmation removes Bootstrap's document focus trap on hide.
  // Keep the still-open form contained without depending on Bootstrap internals.
  document.addEventListener('focusin', event => {
    if (!active?.root.classList.contains('show') || active.root.inert || active.root.contains(event.target)) return;
    if ([...document.querySelectorAll('.modal.show')].some(root => root !== active.root)) return;
    active.root.focus({ preventScroll: true });
  });

  function start(event) {
    const scope = event?.detail?.root || document;
    const direct = scope.querySelector('[data-app-form-modal][data-modal-direct]');
    if (direct && !active) {
      const record = attach(direct, null);
      record.pageUrl = new URL(location.href); record.pageUrl.searchParams.delete('fragment'); record.pageUrl.hash = '';
    }
  }
  document.addEventListener('synapse:page-load', start);
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start, { once: true });
  else start();
})();
