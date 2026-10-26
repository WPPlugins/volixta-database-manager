(() => {
  'use strict';

  const cfg = window.VolixtaDBM || {};
  const app = document.getElementById('vdb-app');
  const notice = document.getElementById('vdb-notice');
  const modal = document.getElementById('vdb-modal');
  const modalContent = document.getElementById('vdb-modal-content');
  const globalSearch = document.getElementById('vdb-global-search');
  const searchResults = document.getElementById('vdb-search-results');
  const navigationLoader = document.getElementById('vdb-navigation-loader');
  const navigationLoaderTitle = document.getElementById('vdb-navigation-loader-title');

  const state = {
    tables: [],
    selectedTable: '',
    records: null,
    recordsPage: 1,
    rowSearch: '',
    filters: [],
    orderBy: '',
    order: 'ASC',
    tableGroup: 'all',
    optionsPage: 1,
    optionsSearch: '',
    optionsScope: 'name',
    optionsAutoload: 'all',
    maintenance: null,
    maintenanceSearch: '',
    maintenanceFilter: 'all',
    maintenanceNotes: [],
    cleanup: null,
    cleanupSettings: null,
  };

  const $ = (selector, root = document) => root.querySelector(selector);
  const $$ = (selector, root = document) => Array.from(root.querySelectorAll(selector));
  const interfaceModes = ['immersive', 'focus', 'standard'];

  function syncFullscreenFix(mode) {
    // All three themes share one full-width canvas.
    document.documentElement.classList.add('volixta-dbm-fullscreen');
  }

  function applyInterfaceMode(mode, { announce = false } = {}) {
    if (!interfaceModes.includes(mode)) return;
    interfaceModes.forEach(item => document.body.classList.remove(`vdb-mode-${item}`));
    document.body.classList.add(`vdb-mode-${mode}`);
    cfg.interfaceMode = mode;
    syncFullscreenFix(mode);

    const status = document.getElementById('vdb-interface-preview-status');
    if (status) {
      const label = mode.charAt(0).toUpperCase() + mode.slice(1);
      status.innerHTML = `<strong>Previewing ${esc(label)}</strong><span>Save settings to keep this design.</span>`;
      status.dataset.mode = mode;
    }
    if (announce) {
      document.dispatchEvent(new CustomEvent('volixta:interface-preview', { detail: { mode } }));
    }
  }

  function bindInterfacePreview() {
    const radios = $$('input[name="volixta_dbm_interface_mode"]');
    if (!radios.length) return;
    radios.forEach(input => input.addEventListener('change', () => {
      if (input.checked) applyInterfaceMode(input.value, { announce: true });
    }));

    const form = radios[0]?.closest('form');
    form?.addEventListener('submit', () => {
      const checked = $('input[name="volixta_dbm_interface_mode"]:checked', form);
      if (checked) applyInterfaceMode(checked.value);
      showNavigationLoader('Saving settings…');
    });
  }

  function esc(value) {
    return String(value ?? '')
      .replaceAll('&', '&amp;')
      .replaceAll('<', '&lt;')
      .replaceAll('>', '&gt;')
      .replaceAll('"', '&quot;')
      .replaceAll("'", '&#039;');
  }

  function attr(value) {
    return esc(value).replaceAll('`', '&#096;');
  }

  function number(value) {
    return new Intl.NumberFormat().format(Number(value || 0));
  }

  function bytes(value) {
    let n = Number(value || 0);
    if (!Number.isFinite(n) || n <= 0) return '0 B';
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    let i = 0;
    while (n >= 1024 && i < units.length - 1) { n /= 1024; i += 1; }
    return `${n >= 10 || i === 0 ? n.toFixed(i === 0 ? 0 : 1) : n.toFixed(2)} ${units[i]}`;
  }

  function debounce(fn, delay = 250) {
    let timer;
    return (...args) => {
      clearTimeout(timer);
      timer = setTimeout(() => fn(...args), delay);
    };
  }

  function clickLabel(element) {
    const explicit = String(element?.dataset?.loadingLabel || '').trim();
    if (explicit) return explicit;
    const strong = element?.querySelector?.('strong')?.textContent?.trim();
    if (strong) return strong;
    const text = String(element?.textContent || '').replace(/\s+/g, ' ').trim();
    return text.length > 52 ? `${text.slice(0, 49)}…` : (text || 'page');
  }

  function showNavigationLoader(label = 'Loading…') {
    if (!navigationLoader) return;
    if (navigationLoaderTitle) navigationLoaderTitle.textContent = label;
    navigationLoader.hidden = false;
    document.body.classList.add('vdb-is-navigating');
    requestAnimationFrame(() => navigationLoader.classList.add('is-visible'));
  }

  function markClick(element) {
    if (!element) return;
    element.classList.remove('is-clicked');
    void element.offsetWidth;
    element.classList.add('is-clicked');
    window.setTimeout(() => element.classList.remove('is-clicked'), 420);
  }

  async function withBusy(button, label, task) {
    if (!button || button.disabled) return task();
    const original = button.innerHTML;
    const originalDisabled = button.disabled;
    button.disabled = true;
    button.classList.add('is-busy');
    button.setAttribute('aria-busy', 'true');
    if (label) button.innerHTML = `<span class="vdb-button-spinner" aria-hidden="true"></span><span>${esc(label)}</span>`;
    try {
      return await task();
    } finally {
      if (button.isConnected) {
        button.disabled = originalDisabled;
        button.classList.remove('is-busy');
        button.removeAttribute('aria-busy');
        button.innerHTML = original;
      }
    }
  }

  async function api(path, options = {}) {
    const response = await fetch(`${cfg.restRoot}${path}`, {
      credentials: 'same-origin',
      ...options,
      headers: {
        'X-WP-Nonce': cfg.nonce,
        ...(options.body ? { 'Content-Type': 'application/json' } : {}),
        ...(options.headers || {}),
      },
    });
    let data = null;
    try { data = await response.json(); } catch (e) { data = null; }
    if (!response.ok) {
      throw new Error(data?.message || `Request failed (${response.status})`);
    }
    return data;
  }

  function showNotice(message, type = 'success') {
    notice.className = `vdb-notice is-${type}`;
    notice.textContent = message;
    notice.hidden = false;
    window.clearTimeout(showNotice.timer);
    showNotice.timer = window.setTimeout(() => { notice.hidden = true; }, 4500);
  }

  function loading(message = 'Loading…') {
    app.innerHTML = `<div class="vdb-loading"><span></span><p>${esc(message)}</p></div>`;
  }

  function empty(title, body) {
    return `<div class="vdb-empty"><div class="vdb-empty-icon"><svg viewBox="0 0 24 24"><ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v7c0 1.7 3.6 3 8 3s8-1.3 8-3V5M4 12v7c0 1.7 3.6 3 8 3s8-1.3 8-3v-7"/></svg></div><h3>${esc(title)}</h3><p>${esc(body)}</p></div>`;
  }

  function openModal(html) {
    modalContent.innerHTML = html;
    modal.hidden = false;
    document.body.classList.add('vdb-modal-open');
    requestAnimationFrame(() => $('.vdb-modal-dialog', modal)?.classList.add('is-open'));
  }

  function closeModal() {
    $('.vdb-modal-dialog', modal)?.classList.remove('is-open');
    window.setTimeout(() => {
      modal.hidden = true;
      modalContent.innerHTML = '';
      document.body.classList.remove('vdb-modal-open');
    }, 120);
  }

  modal?.addEventListener('click', (event) => {
    if (event.target.closest('[data-close-modal]')) closeModal();
  });

  document.addEventListener('click', (event) => {
    const clickable = event.target.closest('button, a[href]');
    if (clickable && !clickable.disabled) markClick(clickable);

    const link = event.target.closest('.vdb-wrap a[href]');
    if (!link || link.dataset.noLoading === 'true') return;
    if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    if (link.target && link.target !== '_self') return;
    if (link.hasAttribute('download')) return;

    let target;
    try { target = new URL(link.href, window.location.href); } catch (error) { return; }
    if (!['http:', 'https:'].includes(target.protocol) || target.origin !== window.location.origin) return;
    if (target.href === window.location.href) {
      event.preventDefault();
      return;
    }
    if (target.pathname === window.location.pathname && target.search === window.location.search && target.hash) return;

    event.preventDefault();
    const label = clickLabel(link);
    showNavigationLoader(label === 'Back to WordPress' ? 'Returning to WordPress…' : `Opening ${label}…`);
    link.classList.add('is-navigating');
    window.setTimeout(() => { window.location.assign(target.href); }, 70);
  });

  window.addEventListener('pageshow', () => {
    document.body.classList.remove('vdb-is-navigating');
    if (navigationLoader) {
      navigationLoader.classList.remove('is-visible');
      navigationLoader.hidden = true;
    }
    $$('.is-navigating').forEach(item => item.classList.remove('is-navigating'));
  });

  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && modal && !modal.hidden) closeModal();
  });

  function pageLink(view, params = {}) {
    const base = cfg.urls?.[view] || '#';
    const url = new URL(base, window.location.origin);
    Object.entries(params).forEach(([key, value]) => url.searchParams.set(key, value));
    return url.toString();
  }

  const staticSearch = [
    { label: 'Database overview', desc: 'Database size and largest tables', view: 'overview', keywords: 'overview database size health' },
    { label: 'Table explorer', desc: 'Browse tables and edit eligible WordPress content or custom rows', view: 'tables', keywords: 'tables rows filters edit records' },
    { label: 'Options Explorer', desc: 'Find, edit or delete wp_options entries', view: 'options', keywords: 'options wp_options autoload settings search delete' },
    { label: 'Database Cleanup', desc: 'Preview and remove stale WordPress data', view: 'cleanup', keywords: 'cleanup revisions transients spam trash orphan metadata' },
    { label: 'Table Optimization', desc: 'Analyze overhead and optimize database tables safely', view: 'tools', keywords: 'tools optimize analyze maintenance overhead tables' },
    { label: 'Settings', desc: 'Interface design and workspace preferences', view: 'settings', keywords: 'settings interface immersive focus standard design rows wizard' },
    { label: 'Volixta Ecosystem', desc: 'Discover Volixta analytics, security, support, task management and booking plugins', view: 'ecosystem', keywords: 'ecosystem volixta plugins analytics security headers support tickets helpdesk task manager kanban booking' },
  ];

  const runGlobalSearch = debounce(async () => {
    const query = globalSearch.value.trim();
    if (query.length < 2) {
      searchResults.hidden = true;
      searchResults.innerHTML = '';
      return;
    }
    searchResults.hidden = false;
    searchResults.innerHTML = '<div class="vdb-search-loading">Searching…</div>';
    try {
      const data = await api(`/search?q=${encodeURIComponent(query)}`);
      const q = query.toLowerCase();
      const sections = staticSearch.filter(item => `${item.label} ${item.desc} ${item.keywords}`.toLowerCase().includes(q));
      const sectionHtml = sections.map(item => `<a class="vdb-search-item" href="${attr(pageLink(item.view))}"><span class="vdb-search-type">Section</span><strong>${esc(item.label)}</strong><small>${esc(item.desc)}</small></a>`).join('');
      const tableHtml = (data.tables || []).map(table => `<a class="vdb-search-item" href="${attr(pageLink('tables', { table }))}"><span class="vdb-search-type">Table</span><strong>${esc(table)}</strong><small>Open table explorer</small></a>`).join('');
      const optionHtml = (data.options || []).map(option => `<a class="vdb-search-item" href="${attr(pageLink('options', { search: option.name }))}"><span class="vdb-search-type">Option</span><strong>${esc(option.name)}</strong><small>${option.autoloaded ? 'Autoloaded · ' : ''}${esc(bytes(option.value_bytes))}</small></a>`).join('');
      const content = `${sectionHtml}${tableHtml}${optionHtml}`;
      searchResults.innerHTML = content || '<div class="vdb-search-empty">No table, option or tool found.</div>';
    } catch (error) {
      searchResults.innerHTML = `<div class="vdb-search-empty">${esc(error.message)}</div>`;
    }
  }, 220);

  globalSearch?.addEventListener('input', runGlobalSearch);
  globalSearch?.addEventListener('focus', () => { if (globalSearch.value.trim().length >= 2) runGlobalSearch(); });
  document.addEventListener('click', (event) => {
    if (!event.target.closest('.vdb-global-search-wrap')) searchResults.hidden = true;
  });
  document.addEventListener('keydown', (event) => {
    if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') {
      event.preventDefault();
      globalSearch?.focus();
      globalSearch?.select();
    }
  });

  async function initOverview() {
    loading('Reading database summary…');
    try {
      const data = await api('/overview');
      const top = (data.tables || []).slice(0, 8);
      app.innerHTML = `
        <section class="vdb-metrics">
          ${metric('Database size', bytes(data.size_bytes), `${esc(data.database)} · ${number(data.table_count)} tables`, 'database')}
          ${metric('Estimated rows', number(data.rows_estimate), 'Approximate row count across base tables', 'rows')}
          ${metric('Autoload size', bytes(data.autoload_bytes), 'Options loaded on most WordPress requests', 'bolt', data.autoload_bytes > 800000 ? 'warn' : '')}
          ${metric('Reported free space', bytes(data.free_bytes), data.free_bytes ? 'Storage-engine signal; inspect Optimization before acting' : 'No notable free space reported', 'spark')}
        </section>
        <section class="vdb-grid-two">
          <div class="vdb-panel">
            <div class="vdb-panel-head"><div><span class="vdb-eyebrow">Storage</span><h2>Largest tables</h2><p>Tables currently using the most database space.</p></div><a class="vdb-button is-ghost" href="${attr(cfg.urls.tables)}">Open explorer</a></div>
            <div class="vdb-table-scroll"><table class="vdb-data-table"><thead><tr><th>Table</th><th>Rows</th><th>Data</th><th>Indexes</th><th>Total</th></tr></thead><tbody>
              ${top.map(row => `<tr><td><a class="vdb-table-name" href="${attr(pageLink('tables', { table: row.name }))}">${esc(row.name)}</a><small>${esc(row.engine || '—')} · ${esc(row.collation || '—')}</small></td><td>${number(row.rows)}</td><td>${bytes(row.data_bytes)}</td><td>${bytes(row.index_bytes)}</td><td><strong>${bytes(row.size_bytes)}</strong></td></tr>`).join('')}
            </tbody></table></div>
          </div>
          <div class="vdb-stack">
            <div class="vdb-panel vdb-health-card">
              <div class="vdb-panel-head"><div><span class="vdb-eyebrow">Quick access</span><h2>Find anything faster</h2><p>Use the global search to jump directly to a table, WordPress option or database tool.</p></div></div>
              <div class="vdb-shortcuts"><button class="vdb-shortcut" data-focus-global><kbd>⌘ K</kbd><span><strong>Global search</strong><small>Tables, options and maintenance tools</small></span></button><a class="vdb-shortcut" href="${attr(cfg.urls.options)}"><span class="vdb-shortcut-icon">⌕</span><span><strong>Options Explorer</strong><small>Search, edit or delete wp_options</small></span></a><a class="vdb-shortcut" href="${attr(cfg.urls.cleanup)}"><span class="vdb-shortcut-icon">⌫</span><span><strong>Cleanup</strong><small>Revisions, transients, trash and orphan data</small></span></a><a class="vdb-shortcut" href="${attr(cfg.urls.tools)}"><span class="vdb-shortcut-icon">↻</span><span><strong>Optimization</strong><small>Analyze and optimize physical tables</small></span></a></div>
            </div>
            <div class="vdb-panel vdb-safety-card"><div class="vdb-safety-icon">✓</div><div><span class="vdb-eyebrow">Safety model</span><h2>Destructive actions stay explicit</h2><p>Selected WordPress content tables use WordPress APIs for editing and deletion. Critical system tables stay protected. All row changes require explicit confirmation and a primary key; no arbitrary SQL console is exposed.</p></div></div>
          </div>
        </section>`;
      $('[data-focus-global]', app)?.addEventListener('click', () => globalSearch?.focus());
    } catch (error) {
      app.innerHTML = empty('Could not read the database', error.message);
    }
  }

  function metric(label, value, detail, icon, tone = '') {
    const icons = {
      database: '<ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v7c0 1.7 3.6 3 8 3s8-1.3 8-3V5M4 12v7c0 1.7 3.6 3 8 3s8-1.3 8-3v-7"/>',
      rows: '<path d="M5 6h14M5 12h14M5 18h14"/><circle cx="3" cy="6" r=".8"/><circle cx="3" cy="12" r=".8"/><circle cx="3" cy="18" r=".8"/>',
      bolt: '<path d="m13 2-8 12h7l-1 8 8-12h-7l1-8Z"/>',
      spark: '<path d="M12 3v4M12 17v4M3 12h4M17 12h4M5.6 5.6l2.8 2.8M15.6 15.6l2.8 2.8M18.4 5.6l-2.8 2.8M8.4 15.6l-2.8 2.8"/>',
    };
    return `<div class="vdb-metric ${tone ? `is-${tone}` : ''}"><div class="vdb-metric-top"><span>${esc(label)}</span><i><svg viewBox="0 0 24 24">${icons[icon] || ''}</svg></i></div><strong>${esc(value)}</strong><small>${esc(detail)}</small></div>`;
  }

  async function fetchTables() {
    if (state.tables.length) return state.tables;
    state.tables = await api('/tables');
    return state.tables;
  }

  function initTablesShell() {
    app.innerHTML = `
      <div class="vdb-table-workspace">
        <aside class="vdb-table-browser">
          <div class="vdb-table-browser-head"><div><span class="vdb-eyebrow">Database</span><h2>Tables <b id="vdb-table-count">0</b></h2></div></div>
          <label class="vdb-input-with-icon"><svg viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg><input id="vdb-table-search" type="search" placeholder="Filter tables…" autocomplete="off"></label>
          <div class="vdb-table-groups"><button class="is-active" data-table-group="all">All</button><button data-table-group="core">Core</button><button data-table-group="custom">Plugins</button></div>
          <div id="vdb-table-list" class="vdb-table-list"><div class="vdb-mini-loading">Loading tables…</div></div>
        </aside>
        <section class="vdb-records-panel">
          <div id="vdb-records-root">${empty('Select a table', 'Choose a table from the left to browse its rows and schema.')}</div>
        </section>
      </div>`;
  }

  async function initTables() {
    initTablesShell();
    try {
      const tables = await fetchTables();
      $('#vdb-table-count').textContent = number(tables.length);
      const requested = new URLSearchParams(window.location.search).get('table');
      state.selectedTable = requested && tables.some(t => t.name === requested) ? requested : (tables[0]?.name || '');
      renderTableList('');
      $('#vdb-table-search')?.addEventListener('input', event => renderTableList(event.target.value));
      $$('.vdb-table-groups [data-table-group]').forEach(button => button.addEventListener('click', () => {
        state.tableGroup = button.dataset.tableGroup;
        $$('.vdb-table-groups [data-table-group]').forEach(item => item.classList.toggle('is-active', item === button));
        renderTableList($('#vdb-table-search').value);
      }));
      $('#vdb-table-list')?.addEventListener('click', event => {
        const button = event.target.closest('[data-table]');
        if (!button) return;
        state.selectedTable = button.dataset.table;
        state.recordsPage = 1;
        state.filters = [];
        state.rowSearch = '';
        state.orderBy = '';
        renderTableList($('#vdb-table-search').value);
        loadRecords();
        const url = new URL(window.location.href);
        url.searchParams.set('table', state.selectedTable);
        history.replaceState(null, '', url);
      });
      if (state.selectedTable) await loadRecords();
    } catch (error) {
      $('#vdb-table-list').innerHTML = `<div class="vdb-search-empty">${esc(error.message)}</div>`;
    }
  }

  function renderTableList(query = '') {
    const root = $('#vdb-table-list');
    const needle = query.trim().toLowerCase();
    const rows = state.tables.filter(table => {
      const matchesText = !needle || table.name.toLowerCase().includes(needle);
      const matchesGroup = state.tableGroup === 'all' || table.kind === state.tableGroup;
      return matchesText && matchesGroup;
    });
    root.innerHTML = rows.map(table => `<button class="vdb-table-list-item ${state.selectedTable === table.name ? 'is-active' : ''}" data-table="${attr(table.name)}"><span><strong>${esc(table.name)}</strong><small>${table.kind === 'core' ? 'WordPress core' : 'Plugin / custom'} · ${number(table.rows)} rows</small></span><b>${esc(bytes(table.size_bytes))}</b></button>`).join('') || '<div class="vdb-search-empty">No matching table.</div>';
  }

  function hiddenKey(table) { return `volixta_dbm_hidden_${table}`; }
  function getHiddenColumns(table) {
    try { return JSON.parse(localStorage.getItem(hiddenKey(table)) || '[]'); } catch (e) { return []; }
  }
  function setHiddenColumns(table, columns) {
    localStorage.setItem(hiddenKey(table), JSON.stringify(columns));
  }

  async function loadRecords() {
    const root = $('#vdb-records-root');
    root.innerHTML = '<div class="vdb-loading is-inline"><span></span><p>Loading records…</p></div>';
    try {
      const params = new URLSearchParams({
        table: state.selectedTable,
        page: String(state.recordsPage),
        per_page: String(cfg.rowsPerPage || 50),
        search: state.rowSearch,
        filters: JSON.stringify(state.filters),
        order_by: state.orderBy,
        order: state.order,
      });
      state.records = await api(`/records?${params.toString()}`);
      renderRecords();
    } catch (error) {
      root.innerHTML = empty('Could not load this table', error.message);
    }
  }

  function renderRecords() {
    const data = state.records;
    const root = $('#vdb-records-root');
    const hidden = getHiddenColumns(data.table);
    const visibleColumns = data.columns.filter(column => !hidden.includes(column.name));
    const hasPrimary = Array.isArray(data.primary_key) && data.primary_key.length > 0;
    const mutation = data.mutation || {};
    const canUpdate = mutation.can_update !== undefined ? !!mutation.can_update : hasPrimary;
    const canDelete = mutation.can_delete !== undefined ? !!mutation.can_delete : hasPrimary;
    const canMutate = canUpdate || canDelete;
    const readOnlyReason = mutation.reason || (!hasPrimary ? 'This table has no reliable primary key.' : 'This table is read-only.');
    const mutationDetail = canMutate
      ? ` · Primary key: ${esc(data.primary_key.join(', '))}`
      : ` · Read-only: ${esc(readOnlyReason)}`;
    const optionsShortcut = mutation.recommended_view === 'options'
      ? `<a class="vdb-button is-ghost" href="${attr(cfg.urls.options)}">Open Options Explorer</a>`
      : '';
    const start = data.total ? ((data.page - 1) * data.per_page) + 1 : 0;
    const end = Math.min(data.page * data.per_page, data.total);

    root.innerHTML = `
      <div class="vdb-records-head">
        <div class="vdb-records-title"><div><span class="vdb-eyebrow">Selected table</span><h2>${esc(data.table)}</h2><p>${number(data.total)} matching rows · ${number(data.columns.length)} columns${mutationDetail}</p></div></div>
        <div class="vdb-records-actions">${optionsShortcut}<button class="vdb-button is-ghost" id="vdb-columns-btn">Columns</button><button class="vdb-button is-ghost" id="vdb-filters-btn">Filters${state.filters.length ? ` <b>${state.filters.length}</b>` : ''}</button><button class="vdb-icon-button" id="vdb-refresh-records" title="Refresh"><svg viewBox="0 0 24 24"><path d="M20 11a8 8 0 1 0 2 5M20 4v7h-7"/></svg></button></div>
      </div>
      <div class="vdb-records-toolbar">
        <label class="vdb-input-with-icon is-wide"><svg viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg><input id="vdb-row-search" type="search" placeholder="Search text columns in this table…" value="${attr(state.rowSearch)}"></label>
        <button class="vdb-button is-primary" id="vdb-row-search-btn">Search</button>
        ${state.rowSearch || state.filters.length ? '<button class="vdb-button is-ghost" id="vdb-clear-query">Clear</button>' : ''}
      </div>
      <div id="vdb-filter-panel" class="vdb-filter-panel" hidden></div>
      <div class="vdb-table-scroll vdb-records-scroll">
        <table class="vdb-data-table is-records"><thead><tr>${visibleColumns.map(column => `<th><button class="vdb-sort-button ${state.orderBy === column.name ? 'is-active' : ''}" data-sort="${attr(column.name)}"><span>${esc(column.name)}</span>${state.orderBy === column.name ? `<b>${state.order === 'ASC' ? '↑' : '↓'}</b>` : ''}</button><small>${esc(column.type)}</small></th>`).join('')}${canMutate ? '<th class="vdb-actions-col">Actions</th>' : ''}</tr></thead><tbody>
          ${data.rows.length ? data.rows.map((row, index) => `<tr>${visibleColumns.map(column => `<td>${cell(row[column.name], column)}</td>`).join('')}${canMutate ? `<td class="vdb-row-actions">${data.protected_rows?.[index] ? '<span class="vdb-readonly-badge" title="Protected configuration or metadata">Protected</span>' : `${canUpdate ? `<button class="vdb-action-btn" data-edit-row="${index}" title="Edit">Edit</button>` : ''}<button class="vdb-action-btn" data-copy-row="${index}" title="Copy JSON">Copy</button>${canDelete ? `<button class="vdb-action-btn is-danger" data-delete-row="${index}" title="Delete">Delete</button>` : ''}`}</td>` : ''}</tr>`).join('') : `<tr><td colspan="${visibleColumns.length + (canMutate ? 1 : 0)}"><div class="vdb-table-empty">No rows match the current query.</div></td></tr>`}
        </tbody></table>
      </div>
      <div class="vdb-pagination"><span>Showing ${number(start)}–${number(end)} of ${number(data.total)}</span><div><button class="vdb-icon-button" id="vdb-prev-page" ${data.page <= 1 ? 'disabled' : ''}>←</button><span>Page <strong>${number(data.page)}</strong> of ${number(data.pages)}</span><button class="vdb-icon-button" id="vdb-next-page" ${data.page >= data.pages ? 'disabled' : ''}>→</button></div></div>`;

    bindRecords();
  }

  function cell(value, column) {
    if (value === null) return '<span class="vdb-null">NULL</span>';
    const text = String(value);
    if (text === '') return '<span class="vdb-empty-value">EMPTY</span>';
    const short = text.length > 180 ? `${text.slice(0, 180)}…` : text;
    return `<span class="vdb-cell-value" title="${attr(text.slice(0, 1000))}">${esc(short)}</span>`;
  }

  function bindRecords() {
    $('#vdb-refresh-records')?.addEventListener('click', event => withBusy(event.currentTarget, '', loadRecords));
    $('#vdb-row-search-btn')?.addEventListener('click', event => withBusy(event.currentTarget, 'Searching…', async () => {
      state.rowSearch = $('#vdb-row-search').value.trim();
      state.recordsPage = 1;
      await loadRecords();
    }));
    $('#vdb-row-search')?.addEventListener('keydown', event => {
      if (event.key === 'Enter') $('#vdb-row-search-btn').click();
    });
    $('#vdb-clear-query')?.addEventListener('click', () => {
      state.rowSearch = '';
      state.filters = [];
      state.recordsPage = 1;
      loadRecords();
    });
    $('#vdb-prev-page')?.addEventListener('click', event => withBusy(event.currentTarget, '', async () => { state.recordsPage -= 1; await loadRecords(); }));
    $('#vdb-next-page')?.addEventListener('click', event => withBusy(event.currentTarget, '', async () => { state.recordsPage += 1; await loadRecords(); }));
    $$('.vdb-sort-button', $('#vdb-records-root')).forEach(button => button.addEventListener('click', () => {
      if (state.orderBy === button.dataset.sort) state.order = state.order === 'ASC' ? 'DESC' : 'ASC';
      else { state.orderBy = button.dataset.sort; state.order = 'ASC'; }
      state.recordsPage = 1;
      loadRecords();
    }));
    $('#vdb-filters-btn')?.addEventListener('click', toggleFilters);
    $('#vdb-columns-btn')?.addEventListener('click', openColumnsModal);
    $$('[data-edit-row]').forEach(button => button.addEventListener('click', () => openEditRow(Number(button.dataset.editRow))));
    $$('[data-delete-row]').forEach(button => button.addEventListener('click', () => deleteRow(Number(button.dataset.deleteRow))));
    $$('[data-copy-row]').forEach(button => button.addEventListener('click', async () => {
      const row = state.records.rows[Number(button.dataset.copyRow)];
      try { await navigator.clipboard.writeText(JSON.stringify(row, null, 2)); showNotice('Row copied as JSON.'); }
      catch (e) { showNotice('Could not copy the row.', 'error'); }
    }));
  }

  function toggleFilters() {
    const panel = $('#vdb-filter-panel');
    if (!panel.hidden) { panel.hidden = true; return; }
    panel.hidden = false;
    renderFiltersPanel();
  }

  const operators = [
    ['=', 'Equals'], ['!=', 'Not equal'], ['LIKE', 'Contains'], ['NOT LIKE', 'Does not contain'],
    ['>', 'Greater than'], ['>=', 'Greater or equal'], ['<', 'Less than'], ['<=', 'Less or equal'],
    ['IN', 'In list'], ['NOT IN', 'Not in list'], ['BETWEEN', 'Between'], ['NOT BETWEEN', 'Not between'],
    ['IS NULL', 'Is NULL'], ['IS NOT NULL', 'Is not NULL'],
  ];

  function filterRow(filter = {}) {
    return `<div class="vdb-filter-row"><select class="vdb-filter-column">${state.records.columns.map(column => `<option value="${attr(column.name)}" ${filter.column === column.name ? 'selected' : ''}>${esc(column.name)}</option>`).join('')}</select><select class="vdb-filter-operator">${operators.map(([value, label]) => `<option value="${attr(value)}" ${filter.operator === value ? 'selected' : ''}>${esc(label)}</option>`).join('')}</select><input class="vdb-filter-value" type="text" value="${attr(filter.value ?? '')}" placeholder="Value; comma for lists/ranges"><button class="vdb-icon-button is-danger" data-remove-filter title="Remove">×</button></div>`;
  }

  function renderFiltersPanel() {
    const panel = $('#vdb-filter-panel');
    panel.innerHTML = `<div class="vdb-filter-head"><div><strong>Row filters</strong><small>All filters are combined with AND.</small></div><button class="vdb-button is-ghost" id="vdb-add-filter">+ Add filter</button></div><div id="vdb-filter-rows">${state.filters.length ? state.filters.map(filterRow).join('') : filterRow()}</div><div class="vdb-filter-footer"><button class="vdb-button is-ghost" id="vdb-reset-filters">Reset</button><button class="vdb-button is-primary" id="vdb-apply-filters">Apply filters</button></div>`;
    const rows = $('#vdb-filter-rows');
    $('#vdb-add-filter')?.addEventListener('click', () => rows.insertAdjacentHTML('beforeend', filterRow()));
    rows.addEventListener('click', event => {
      const button = event.target.closest('[data-remove-filter]');
      if (button) button.closest('.vdb-filter-row')?.remove();
    });
    $('#vdb-reset-filters')?.addEventListener('click', () => { state.filters = []; state.recordsPage = 1; loadRecords(); });
    $('#vdb-apply-filters')?.addEventListener('click', () => {
      state.filters = $$('.vdb-filter-row', rows).map(row => ({
        column: $('.vdb-filter-column', row).value,
        operator: $('.vdb-filter-operator', row).value,
        value: $('.vdb-filter-value', row).value,
      }));
      state.recordsPage = 1;
      loadRecords();
    });
  }

  function openColumnsModal() {
    const hidden = getHiddenColumns(state.records.table);
    openModal(`<div class="vdb-modal-head"><div><span class="vdb-eyebrow">Table preferences</span><h2>Visible columns</h2><p>${esc(state.records.table)}</p></div><button class="vdb-modal-close" data-close-modal>×</button></div><div class="vdb-modal-body"><div class="vdb-column-list">${state.records.columns.map(column => `<label><input type="checkbox" value="${attr(column.name)}" ${hidden.includes(column.name) ? '' : 'checked'}><span><strong>${esc(column.name)}</strong><small>${esc(column.type)}</small></span></label>`).join('')}</div></div><div class="vdb-modal-footer"><button class="vdb-button is-ghost" data-close-modal>Cancel</button><button class="vdb-button is-primary" id="vdb-save-columns">Save columns</button></div>`);
    $('#vdb-save-columns', modal)?.addEventListener('click', () => {
      const visible = $$('input[type="checkbox"]:checked', modalContent).map(input => input.value);
      const newHidden = state.records.columns.map(c => c.name).filter(name => !visible.includes(name));
      setHiddenColumns(state.records.table, newHidden);
      closeModal();
      renderRecords();
    });
  }

  function rowWhere(row) {
    const where = {};
    state.records.primary_key.forEach(key => { where[key] = row[key]; });
    return where;
  }

  function openEditRow(index) {
    const row = state.records.rows[index];
    const table = state.records.table;
    const editable = state.records.mutation?.editable_columns || [];
    const coreNote = state.records.mutation?.core_content
      ? '<div class="vdb-form-note is-warn"><strong>WordPress content</strong><span>This will update live WordPress data through its APIs. Back up your site before significant changes.</span></div>'
      : '';
    openModal(`<div class="vdb-modal-head"><div><span class="vdb-eyebrow">Edit row</span><h2>${esc(table)}</h2><p>Primary key: ${esc(state.records.primary_key.map(key => `${key}=${row[key]}`).join(' · '))}</p></div><button class="vdb-modal-close" data-close-modal>×</button></div><div class="vdb-modal-body">${coreNote}<div class="vdb-edit-grid">${state.records.columns.map(column => {
      const writable = editable.includes(column.name) && row[column.name] !== '[Protected]';
      const isNull = row[column.name] === null;
      const nullControl = column.nullable && writable ? `<label class="vdb-null-toggle"><input type="checkbox" data-null-field="${attr(column.name)}" ${isNull ? 'checked' : ''}> NULL</label>` : '';
      return `<label><span><strong>${esc(column.name)}</strong><small>${esc(column.type)}${column.key === 'PRI' ? ' · PRIMARY' : ''}${writable ? '' : ' · PROTECTED'}</small>${nullControl}</span><textarea data-field="${attr(column.name)}" rows="${String(row[column.name] ?? '').length > 140 ? 5 : 2}" ${(!writable || isNull) ? 'disabled' : ''}>${esc(row[column.name] ?? '')}</textarea></label>`;
    }).join('')}</div><div class="vdb-form-note">Only changed, editable fields will be saved. Primary keys and protected columns cannot be changed.</div><label class="vdb-option-editor"><span>Type the exact table name <strong>${esc(table)}</strong> to confirm saving</span><input id="vdb-row-confirm-name" type="text" autocomplete="off" spellcheck="false"></label></div><div class="vdb-modal-footer"><button class="vdb-button is-ghost" data-close-modal>Cancel</button><button class="vdb-button is-primary" id="vdb-save-row" disabled>Save changes</button></div>`);
    $$('[data-null-field]', modalContent).forEach(toggle => toggle.addEventListener('change', () => {
      const field = $(`[data-field="${CSS.escape(toggle.dataset.nullField)}"]`, modalContent);
      if (field) field.disabled = toggle.checked;
    }));
    const confirmInput = $('#vdb-row-confirm-name', modal);
    const saveButton = $('#vdb-save-row', modal);
    confirmInput?.addEventListener('input', () => { saveButton.disabled = confirmInput.value !== table; });
    saveButton?.addEventListener('click', async event => {
      const button = event.currentTarget;
      const data = {};
      $$('[data-field]', modalContent).forEach(field => {
        const key = field.dataset.field;
        if (!editable.includes(key) || row[key] === '[Protected]') return;
        const nullToggle = $(`[data-null-field="${CSS.escape(key)}"]`, modalContent);
        const value = nullToggle?.checked ? null : field.value;
        if (value !== row[key]) data[key] = value;
      });
      if (!Object.keys(data).length) { showNotice('No changes to save.', 'error'); return; }
      button.disabled = true;
      button.textContent = 'Saving…';
      try {
        await api('/row/update', { method: 'POST', body: JSON.stringify({ table, data, where: rowWhere(row), confirmation: confirmInput.value }) });
        closeModal();
        showNotice('Row updated successfully.');
        await loadRecords();
      } catch (error) {
        button.disabled = false;
        button.textContent = 'Save changes';
        showNotice(error.message, 'error');
      }
    });
  }

  function deleteRow(index) {
    const row = state.records.rows[index];
    const table = state.records.table;
    const identity = state.records.primary_key.map(key => `${key}=${row[key]}`).join(', ');
    const caution = state.records.mutation?.core_content
      ? '<div class="vdb-form-note is-warn"><strong>WordPress content</strong><span>Permanent deletion may also remove related WordPress content and metadata. Media attachments must be deleted in the Media Library.</span></div>'
      : '';
    openModal(`<div class="vdb-modal-head"><div><span class="vdb-eyebrow">Delete row</span><h2>${esc(table)}</h2><p>${esc(identity)}</p></div><button class="vdb-modal-close" data-close-modal>×</button></div><div class="vdb-modal-body">${caution}<div class="vdb-danger-box"><strong>Permanent deletion</strong><p>This action cannot be undone. Back up important data first.</p></div><label class="vdb-option-editor"><span>Type the exact table name <strong>${esc(table)}</strong> to confirm deletion</span><input id="vdb-row-delete-confirm-name" type="text" autocomplete="off" spellcheck="false"></label></div><div class="vdb-modal-footer"><button class="vdb-button is-ghost" data-close-modal>Cancel</button><button class="vdb-button is-danger" id="vdb-row-delete-confirm" disabled>Delete row</button></div>`);
    const confirmInput = $('#vdb-row-delete-confirm-name', modal);
    const confirmButton = $('#vdb-row-delete-confirm', modal);
    confirmInput?.addEventListener('input', () => { confirmButton.disabled = confirmInput.value !== table; });
    confirmButton?.addEventListener('click', async () => {
      confirmButton.disabled = true;
      confirmButton.textContent = 'Deleting…';
      try {
        await api('/row/delete', { method: 'POST', body: JSON.stringify({ table, where: rowWhere(row), confirmation: confirmInput.value }) });
        closeModal();
        showNotice('Row deleted.');
        if (state.records.rows.length === 1 && state.recordsPage > 1) state.recordsPage -= 1;
        await loadRecords();
      } catch (error) {
        confirmButton.disabled = false;
        confirmButton.textContent = 'Delete row';
        showNotice(error.message, 'error');
      }
    });
  }

  async function initOptions() {
    const params = new URLSearchParams(window.location.search);
    state.optionsSearch = params.get('search') || '';
    app.innerHTML = `
      <section class="vdb-panel vdb-options-panel">
        <div class="vdb-panel-head"><div><span class="vdb-eyebrow">wp_options</span><h2>Options Explorer</h2><p>Browse and manage WordPress and plugin options. Connector credentials and sensitive identifiers stay protected.</p></div><span class="vdb-readonly-badge">Connector credentials protected</span></div>
        <div class="vdb-options-toolbar">
          <label class="vdb-input-with-icon is-flex"><svg viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg><input id="vdb-options-search" type="search" value="${attr(state.optionsSearch)}" placeholder="Search options…" autocomplete="off"></label>
          <select id="vdb-options-scope"><option value="name">Option name</option><option value="value">Option value</option><option value="all">Name or value</option></select>
          <select id="vdb-options-autoload"><option value="all">All autoload states</option><option value="on">Autoloaded</option><option value="off">Not autoloaded</option></select>
          <button class="vdb-button is-primary" id="vdb-options-search-btn">Search</button>
        </div>
        <div id="vdb-options-root"><div class="vdb-loading is-inline"><span></span><p>Loading options…</p></div></div>
      </section>`;
    if (!['name', 'value', 'all'].includes(state.optionsScope)) state.optionsScope = 'name';
    $('#vdb-options-scope').value = state.optionsScope;
    $('#vdb-options-autoload').value = state.optionsAutoload;
    $('#vdb-options-search-btn')?.addEventListener('click', event => withBusy(event.currentTarget, 'Searching…', async () => {
      state.optionsSearch = $('#vdb-options-search').value.trim();
      state.optionsScope = $('#vdb-options-scope').value;
      state.optionsAutoload = $('#vdb-options-autoload').value;
      state.optionsPage = 1;
      const url = new URL(window.location.href);
      if (state.optionsSearch) url.searchParams.set('search', state.optionsSearch); else url.searchParams.delete('search');
      history.replaceState(null, '', url);
      await loadOptions();
    }));
    $('#vdb-options-search')?.addEventListener('keydown', event => { if (event.key === 'Enter') $('#vdb-options-search-btn').click(); });
    $('#vdb-options-autoload')?.addEventListener('change', () => $('#vdb-options-search-btn').click());
    $('#vdb-options-scope')?.addEventListener('change', () => { state.optionsScope = $('#vdb-options-scope').value; });
    await loadOptions();
  }

  async function loadOptions() {
    const root = $('#vdb-options-root');
    root.innerHTML = '<div class="vdb-loading is-inline"><span></span><p>Searching options…</p></div>';
    try {
      const params = new URLSearchParams({
        search: state.optionsSearch,
        scope: state.optionsScope,
        autoload: state.optionsAutoload,
        page: String(state.optionsPage),
        per_page: String(cfg.rowsPerPage || 50),
      });
      const data = await api(`/options?${params.toString()}`);
      const start = data.total ? ((data.page - 1) * data.per_page) + 1 : 0;
      const end = Math.min(data.page * data.per_page, data.total);
      const rows = data.items.length ? data.items.map((item, index) => {
        const badges = `${!item.value_visible ? '<small class="vdb-tag">Large value</small>' : ''}${item.serialized ? '<small class="vdb-tag">Serialized</small>' : ''}${item.critical ? '<small class="vdb-tag is-critical">Critical</small>' : ''}`;
        return `<tr>
          <td><strong class="vdb-option-name">${esc(item.name)}</strong>${badges}</td>
          <td><code>${esc(item.preview || '—')}</code></td>
          <td><span class="vdb-status ${item.autoloaded ? 'is-on' : ''}"><i></i>${item.autoloaded ? 'On' : 'Off'}</span><small>${esc(item.autoload)}</small></td>
          <td>${esc(bytes(item.value_bytes))}</td>
          <td class="vdb-option-actions">
            <button class="vdb-action-btn" data-option-edit="${index}" ${!item.editable ? 'disabled title="Large or serialized values cannot be edited as plain text"' : ''}>Edit</button>
            <button class="vdb-action-btn is-danger" data-option-delete="${index}">Delete</button>
          </td>
        </tr>`;
      }).join('') : '<tr><td colspan="5"><div class="vdb-table-empty">No options match your search.</div></td></tr>';

      root.innerHTML = `<div class="vdb-options-summary"><span>${number(data.total)} options found</span>${state.optionsSearch ? `<b>Query: “${esc(state.optionsSearch)}”</b>` : '<b>Connector credentials excluded from results.</b>'}</div><div class="vdb-table-scroll"><table class="vdb-data-table vdb-options-table"><thead><tr><th>Option</th><th>Value preview</th><th>Autoload</th><th>Size</th><th>Actions</th></tr></thead><tbody>${rows}</tbody></table></div><div class="vdb-pagination"><span>Showing ${number(start)}–${number(end)} of ${number(data.total)}</span><div><button class="vdb-icon-button" id="vdb-options-prev" ${data.page <= 1 ? 'disabled' : ''}>←</button><span>Page <strong>${number(data.page)}</strong> of ${number(data.pages)}</span><button class="vdb-icon-button" id="vdb-options-next" ${data.page >= data.pages ? 'disabled' : ''}>→</button></div></div>`;
      $('#vdb-options-prev')?.addEventListener('click', event => withBusy(event.currentTarget, '', async () => { state.optionsPage -= 1; await loadOptions(); }));
      $('#vdb-options-next')?.addEventListener('click', event => withBusy(event.currentTarget, '', async () => { state.optionsPage += 1; await loadOptions(); }));
      $$('[data-option-edit]', root).forEach(button => button.addEventListener('click', () => openOptionEditor(data.items[Number(button.dataset.optionEdit)])));
      $$('[data-option-delete]', root).forEach(button => button.addEventListener('click', () => openOptionDelete(data.items[Number(button.dataset.optionDelete)])));
    } catch (error) {
      root.innerHTML = empty('Could not search WordPress options', error.message);
    }
  }

  function openOptionEditor(option) {
    const criticalGuard = option.critical
      ? `<div class="vdb-danger-box"><strong>Critical WordPress option</strong><p>${esc(option.critical_reason || 'WordPress may rely on this option to run correctly.')}</p></div><label class="vdb-option-editor"><span>Type the exact option name to unlock saving</span><input id="vdb-edit-option-confirm-name" type="text" autocomplete="off" placeholder="${attr(option.name)}"></label>`
      : `<label class="vdb-option-editor"><span>Type the exact option name to unlock saving</span><input id="vdb-edit-option-confirm-name" type="text" autocomplete="off" placeholder="${attr(option.name)}"></label>`;
    openModal(`<div class="vdb-modal-head"><div><span class="vdb-eyebrow">Edit option</span><h2>${esc(option.name)}</h2><p>${esc(bytes(option.value_bytes))} · autoload: ${esc(option.autoload)}</p></div><button class="vdb-modal-close" data-close-modal>×</button></div><div class="vdb-modal-body">${criticalGuard}<label class="vdb-option-editor"><span>Option value</span><textarea id="vdb-option-value" rows="12">${esc(option.value)}</textarea></label><label class="vdb-option-editor"><span>Autoload</span><select id="vdb-option-autoload"><option value="preserve">Keep current setting</option><option value="on">Turn autoload on</option><option value="off">Turn autoload off</option></select></label><div class="vdb-form-note">You can edit plain text and JSON values. Serialized PHP values are read-only to avoid corrupting their structure.</div></div><div class="vdb-modal-footer is-between"><button class="vdb-button is-danger-outline" id="vdb-delete-option-from-editor">Delete option</button><div><button class="vdb-button is-ghost" data-close-modal>Cancel</button><button class="vdb-button is-primary" id="vdb-save-option" disabled>Save option</button></div></div>`);
    $('#vdb-delete-option-from-editor', modal)?.addEventListener('click', () => {
      closeModal();
      window.setTimeout(() => openOptionDelete(option), 140);
    });
    const confirmInput = $('#vdb-edit-option-confirm-name', modal);
    const saveButton = $('#vdb-save-option', modal);
    if (confirmInput && saveButton) {
      confirmInput.addEventListener('input', () => {
        saveButton.disabled = confirmInput.value !== option.name;
      });
    }
    saveButton?.addEventListener('click', async event => {
      const button = event.currentTarget;
      button.disabled = true;
      button.textContent = 'Saving…';
      try {
        await api('/option/update', { method: 'POST', body: JSON.stringify({
          name: option.name,
          value: $('#vdb-option-value', modal).value,
          autoload: $('#vdb-option-autoload', modal).value,
          force: !!option.critical,
          confirmation: confirmInput?.value || '',
        }) });
        closeModal();
        showNotice('Option updated successfully.');
        await loadOptions();
      } catch (error) {
        button.disabled = false;
        button.textContent = 'Save option';
        showNotice(error.message, 'error');
      }
    });
  }

  function openOptionDelete(option) {
    const serializedNote = !option.value_visible ? '<div class="vdb-form-note is-warn"><strong>Large option value</strong><span>The full value was not loaded. Deleting removes the entire option; confirm that this is intended.</span></div>' : '';
    const criticalNote = option.critical
      ? `<div class="vdb-danger-box"><strong>Critical WordPress option</strong><p>${esc(option.critical_reason || 'WordPress may rely on this option to run correctly.')}</p></div><label class="vdb-option-editor"><span>Type the exact option name to unlock deletion</span><input id="vdb-delete-option-confirm-name" type="text" autocomplete="off" placeholder="${attr(option.name)}"></label>`
      : `<div class="vdb-form-note is-warn"><strong>This cannot be undone.</strong><span>WordPress option caches and deletion hooks are respected.</span></div><label class="vdb-option-editor"><span>Type the exact option name to unlock deletion</span><input id="vdb-delete-option-confirm-name" type="text" autocomplete="off" placeholder="${attr(option.name)}"></label>`;

    openModal(`<div class="vdb-modal-head"><div><span class="vdb-eyebrow">Delete option</span><h2>${esc(option.name)}</h2><p>${esc(bytes(option.value_bytes))} · ${option.autoloaded ? 'autoloaded' : 'not autoloaded'}</p></div><button class="vdb-modal-close" data-close-modal>×</button></div><div class="vdb-modal-body">${criticalNote}${serializedNote}</div><div class="vdb-modal-footer"><button class="vdb-button is-ghost" data-close-modal>Cancel</button><button class="vdb-button is-danger" id="vdb-confirm-delete-option" disabled>Delete option</button></div>`);

    const confirmButton = $('#vdb-confirm-delete-option', modal);
    const confirmInput = $('#vdb-delete-option-confirm-name', modal);
    if (confirmInput && confirmButton) {
      confirmInput.addEventListener('input', () => {
        confirmButton.disabled = confirmInput.value !== option.name;
      });
    }

    confirmButton?.addEventListener('click', async () => {
      confirmButton.disabled = true;
      confirmButton.textContent = 'Deleting…';
      try {
        await api('/option/delete', {
          method: 'POST',
          body: JSON.stringify({
            name: option.name,
            force: !!option.critical,
            confirmation: confirmInput?.value || '',
          }),
        });
        const visibleOptions = $$('[data-option-delete]', $('#vdb-options-root')).length;
        closeModal();
        showNotice(`Option “${option.name}” deleted.`);
        if (visibleOptions <= 1 && state.optionsPage > 1) state.optionsPage -= 1;
        await loadOptions();
      } catch (error) {
        confirmButton.disabled = false;
        confirmButton.textContent = 'Delete option';
        showNotice(error.message, 'error');
      }
    });
  }


  function cleanupRiskBadge(risk) {
    if (risk === 'safe') return '<span class="vdb-risk-badge is-safe">Safe</span>';
    if (risk === 'review') return '<span class="vdb-risk-badge is-review">Review</span>';
    return '<span class="vdb-risk-badge is-advanced">Advanced</span>';
  }

  function cleanupSettingsFromForm() {
    const base = state.cleanupSettings || state.cleanup?.settings || {};
    const getNumber = (id, fallback) => {
      const node = $(id);
      if (!node) return Number(fallback || 0);
      const value = Number.parseInt(node.value, 10);
      return Number.isFinite(value) ? Math.max(0, value) : Number(fallback || 0);
    };
    return {
      revision_keep: getNumber('#vdb-clean-revision-keep', base.revision_keep),
      revision_days: getNumber('#vdb-clean-revision-days', base.revision_days),
      auto_draft_days: getNumber('#vdb-clean-auto-days', base.auto_draft_days),
      trash_days: getNumber('#vdb-clean-trash-days', base.trash_days),
      automatic_enabled: $('#vdb-clean-auto-enabled') ? !!$('#vdb-clean-auto-enabled').checked : !!base.automatic_enabled,
      frequency: $('#vdb-clean-frequency')?.value || base.frequency || 'weekly',
    };
  }

  function cleanupQuery(settings) {
    const params = new URLSearchParams();
    ['revision_keep', 'revision_days', 'auto_draft_days', 'trash_days'].forEach(key => {
      if (settings && settings[key] !== undefined) params.set(key, String(settings[key]));
    });
    return params.toString();
  }

  function cleanupCard(category) {
    const count = Number(category.count || 0);
    const actionTone = category.risk === 'safe' ? 'is-primary' : (category.risk === 'review' ? 'is-warn' : 'is-danger');
    const automatic = category.automatic ? '<span class="vdb-clean-auto-hint">Eligible for automatic safe cleanup</span>' : '<span class="vdb-clean-auto-hint is-manual">Manual only</span>';
    return `<article class="vdb-clean-card ${count ? 'has-items' : 'is-empty'}" data-clean-category="${attr(category.key)}">
      <div class="vdb-clean-card-top">
        <div>${cleanupRiskBadge(category.risk)}${automatic}</div>
        <strong class="vdb-clean-count">${number(count)}</strong>
      </div>
      <h3>${esc(category.title)}</h3>
      <p>${esc(category.description)}</p>
      <div class="vdb-clean-meta"><span>${count ? `${number(count)} item${count === 1 ? '' : 's'}` : 'Nothing to clean'}</span><span>${category.bytes ? `~${esc(bytes(category.bytes))}` : '—'}</span></div>
      <div class="vdb-clean-actions">
        <button class="vdb-button is-ghost" data-clean-preview="${attr(category.key)}" ${count ? '' : 'disabled'}>Preview</button>
        <button class="vdb-button ${actionTone}" data-clean-run="${attr(category.key)}" ${count ? '' : 'disabled'}>Clean</button>
      </div>
    </article>`;
  }

  function renderCleanup(data) {
    state.cleanup = data;
    state.cleanupSettings = data.settings || {};
    const settings = state.cleanupSettings;
    const summary = data.summary || {};
    const categories = data.categories || [];
    const safe = categories.filter(item => item.risk === 'safe');
    const review = categories.filter(item => item.risk === 'review');
    const advanced = categories.filter(item => item.risk === 'advanced');
    const automaticWarning = data.automatic_warning || '';
    const automaticHistory = Array.isArray(data.automatic_history) ? data.automatic_history : [];

    app.innerHTML = `
      <section class="vdb-metrics vdb-clean-metrics">
        ${metric('Cleanup candidates', number(summary.removable_count), 'Rows or cache entries detected by current retention rules', 'rows', summary.removable_count > 0 ? 'warn' : '')}
        ${metric('Estimated data', bytes(summary.estimated_bytes), 'Logical payload estimate before table optimization', 'database')}
        ${metric('Safe categories', number(summary.safe_ready), 'Categories ready for low-risk cleanup', 'bolt', summary.safe_ready > 0 ? 'success' : '')}
        ${metric('Needs review', number(summary.review_ready), 'Review or Advanced categories with findings', 'spark', summary.review_ready > 0 ? 'warn' : '')}
      </section>

      <section class="vdb-tool-intro vdb-clean-intro">
        <div>
          <span class="vdb-eyebrow">Database Cleanup</span>
          <h2>Remove stale WordPress data before rebuilding tables</h2>
          <p>Cleanup deletes data that WordPress no longer needs. It is intentionally separate from table optimization, and every category is classified as Safe, Review or Advanced.</p>
        </div>
        <button class="vdb-button is-primary" id="vdb-clean-all-safe" ${safe.some(item => Number(item.count) > 0) ? '' : 'disabled'}>Clean safe items</button>
      </section>

      <section class="vdb-panel vdb-clean-settings">
        <div class="vdb-panel-head">
          <div><span class="vdb-eyebrow">Retention</span><h2>Cleanup rules</h2><p>Volixta keeps recent content instead of blindly deleting everything.</p></div>
          <button class="vdb-button is-ghost" id="vdb-save-clean-settings">Save settings</button>
        </div>
        <div class="vdb-clean-settings-grid">
          <label><span>Keep latest revisions</span><input id="vdb-clean-revision-keep" type="number" min="0" max="99" value="${attr(settings.revision_keep)}"><small>Per post. 0 allows all old revisions to be removed.</small></label>
          <label><span>Revision minimum age</span><div class="vdb-number-suffix"><input id="vdb-clean-revision-days" type="number" min="0" max="3650" value="${attr(settings.revision_days)}"><b>days</b></div><small>Recent revisions stay untouched.</small></label>
          <label><span>Auto-draft minimum age</span><div class="vdb-number-suffix"><input id="vdb-clean-auto-days" type="number" min="0" max="3650" value="${attr(settings.auto_draft_days)}"><b>days</b></div><small>Protects very recent editor drafts.</small></label>
          <label><span>Cleanup retention</span><div class="vdb-number-suffix"><input id="vdb-clean-trash-days" type="number" min="0" max="3650" value="${attr(settings.trash_days)}"><b>days</b></div><small>Applies to trash, spam, pending comments, pingbacks and trackbacks.</small></label>
        </div>
        ${automaticWarning ? `<div class="vdb-form-note is-warn"><strong>Automatic cleanup paused</strong><span>${esc(automaticWarning)}</span></div>` : ''}
        <div class="vdb-auto-clean-row">
          <label class="vdb-toggle-line"><input id="vdb-clean-auto-enabled" type="checkbox" ${settings.automatic_enabled ? 'checked' : ''}><span><strong>Automatic safe cleanup</strong><small>Only Safe categories are eligible. All retention limits must be above zero for automatic cleanup.</small></span></label>
          <div class="vdb-select-wrap vdb-frequency-wrap${settings.automatic_enabled ? '' : ' is-disabled'}">
            <select id="vdb-clean-frequency" aria-label="Automatic cleanup frequency" ${settings.automatic_enabled ? '' : 'disabled'}>
              <option value="daily" ${settings.frequency === 'daily' ? 'selected' : ''}>Daily</option>
              <option value="weekly" ${settings.frequency === 'weekly' ? 'selected' : ''}>Weekly</option>
              <option value="monthly" ${settings.frequency === 'monthly' ? 'selected' : ''}>Monthly</option>
            </select>
          </div>
        </div>
      </section>

      ${automaticHistory.length ? `<section class="vdb-panel vdb-clean-history">
        <div class="vdb-panel-head"><div><span class="vdb-eyebrow">Scheduled Cleanup</span><h2>Recent activity</h2><p>Last ${number(automaticHistory.length)} scheduled runs, including any skipped or incomplete jobs.</p></div></div>
        <div class="vdb-clean-history-list">${automaticHistory.map(entry => `<div class="vdb-clean-history-item"><strong>${esc(new Date(Number(entry.time || 0) * 1000).toLocaleString())}</strong><span>${esc(entry.status || 'unknown')} · ${number(entry.deleted || 0)} item(s) removed${entry.message ? ` · ${esc(entry.message)}` : ''}</span></div>`).join('')}</div>
      </section>` : ''}

      <section class="vdb-clean-section">
        <div class="vdb-clean-section-head"><div><span class="vdb-eyebrow">Safe</span><h2>Recommended cleanup</h2></div><p>Uses WordPress deletion APIs and conservative retention rules.</p></div>
        <div class="vdb-clean-grid">${safe.map(cleanupCard).join('')}</div>
      </section>

      <section class="vdb-clean-section">
        <div class="vdb-clean-section-head"><div><span class="vdb-eyebrow">Review</span><h2>Review before deletion</h2></div><p>Pending comments, legacy link notifications and orphaned metadata stay manual. Preview first.</p></div>
        <div class="vdb-clean-grid">${review.map(cleanupCard).join('')}</div>
      </section>

      <section class="vdb-clean-section">
        <div class="vdb-clean-section-head"><div><span class="vdb-eyebrow">Advanced</span><h2>Manual-only cleanup</h2></div><p>Potentially disruptive cache or relationship cleanup. Never scheduled automatically.</p></div>
        <div class="vdb-clean-grid">${advanced.map(cleanupCard).join('')}</div>
      </section>

      <section class="vdb-clean-section vdb-insights-section">
        <div class="vdb-clean-section-head"><div><span class="vdb-eyebrow">Read-only analysis</span><h2>More database insights</h2></div><p>These reports never delete database rows or media files. Run them only when needed.</p></div>
        <div class="vdb-clean-grid vdb-insights-grid">
          <article class="vdb-clean-card vdb-insight-card">
            <div class="vdb-clean-card-top"><span class="vdb-risk-badge is-safe">Read only</span><span class="vdb-clean-auto-hint is-manual">On demand</span></div>
            <h3>Duplicate metadata report</h3>
            <p>Preview matching metadata values in postmeta, commentmeta, usermeta and termmeta. Repeated metadata can be intentional, so nothing is deleted.</p>
            <div class="vdb-clean-meta"><span>Sample of recent rows</span><span>No deletion</span></div>
            <div class="vdb-clean-actions"><button class="vdb-button is-ghost" id="vdb-inspect-duplicates">Inspect duplicates</button></div>
          </article>
          <article class="vdb-clean-card vdb-insight-card">
            <div class="vdb-clean-card-top"><span class="vdb-risk-badge is-safe">Read only</span><span class="vdb-clean-auto-hint is-manual">On demand</span></div>
            <h3>Potentially unused media</h3>
            <p>Look for attachments without obvious references in posts or common page-builder settings. Manage an exclusion list; no media files are deleted.</p>
            <div class="vdb-clean-meta"><span>10 attachments per page</span><span>No deletion</span></div>
            <div class="vdb-clean-actions"><button class="vdb-button is-ghost" id="vdb-inspect-media">Inspect media</button></div>
          </article>
        </div>
      </section>`;

    bindCleanupEvents();
  }

  async function loadCleanup(showLoader = true, settingsOverride = null) {
    if (showLoader) loading('Scanning WordPress cleanup opportunities…');
    const settings = settingsOverride || state.cleanupSettings;
    const query = cleanupQuery(settings);
    const data = await api(`/cleanup${query ? `?${query}` : ''}`);
    renderCleanup(data);
    return data;
  }

  function cleanupCategory(key) {
    return (state.cleanup?.categories || []).find(item => item.key === key) || null;
  }

  async function previewCleanup(key) {
    const category = cleanupCategory(key);
    if (!category) return;
    const settings = cleanupSettingsFromForm();
    const query = new URLSearchParams({ category: key, limit: '25', ...Object.fromEntries(Object.entries(settings).filter(([name]) => ['revision_keep', 'revision_days', 'auto_draft_days', 'trash_days'].includes(name))) });
    openModal(`<div class="vdb-modal-head"><div><span class="vdb-eyebrow">Cleanup preview</span><h2>${esc(category.title)}</h2><p>Loading a sample of items that match the current rules…</p></div><button class="vdb-modal-close" data-close-modal>×</button></div><div class="vdb-modal-body"><div class="vdb-loading is-inline"><span></span><p>Preparing preview…</p></div></div>`);
    try {
      const data = await api(`/cleanup/preview?${query.toString()}`);
      const items = data.items || [];
      const list = items.length
        ? `<div class="vdb-clean-preview-list">${items.map(item => `<div><strong>${esc(item.label)}</strong><small>${esc(item.detail || '')}</small></div>`).join('')}</div>`
        : '<div class="vdb-table-empty">No matching items remain.</div>';
      modalContent.innerHTML = `<div class="vdb-modal-head"><div><span class="vdb-eyebrow">Cleanup preview</span><h2>${esc(category.title)}</h2><p>${number(data.category?.count || 0)} total candidate(s) · showing up to ${number(items.length)}</p></div><button class="vdb-modal-close" data-close-modal>×</button></div><div class="vdb-modal-body">${cleanupRiskBadge(category.risk)}${list}${(data.category?.count || 0) > items.length ? `<div class="vdb-form-note">Only the first ${number(items.length)} candidates are shown. Cleanup processes all matching items in batches.</div>` : ''}</div><div class="vdb-modal-footer"><button class="vdb-button is-ghost" data-close-modal>Close</button><button class="vdb-button ${category.risk === 'safe' ? 'is-primary' : 'is-danger'}" id="vdb-clean-preview-run" ${(data.category?.count || 0) ? '' : 'disabled'}>Clean these candidates</button></div>`;
      $('#vdb-clean-preview-run', modal)?.addEventListener('click', () => {
        closeModal();
        window.setTimeout(() => confirmCleanup(key), 140);
      });
    } catch (error) {
      modalContent.innerHTML = `<div class="vdb-modal-head"><div><span class="vdb-eyebrow">Cleanup preview</span><h2>Could not build preview</h2></div><button class="vdb-modal-close" data-close-modal>×</button></div><div class="vdb-modal-body"><div class="vdb-danger-box"><strong>${esc(error.message)}</strong></div></div>`;
    }
  }

  function confirmCleanup(key) {
    const category = cleanupCategory(key);
    if (!category || !Number(category.count || 0)) return;
    const requiresCheck = true; // Every manual cleanup requires explicit approval.
    const warning = category.risk === 'safe'
      ? '<div class="vdb-form-note"><strong>Retention rules are applied.</strong><span>Volixta will process this category in small batches using WordPress APIs where available.</span></div>'
      : `<div class="vdb-danger-box"><strong>${category.risk === 'advanced' ? 'Advanced cleanup' : 'Review before deletion'}</strong><p>${esc(category.description)}</p></div>`;
    const confirm = `<label class="vdb-confirm-check"><input type="checkbox" id="vdb-clean-confirm-check"><span><strong>I reviewed this category and want to delete the matching data.</strong><small>This operation cannot be undone without a backup.</small></span></label>`;

    openModal(`<div class="vdb-modal-head"><div><span class="vdb-eyebrow">Confirm cleanup</span><h2>${esc(category.title)}</h2><p>${number(category.count)} candidate(s) · approximately ${esc(bytes(category.bytes || 0))}</p></div><button class="vdb-modal-close" data-close-modal>×</button></div><div class="vdb-modal-body">${warning}${confirm}</div><div class="vdb-modal-footer"><button class="vdb-button is-ghost" data-close-modal>Cancel</button><button class="vdb-button ${category.risk === 'safe' ? 'is-primary' : 'is-danger'}" id="vdb-confirm-clean-category" ${requiresCheck ? 'disabled' : ''}>Clean now</button></div>`);
    const button = $('#vdb-confirm-clean-category', modal);
    const checkbox = $('#vdb-clean-confirm-check', modal);
    checkbox?.addEventListener('change', () => { button.disabled = !checkbox.checked; });
    button?.addEventListener('click', () => runCleanupCategories([key], { [key]: `${category.risk}:${category.key}` }));
  }

  async function runCleanupCategories(keys, confirmations = {}) {
    const valid = keys.map(cleanupCategory).filter(item => item && Number(item.count || 0) > 0);
    if (!valid.length) return;

    const settings = cleanupSettingsFromForm();
    const totalInitial = valid.reduce((sum, item) => sum + Number(item.count || 0), 0);
    let totalDeleted = 0;
    let errors = [];
    let currentLabel = valid[0].title;

    openModal(`<div class="vdb-modal-head"><div><span class="vdb-eyebrow">Database cleanup</span><h2 id="vdb-clean-progress-title">Cleaning ${esc(currentLabel)}</h2><p id="vdb-clean-progress-text">0 / ${number(totalInitial)} items removed</p></div></div><div class="vdb-modal-body"><div class="vdb-clean-progress"><i id="vdb-clean-progress-bar" style="width:0%"></i></div><div class="vdb-form-note"><strong>Processing in batches</strong><span>Keep this page open until cleanup completes.</span></div></div>`);

    const progressTitle = $('#vdb-clean-progress-title', modal);
    const progressText = $('#vdb-clean-progress-text', modal);
    const progressBar = $('#vdb-clean-progress-bar', modal);

    try {
      for (const category of valid) {
        currentLabel = category.title;
        if (progressTitle) progressTitle.textContent = `Cleaning ${currentLabel}`;
        let loops = 0;
        while (loops < 1000) {
          loops += 1;
          const result = await api('/cleanup/run', {
            method: 'POST',
            body: JSON.stringify({ category: category.key, settings, limit: 100, confirmation: confirmations[category.key] || '' }),
          });
          totalDeleted += Number(result.deleted || 0);
          if (Array.isArray(result.errors)) errors.push(...result.errors);
          const pct = totalInitial ? Math.min(100, Math.round((totalDeleted / totalInitial) * 100)) : 100;
          if (progressText) progressText.textContent = `${number(totalDeleted)} / ${number(totalInitial)} items removed`;
          if (progressBar) progressBar.style.width = `${pct}%`;
          if (Number(result.deleted || 0) === 0 && Number(result.attempted || 0) > 0 && Number(result.remaining || 0) > 0) {
            errors.push(`${category.title}: some candidates could not be deleted.`);
            break;
          }
          if (Number(result.remaining || 0) <= 0 || Number(result.attempted || 0) === 0) break;
        }
      }

      modalContent.innerHTML = `<div class="vdb-modal-head"><div><span class="vdb-eyebrow">Cleanup complete</span><h2>${number(totalDeleted)} item(s) removed</h2><p>${errors.length ? `${number(errors.length)} warning(s) were returned.` : 'The selected cleanup categories finished successfully.'}</p></div><button class="vdb-modal-close" data-close-modal>×</button></div><div class="vdb-modal-body">${errors.length ? `<div class="vdb-danger-box"><strong>Warnings</strong><p>${esc(Array.from(new Set(errors)).slice(0, 5).join(' · '))}</p></div>` : '<div class="vdb-form-note"><strong>Next step</strong><span>Table Optimization is separate. Run it only if Volixta reports a meaningful physical table optimization opportunity.</span></div>'}</div><div class="vdb-modal-footer"><button class="vdb-button is-primary" data-close-modal>Done</button></div>`;
      showNotice(`${number(totalDeleted)} cleanup item(s) removed.`);
      await loadCleanup(false, settings);
    } catch (error) {
      modalContent.innerHTML = `<div class="vdb-modal-head"><div><span class="vdb-eyebrow">Cleanup stopped</span><h2>Could not finish cleanup</h2></div><button class="vdb-modal-close" data-close-modal>×</button></div><div class="vdb-modal-body"><div class="vdb-danger-box"><strong>${esc(error.message)}</strong><p>${number(totalDeleted)} item(s) were removed before the error.</p></div></div><div class="vdb-modal-footer"><button class="vdb-button is-ghost" data-close-modal>Close</button></div>`;
      showNotice(error.message, 'error');
      await loadCleanup(false, settings).catch(() => {});
    }
  }

  async function inspectDuplicateMetadata() {
    openModal(`<div class="vdb-modal-head"><div><span class="vdb-eyebrow">Read-only analysis</span><h2>Duplicate metadata</h2><p>Checking a bounded sample of recent metadata rows…</p></div><button class="vdb-modal-close" data-close-modal>×</button></div><div class="vdb-modal-body"><div class="vdb-loading is-inline"><span></span><p>Reading metadata groups…</p></div></div>`);
    try {
      const data = await api('/cleanup/duplicate-metadata');
      const groups = Array.isArray(data.items) ? data.items : [];
      const tables = Object.entries(data.scanned || {}).map(([key, count]) => `${esc(key)}: ${number(count)}`).join(' · ');
      const results = groups.length
        ? `<div class="vdb-clean-preview-list">${groups.map(item => `<div><strong>${esc(item.table)} · ${esc(item.meta_key)}</strong><small>Record #${number(item.owner_id)} · ${number(item.copies)} copies · Sample meta IDs: ${(item.sample_meta_ids || []).map(number).join(', ')}</small></div>`).join('')}</div>`
        : '<div class="vdb-table-empty">No matching values found in the sampled rows.</div>';
      modalContent.innerHTML = `<div class="vdb-modal-head"><div><span class="vdb-eyebrow">Read-only analysis</span><h2>Duplicate metadata</h2><p>${number(data.groups_in_sample)} possible duplicate group(s) in this sample.</p></div><button class="vdb-modal-close" data-close-modal>×</button></div><div class="vdb-modal-body"><div class="vdb-form-note"><strong>Preview only — no rows will be deleted.</strong><span>${esc(data.warning || '')}</span></div><p class="vdb-insights-summary">Rows examined · ${tables}</p>${results}${data.limited ? '<p class="vdb-insights-summary">Showing the first 40 groups only.</p>' : ''}</div><div class="vdb-modal-footer"><button class="vdb-button is-ghost" data-close-modal>Close</button></div>`;
    } catch (error) {
      modalContent.innerHTML = `<div class="vdb-modal-head"><div><h2>Could not inspect metadata</h2></div><button class="vdb-modal-close" data-close-modal>×</button></div><div class="vdb-modal-body"><div class="vdb-danger-box"><strong>${esc(error.message)}</strong></div></div>`;
    }
  }

  async function inspectMedia(afterId = 0) {
    openModal(`<div class="vdb-modal-head"><div><span class="vdb-eyebrow">Read-only analysis</span><h2>Potentially unused media</h2><p>Checking the next attachment batch…</p></div><button class="vdb-modal-close" data-close-modal>×</button></div><div class="vdb-modal-body"><div class="vdb-loading is-inline"><span></span><p>Checking references…</p></div></div>`);
    try {
      const data = await api(`/cleanup/media-report?after_id=${encodeURIComponent(afterId)}`);
      const items = Array.isArray(data.items) ? data.items : [];
      const list = items.length
        ? `<div class="vdb-clean-preview-list">${items.map(item => `<div><strong>${esc(item.title)}</strong><small>Attachment #${number(item.id)} · ${esc(item.mime)} · No reference found in the checked locations</small><a class="vdb-insights-link" href="${attr(item.edit_url)}" target="_blank" rel="noopener noreferrer">Review in Media Library ↗</a></div>`).join('')}</div>`
        : '<div class="vdb-table-empty">No potential candidates found in this batch.</div>';
      modalContent.innerHTML = `<div class="vdb-modal-head"><div><span class="vdb-eyebrow">Read-only analysis</span><h2>Potentially unused media</h2><p>${number(data.checked)} attachment(s) examined · ${number(data.linked)} linked · ${number(data.excluded)} excluded</p></div><button class="vdb-modal-close" data-close-modal>×</button></div><div class="vdb-modal-body"><div class="vdb-form-note is-warn"><strong>Not safe-to-delete advice.</strong><span>${esc(data.warning || '')}</span></div>${list}<div class="vdb-insights-exclusions"><label for="vdb-media-excluded-ids">Exclude attachment IDs from this report</label><div class="vdb-insights-exclusion-row"><input id="vdb-media-excluded-ids" type="text" value="${attr((data.exclusions || []).join(', '))}" placeholder="Example: 123, 456"><button type="button" class="vdb-button is-ghost" id="vdb-save-media-exclusions">Save list</button></div><small>Comma-separated IDs. Removing an ID here includes it again in future reports. This never deletes media.</small></div></div><div class="vdb-modal-footer"><button class="vdb-button is-ghost" data-close-modal>Close</button>${afterId > 0 ? '<button class="vdb-button is-ghost" id="vdb-media-restart">Start over</button>' : ''}${data.next_cursor !== null ? '<button class="vdb-button is-primary" id="vdb-media-next">Next 10</button>' : ''}</div>`;
      $('#vdb-media-restart', modal)?.addEventListener('click', () => inspectMedia(0));
      $('#vdb-media-next', modal)?.addEventListener('click', () => inspectMedia(Number(data.next_cursor)));
      $('#vdb-save-media-exclusions', modal)?.addEventListener('click', async (event) => {
        const button = event.currentTarget;
        const text = $('#vdb-media-excluded-ids', modal)?.value.trim() || '';
        const tokens = text ? text.split(/[\s,;]+/).filter(Boolean) : [];
        if (tokens.some(token => !/^\d+$/.test(token))) {
          showNotice('Enter attachment IDs as numbers separated by commas.', 'error');
          return;
        }
        button.disabled = true;
        try {
          await api('/cleanup/media-exclusions', { method: 'POST', body: JSON.stringify({ ids: tokens }) });
          showNotice('Media report exclusions saved. No files were changed.');
          await inspectMedia(afterId);
        } catch (error) {
          button.disabled = false;
          showNotice(error.message, 'error');
        }
      });
    } catch (error) {
      modalContent.innerHTML = `<div class="vdb-modal-head"><div><h2>Could not inspect media</h2></div><button class="vdb-modal-close" data-close-modal>×</button></div><div class="vdb-modal-body"><div class="vdb-danger-box"><strong>${esc(error.message)}</strong></div></div>`;
    }
  }

  function bindCleanupEvents() {
    $('#vdb-inspect-duplicates')?.addEventListener('click', inspectDuplicateMetadata);
    $('#vdb-inspect-media')?.addEventListener('click', () => inspectMedia(0));
    $$('[data-clean-preview]', app).forEach(button => button.addEventListener('click', () => previewCleanup(button.dataset.cleanPreview)));
    $$('[data-clean-run]', app).forEach(button => button.addEventListener('click', () => confirmCleanup(button.dataset.cleanRun)));
    $('#vdb-clean-all-safe')?.addEventListener('click', () => {
      const safe = (state.cleanup?.categories || []).filter(item => item.risk === 'safe' && Number(item.count || 0) > 0);
      if (!safe.length) return;
      openModal(`<div class="vdb-modal-head"><div><span class="vdb-eyebrow">Safe cleanup</span><h2>Clean ${number(safe.length)} safe categories?</h2><p>${number(safe.reduce((sum, item) => sum + Number(item.count || 0), 0))} candidate(s) match the current retention rules.</p></div><button class="vdb-modal-close" data-close-modal>×</button></div><div class="vdb-modal-body"><div class="vdb-form-note"><strong>Only Safe categories are included.</strong><span>Review and Advanced cleanup categories are never included in this bulk action.</span></div><div class="vdb-clean-preview-list">${safe.map(item => `<div><strong>${esc(item.title)}</strong><small>${number(item.count)} candidate(s)</small></div>`).join('')}</div><label class="vdb-confirm-check"><input type="checkbox" id="vdb-clean-all-confirm"><span><strong>I confirm this bulk cleanup.</strong><small>The selected items will be permanently removed.</small></span></label></div><div class="vdb-modal-footer"><button class="vdb-button is-ghost" data-close-modal>Cancel</button><button class="vdb-button is-primary" id="vdb-confirm-clean-safe" disabled>Clean safe items</button></div>`);
      const bulkConfirm = $('#vdb-clean-all-confirm', modal);
      const bulkButton = $('#vdb-confirm-clean-safe', modal);
      bulkConfirm?.addEventListener('change', () => { bulkButton.disabled = !bulkConfirm.checked; });
      bulkButton?.addEventListener('click', () => runCleanupCategories(safe.map(item => item.key), Object.fromEntries(safe.map(item => [item.key, `safe:${item.key}`]))));
    });

    const refreshFromRules = debounce(() => {
      const settings = cleanupSettingsFromForm();
      state.cleanupSettings = settings;
      loadCleanup(false, settings).catch(error => showNotice(error.message, 'error'));
    }, 450);
    ['#vdb-clean-revision-keep', '#vdb-clean-revision-days', '#vdb-clean-auto-days', '#vdb-clean-trash-days'].forEach(selector => {
      $(selector)?.addEventListener('change', refreshFromRules);
    });

    $('#vdb-clean-auto-enabled')?.addEventListener('change', event => {
      const select = $('#vdb-clean-frequency');
      const wrap = select?.closest('.vdb-select-wrap');
      if (select) select.disabled = !event.target.checked;
      wrap?.classList.toggle('is-disabled', !event.target.checked);
    });

    $('#vdb-save-clean-settings')?.addEventListener('click', async event => {
      const button = event.currentTarget;
      const settings = cleanupSettingsFromForm();
      button.disabled = true;
      button.textContent = 'Saving…';
      try {
        const result = await api('/cleanup/settings', { method: 'POST', body: JSON.stringify(settings) });
        state.cleanupSettings = result.settings || settings;
        showNotice('Cleanup settings saved.');
        await loadCleanup(false, state.cleanupSettings);
      } catch (error) {
        showNotice(error.message, 'error');
      } finally {
        button.disabled = false;
        button.textContent = 'Save settings';
      }
    });
  }

  async function initCleanup() {
    try {
      await loadCleanup(true);
    } catch (error) {
      app.innerHTML = empty('Could not load database cleanup', error.message);
    }
  }

  function maintenanceBadge(table) {
    const status = table.status || (!table.supported ? 'unsupported' : (!table.optimizable ? 'blocked' : (table.recommended ? 'recommended' : 'available')));
    if (status === 'unsupported') return '<span class="vdb-opt-badge is-unsupported">Optimize unsupported</span>';
    if (status === 'blocked') return '<span class="vdb-opt-badge is-blocked">Optimize not recommended</span>';
    if (status === 'recommended') return '<span class="vdb-opt-badge is-recommended">Recommended</span>';
    if (status === 'noop') return '<span class="vdb-opt-badge is-noop">No optimization needed</span>';
    return '<span class="vdb-opt-badge is-ok">Available</span>';
  }

  function maintenanceRows(data) {
    return (data.tables || []).map(table => {
      const status = table.status || (!table.supported ? 'unsupported' : (table.recommended ? 'recommended' : (table.optimizable ? 'available' : 'blocked')));
      const overhead = table.free_bytes > 0 ? bytes(table.free_bytes) : '—';
      const ratio = Number(table.free_ratio || 0) > 0 ? `${(Number(table.free_ratio) * 100).toFixed(Number(table.free_ratio) >= 0.1 ? 0 : 1)}% of table` : '';
      const overheadNote = table.raw_free_bytes > 0 && table.free_bytes === 0
        ? `<small>${esc(table.overhead_note)}</small>`
        : (!table.overhead_reliable && table.free_bytes > 0 ? `<small>${esc(ratio ? `${ratio} · InnoDB estimate` : 'InnoDB estimate')}</small>` : (ratio ? `<small>${esc(ratio)}</small>` : ''));
      const scope = table.scope === 'external' ? 'Other prefix' : (table.scope === 'network' ? 'Network / other site' : 'Site prefix');
      return `<tr data-maint-row="${attr(table.name)}" data-maint-status="${attr(status)}" data-maint-search="${attr(`${table.name} ${table.engine} ${table.reason}`.toLowerCase())}">
        <td><input class="vdb-tool-check" type="checkbox" value="${attr(table.name)}"></td>
        <td class="vdb-maint-table-name"><strong>${esc(table.name)}</strong><small>${esc(scope)}${table.large_table ? ` · Large table (${esc(bytes(table.size_bytes))})` : ''}</small><small>${esc(table.reason)}</small></td>
        <td><span class="vdb-engine-badge">${esc(table.engine || '—')}</span></td>
        <td>${number(table.rows)}</td>
        <td>${esc(bytes(table.data_bytes))}</td>
        <td>${esc(bytes(table.index_bytes))}</td>
        <td class="vdb-overhead-cell"><strong>${esc(overhead)}</strong>${overheadNote}</td>
        <td>${maintenanceBadge(table)}</td>
        <td class="vdb-maint-actions">
          <button class="vdb-mini-button" data-maint-action="CHECK" data-table="${attr(table.name)}" ${table.checkable ? '' : 'disabled'}>Check</button>
          <button class="vdb-mini-button" data-maint-action="ANALYZE" data-table="${attr(table.name)}">Analyze</button>
          <button class="vdb-mini-button is-danger" data-maint-action="REPAIR" data-table="${attr(table.name)}" ${table.repairable ? '' : 'disabled'} title="${attr(table.repairable ? 'Repair is available for this storage engine' : table.repair_reason || 'Repair is unavailable')}">Repair</button>
          <button class="vdb-mini-button is-primary" data-maint-action="OPTIMIZE" data-table="${attr(table.name)}" ${table.optimizable ? '' : 'disabled'} title="${attr(table.optimizable ? 'Optimization is available for this table' : table.reason)}">Optimize</button>
          <span class="vdb-tool-status" data-tool-status>Ready</span>
        </td>
      </tr>`;
    }).join('');
  }

  function renderMaintenance(data) {
    state.maintenance = data;
    const summary = data.summary || {};
    const server = data.server || {};
    const filePerTable = server.innodb_file_per_table_available
      ? (server.innodb_file_per_table ? 'InnoDB file-per-table ON' : 'InnoDB file-per-table OFF')
      : 'InnoDB file-per-table unknown';
    const serverDetail = `${server.type || 'Database'} ${server.version || ''} · ${filePerTable}`;
    const pagination = data.pagination || {};
    const scanned = Number(summary.scanned_count ?? (data.tables || []).length);
    const total = Number(summary.table_count || scanned);
    const partial = scanned < total;
    const notes = (state.maintenanceNotes || []).slice(0, 12);
    const report = notes.length
      ? `<section class="vdb-maint-notes"><strong>Latest server messages</strong><ul>${notes.map(note => `<li>${esc(note)}</li>`).join('')}</ul></section>` : '';
    const restriction = server.optimize_restricted
      ? `<div class="vdb-tool-warning"><strong>Optimization restricted by hosting</strong><span>${esc(server.optimize_restriction_reason || 'This host does not permit OPTIMIZE TABLE.')}</span></div>`
      : '';

    app.innerHTML = `
      <section class="vdb-metrics vdb-maint-metrics">
        ${metric('Reported free space (scanned)', bytes(summary.overhead_bytes), 'Storage-engine estimate for scanned tables; not guaranteed disk space', 'spark', summary.overhead_bytes > 0 ? 'warn' : '')}
        ${metric('Recommended', number(summary.recommended_count), `${number(scanned)} of ${number(total)} tables inspected`, 'bolt', summary.recommended_count > 0 ? 'success' : '')}
        ${metric('Optimization available', `${number(summary.optimizable_count)}/${number(scanned)}`, `${number(summary.repairable_count || 0)} scanned table(s) also support REPAIR`, 'database')}
        ${metric('Database server', `${server.type || 'Unknown'} ${server.version || ''}`, filePerTable, 'rows')}
      </section>

      <section class="vdb-tool-intro vdb-optimize-intro">
        <div>
          <span class="vdb-eyebrow">Table Maintenance</span>
          <h2>Check first, then repair or rebuild only when justified</h2>
          <p>CHECK and ANALYZE are diagnostic. REPAIR is restricted to supported engines, while OPTIMIZE keeps Volixta’s conservative engine and free-space checks.</p>
        </div>
        <div class="vdb-tool-warning">
          <strong>Destructive maintenance stays guarded</strong>
          <span>REPAIR and OPTIMIZE require explicit confirmation on both the interface and server. Keep a recent backup for important production databases.</span>
        </div>
        ${restriction}
      </section>
      ${report}

      <section class="vdb-panel vdb-optimize-panel">
        <div class="vdb-panel-head vdb-optimize-head">
          <div><span class="vdb-eyebrow">Table diagnostics</span><h2>Physical table health and optimization</h2><p>${esc(serverDetail)}</p></div>
          <div class="vdb-bulk-actions">
            <button class="vdb-button is-ghost" id="vdb-check-selected">Check selected</button>
            <button class="vdb-button is-ghost" id="vdb-analyze-selected">Analyze selected</button>
            <button class="vdb-button is-danger-outline" id="vdb-repair-selected">Repair selected</button>
            <button class="vdb-button is-primary" id="vdb-optimize-selected">Optimize selected</button>
          </div>
        </div>
        <div class="vdb-maint-toolbar">
          <label class="vdb-input-with-icon vdb-maint-search"><svg viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg><input id="vdb-maint-search" type="search" placeholder="Search tables or engines…" autocomplete="off"></label>
          <select id="vdb-maint-filter">
            <option value="all">All tables</option>
            <option value="recommended">Recommended</option>
            <option value="actionable">Available to optimize</option>
            <option value="noop">No optimization needed</option>
            <option value="blocked">Not recommended</option>
            <option value="unsupported">Optimize unsupported</option>
            <option value="external">Other / network prefix</option>
          </select>
          <button class="vdb-button is-ghost" id="vdb-select-recommended">Select recommended</button>
          <button class="vdb-button is-text" id="vdb-clear-selected">Clear selection</button>
        </div>
        <div class="vdb-tools-selectbar"><label><input type="checkbox" id="vdb-select-all-tools"> <span>Select visible tables</span></label><span><b id="vdb-visible-count">${number(scanned)}</b> visible of ${number(total)} total · <b id="vdb-selected-count">0</b> selected</span></div>
        <div class="vdb-table-scroll"><table class="vdb-data-table vdb-maint-table"><thead><tr><th></th><th>Table</th><th>Engine</th><th>Rows</th><th>Data</th><th>Indexes</th><th>Reported free</th><th>Optimization</th><th>Actions</th></tr></thead><tbody>${maintenanceRows(data)}</tbody></table></div>
        ${pagination.has_more ? `<div class="vdb-maint-pager"><span>${number(scanned)} of ${number(total)} tables inspected. Totals above currently reflect scanned tables only.</span><button class="vdb-button is-ghost" id="vdb-maint-load-more">Load next ${number(Math.min(Number(pagination.per_page || 75), total - scanned))} tables</button></div>` : (partial ? '' : `<div class="vdb-maint-pager"><span>All ${number(total)} tables inspected.</span></div>`)}
        <div class="vdb-maint-footnote"><strong>How Volixta decides:</strong> CHECK/ANALYZE provide diagnostics without exposing arbitrary SQL. REPAIR is limited to supported engines. InnoDB <code>DATA_FREE</code> is never presented as guaranteed reclaimable disk space, and shared-tablespace values are hidden.</div>
      </section>`;

    bindMaintenanceEvents();
    applyMaintenanceFilter();
  }

  async function loadMaintenance(showLoader = true) {
    if (showLoader) loading('Inspecting physical table optimization opportunities…');
    const data = await api('/maintenance?page=1&per_page=75');
    renderMaintenance(data);
    return data;
  }

  function combineMaintenancePages(current, next) {
    const tables = [...(current.tables || []), ...(next.tables || [])];
    tables.sort((a, b) => {
      if (!!a.recommended !== !!b.recommended) return a.recommended ? -1 : 1;
      if (Number(a.free_bytes) !== Number(b.free_bytes)) return Number(b.free_bytes) - Number(a.free_bytes);
      return String(a.name).localeCompare(String(b.name));
    });
    const total = Number(next.pagination?.total ?? tables.length);
    return {
      server: next.server,
      tables,
      pagination: next.pagination,
      summary: {
        table_count: total,
        scanned_count: tables.length,
        supported_count: tables.filter(table => table.supported).length,
        optimizable_count: tables.filter(table => table.optimizable).length,
        recommended_count: tables.filter(table => table.recommended).length,
        repairable_count: tables.filter(table => table.repairable).length,
        size_bytes: tables.reduce((totalSize, table) => totalSize + Number(table.size_bytes || 0), 0),
        overhead_bytes: tables.reduce((free, table) => free + (table.optimizable ? Number(table.free_bytes || 0) : 0), 0),
      },
    };
  }

  async function loadMoreMaintenance() {
    const current = state.maintenance;
    const nextPage = current?.pagination?.next_page;
    if (!nextPage) return;
    const button = $('#vdb-maint-load-more');
    if (button) {
      button.disabled = true;
      button.textContent = 'Loading tables…';
    }
    try {
      const response = await api(`/maintenance?page=${encodeURIComponent(nextPage)}&per_page=${encodeURIComponent(current.pagination.per_page || 75)}`);
      const selected = new Set(selectedMaintenanceNames());
      const merged = combineMaintenancePages(current, response);
      renderMaintenance(merged);
      $$('.vdb-tool-check', app).forEach(check => { check.checked = selected.has(check.value); });
      updateMaintenanceSelection();
    } catch (error) {
      showNotice(`Could not load more tables: ${error.message}`, 'error');
      if (button) {
        button.disabled = false;
        button.textContent = 'Retry loading tables';
      }
    }
  }

  function visibleMaintenanceRows() {
    return $$('[data-maint-row]', app).filter(row => !row.hidden);
  }

  function updateMaintenanceSelection() {
    const checks = $$('.vdb-tool-check', app);
    const visible = visibleMaintenanceRows();
    const selected = checks.filter(check => check.checked);
    const count = $('#vdb-selected-count');
    const visibleCount = $('#vdb-visible-count');
    if (count) count.textContent = number(selected.length);
    if (visibleCount) visibleCount.textContent = number(visible.length);
    const selectAll = $('#vdb-select-all-tools');
    if (selectAll) {
      const visibleChecks = visible.map(row => $('.vdb-tool-check', row)).filter(Boolean);
      selectAll.checked = visibleChecks.length > 0 && visibleChecks.every(check => check.checked);
      selectAll.indeterminate = visibleChecks.some(check => check.checked) && !selectAll.checked;
    }
  }

  function applyMaintenanceFilter() {
    const query = String(state.maintenanceSearch || '').trim().toLowerCase();
    const filter = state.maintenanceFilter || 'all';
    $$('[data-maint-row]', app).forEach(row => {
      const matchesSearch = !query || String(row.dataset.maintSearch || '').includes(query);
      const status = row.dataset.maintStatus || '';
      const table = tableByName(row.dataset.maintRow || '');
      const matchesFilter = filter === 'all' || status === filter || (filter === 'actionable' && ['recommended', 'available', 'noop'].includes(status)) || (filter === 'external' && table?.scope !== 'site');
      row.hidden = !(matchesSearch && matchesFilter);
    });
    updateMaintenanceSelection();
  }

  function selectedMaintenanceNames() {
    return $$('.vdb-tool-check:checked', app).map(check => check.value);
  }

  function tableByName(name) {
    return (state.maintenance?.tables || []).find(table => table.name === name) || null;
  }

  function bindMaintenanceEvents() {
    $('#vdb-maint-load-more')?.addEventListener('click', loadMoreMaintenance);
    $$('.vdb-tool-check', app).forEach(check => check.addEventListener('change', updateMaintenanceSelection));
    $('#vdb-select-all-tools')?.addEventListener('change', event => {
      visibleMaintenanceRows().forEach(row => {
        const check = $('.vdb-tool-check', row);
        if (check) check.checked = event.target.checked;
      });
      updateMaintenanceSelection();
    });
    $('#vdb-maint-search')?.addEventListener('input', debounce(event => {
      state.maintenanceSearch = event.target.value;
      applyMaintenanceFilter();
    }, 120));
    $('#vdb-maint-filter')?.addEventListener('change', event => {
      state.maintenanceFilter = event.target.value;
      applyMaintenanceFilter();
    });
    $('#vdb-select-recommended')?.addEventListener('click', () => {
      $$('.vdb-tool-check', app).forEach(check => {
        const table = tableByName(check.value);
        check.checked = !!table?.recommended;
      });
      updateMaintenanceSelection();
    });
    $('#vdb-clear-selected')?.addEventListener('click', () => {
      $$('.vdb-tool-check', app).forEach(check => { check.checked = false; });
      updateMaintenanceSelection();
    });
    $('#vdb-check-selected')?.addEventListener('click', () => requestTableActions('CHECK'));
    $('#vdb-analyze-selected')?.addEventListener('click', () => requestTableActions('ANALYZE'));
    $('#vdb-repair-selected')?.addEventListener('click', () => requestTableActions('REPAIR'));
    $('#vdb-optimize-selected')?.addEventListener('click', () => requestTableActions('OPTIMIZE'));
    $$('[data-maint-action]', app).forEach(button => button.addEventListener('click', () => requestTableActions(button.dataset.maintAction, [button.dataset.table])));
  }

  function requestTableActions(action, names = null) {
    const selectedNames = (names || selectedMaintenanceNames()).filter(Boolean);
    if (!selectedNames.length) {
      showNotice('Select at least one table first.', 'error');
      return;
    }

    const tables = selectedNames.map(tableByName).filter(Boolean);
    if (action === 'OPTIMIZE') {
      const blocked = tables.filter(table => !table.optimizable);
      if (blocked.length) {
        showNotice(`${blocked.length} selected table(s) are not considered safely optimizable. Remove them from the selection first.`, 'error');
        return;
      }
      openMaintenanceConfirmation('OPTIMIZE', tables);
      return;
    }
    if (action === 'REPAIR') {
      const blocked = tables.filter(table => !table.repairable);
      if (blocked.length) {
        showNotice(`${blocked.length} selected table(s) use a storage engine that Volixta will not repair. Remove them from the selection first.`, 'error');
        return;
      }
      openMaintenanceConfirmation('REPAIR', tables);
      return;
    }

    runTableActions(action, selectedNames);
  }

  function openMaintenanceConfirmation(action, tables) {
    const isOptimize = action === 'OPTIMIZE';
    const overhead = tables.reduce((sum, table) => sum + Number(table.free_bytes || 0), 0);
    const preview = tables.slice(0, 6).map(table => `<li><strong>${esc(table.name)}</strong><span>${esc(table.engine)} · ${esc(bytes(table.size_bytes))}${table.scope !== 'site' ? ' · Other / network prefix' : ''}${table.large_table ? ' · LARGE TABLE' : ''}${isOptimize ? ` · ${esc(bytes(table.free_bytes))} reported free` : ''}</span></li>`).join('');
    const more = tables.length > 6 ? `<li class="is-more">+ ${number(tables.length - 6)} more table(s)</li>` : '';
    const title = isOptimize ? `Optimize ${number(tables.length)} table(s)?` : `Repair ${number(tables.length)} table(s)?`;
    const detail = isOptimize ? `Reported internal free-space estimate: ${esc(bytes(overhead))} (not guaranteed recoverable disk space)` : 'Repair is limited to storage engines that support this maintenance command.';
    const largeCount = tables.filter(table => table.large_table).length;
    const outsideCount = tables.filter(table => table.scope !== 'site').length;
    const warningTitle = isOptimize ? 'Optimization may rebuild tables' : 'Repair can rewrite table data and indexes';
    const warningText = (isOptimize
      ? 'This can temporarily increase disk usage and database load, and can lock tables. InnoDB overhead is not a promise of recovered disk space.'
      : 'Use REPAIR only after CHECK indicates a problem or when you have a specific reason. Keep a backup of important data.')
      + (largeCount ? ` ${largeCount} large table(s) (512 MB or more): allow extra disk space and run during low traffic.` : '')
      + (outsideCount ? ` ${outsideCount} selected table(s) have a different or network prefix; confirm ownership before proceeding.` : '');
    openModal(`<div class="vdb-modal-head"><div><span class="vdb-eyebrow">Confirm maintenance</span><h2>${title}</h2><p>${detail}</p></div><button class="vdb-modal-close" data-close-modal>×</button></div><div class="vdb-modal-body"><div class="vdb-opt-confirm-warning"><strong>${warningTitle}</strong><p>${warningText}</p></div><ul class="vdb-opt-confirm-list">${preview}${more}</ul><label class="vdb-confirm-check"><input type="checkbox" id="vdb-maint-confirm-check"><span><strong>I understand the operation and have a recent backup if this site is important.</strong><small>This confirmation is required before running ${action}.</small></span></label></div><div class="vdb-modal-footer"><button class="vdb-button is-ghost" data-close-modal>Cancel</button><button class="vdb-button ${isOptimize ? 'is-primary' : 'is-danger'}" id="vdb-confirm-maintenance" disabled>${isOptimize ? 'Optimize tables' : 'Repair tables'}</button></div>`);
    const checkbox = $('#vdb-maint-confirm-check', modal);
    const confirm = $('#vdb-confirm-maintenance', modal);
    checkbox?.addEventListener('change', () => { confirm.disabled = !checkbox.checked; });
    confirm?.addEventListener('click', () => {
      const names = tables.map(table => table.name);
      closeModal();
      runTableActions(action, names, true);
    });
  }

  function maintenanceRow(name) {
    return $$('[data-maint-row]', app).find(row => row.dataset.maintRow === name) || null;
  }

  async function runTableActions(action, names, confirmed = false) {
    const uniqueNames = Array.from(new Set(names || []));
    if (!uniqueNames.length) return;
    const buttons = [$('#vdb-check-selected'), $('#vdb-analyze-selected'), $('#vdb-repair-selected'), $('#vdb-optimize-selected')].filter(Boolean);
    buttons.forEach(button => { button.disabled = true; });
    let succeeded = 0;
    let reclaimed = 0;
    let innodbFreeChange = 0;
    let warningsCount = 0;
    const maintenanceNotes = [];
    const labels = { CHECK: 'Check', ANALYZE: 'Analyze', REPAIR: 'Repair', OPTIMIZE: 'Optimize' };
    const running = { CHECK: 'Checking', ANALYZE: 'Analyzing', REPAIR: 'Repairing', OPTIMIZE: 'Optimizing' };

    for (const name of uniqueNames) {
      const row = maintenanceRow(name);
      const status = row ? $('.vdb-tool-status', row) : null;
      if (status) {
        status.className = 'vdb-tool-status is-running';
        status.textContent = `${running[action] || 'Running'}…`;
      }
      try {
        const confirmation = confirmed && ['OPTIMIZE', 'REPAIR'].includes(action) ? `${action}:${name}` : '';
        const result = await api('/table/action', { method: 'POST', body: JSON.stringify({ table: name, action, confirmation }) });
        const messages = (result.result || []).map(item => item.Msg_text).filter(Boolean);
        reclaimed += Number(result.estimated_reclaimed_bytes || 0);
        innodbFreeChange += Number(result.innodb_internal_free_change_bytes || 0);
        const warnings = Array.isArray(result.warnings) ? result.warnings : [];
        warningsCount += warnings.length;
        warnings.forEach(message => maintenanceNotes.push(`${name}: ${message}`));
        if (status) {
          status.className = 'vdb-tool-status is-success';
          status.textContent = warnings.length ? `OK · ${warnings.join(' · ')}` : (messages.find(message => message === 'OK') || messages[0] || 'Done');
          status.title = warnings.join(' · ');
        }
        succeeded += 1;
      } catch (error) {
        maintenanceNotes.push(`${name}: ${error.message}`);
        if (status) {
          status.className = 'vdb-tool-status is-error';
          status.textContent = error.message;
        }
      }
    }

    buttons.forEach(button => { button.disabled = false; });
    state.maintenanceNotes = maintenanceNotes;
    const label = labels[action] || action;
    const suffix = action === 'OPTIMIZE'
      ? `${reclaimed > 0 ? ` · ${bytes(reclaimed)} decrease in reported free space (non-InnoDB)` : ''}${innodbFreeChange > 0 ? ` · ${bytes(innodbFreeChange)} InnoDB internal free-space change (not disk reclaimed)` : ''}`
      : '';
    showNotice(`${label} finished for ${succeeded}/${uniqueNames.length} table(s)${suffix}${warningsCount ? ` · ${warningsCount} server note(s)` : ''}.`, succeeded === uniqueNames.length ? 'success' : 'error');

    try {
      const fresh = await api('/maintenance?page=1&per_page=75');
      renderMaintenance(fresh);
    } catch (error) {
      // Keep the current table and status messages if the refresh fails.
    }
  }

  async function initTools() {
    try {
      await loadMaintenance(true);
    } catch (error) {
      app.innerHTML = empty('Could not load database optimization', error.message);
    }
  }

  async function saveReviewDecision(decision) {
    const prompt = cfg.reviewPrompt || {};
    const body = new URLSearchParams();
    body.set('action', 'volixta_dbm_review_prompt');
    body.set('nonce', String(prompt.nonce || ''));
    body.set('decision', decision);

    const response = await fetch(String(prompt.ajaxUrl || ''), {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
      body: body.toString(),
    });
    const payload = await response.json().catch(() => null);
    if (!response.ok || !payload?.success) {
      throw new Error(payload?.data?.message || 'Could not save the review preference.');
    }
  }

  function initReviewPrompt() {
    const prompt = cfg.reviewPrompt || {};
    if (!prompt.show || !prompt.ajaxUrl || !prompt.nonce || !prompt.reviewUrl) return;
    if (document.getElementById('vdb-review-prompt')) return;

    try {
      if (window.sessionStorage.getItem('volixtaDbmReviewHidden') === '1') return;
    } catch (error) {
      // sessionStorage can be unavailable in hardened browser contexts.
    }

    const copy = prompt.copy || {};
    const root = document.createElement('div');
    root.id = 'vdb-review-prompt';
    root.className = 'vdb-review-overlay';
    root.innerHTML = `
      <section class="vdb-review-card" role="dialog" aria-modal="true" aria-labelledby="vdb-review-title" aria-describedby="vdb-review-message">
        <button class="vdb-review-close" type="button" aria-label="${attr(copy.close || 'Close and remind me later')}">
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>
        </button>
        <div class="vdb-review-icon" aria-hidden="true">
          <svg viewBox="0 0 48 48"><ellipse cx="24" cy="12" rx="14" ry="6"/><path d="M10 12v12c0 3.3 6.3 6 14 6s14-2.7 14-6V12M10 24v12c0 3.3 6.3 6 14 6s14-2.7 14-6V24"/></svg>
        </div>
        <div class="vdb-review-content">
          <span class="vdb-review-eyebrow">${esc(copy.eyebrow || 'A small favor')}</span>
          <h2 id="vdb-review-title">${esc(copy.title || 'Enjoying Volixta Database Manager?')}</h2>
          <div class="vdb-review-stars" aria-hidden="true">★★★★★</div>
          <p id="vdb-review-message">${esc(copy.message || '')}</p>
          <div class="vdb-review-actions">
            <a class="vdb-review-primary" href="${attr(prompt.reviewUrl)}" target="_blank" rel="noopener noreferrer">${esc(copy.review || 'Leave a review')}</a>
            <button class="vdb-review-later" type="button">${esc(copy.later || 'Remind me later')}</button>
            <button class="vdb-review-dismiss" type="button">${esc(copy.dismiss || "Don't ask again")}</button>
          </div>
        </div>
      </section>`;

    document.body.appendChild(root);
    window.requestAnimationFrame(() => root.classList.add('is-visible'));

    const reviewLink = $('.vdb-review-primary', root);
    const laterButton = $('.vdb-review-later', root);
    const dismissButton = $('.vdb-review-dismiss', root);
    const closeButton = $('.vdb-review-close', root);
    let pending = false;

    const hideForSession = () => {
      try { window.sessionStorage.setItem('volixtaDbmReviewHidden', '1'); } catch (error) { /* no-op */ }
    };

    const closePrompt = () => {
      hideForSession();
      root.classList.remove('is-visible');
      root.classList.add('is-closing');
      window.setTimeout(() => root.remove(), 180);
      document.removeEventListener('keydown', onKeydown);
    };

    const decide = async (decision) => {
      if (pending) return;
      pending = true;
      root.classList.add('is-busy');
      try {
        await saveReviewDecision(decision);
      } catch (error) {
        showNotice(error.message || 'Could not save the review preference.', 'error');
      } finally {
        closePrompt();
      }
    };

    const onKeydown = (event) => {
      if (event.key === 'Escape') {
        event.preventDefault();
        decide('later');
      }
    };

    // Opening the review page is not proof that a review was submitted.
    // Keep the prompt state unchanged; only "Don't ask again" may dismiss it permanently.
    laterButton?.addEventListener('click', () => decide('later'));
    dismissButton?.addEventListener('click', () => decide('dismiss'));
    closeButton?.addEventListener('click', () => decide('later'));
    root.addEventListener('click', (event) => {
      if (event.target === root) decide('later');
    });
    document.addEventListener('keydown', onKeydown);
    window.setTimeout(() => reviewLink?.focus(), 80);
  }

  async function init() {
    syncFullscreenFix(cfg.interfaceMode || 'immersive');
    // On small screens the sidebar becomes a horizontal tab strip. Keep the
    // selected view visible, including Volixta Ecosystem at the far end.
    const nav = $('.vdb-nav');
    if (nav && window.matchMedia('(max-width: 700px)').matches) {
      const active = $('.vdb-nav-link.is-active', nav);
      if (active) {
        nav.scrollLeft += active.getBoundingClientRect().left - nav.getBoundingClientRect().left
          - (nav.clientWidth - active.clientWidth) / 2;
      }
    }
    bindInterfacePreview();
    window.setTimeout(initReviewPrompt, 700);
    const view = cfg.view || 'overview';
    if (view === 'tables') return initTables();
    if (view === 'options') return initOptions();
    if (view === 'cleanup') return initCleanup();
    if (view === 'tools') return initTools();
    if (view === 'settings' || view === 'ecosystem') return Promise.resolve();
    return initOverview();
  }

  init();
})();
