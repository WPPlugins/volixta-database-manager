(() => {
  'use strict';

  const modes = ['immersive', 'focus', 'standard'];
  const body = document.body;
  const navLoader = document.getElementById('vdb-setup-nav-loader');
  const navTitle = document.getElementById('vdb-setup-nav-title');
  let navigating = false;

  function applyMode(mode) {
    if (!modes.includes(mode)) return;
    modes.forEach(item => body.classList.remove(`vdb-setup-mode-${item}`));
    body.classList.add(`vdb-setup-mode-${mode}`);
  }

  function showNavigationFeedback(label) {
    if (!navLoader) return;
    if (navTitle) navTitle.textContent = label || 'Loading…';
    navLoader.hidden = false;
    body.classList.add('vdb-setup-is-navigating');
    requestAnimationFrame(() => navLoader.classList.add('is-visible'));
  }

  function setControlBusy(control, label) {
    if (!control || control.classList.contains('is-loading')) return;
    control.classList.add('is-loading', 'is-clicked');
    control.setAttribute('aria-busy', 'true');
    control.setAttribute('aria-disabled', 'true');
    control.dataset.originalHtml = control.innerHTML;

    if (control.classList.contains('vdb-setup-button') || control.classList.contains('vdb-setup-skip-button')) {
      const visibleLabel = label || control.textContent.trim();
      control.innerHTML = `<i class="vdb-setup-button-spinner" aria-hidden="true"></i><span>${escapeHtml(visibleLabel)}</span>`;
    }
  }

  function escapeHtml(value) {
    return String(value).replace(/[&<>'"]/g, char => ({
      '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#039;', '"': '&quot;'
    }[char]));
  }

  document.querySelectorAll('input[name="volixta_dbm_interface_mode"]').forEach(input => {
    input.addEventListener('change', () => {
      if (input.checked) applyMode(input.value);
    });
  });

  document.querySelectorAll('.vdb-setup-card form, .vdb-setup-skip-form').forEach(form => {
    form.addEventListener('submit', event => {
      const submitter = event.submitter || form.querySelector('[type="submit"]');
      if (!submitter) return;

      event.preventDefault();
      if (navigating) return;

      navigating = true;
      const label = submitter.dataset.loadingLabel || (
        submitter.value === 'skip' ? 'Skipping setup…' :
        submitter.value === 'complete' ? 'Opening Volixta Database…' :
        'Saving your choices…'
      );

      // Native form.submit() does not include the clicked submit button. Preserve
      // its action explicitly before delaying navigation for visible feedback.
      if (submitter.name) {
        const actionInput = document.createElement('input');
        actionInput.type = 'hidden';
        actionInput.name = submitter.name;
        actionInput.value = submitter.value || '';
        form.appendChild(actionInput);
      }

      setControlBusy(submitter, label);
      showNavigationFeedback(label);
      window.setTimeout(() => HTMLFormElement.prototype.submit.call(form), 90);
    });
  });

  document.querySelectorAll('[data-setup-nav]').forEach(link => {
    link.addEventListener('click', event => {
      if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
      const href = link.getAttribute('href');
      if (!href || href.startsWith('#')) return;
      if (navigating) {
        event.preventDefault();
        return;
      }

      event.preventDefault();
      navigating = true;
      const label = link.dataset.loadingLabel || 'Loading…';
      link.classList.add('is-clicked', 'is-loading');
      link.setAttribute('aria-busy', 'true');
      link.setAttribute('aria-disabled', 'true');
      showNavigationFeedback(label);
      window.setTimeout(() => { window.location.href = href; }, 90);
    });
  });
})();
