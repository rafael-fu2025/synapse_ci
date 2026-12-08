/** Small delegated helpers for the team task editor, loaded with the app layout. */
(function () {
  'use strict';
  if (window.SynapseTeamTaskForm) return;

  document.addEventListener('click', event => {
    const button = event.target.closest('[data-assign-to-me]');
    if (!button) return;
    event.preventDefault();
    const select = document.querySelector(button.dataset.target || '');
    if (!select) return;
    const value = button.dataset.value || '';
    if (![...select.options].some(option => option.value === value)) return;
    select.value = value;
    select.dispatchEvent(new Event('change', { bubbles: true }));
    select.focus({ preventScroll: true });
  });

  window.SynapseTeamTaskForm = { ready: true };
})();
