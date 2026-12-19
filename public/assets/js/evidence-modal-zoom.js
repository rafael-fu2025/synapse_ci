(() => {
  'use strict';

  if (window.SynapseEvidenceZoom) return;

  const MIN_ZOOM = 0.5;
  const MAX_ZOOM = 4.0;
  const STEP = 0.25;

  function clamp(value) {
    return Math.round(Math.min(MAX_ZOOM, Math.max(MIN_ZOOM, value)) * 100) / 100;
  }

  function currentZoom(modal) {
    const parsed = parseFloat(modal.dataset.evidenceZoom || '1');
    return Number.isFinite(parsed) ? parsed : 1;
  }

  function fitBaseSize(modal, img) {
    const viewport = modal.querySelector('[data-evidence-zoom-viewport]');
    if (!viewport || !img || !img.naturalWidth || !img.naturalHeight) return null;
    const style = window.getComputedStyle(viewport);
    const padX = (parseFloat(style.paddingLeft) || 0) + (parseFloat(style.paddingRight) || 0);
    const padY = (parseFloat(style.paddingTop) || 0) + (parseFloat(style.paddingBottom) || 0);
    const availW = Math.max(120, viewport.clientWidth - padX);
    const availH = Math.max(120, viewport.clientHeight - padY);
    const scale = Math.min(1, availW / img.naturalWidth, availH / img.naturalHeight);
    return {
      width: Math.max(1, Math.round(img.naturalWidth * scale)),
      height: Math.max(1, Math.round(img.naturalHeight * scale)),
    };
  }

  function applyZoom(modal, nextZoom) {
    const viewport = modal.querySelector('[data-evidence-zoom-viewport]');
    const img = modal.querySelector('[data-evidence-zoom-img]');
    if (!viewport || !img) return;

    const prevScrollW = Math.max(1, viewport.scrollWidth);
    const prevScrollH = Math.max(1, viewport.scrollHeight);
    const centerRatioX = (viewport.scrollLeft + viewport.clientWidth / 2) / prevScrollW;
    const centerRatioY = (viewport.scrollTop + viewport.clientHeight / 2) / prevScrollH;

    const zoom = clamp(nextZoom);
    modal.dataset.evidenceZoom = String(zoom);

    const base = fitBaseSize(modal, img);
    if (base) {
      const targetW = Math.max(1, Math.round(base.width * zoom));
      const targetH = Math.max(1, Math.round(base.height * zoom));
      img.style.width = `${targetW}px`;
      img.style.height = `${targetH}px`;
      img.style.maxWidth = 'none';
      img.style.maxHeight = 'none';
    }

    const canPan = viewport.scrollWidth > viewport.clientWidth + 1 || viewport.scrollHeight > viewport.clientHeight + 1;
    viewport.dataset.canPan = canPan ? '1' : '0';
    viewport.style.cursor = canPan ? 'grab' : 'default';
    viewport.style.touchAction = canPan ? 'none' : 'auto';
    img.style.cursor = canPan ? 'grab' : 'zoom-in';

    if (zoom <= 1) {
      viewport.scrollLeft = 0;
      viewport.scrollTop = 0;
    } else {
      viewport.scrollLeft = Math.max(0, Math.round(centerRatioX * viewport.scrollWidth - viewport.clientWidth / 2));
      viewport.scrollTop = Math.max(0, Math.round(centerRatioY * viewport.scrollHeight - viewport.clientHeight / 2));
    }

    const label = modal.querySelector('[data-evidence-zoom-label]');
    if (label) label.textContent = `${Math.round(zoom * 100)}%`;

    const outBtn = modal.querySelector('[data-evidence-zoom-action="out"]');
    const inBtn = modal.querySelector('[data-evidence-zoom-action="in"]');
    const resetBtn = modal.querySelector('[data-evidence-zoom-action="reset"]');
    if (outBtn) outBtn.disabled = zoom <= MIN_ZOOM;
    if (inBtn) inBtn.disabled = zoom >= MAX_ZOOM;
    if (resetBtn) resetBtn.disabled = zoom === 1;
  }

  // Toolbar button clicks
  document.addEventListener('click', (event) => {
    const target = event.target instanceof Element ? event.target : event.target?.parentElement;
    if (!target) return;
    const btn = target.closest('[data-evidence-zoom-action]');
    if (!btn) return;
    const modal = btn.closest('[data-evidence-modal]');
    if (!modal) return;
    const action = btn.getAttribute('data-evidence-zoom-action');
    const cur = currentZoom(modal);
    if (action === 'in') applyZoom(modal, cur + STEP);
    else if (action === 'out') applyZoom(modal, cur - STEP);
    else if (action === 'reset') applyZoom(modal, 1);
  });

  // Double-click image to toggle 100% <-> 200% (leaves press-and-drag cleanly for panning)
  document.addEventListener('dblclick', (event) => {
    const target = event.target instanceof Element ? event.target : null;
    const img = target?.closest?.('[data-evidence-zoom-img]');
    if (!img) return;
    const modal = img.closest('[data-evidence-modal]');
    if (!modal) return;
    applyZoom(modal, currentZoom(modal) > 1 ? 1 : 2);
  });

  // Pointer drag / press-and-hold panning inside the fixed viewport
  let dragState = null;

  document.addEventListener('pointerdown', (event) => {
    if (event.button !== 0 && event.pointerType === 'mouse') return;
    const target = event.target instanceof Element ? event.target : null;
    const viewport = target?.closest?.('[data-evidence-zoom-viewport]');
    if (!viewport || viewport.dataset.canPan !== '1') return;
    if (target.closest('button, a, iframe')) return;

    event.preventDefault();
    dragState = {
      viewport,
      pointerId: event.pointerId,
      startX: event.clientX,
      startY: event.clientY,
      startScrollLeft: viewport.scrollLeft,
      startScrollTop: viewport.scrollTop,
    };
    viewport.style.cursor = 'grabbing';
    const img = viewport.querySelector('[data-evidence-zoom-img]');
    if (img) img.style.cursor = 'grabbing';
    try {
      viewport.setPointerCapture(event.pointerId);
    } catch {
      // Ignore capture errors on synthetic events.
    }
  });

  document.addEventListener('pointermove', (event) => {
    if (!dragState || event.pointerId !== dragState.pointerId) return;
    event.preventDefault();
    const dx = event.clientX - dragState.startX;
    const dy = event.clientY - dragState.startY;
    dragState.viewport.scrollLeft = dragState.startScrollLeft - dx;
    dragState.viewport.scrollTop = dragState.startScrollTop - dy;
  });

  function endDrag(event) {
    if (!dragState || (event && event.pointerId !== dragState.pointerId)) return;
    const { viewport, pointerId } = dragState;
    dragState = null;
    const canPan = viewport.dataset.canPan === '1';
    viewport.style.cursor = canPan ? 'grab' : 'default';
    const img = viewport.querySelector('[data-evidence-zoom-img]');
    if (img) img.style.cursor = canPan ? 'grab' : 'zoom-in';
    try {
      if (viewport.hasPointerCapture?.(pointerId)) {
        viewport.releasePointerCapture(pointerId);
      }
    } catch {
      // Ignore capture release errors.
    }
  }

  document.addEventListener('pointerup', endDrag);
  document.addEventListener('pointercancel', endDrag);

  // Ctrl/Cmd + Wheel zoom inside viewport
  document.addEventListener('wheel', (event) => {
    const target = event.target instanceof Element ? event.target : null;
    const viewport = target?.closest?.('[data-evidence-zoom-viewport]');
    if (!viewport) return;
    const modal = viewport.closest('[data-evidence-modal]');
    if (!modal || !modal.querySelector('[data-evidence-zoom-img]')) return;
    if (!event.ctrlKey && !event.metaKey) return;
    event.preventDefault();
    const delta = event.deltaY < 0 ? STEP : -STEP;
    applyZoom(modal, currentZoom(modal) + delta);
  }, { passive: false });

  function resetModalZoom(modal) {
    const img = modal.querySelector('[data-evidence-zoom-img]');
    if (!img) return;
    if (img.complete && img.naturalWidth > 0) {
      applyZoom(modal, 1);
    } else {
      img.addEventListener('load', () => applyZoom(modal, 1), { once: true });
    }
  }

  document.addEventListener('shown.bs.modal', (event) => {
    const modal = event.target instanceof Element && event.target.matches('[data-evidence-modal]')
      ? event.target
      : null;
    if (modal) resetModalZoom(modal);
  });

  document.addEventListener('hidden.bs.modal', (event) => {
    const modal = event.target instanceof Element && event.target.matches('[data-evidence-modal]')
      ? event.target
      : null;
    if (modal) {
      endDrag(null);
      modal.dataset.evidenceZoom = '1';
      const label = modal.querySelector('[data-evidence-zoom-label]');
      if (label) label.textContent = '100%';
    }
  });

  window.SynapseEvidenceZoom = { applyZoom };
})();
