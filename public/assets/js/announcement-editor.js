(() => {
  'use strict';

  if (window.SynapseAnnouncementEditor) return;

  const instances = new WeakMap();
  const MAX_LEN = 10000;

  function hasHtmlTags(value) {
    return /<\s*\/?\s*(?:p|br|strong|b|em|i|u|s|ul|ol|li|h[1-6]|blockquote|a)\b/i.test(value || '');
  }

  function sanitizeQuillHtml(quill) {
    const text = (quill.getText() || '').replace(/\n+$/, '').trim();
    if (text === '') {
      return '';
    }
    // Quill 2 uses <ol><li data-list="bullet">...</li></ol> internally; convert to semantic <ul> / <ol>.
    const raw = quill.getSemanticHTML ? quill.getSemanticHTML() : quill.root.innerHTML;
    return raw.trim();
  }

  function mountEditor(textarea) {
    if (!(textarea instanceof HTMLTextAreaElement)) return;
    if (instances.has(textarea) || typeof window.Quill !== 'function') return;

    const maxLen = Number(textarea.getAttribute('maxlength')) || MAX_LEN;

    const shell = document.createElement('div');
    shell.className = 'synapse-quill-shell';

    const editorHost = document.createElement('div');
    editorHost.className = 'synapse-quill-editor';
    shell.appendChild(editorHost);

    const metaRow = document.createElement('div');
    metaRow.className = 'd-flex justify-content-between align-items-center mt-1';
    const hint = document.createElement('small');
    hint.className = 'text-muted';
    hint.textContent = 'Supports headings, bold, italic, underline, lists, and links.';
    const counter = document.createElement('small');
    counter.className = 'text-muted font-monospace';
    metaRow.append(hint, counter);

    textarea.insertAdjacentElement('afterend', shell);
    shell.insertAdjacentElement('afterend', metaRow);
    textarea.classList.add('d-none');
    textarea.removeAttribute('required');

    const quill = new window.Quill(editorHost, {
      theme: 'snow',
      placeholder: 'Write your campus announcement here...',
      formats: ['header', 'bold', 'italic', 'underline', 'strike', 'list', 'blockquote', 'link'],
      modules: {
        toolbar: [
          [{ header: [3, 4, false] }],
          ['bold', 'italic', 'underline', 'strike'],
          [{ list: 'bullet' }, { list: 'ordered' }],
          ['blockquote', 'link'],
          ['clean'],
        ],
      },
    });

    // Load existing draft content cleanly (rich HTML or legacy plain text)
    const initialValue = textarea.value || '';
    if (initialValue.trim() !== '') {
      if (hasHtmlTags(initialValue)) {
        quill.clipboard.dangerouslyPasteHTML(initialValue);
      } else {
        quill.setText(initialValue);
      }
    }

    const sync = () => {
      const html = sanitizeQuillHtml(quill);
      textarea.value = html;
      const len = html.length;
      counter.textContent = `${len.toLocaleString()} / ${maxLen.toLocaleString()}`;
      counter.classList.toggle('text-danger', len > maxLen);
      textarea.setCustomValidity(
        html === ''
          ? 'Please enter announcement content.'
          : (len > maxLen ? `Announcement content exceeds ${maxLen.toLocaleString()} characters.` : '')
      );
    };

    quill.on('text-change', sync);
    sync();

    const form = textarea.closest('form');
    const onSubmit = (event) => {
      sync();
      if (textarea.value === '' || textarea.value.length > maxLen) {
        event.preventDefault();
        event.stopImmediatePropagation();
        shell.classList.add('is-invalid');
        quill.focus();
      } else {
        shell.classList.remove('is-invalid');
      }
    };
    form?.addEventListener('submit', onSubmit, true);

    // Focus Quill when clicking the associated <label for="...">
    const label = textarea.id ? document.querySelector(`label[for="${CSS.escape(textarea.id)}"]`) : null;
    const onLabelClick = (event) => {
      event.preventDefault();
      quill.focus();
    };
    label?.addEventListener('click', onLabelClick);

    instances.set(textarea, {
      quill,
      shell,
      metaRow,
      destroy() {
        form?.removeEventListener('submit', onSubmit, true);
        label?.removeEventListener('click', onLabelClick);
        shell.remove();
        metaRow.remove();
        textarea.classList.remove('d-none');
        textarea.setAttribute('required', 'required');
        instances.delete(textarea);
      },
    });
  }

  function init(root) {
    const scope = root || document;
    const targets = scope.matches?.('textarea[data-announcement-editor]')
      ? [scope]
      : Array.from(scope.querySelectorAll('textarea[data-announcement-editor]'));
    targets.forEach(mountEditor);
  }

  function destroy(root) {
    const scope = root || document;
    const targets = scope.matches?.('textarea[data-announcement-editor]')
      ? [scope]
      : Array.from(scope.querySelectorAll('textarea[data-announcement-editor]'));
    targets.forEach((ta) => instances.get(ta)?.destroy());
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => init(document));
  } else {
    init(document);
  }
  document.addEventListener('synapse:page-load', (event) => init(event.detail?.root || document));

  window.SynapseAnnouncementEditor = { init, destroy };
})();
