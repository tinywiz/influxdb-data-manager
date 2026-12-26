(function () {
  'use strict';

  const $ = (id) => document.getElementById(id);
  const meta = (name) => {
    const el = document.querySelector('meta[name="' + name + '"]');
    return el ? el.content : '';
  };
  const body = document.body;
  const canEdit = body.dataset.canEdit === '1';
  const isAdmin = body.dataset.isAdmin === '1';
  const currentUserId = Number(body.dataset.userId || 0);
  let csrf = meta('csrf-token');
  let LOCALE = 'sv';
  let I18N = {};

  function T(text, params) {
    let out = Object.prototype.hasOwnProperty.call(I18N, text) ? I18N[text] : text;
    if (params) {
      Object.keys(params).forEach(function (key) {
        out = out.split('{' + key + '}').join(String(params[key]));
      });
    }
    return out;
  }

  async function loadLocaleData() {
    try {
      const res = await fetch('api.php?action=locale', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
      if (!res.ok) return;
      const data = await res.json();
      if (data && data.locale) {
        LOCALE = data.locale;
        I18N = (data.strings && typeof data.strings === 'object') ? data.strings : {};
        document.documentElement.lang = LOCALE;
      }
    } catch (e) { /* template language still applies */ }
  }

  function bindLanguageLinks() {
    document.querySelectorAll('a[hreflang]').forEach(function (link) {
      link.addEventListener('click', function () {
        if (window.location.hash) link.href = link.href.replace(/#.*$/, '') + window.location.hash;
      });
    });
  }

  const state = {
    connections: [],
    activeConnectionId: null,
    orgs: [],
    org: null,
    buckets: [],
    bucket: null,
    measurement: null,
    measurements: [],
    fields: [],
    tagKeys: [],
    rows: [],
    hasMore: false,
    table: null,
    chart: null,
    previewChart: null,
    selected: new Map(),
    preview: null,
    transformRows: [],
    previewApplyKind: null,
    tagRowSeq: 0,
    lastDataRequest: 0,
    initialLoadStarted: false,
    users: [],
    auditLoaded: false,
    rebuild: {
      jobs: [],
      job: null,
      driving: false,
      stopRequested: false,
      formSource: null,
      deleteJobId: null
    },
    deleteMeasurement: null,
  };

  const COLORS = ['#0d6efd', '#20c997', '#fd7e14', '#6f42c1', '#d63384', '#0dcaf0', '#ffc107', '#198754', '#dc3545', '#6c757d', '#3d8bfd', '#75b798', '#f59f00', '#a370f7', '#e685b5', '#3dd5f3'];

  // ---------------------------------------------------------------------
  // Generic helpers
  // ---------------------------------------------------------------------

  function esc(value) {
    return String(value === null || value === undefined ? '' : value).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  function pad(n) { return String(n).padStart(2, '0'); }

  function toLocalInput(d) {
    return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()) + 'T' + pad(d.getHours()) + ':' + pad(d.getMinutes()) + ':' + pad(d.getSeconds());
  }

  function setDefaultTimes() {
    const now = new Date();
    const from = new Date(now.getTime() - 24 * 3600 * 1000);
    $('startTime').value = toLocalInput(from);
    $('stopTime').value = toLocalInput(now);
  }

  function parseLocalDate(id) {
    const value = $(id).value;
    const date = value ? new Date(value) : null;
    return date && !isNaN(date.getTime()) ? date : null;
  }

  function setTimeRange(start, stop, fetchData) {
    $('startTime').value = toLocalInput(start);
    $('stopTime').value = toLocalInput(stop);
    if (fetchData && state.measurement) loadData();
  }

  function applyTimePreset(preset) {
    const stop = new Date();
    const start = new Date(stop);
    if (preset === '1y') start.setFullYear(start.getFullYear() - 1);
    else {
      const amount = Number.parseInt(preset, 10);
      if (!Number.isFinite(amount) || amount < 1) return;
      start.setDate(start.getDate() - amount);
    }
    setTimeRange(start, stop, true);
  }

  function shiftCalendar(date, unit, amount) {
    const moved = new Date(date);
    if (unit === 'day') moved.setDate(moved.getDate() + amount);
    else if (unit === 'week') moved.setDate(moved.getDate() + amount * 7);
    else if (unit === 'month') {
      const day = moved.getDate();
      moved.setDate(1);
      moved.setMonth(moved.getMonth() + amount);
      const lastDay = new Date(moved.getFullYear(), moved.getMonth() + 1, 0).getDate();
      moved.setDate(Math.min(day, lastDay));
    } else if (unit === 'year') {
      const month = moved.getMonth(), day = moved.getDate();
      moved.setDate(1);
      moved.setFullYear(moved.getFullYear() + amount);
      moved.setMonth(month);
      const lastDay = new Date(moved.getFullYear(), month + 1, 0).getDate();
      moved.setDate(Math.min(day, lastDay));
    }
    return moved;
  }

  function shiftTimeRange(direction) {
    const start = parseLocalDate('startTime'), stop = parseLocalDate('stopTime');
    if (!start || !stop || stop <= start) {
      notify(T('Ange ett giltigt Från/Till-intervall innan du flyttar det.'), 'warning');
      return;
    }
    const unit = $('timeShiftUnit').value;
    setTimeRange(shiftCalendar(start, unit, direction), shiftCalendar(stop, unit, direction), true);
  }

  const timeFormatter = new Intl.DateTimeFormat('sv-SE', { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit' });

  function fmtTime(iso) {
    const d = new Date(iso);
    if (isNaN(d.getTime())) return String(iso || '');
    return timeFormatter.format(d);
  }

  function fmtValue(value, type) {
    if (value === null || value === undefined) return '–';
    if (type === 'bool') return value === true || value === 'true' || value === 1 || value === '1' ? 'true' : 'false';
    if (typeof value === 'object') return JSON.stringify(value);
    return String(value);
  }

  function sortedTagEntries(tags) {
    return Object.keys(tags || {}).sort().map(function (k) { return [k, String(tags[k])]; });
  }

  function tagsText(tags) {
    const entries = sortedTagEntries(tags);
    if (!entries.length) return '—';
    return entries.map(function (e) { return e[0] + '=' + e[1]; }).join(' · ');
  }

  function tagsHtml(tags) {
    const entries = sortedTagEntries(tags);
    if (!entries.length) return '<span class="text-body-secondary">—</span>';
    return entries.map(function (e) { return '<span class="tag-chip">' + esc(e[0] + '=' + e[1]) + '</span>'; }).join('');
  }

  function rowKey(row) {
    return JSON.stringify([row.time, row.measurement, row.field, sortedTagEntries(row.tags)]);
  }

  function selectionFromRows(rows) {
    return rows.map(function (r) {
      return { time: r.time, measurement: r.measurement, tags: r.tags || {}, field: r.field };
    });
  }

  function uniquePointCount(rows) {
    const set = new Set();
    rows.forEach(function (r) { set.add(JSON.stringify([r.time, r.measurement, sortedTagEntries(r.tags)])); });
    return set.size;
  }

  function notify(message, type, delay) {
    type = type || 'info';
    message = T(message);
    const el = document.createElement('div');
    el.className = 'toast align-items-center text-bg-' + type + ' border-0';
    el.setAttribute('role', 'alert');
    el.innerHTML = '<div class="d-flex"><div class="toast-body">' + esc(message) + '</div>' +
      '<button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast" aria-label="' + esc(T('Stäng')) + '"></button></div>';
    $('toastArea').appendChild(el);
    const toast = new bootstrap.Toast(el, { delay: delay || (type === 'danger' ? 12000 : 6000) });
    el.addEventListener('hidden.bs.toast', function () { el.remove(); });
    toast.show();
  }

  function showError(e) {
    notify(e && e.message ? e.message : String(e), 'danger');
  }

  let busyDepth = 0;
  function busy(on, text) {
    if (on) {
      busyDepth++;
      $('busyText').textContent = T(text || T('Arbetar…'));
      $('busyOverlay').classList.remove('d-none');
    } else {
      busyDepth = Math.max(0, busyDepth - 1);
      if (busyDepth === 0) $('busyOverlay').classList.add('d-none');
    }
  }

  async function withBusy(fn, text) {
    busy(true, text);
    try { return await fn(); } finally { busy(false); }
  }

  // ---------------------------------------------------------------------
  // API
  // ---------------------------------------------------------------------

  async function api(action, params, method) {
    params = params || {};
    method = method || 'GET';
    let url = 'api.php?action=' + encodeURIComponent(action);
    const opts = { method: method, credentials: 'same-origin', headers: { 'Accept': 'application/json' } };
    if (method === 'GET') {
      const q = new URLSearchParams();
      Object.entries(params).forEach(function (entry) {
        const v = entry[1];
        if (v !== undefined && v !== null && v !== '') q.append(entry[0], String(v));
      });
      const s = q.toString();
      if (s) url += '&' + s;
    } else {
      opts.headers['Content-Type'] = 'application/json';
      opts.headers['X-CSRF-Token'] = csrf;
      opts.body = JSON.stringify(params);
    }
    const res = await fetch(url, opts);
    let data = null;
    try { data = await res.json(); } catch (e) { /* handled below */ }
    if (res.status === 401) {
      window.location.reload();
      throw new Error(T('Din inloggning har gått ut.'));
    }
    if (!data) {
      const type = (res.headers.get('Content-Type') || '').toLowerCase();
      const hint = res.status >= 500
        ? T('Servern returnerade en felsida i stället för appens JSON-svar. Felet kan ha uppstått innan API-felhanteringen, till exempel vid PHP-start eller databasåtkomst. Kontrollera PHP-/Apache- eller containerloggen.')
        : T('Servern returnerade ett tomt eller ogiltigt API-svar. Kontrollera PHP-/Apache- eller containerloggen om problemet fortsätter.');
      throw new Error(T('Ogiltigt svar från servern (HTTP {status}, {type}). ', { status: res.status, type: type || T('okänd innehållstyp') }) + hint);
    }
    if (!res.ok || data.error) throw new Error(data.error || T('Något gick fel (HTTP {status}).', { status: res.status }));
    return data;
  }

  function filenameFromDisposition(header, fallback) {
    if (!header) return fallback;
    const m = /filename="?([^";]+)"?/i.exec(header);
    return m ? m[1] : fallback;
  }

  async function postForBlob(action, params) {
    const res = await fetch('api.php?action=' + encodeURIComponent(action), {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf, 'Accept': 'application/json, application/octet-stream' },
      body: JSON.stringify(params || {})
    });
    if (res.status === 401) { window.location.reload(); throw new Error(T('Inloggningen har gått ut.')); }
    const ct = (res.headers.get('Content-Type') || '').toLowerCase();
    const isDownload = (res.headers.get('Content-Disposition') || '').toLowerCase().indexOf('attachment') === 0;
    if (!res.ok || (ct.indexOf('application/json') === 0 && !isDownload)) {
      let message = T('Nedladdningen misslyckades (HTTP {status}).', { status: res.status });
      try { const j = await res.json(); if (j && j.error) message = j.error; }
      catch (e) {
        if (res.status >= 500) message += ' ' + T('Servern returnerade ingen JSON-förklaring. Kontrollera PHP-/Apache- eller containerloggen.');
      }
      throw new Error(message);
    }
    return { blob: await res.blob(), filename: filenameFromDisposition(res.headers.get('Content-Disposition'), 'download') };
  }

  function saveBlob(blob, filename) {
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(function () { URL.revokeObjectURL(url); }, 2000);
  }

  // ---------------------------------------------------------------------
  // Navigation, tabs, theme, session
  // ---------------------------------------------------------------------

  function showSection(name) {
    const target = $('section-' + name);
    if (!target) name = 'explore';
    document.querySelectorAll('.app-section').forEach(function (s) { s.classList.add('d-none'); });
    ( $('section-' + name) || $('section-explore') ).classList.remove('d-none');
    document.querySelectorAll('#mainTabs [data-section]').forEach(function (b) {
      const current = b.dataset.section === name;
      b.classList.toggle('active', current);
      if (current) b.setAttribute('aria-current', 'page'); else b.removeAttribute('aria-current');
    });
    try { history.replaceState(null, '', '#' + name); } catch (e) { /* ignore */ }
    if (name === 'users' && isAdmin) loadUsers().catch(showError);
    if (name === 'connections' && isAdmin) renderConnectionsTable();
    if (name === 'migration' && isAdmin) enterMigrationSection();
    if (name === 'audit' && isAdmin) loadAudit().catch(showError);
    if (name === 'account') updateAccountInfo();
    setSidebarOpen(false);
  }

  function setSidebarOpen(open) {
    document.body.classList.toggle('app-sidebar-open', !!open);
    const toggle = $('sidebarToggle');
    if (toggle) toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
  }

  function updateAccountInfo() {
    if ($('accountName')) $('accountName').textContent = body.dataset.username || '';
    if ($('accountRole')) $('accountRole').textContent = body.dataset.role || '';
  }

  function bindTheme() {
    $('themeToggle').addEventListener('click', function () {
      const root = document.documentElement;
      const next = root.getAttribute('data-bs-theme') === 'dark' ? 'light' : 'dark';
      root.setAttribute('data-bs-theme', next);
      try { localStorage.setItem('idm-theme', next); } catch (e) { /* ignore */ }
      if (state.rows.length) buildChart();
      if (state.preview) buildPreviewChart(state.preview);
    });
  }

  // ---------------------------------------------------------------------
  // Connections, organizations, buckets and metadata
  // ---------------------------------------------------------------------

  function renderConnectionSelect() {
    const sel = $('connectionSelect');
    if (!state.connections.length) {
      sel.innerHTML = '<option value="">' + esc(T('Ingen anslutning')) + '</option>';
      sel.disabled = true;
      return;
    }
    sel.disabled = false;
    sel.innerHTML = state.connections.map(function (c) {
      return '<option value="' + c.id + '">' + esc(c.name) + '</option>';
    }).join('');
    sel.value = state.activeConnectionId ? String(state.activeConnectionId) : String(state.connections[0].id);
    updateExploreScope();
  }

  function updateExploreScope() {
    const target = $('exploreScope');
    if (!target) return;
    const connection = state.connections.find(function (item) { return item.id === state.activeConnectionId; });
    const parts = [
      [T('Anslutning'), connection ? connection.name : T('Ingen anslutning')],
      [T('Organisation'), state.org || T('Ingen organisation vald')],
      [T('Bucket'), state.bucket || T('Ingen bucket vald')],
      [T('Measurement'), state.measurement || T('Ingen measurement vald')]
    ];
    target.innerHTML = parts.map(function (part) {
      return '<span class="badge text-bg-light border"><span class="text-body-secondary">' + esc(part[0]) + ':</span> ' + esc(part[1]) + '</span>';
    }).join('');
  }

  function showNoConnection() {
    $('noConnection').classList.remove('d-none');
    $('noConnectionText').textContent = isAdmin
      ? T(' Gå till fliken Anslutningar och lägg till URL, organisation och API-token.')
      : T(' Be en administratör att lägga till en InfluxDB-anslutning.');
    $('exploreBody').classList.add('d-none');
    $('orgSelect').innerHTML = '';
    $('orgSelect').disabled = true;
    $('importBucketLabel').textContent = '–';
    state.rows = [];
    state.buckets = [];
    state.measurements = [];
    state.bucket = null;
    state.measurement = null;
    destroyChart();
    if (state.table) state.table.clear().draw();
    $('resultSummary').textContent = '';
    $('chartWrap').classList.add('d-none');
    $('chartEmpty').classList.remove('d-none');
    syncImportBucketSelect();
    refreshRebuildForm();
  }

  function showExplore() {
    $('noConnection').classList.add('d-none');
    $('exploreBody').classList.remove('d-none');
  }

  async function refreshConnections() {
    const j = await api('connections');
    state.connections = j.connections || [];
    state.activeConnectionId = j.active_id || null;
    renderConnectionSelect();
    renderConnectionsTable();
    if (!state.connections.length) {
      showNoConnection();
      if (isAdmin) showSection('connections');
      return false;
    }
    showExplore();
    return true;
  }

  async function loadOrganizations() {
    const j = await api('organizations');
    state.orgs = j.orgs || [];
    if (!state.orgs.length) state.orgs = [{ id: '', name: j.default || '', description: '' }];
    let saved = null;
    try { saved = localStorage.getItem('idm-org-' + state.activeConnectionId); } catch (e) { /* ignore */ }
    const names = state.orgs.map(function (o) { return o.name; });
    state.org = (saved && names.indexOf(saved) >= 0) ? saved : (j.default || names[0] || null);
    renderOrgSelect();
  }

  function renderOrgSelect() {
    const sel = $('orgSelect');
    sel.disabled = !state.orgs.length;
    sel.innerHTML = state.orgs.map(function (o) {
      return '<option value="' + esc(o.name) + '">' + esc(o.name) + '</option>';
    }).join('');
    if (state.org !== null) sel.value = state.org;
    updateExploreScope();
  }

  async function loadBuckets() {
    if (!state.org) return;
    const j = await api('buckets', { org: state.org });
    state.buckets = j.buckets || [];
    const sel = $('bucketSelect');
    const previous = state.bucket;
    sel.innerHTML = state.buckets.length
      ? state.buckets.map(function (b) {
        const label = b.name + (b.type === 'system' ? ' (system)' : '');
        return '<option value="' + esc(b.name) + '">' + esc(label) + '</option>';
      }).join('')
      : '<option value="">' + esc(T('Inga buckets')) + '</option>';
    if (state.buckets.length) {
      const names = state.buckets.map(function (b) { return b.name; });
      state.bucket = (previous && names.indexOf(previous) >= 0) ? previous : names[0];
      sel.value = state.bucket;
    } else {
      state.bucket = null;
    }
    updateExploreScope();
    $('importBucketLabel').textContent = state.bucket || '–';
    await loadMeasurements();
  }

  function syncImportBucketSelect() {
    const sel = $('importBucketSelect');
    if (!sel) return;
    sel.innerHTML = state.buckets.length
      ? state.buckets.map(function (b) { return '<option value="' + esc(b.name) + '">' + esc(b.name) + '</option>'; }).join('')
      : '<option value="">' + esc(T('Inga buckets')) + '</option>';
    if (state.bucket) sel.value = state.bucket;
  }

  async function setActiveBucket(bucket) {
    if (!bucket || bucket === state.bucket) return;
    state.bucket = bucket;
    state.measurement = null;
    updateExploreScope();
    state.rows = [];
    state.selected.clear();
    $('bucketSelect').value = bucket;
    $('importBucketLabel').textContent = bucket;
    destroyChart();
    if (state.table) state.table.clear().draw();
    updateSelectionUi();
    try {
      await withBusy(loadMeasurements, T('Hämtar measurements…'));
    } catch (e) {
      showError(e);
    } finally {
      syncImportBucketSelect();
      refreshRebuildForm();
    }
  }

  async function loadMeasurements(preferredName) {
    const sel = $('measurementSelect');
    syncImportBucketSelect();
    state.measurements = [];
    state.fields = [];
    state.tagKeys = [];
    sel.innerHTML = '';
    $('fieldSelect').innerHTML = '<option value="">' + esc(T('Alla fields')) + '</option>';
    $('tagKeyList').innerHTML = '';
    clearTagFilters();
    if (!state.bucket) {
      state.measurement = null;
      updateExploreScope();
      state.rows = [];
      if (state.table) state.table.clear().draw();
      $('resultSummary').textContent = T('Ingen bucket vald.');
      destroyChart();
      refreshRebuildForm();
      return;
    }
    const lookback = $('lookbackSelect').value || '-30d';
    const j = await api('measurements', { bucket: state.bucket, lookback: lookback, org: state.org });
    const names = Array.from(new Set(j.items || []));
    // A verified staging measurement may contain only data outside the
    // metadata lookback. Make it selectable anyway after activation.
    if (preferredName && names.indexOf(preferredName) < 0) names.push(preferredName);
    state.measurements = names;
    sel.innerHTML = names.length
      ? names.map(function (n) { return '<option value="' + esc(n) + '">' + esc(n) + '</option>'; }).join('')
      : '<option value="">' + esc(T('Inga measurements')) + '</option>';
    if (!names.length) {
      state.measurement = null;
      updateExploreScope();
      state.rows = [];
      if (state.table) state.table.clear().draw();
      $('resultSummary').textContent = T('Inga measurements hittades i sökfönstret.');
      destroyChart();
      refreshRebuildForm();
      return;
    }
    state.measurement = (preferredName && names.indexOf(preferredName) >= 0) ? preferredName : names[0];
    sel.value = state.measurement;
    updateExploreScope();
    await loadFieldsAndTags();
    await loadData();
    refreshRebuildForm();
  }

  async function loadFieldsAndTags() {
    if (!state.bucket || !state.measurement) return;
    const lookback = $('lookbackSelect').value || '-30d';
    const [fields, tagKeys] = await Promise.all([
      api('fields', { bucket: state.bucket, measurement: state.measurement, lookback: lookback, org: state.org }),
      api('tag_keys', { bucket: state.bucket, measurement: state.measurement, lookback: lookback, org: state.org })
    ]);
    state.fields = fields.items || [];
    state.tagKeys = tagKeys.items || [];
    const currentField = $('fieldSelect').value;
    $('fieldSelect').innerHTML = '<option value="">' + esc(T('Alla fields')) + '</option>' + state.fields.map(function (f) {
      return '<option value="' + esc(f) + '">' + esc(f) + '</option>';
    }).join('');
    if (currentField && state.fields.indexOf(currentField) >= 0) $('fieldSelect').value = currentField;
    $('tagKeyList').innerHTML = state.tagKeys.map(function (k) {
      return '<option value="' + esc(k) + '"></option>';
    }).join('');
  }

  async function activateConnection(id) {
    await api('connections.activate', { id: id }, 'POST');
    state.activeConnectionId = id;
    // Clear context tied to the previous server.
    state.bucket = null;
    state.measurement = null;
    state.bucket = null;
    state.rows = [];
    state.selected.clear();
    clearTagFilters();
    if (state.table) state.table.clear().draw();
    destroyChart();
    renderConnectionsTable();
    await loadOrganizations();
    await loadBuckets();
  }

  async function onConnectionSelectChanged() {
    const id = Number($('connectionSelect').value);
    if (!id || id === state.activeConnectionId) return;
    await withBusy(function () { return activateConnection(id); }, T('Byter anslutning…'));
    refreshRebuildForm();
  }

  async function onOrganizationChanged() {
    state.org = $('orgSelect').value || null;
    if (!state.org) return;
    try { localStorage.setItem('idm-org-' + state.activeConnectionId, state.org); } catch (e) { /* ignore */ }
    state.bucket = null;
    state.measurement = null;
    state.rows = [];
    state.selected.clear();
    clearTagFilters();
    destroyChart();
    await withBusy(function () { return loadBuckets(); }, T('Hämtar buckets…'));
    refreshRebuildForm();
  }

  // ---------------------------------------------------------------------
  // Tag filter rows
  // ---------------------------------------------------------------------

  function clearTagFilters() {
    if ($('tagFilters')) $('tagFilters').innerHTML = '';
  }

  function addTagFilterRow() {
    const wrap = $('tagFilters');
    if (!wrap) return;
    state.tagRowSeq++;
    const id = 'tagdl-' + state.tagRowSeq;
    const row = document.createElement('div');
    row.className = 'tag-filter-row d-flex flex-wrap gap-2 align-items-center';
    row.innerHTML = '<input class="form-control form-control-sm tag-key flex-grow-1" list="tagKeyList" placeholder="' + esc(T('Taggnyckel')) + '" aria-label="' + esc(T('Taggnyckel')) + '" style="min-width:130px;max-width:260px">' +
      '<input class="form-control form-control-sm tag-value flex-grow-1" list="' + id + '" placeholder="' + esc(T('Taggvärde')) + '" aria-label="' + esc(T('Taggvärde')) + '" style="min-width:130px;max-width:260px">' +
      '<button class="btn btn-sm btn-outline-danger remove-tag" type="button" aria-label="' + esc(T('Ta bort tag-filter')) + '">' + esc(T('Ta bort')) + '</button>' +
      '<datalist id="' + id + '"></datalist>';
    wrap.appendChild(row);
    const keyInput = row.querySelector('.tag-key');
    const valueInput = row.querySelector('.tag-value');
    row.querySelector('.remove-tag').addEventListener('click', function () { row.remove(); });
    keyInput.addEventListener('change', async function () {
      const key = keyInput.value.trim();
      if (!key || !state.measurement) return;
      try {
        const j = await api('tag_values', {
          bucket: state.bucket, measurement: state.measurement, tag: key,
          lookback: $('lookbackSelect').value || '-30d', org: state.org
        });
        const dl = $(id);
        dl.innerHTML = (j.items || []).map(function (v) { return '<option value="' + esc(v) + '"></option>'; }).join('');
      } catch (e) {
        /* unknown tag is reported when querying */
      }
    });
    keyInput.focus();
  }

  function collectTagFilters() {
    const out = [];
    const seen = new Set();
    document.querySelectorAll('#tagFilters .tag-filter-row').forEach(function (row) {
      const k = row.querySelector('.tag-key').value.trim();
      const v = row.querySelector('.tag-value').value;
      if (!k && !v) return;
      if (!k || !v) throw new Error(T('Fyll i både taggnyckel och taggvärde för varje tag-filter.'));
      if (seen.has(k)) throw new Error(T('Taggnyckeln "{key}" finns flera gånger i filtret.', { key: k }));
      seen.add(k);
      out.push([k, v]);
    });
    return out;
  }

  // ---------------------------------------------------------------------
  // Data query, table and chart
  // ---------------------------------------------------------------------

  function currentFilters(includeLimit) {
    if (!state.bucket) throw new Error(T('Välj en bucket först.'));
    if (!state.measurement) throw new Error(T('Välj en measurement först.'));
    const start = $('startTime').value;
    const stop = $('stopTime').value;
    if (!start || !stop) throw new Error(T('Ange både starttid och sluttid.'));
    const startDate = new Date(start);
    const stopDate = new Date(stop);
    if (isNaN(startDate.getTime()) || isNaN(stopDate.getTime())) throw new Error(T('Ange giltiga tider.'));
    const params = {
      bucket: state.bucket,
      measurement: state.measurement,
      field: $('fieldSelect').value,
      value: $('valueFilter').value,
      start: startDate.toISOString(),
      stop: stopDate.toISOString(),
      tags: JSON.stringify(collectTagFilters()),
      org: state.org
    };
    if (includeLimit !== false) params.limit = $('limitSelect').value;
    return params;
  }

  async function loadData() {
    if (!state.bucket || !state.measurement) return;
    let params;
    try { params = currentFilters(true); } catch (e) { showError(e); return; }
    const requestId = ++state.lastDataRequest;
    try {
      const res = await withBusy(function () { return api('data', params); }, T('Hämtar data…'));
      if (requestId !== state.lastDataRequest) return;
      state.rows = res.rows || [];
      state.hasMore = !!res.has_more;
      state.selected.clear();
      $('resultSummary').textContent = state.rows.length + T(' rader') +
        (state.hasMore ? T(' · fler rader finns – öka max eller begränsa tidsintervallet') : '') +
        ' · ' + fmtTime(res.range.start).slice(0, 16) + ' – ' + fmtTime(res.range.stop).slice(0, 16);
      if (state.table) {
        state.table.clear();
        state.table.rows.add(state.rows);
        state.table.draw(false);
      }
      updateSelectionUi();
      buildChart();
      if (state.hasMore) notify(T('Frågan returnerade fler rader än gränsen. Öka max rader eller begränsa tidsintervallet för att se mer.'), 'warning');
    } catch (e) {
      if (requestId === state.lastDataRequest) showError(e);
    }
  }

  function tableColumns() {
    const cols = [];
    if (canEdit) {
      cols.push({
        data: null, orderable: false, searchable: false, className: 'select-col',
        render: function (data, type, row, meta) {
          return '<input class="form-check-input row-select" type="checkbox" data-index="' + meta.row + '" aria-label="' + esc(T('Välj rad')) + '" ' +
            (state.selected.has(rowKey(row)) ? 'checked ' : '') + '>';
        }
      });
    }
    cols.push({
      data: 'time',
      render: function (d, type) {
        if (type !== 'display') return d;
        return '<span title="' + esc(d) + '">' + esc(fmtTime(d)) + '</span>';
      }
    });
    cols.push({
      data: 'field',
      render: function (d, type) {
        if (type !== 'display') return d;
        return '<span class="field-cell">' + esc(d) + '</span>';
      }
    });
    cols.push({
      data: T('value'),
      render: function (d, type, row) {
        if (type !== 'display') {
          if ((row.type === 'float' || row.type === 'int' || row.type === 'uint') && d !== null && d !== '' && isFinite(Number(d))) return Number(d);
          return fmtValue(d, row.type);
        }
        return '<span class="value-cell" title="' + esc(fmtValue(d, row.type)) + '">' + esc(fmtValue(d, row.type)) + '</span>';
      }
    });
    cols.push({
      data: T('type'),
      render: function (d, type) {
        if (type !== 'display') return d;
        return '<span class="badge text-bg-secondary type-badge">' + esc(d) + '</span>';
      }
    });
    cols.push({
      data: T('tags'),
      render: function (d, type) {
        if (type !== 'display') return tagsText(d);
        return '<span class="tag-cell">' + tagsHtml(d) + '</span>';
      }
    });
    if (canEdit) {
      cols.push({
        data: null, orderable: false, searchable: false,
        render: function (data, type, row, meta) {
          return '<div class="d-flex gap-1">' +
            '<button type="button" class="btn btn-sm btn-outline-primary" data-row-action="edit" data-index="' + meta.row + '">' + esc(T('Redigera')) + '</button>' +
            '<button type="button" class="btn btn-sm btn-outline-danger" data-row-action="delete" data-index="' + meta.row + '">' + esc(T('Radera')) + '</button></div>';
        }
      });
    }
    return cols;
  }

  function initTable() {
    if (state.table) { state.table.destroy(); state.table = null; }
    state.table = new DataTable('#dataTable', {
      data: [],
      columns: tableColumns(),
      pageLength: 25,
      lengthMenu: [[10, 25, 50, 100], [10, 25, 50, 100]],
      order: [[canEdit ? 1 : 0, 'desc']],
      layout: { topStart: 'pageLength', topEnd: 'search', bottomStart: 'info', bottomEnd: 'paging' },
      language: {
        search: T('Sök:'), searchPlaceholder: T('Sök i resultatet…'),
        lengthMenu: T('Visa _MENU_ rader'),
        info: T('Visar _START_–_END_ av _TOTAL_ rader'),
        infoEmpty: T('Inga rader'), infoFiltered: T('(filtrerat från _MAX_ totalt)'),
        zeroRecords: T('Inga matchande rader'), emptyTable: T('Inga datapunkter'),
        loadingRecords: T('Laddar…'),
        paginate: { first: T('Första'), previous: T('Föregående'), next: T('Nästa'), last: T('Sista') }
      },
      deferRender: true,
      autoWidth: false,
      drawCallback: function () { syncSelectAll(); }
    });
  }

  function updateSelectionUi() {
    const count = state.selected.size;
    if ($('selectedCount')) $('selectedCount').textContent = count + T(' valda');
    const buttons = ['bulkEditBtn', 'bulkTimeBtn', 'bulkMeasurementBtn', 'bulkCopyBtn', 'bulkDeleteBtn'];
    buttons.forEach(function (id) { if ($(id)) $(id).disabled = count === 0; });
    syncSelectAll();
  }

  function syncSelectAll() {
    const el = $('selectAllRows');
    if (!el) return;
    el.checked = state.rows.length > 0 && state.selected.size === state.rows.length;
    el.indeterminate = state.selected.size > 0 && state.selected.size < state.rows.length;
  }

  function selectedRows() {
    return Array.from(state.selected.values());
  }

  function chartColors() {
    const cs = getComputedStyle(document.documentElement);
    return {
      text: cs.getPropertyValue('--bs-body-color').trim() || '#212529',
      grid: cs.getPropertyValue('--bs-border-color').trim() || 'rgba(0,0,0,0.1)'
    };
  }

  function destroyChart() {
    if (state.chart) { state.chart.destroy(); state.chart = null; }
  }

  function numericRows(rows) {
    return rows.filter(function (r) {
      return (r.type === 'float' || r.type === 'int' || r.type === 'uint') && r.value !== null && r.value !== '' && isFinite(Number(r.value));
    });
  }

  function buildChart() {
    destroyChart();
    const rows = numericRows(state.rows);
    if (!rows.length) {
      $('chartWrap').classList.add('d-none');
      $('chartEmpty').classList.remove('d-none');
      $('chartEmpty').textContent = T('Hämta numeriska data för att se tidsserier. Flera fields och taggkombinationer ritas som separata serier.');
      $('chartNote').textContent = '';
      return;
    }
    const resolution = Number($('chartResolution').value || 0);
    const normalize = $('chartNormalize').checked;
    const series = new Map();
    rows.forEach(function (r) {
      const tagSig = JSON.stringify(sortedTagEntries(r.tags));
      const key = r.field + '\x1f' + tagSig;
      if (!series.has(key)) {
        const tags = sortedTagEntries(r.tags).map(function (t) { return t[0] + '=' + t[1]; }).join(', ');
        series.set(key, { label: r.field + (tags ? ' · ' + tags : ''), points: [] });
      }
      series.get(key).points.push({ t: Date.parse(r.time), y: Number(r.value) });
    });
    let allSeries = Array.from(series.values());
    if (resolution > 0) {
      allSeries.forEach(function (s) {
        const buckets = new Map();
        s.points.forEach(function (p) {
          const b = Math.floor(p.t / 1000 / resolution) * resolution;
          if (!buckets.has(b)) buckets.set(b, { sum: 0, n: 0 });
          buckets.get(b).sum += p.y;
          buckets.get(b).n++;
        });
        s.points = Array.from(buckets.entries()).map(function (e) { return { t: e[0] * 1000, y: e[1].sum / e[1].n }; });
      });
    }
    allSeries.forEach(function (s) { s.points.sort(function (a, b) { return a.t - b.t; }); });
    const totalSeries = allSeries.length;
    if (allSeries.length > 16) allSeries = allSeries.slice(0, 16);
    const timeSet = new Set();
    allSeries.forEach(function (s) { s.points.forEach(function (p) { timeSet.add(p.t); }); });
    const times = Array.from(timeSet).sort(function (a, b) { return a - b; });
    const indexByTime = new Map();
    times.forEach(function (t, i) { indexByTime.set(t, i); });
    const labels = times.map(function (t) { return fmtTime(new Date(t).toISOString()); });
    const colors = chartColors();
    const datasets = allSeries.map(function (s, idx) {
      let values = s.points.map(function (p) { return p.y; });
      if (normalize) {
        const min = Math.min.apply(null, values);
        const max = Math.max.apply(null, values);
        values = values.map(function (v) { return max === min ? 50 : ((v - min) / (max - min)) * 100; });
      }
      const data = new Array(times.length).fill(null);
      s.points.forEach(function (p, j) { data[indexByTime.get(p.t)] = values[j]; });
      return {
        label: s.label, data: data, borderColor: COLORS[idx % COLORS.length],
        backgroundColor: COLORS[idx % COLORS.length] + '22', borderWidth: 1.6,
        pointRadius: s.points.length <= 60 ? 2.2 : 0, pointHoverRadius: 3, tension: 0.15, spanGaps: false, fill: false
      };
    });
    $('chartEmpty').classList.add('d-none');
    $('chartWrap').classList.remove('d-none');
    state.chart = new Chart($('chartCanvas'), {
      type: 'line',
      data: { labels: labels, datasets: datasets },
      options: {
        responsive: true, maintainAspectRatio: false, animation: false,
        interaction: { mode: 'index', intersect: false },
        plugins: {
          legend: { position: 'bottom', labels: { color: colors.text, boxWidth: 12, usePointStyle: true, font: { size: 11 } } },
          tooltip: { enabled: true }
        },
        scales: {
          x: { ticks: { color: colors.text, maxRotation: 0, autoSkip: true, maxTicksLimit: 10, font: { size: 10 } }, grid: { color: colors.grid } },
          y: { ticks: { color: colors.text, font: { size: 10 } }, grid: { color: colors.grid }, title: { display: normalize, text: T('Normaliserat (%)'), color: colors.text } }
        }
      }
    });
    let note = allSeries.length + T(' serie') + ' · ' + rows.length + T(' numeriska rader');
    if (normalize) note += T(' · normaliserat 0–100 per serie');
    if (resolution > 0) note += T(' · medelvärde per ') + resolution + ' s';
    if (totalSeries > 16) note += T(' · visar första 16 av ') + totalSeries + T(' serier');
    $('chartNote').textContent = note;
  }

  // ---------------------------------------------------------------------
  // Preview modal
  // ---------------------------------------------------------------------

  function actionLabel(a) {
    return { update: T('Uppdatera'), delete: T('Radera'), move: T('Flytta'), copy: T('Kopiera'), import: T('Importera') }[a] || a;
  }

  function previewSummary(p) {
    if (p.kind === 'delete') return T('Följande datapunkter och samtliga deras field-värden tas bort.');
    if (p.kind === 'timestamp' || p.kind === 'measurement') return T('Datapunkterna flyttas genom att nya punkter skrivs och originalen raderas.');
    if (p.kind === 'copy') return T('Kopior skrivs till målet. Originalen lämnas orörda.');
    if (p.kind === 'import') return T('Importerade field-värden skrivs till bucketen.');
    return T('Field-värden uppdateras på samma InfluxDB-punkt. Övriga fields påverkas inte.');
  }

  function showPreview(p) {
    state.preview = p;
    state.previewApplyKind = p.kind;
    $('previewTitle').textContent = p.title || T('Förhandsgranskning');
    $('previewSummary').textContent = previewSummary(p);
    const measurements = [...new Set((p.changes || []).map(function (change) { return change.measurement; }).filter(Boolean))];
    let scope = T('Anslutning') + ': ' + (p.connection_name || T('Aktiv anslutning')) + ' · ' + T('Bucket') + ': ' + (p.bucket || '–');
    if (measurements.length) scope += ' · ' + T('Källa') + ': ' + measurements.slice(0, 3).join(', ') + (measurements.length > 3 ? ' +' + (measurements.length - 3) : '');
    if (p.target_measurement) scope += ' → ' + T('Mål') + ': ' + p.target_measurement;
    $('previewScope').textContent = scope;
    const counts = p.counts || {};
    const pointLabel = Number(counts.points || 0) === 1 ? T('datapunkt') : T('datapunkter');
    const fieldLabel = Number(counts.fields || 0) === 1 ? T('field-värde') : T('field-värden');
    $('previewCounts').innerHTML =
      '<span class="badge text-bg-primary">' + esc(counts.points || 0) + ' ' + pointLabel + '</span>' +
      '<span class="badge text-bg-primary">' + esc(counts.fields || 0) + ' ' + fieldLabel + '</span>' +
      '<span class="badge text-bg-secondary">' + esc(p.bucket || '') + (p.target_bucket ? ' → ' + esc(p.target_bucket) : '') + '</span>';
    $('previewWarnings').innerHTML = (p.warnings || []).map(function (w) {
      return '<div class="alert alert-warning py-2 px-3 small mb-2">' + esc(w) + '</div>';
    }).join('');
    let errHtml = '';
    if ((p.error_count || 0) > 0) {
      const errorLead = Number(p.error_count) === 1
        ? T('1 fel gör att åtgärden inte kan tillämpas.')
        : T('{count} fel gör att åtgärden inte kan tillämpas.', { count: p.error_count });
      errHtml += '<div class="alert alert-danger small mb-2"><strong>' + esc(errorLead) + '</strong><ul class="mb-0 mt-1">' +
        (p.errors || []).map(function (e) { return '<li>' + esc(e) + '</li>'; }).join('') + '</ul></div>';
    }
    $('previewErrors').innerHTML = errHtml;
    const changes = p.changes || [];
    $('previewChangesBody').innerHTML = changes.map(function (c) {
      let target = fmtValue(c.after, c.after_type);
      if (c.action === 'delete') target = T('— raderas —');
      let targetSub = '';
      if (c.new_time || c.new_measurement || c.new_bucket) {
        targetSub = '<div class="small text-body-secondary">→ ' + esc(c.new_measurement || c.measurement) + ' @ ' + esc(fmtTime(c.new_time || c.time)) +
          (c.new_bucket ? ' · ' + esc(c.new_bucket) : '') + '</div>';
      } else if (c.after_type && c.after_type !== c.before_type) {
        targetSub = '<div class="small text-body-secondary">' + esc(c.after_type) + '</div>';
      }
      return '<tr>' +
        '<td>' + esc(actionLabel(c.action)) + '</td>' +
        '<td>' + esc(fmtTime(c.time)) + '</td>' +
        '<td>' + esc(c.measurement) + '<br><code>' + esc(c.field) + '</code></td>' +
        '<td>' + tagsHtml(c.tags) + '</td>' +
        '<td><code>' + esc(fmtValue(c.before, c.before_type)) + '</code><div class="small text-body-secondary">' + esc(c.before_type || '') + '</div></td>' +
        '<td><code>' + esc(target) + '</code>' + targetSub + '</td></tr>';
    }).join('');
    $('previewChangeNote').textContent = (p.change_count || 0) > changes.length
      ? T('Visar de första {shown} av {total} ändrade field-värden.', { shown: changes.length, total: p.change_count })
      : '';
    const ack = $('previewAck');
    ack.checked = false;
    ack.disabled = !p.apply_allowed;
    const ackText = {
      delete: T('Jag förstår att hela punkten – alla fields med samma measurement, taggar och tid – raderas och att det inte kan ångras.'),
      timestamp: T('Jag förstår att originalen raderas efter att de nya punkterna skrivits och att en misslyckad radering kan lämna dubbletter.'),
      measurement: T('Jag förstår att originalen raderas efter att de nya punkterna skrivits och att en misslyckad radering kan lämna dubbletter.'),
      copy: T('Jag har granskat målet och vill skriva kopiorna.'),
      import: T('Jag har granskat importen och vill skriva värdena.'),
      transform: T('Jag har granskat ändringarna och vill skriva dem.')
    };
    $('previewAckLabel').textContent = ackText[p.kind] || T('Jag har granskat ändringarna och vill fortsätta.');
    updatePreviewApplyState();
    $('previewExpiry').textContent = T('Förhandsgranskningen är giltig till ') + fmtTime(p.expires_at) + T(' och kan bara tillämpas en gång.');
    buildPreviewChart(p);
    bootstrap.Modal.getOrCreateInstance($('previewModal')).show();
  }

  function updatePreviewApplyState() {
    const p = state.preview;
    $('previewApplyBtn').disabled = !p || !p.apply_allowed || !$('previewAck').checked;
  }

  function buildPreviewChart(p) {
    if (state.previewChart) { state.previewChart.destroy(); state.previewChart = null; }
    const wrap = $('previewChartWrap');
    if (!p || p.kind !== 'transform') { wrap.classList.add('d-none'); return; }
    const numeric = (p.changes || []).filter(function (c) {
      return ['float', 'int', 'uint'].indexOf(c.before_type) >= 0 && ['float', 'int', 'uint'].indexOf(c.after_type) >= 0 &&
        c.before !== null && c.after !== null && isFinite(Number(c.before)) && isFinite(Number(c.after));
    }).slice(0, 120);
    const changed = numeric.filter(function (c) { return Number(c.before) !== Number(c.after); });
    if (!changed.length) { wrap.classList.add('d-none'); return; }
    wrap.classList.remove('d-none');
    const labels = changed.map(function (c, i) { return c.field + ' @ ' + fmtTime(c.time).slice(0, 16) + (changed.length > 12 ? ' #' + (i + 1) : ''); });
    const colors = chartColors();
    state.previewChart = new Chart($('previewChart'), {
      type: 'line',
      data: {
        labels: labels,
        datasets: [
          { label: T('Före'), data: changed.map(function (c) { return Number(c.before); }), borderColor: '#dc3545', backgroundColor: '#dc354522', borderWidth: 1.5, pointRadius: 2, tension: 0.1 },
          { label: T('Efter'), data: changed.map(function (c) { return Number(c.after); }), borderColor: '#198754', backgroundColor: '#19875422', borderWidth: 1.5, pointRadius: 2, tension: 0.1 }
        ]
      },
      options: {
        responsive: true, maintainAspectRatio: false, animation: false,
        plugins: { legend: { labels: { color: colors.text, boxWidth: 12 } } },
        scales: {
          x: { ticks: { color: colors.text, maxRotation: 0, autoSkip: true, maxTicksLimit: 8, font: { size: 9 } }, grid: { color: colors.grid } },
          y: { ticks: { color: colors.text, font: { size: 10 } }, grid: { color: colors.grid } }
        }
      }
    });
  }

  async function applyPreview() {
    if (!state.preview || !state.preview.apply_allowed) return;
    if (!$('previewAck').checked) return;
    const id = state.preview.id;
    const kind = state.preview.kind;
    $('previewApplyBtn').disabled = true;
    busy(true, T('Tillämpar ändringarna…'));
    try {
      const res = await api('preview.apply', { id: id }, 'POST');
      bootstrap.Modal.getOrCreateInstance($('previewModal')).hide();
      notify(res.message, res.ok ? 'success' : 'danger', res.ok ? 7000 : 15000);
      if (res.errors && res.errors.length) {
        notify(res.errors.join(' | '), 'danger', 18000);
      }
      state.preview = null;
      if (kind === 'import') {
        await loadMeasurements();
      } else {
        await loadData();
      }
    } catch (e) {
      $('previewApplyBtn').disabled = false;
      showError(e);
    } finally {
      busy(false);
    }
  }

  function requestPreview(payload, busyText) {
    return withBusy(function () { return api('preview', payload, 'POST'); }, busyText || T('Skapar förhandsgranskning…'))
      .then(function (p) { showPreview(p); })
      .catch(showError);
  }

  function bindPreviewModal() {
    $('previewAck').addEventListener('change', updatePreviewApplyState);
    $('previewApplyBtn').addEventListener('click', function () { applyPreview(); });
    $('previewModal').addEventListener('hidden.bs.modal', function () {
      if (state.previewChart) { state.previewChart.destroy(); state.previewChart = null; }
      state.preview = null;
      $('previewAck').checked = false;
      $('previewApplyBtn').disabled = true;
    });
  }

  // ---------------------------------------------------------------------
  // Data modification dialogs (all end in a server-side preview)
  // ---------------------------------------------------------------------

  function typeOptions(includeKeep, selected) {
    const opts = [];
    if (includeKeep) opts.push({ value: '', label: T('Behåll nuvarande datatyp') });
    [['float', T('Float')], ['int', T('Integer')], ['uint', T('Unsigned integer')], ['bool', T('Boolean')], ['string', T('String')]].forEach(function (t) {
      opts.push({ value: t[0], label: t[1] });
    });
    return opts.map(function (o) {
      return '<option value="' + o.value + '"' + (o.value === (selected || '') ? ' selected' : '') + '>' + esc(o.label) + '</option>';
    }).join('');
  }

  function updateTransformUi(keepType) {
    const op = $('transformOperation').value;
    const labels = { set: T('Nytt värde'), multiply: T('Faktor'), divide: T('Divisor'), add: T('Värde att addera'), subtract: T('Värde att subtrahera') };
    $('transformOperandWrap').classList.toggle('d-none', op === 'convert');
    $('transformOperandLabel').textContent = labels[op] || T('Värde');
    const arithmetic = op !== 'set' && op !== 'convert';
    if (keepType !== false) {
      const current = $('transformType').value;
      $('transformType').innerHTML = typeOptions(arithmetic, current);
      if (!arithmetic && (current === '' || !$('transformType').value)) $('transformType').value = 'float';
      if (arithmetic) $('transformType').value = current || '';
    }
    $('transformNote').textContent = op === 'convert'
      ? T('Konverterar värdet till vald typ. InfluxDB kan neka skrivningen om fieldet redan har en annan typ i sharden.')
      : (op === 'set'
        ? T('Värdet tolkas enligt vald typ. Att sätta samma typ och värde ändrar inget.')
        : T('Numerisk operation. Integer och unsigned integer kräver att resultatet är ett heltal – välj Float för decimaler. Resultatet avrundas inte.'));
  }

  function openTransform(rows, single) {
    if (!rows.length) return;
    state.transformRows = rows;
    const points = uniquePointCount(rows);
    $('transformTitle').textContent = single ? T('Redigera field-värde') : T('Redigera valda field-värden');
    $('transformSelectionInfo').textContent = rows.length + T(' field-värden på ') + points + T(' datapunkter. ') +
      (single ? T('Ändringen skriver över värdet; andra fields på samma punkt påverkas inte.') : T('Alla valda field-värden får samma åtgärd. Datatypskontroll görs per värde i förhandsgranskningen.'));
    $('transformOperation').value = 'set';
    $('transformOperand').value = single ? fmtValue(rows[0].value, rows[0].type) : '';
    $('transformType').innerHTML = typeOptions(false, 'float');
    if (single) {
      $('transformType').value = rows[0].type || 'float';
    } else {
      const types = new Set(rows.map(function (r) { return r.type; }));
      $('transformType').value = types.size === 1 ? rows[0].type : 'float';
    }
    updateTransformUi();
    bootstrap.Modal.getOrCreateInstance($('transformModal')).show();
  }

  function bindTransformModal() {
    if (!$('transformForm')) return;
    $('transformOperation').addEventListener('change', function () { updateTransformUi(); });
    $('transformForm').addEventListener('submit', function (ev) {
      ev.preventDefault();
      if (!state.transformRows.length) return;
      const operation = $('transformOperation').value;
      const targetType = $('transformType').value;
      const operand = $('transformOperand').value;
      if (operation === 'convert' && !targetType) { notify(T('Välj datatyp att konvertera till.'), 'warning'); return; }
      if (operation === 'set' && !targetType) { notify(T('Välj datatyp för det nya värdet.'), 'warning'); return; }
      if (operation !== 'convert' && (operation !== 'set' || operand === '') && operand === '') {
        // Empty string is a legitimate value for type string; only block arithmetic/other types.
        if (!(operation === 'set' && targetType === 'string')) {
          notify(T('Ange ett värde för åtgärden.'), 'warning');
          return;
        }
      }
      const params = { operation: operation, operand: operand, target_type: targetType || '' };
      bootstrap.Modal.getOrCreateInstance($('transformModal')).hide();
      requestPreview({
        connection_id: state.activeConnectionId, bucket: state.bucket, org: state.org,
        kind: 'transform', selection: selectionFromRows(state.transformRows), params: params
      });
    });
  }

  function bindPointModals() {
    if (!$('timeForm')) return;
    $('timeMode').addEventListener('change', function () {
      const add = $('timeMode').value === 'add';
      $('timeDeltaWrap').classList.toggle('d-none', !add);
      $('timeFixedWrap').classList.toggle('d-none', add);
    });
    $('timeForm').addEventListener('submit', function (ev) {
      ev.preventDefault();
      const mode = $('timeMode').value;
      let params;
      if (mode === 'add') {
        const delta = $('timeDelta').value.trim();
        if (!/^-?\d+$/.test(delta)) { notify(T('Ange ett heltal antal sekunder.'), 'warning'); return; }
        params = { mode: 'add', delta_seconds: delta };
      } else {
        if (!$('timeNewTime').value) { notify(T('Ange en ny tid.'), 'warning'); return; }
        const d = new Date($('timeNewTime').value);
        if (isNaN(d.getTime())) { notify(T('Ange en giltig tid.'), 'warning'); return; }
        params = { mode: 'set', new_time: d.toISOString() };
      }
      bootstrap.Modal.getOrCreateInstance($('timeModal')).hide();
      requestPreview({
        connection_id: state.activeConnectionId, bucket: state.bucket, org: state.org,
        kind: 'timestamp', selection: selectionFromRows(selectedRows()), params: params
      });
    });
    $('measurementForm').addEventListener('submit', function (ev) {
      ev.preventDefault();
      const m = $('newMeasurementInput').value.trim();
      if (!m) { notify(T('Ange en measurement.'), 'warning'); return; }
      bootstrap.Modal.getOrCreateInstance($('measurementModal')).hide();
      requestPreview({
        connection_id: state.activeConnectionId, bucket: state.bucket, org: state.org,
        kind: 'measurement', selection: selectionFromRows(selectedRows()), params: { new_measurement: m }
      });
    });
    $('copyForm').addEventListener('submit', function (ev) {
      ev.preventDefault();
      const target = $('copyTargetBucket').value;
      if (!target) { notify(T('Välj en mål-bucket.'), 'warning'); return; }
      const delta = $('copyDelta').value.trim() || '0';
      if (!/^-?\d+$/.test(delta)) { notify(T('Tidsförskjutningen måste vara ett heltal sekunder.'), 'warning'); return; }
      bootstrap.Modal.getOrCreateInstance($('copyModal')).hide();
      requestPreview({
        connection_id: state.activeConnectionId, bucket: state.bucket, org: state.org,
        kind: 'copy', selection: selectionFromRows(selectedRows()),
        params: { target_bucket: target, target_measurement: $('copyTargetMeasurement').value.trim(), delta_seconds: delta }
      });
    });
  }

  function openTimeModal() {
    $('timeMode').value = 'add';
    $('timeDeltaWrap').classList.remove('d-none');
    $('timeFixedWrap').classList.add('d-none');
    $('timeDelta').value = '3600';
    $('timeNewTime').value = '';
    bootstrap.Modal.getOrCreateInstance($('timeModal')).show();
  }

  function openMeasurementModal() {
    $('newMeasurementInput').value = state.measurement || '';
    bootstrap.Modal.getOrCreateInstance($('measurementModal')).show();
  }

  function openCopyModal() {
    const sel = $('copyTargetBucket');
    sel.innerHTML = state.buckets.map(function (b) { return '<option value="' + esc(b.name) + '">' + esc(b.name) + '</option>'; }).join('');
    const other = state.buckets.find(function (b) { return b.name !== state.bucket; });
    sel.value = other ? other.name : state.bucket;
    $('copyTargetMeasurement').value = '';
    $('copyDelta').value = '0';
    bootstrap.Modal.getOrCreateInstance($('copyModal')).show();
  }

  function requestDeleteRows(rows) {
    if (!rows.length) return;
    requestPreview({
      connection_id: state.activeConnectionId, bucket: state.bucket, org: state.org,
      kind: 'delete', selection: selectionFromRows(rows), params: {}
    }, T('Skapar raderingsförhandsgranskning…'));
  }

  function bindDataTableEvents() {
    const tableEl = $('dataTable');
    tableEl.addEventListener('click', function (ev) {
      const btn = ev.target.closest('button[data-row-action]');
      if (!btn) return;
      const idx = Number(btn.dataset.index);
      const row = state.rows[idx];
      if (!row) return;
      if (btn.dataset.rowAction === 'edit') openTransform([row], true);
      if (btn.dataset.rowAction === 'delete') requestDeleteRows([row]);
    });
    tableEl.addEventListener('change', function (ev) {
      const cb = ev.target.closest('.row-select');
      if (!cb) return;
      const idx = Number(cb.dataset.index);
      const row = state.rows[idx];
      if (!row) return;
      const key = rowKey(row);
      if (cb.checked) state.selected.set(key, row); else state.selected.delete(key);
      updateSelectionUi();
    });
    if ($('selectAllRows')) {
      $('selectAllRows').addEventListener('change', function () {
        if (this.checked) {
          state.rows.forEach(function (r) { state.selected.set(rowKey(r), r); });
        } else {
          state.selected.clear();
        }
        if (state.table) state.table.rows().invalidate().draw(false);
        updateSelectionUi();
      });
    }
    if ($('bulkEditBtn')) {
      $('bulkEditBtn').addEventListener('click', function () { openTransform(selectedRows(), false); });
      $('bulkTimeBtn').addEventListener('click', openTimeModal);
      $('bulkMeasurementBtn').addEventListener('click', openMeasurementModal);
      $('bulkCopyBtn').addEventListener('click', openCopyModal);
      $('bulkDeleteBtn').addEventListener('click', function () { requestDeleteRows(selectedRows()); });
    }
  }

  // ---------------------------------------------------------------------
  // Import
  // ---------------------------------------------------------------------

  function bindImport() {
    $('importBucketSelect').addEventListener('change', function () {
      setActiveBucket(this.value || null).catch(showError);
    });
    syncImportBucketSelect();
    $('importPreviewBtn').addEventListener('click', async function () {
      const fileInput = $('importFile');
      const textarea = $('importText');
      let data = textarea.value;
      if (fileInput.files && fileInput.files[0]) {
        const file = fileInput.files[0];
        if (file.size > 5000000) { notify(T('Filen är större än 5 MB. Dela upp den i mindre filer.'), 'danger'); return; }
        data = await file.text();
        if (textarea.value.trim()) {
          if (!window.confirm(T('Både fil och inklistrad text finns. Använd filens innehåll?'))) data = textarea.value;
        }
      }
      if (!data.trim()) { notify(T('Välj en fil eller klistra in innehåll.'), 'warning'); return; }
      if (data.length > 5000000) { notify(T('Importen är större än 5 MB.'), 'danger'); return; }
      if (!state.bucket) { notify(T('Välj en bucket i listan först.'), 'warning'); return; }
      requestPreview({
        connection_id: state.activeConnectionId, bucket: state.bucket, org: state.org,
        kind: 'import', format: $('importFormat').value, data: data
      }, T('Läser och validerar importen…'));
    });
    $('importFile').addEventListener('change', function () {
      const f = this.files && this.files[0];
      if (f) {
        $('importFormat').value = /\.json$/i.test(f.name) ? 'json' : 'csv';
        $('importText').value = '';
      }
    });
  }

  // ---------------------------------------------------------------------
  // Admin: connections UI
  // ---------------------------------------------------------------------

  function renderConnectionsTable() {
    if (!isAdmin || !$('connectionsBody')) return;
    $('connectionsBody').innerHTML = state.connections.map(function (c) {
      return '<tr>' +
        '<td><strong>' + esc(c.name) + '</strong>' + (c.is_active ? ' <span class="badge text-bg-success">' + esc(T('Aktiv')) + '</span>' : '') + '</td>' +
        '<td class="small text-break">' + esc(c.url) + '</td>' +
        '<td>' + esc(c.org) + '</td>' +
        '<td>' + (c.is_active ? '<span class="text-success">' + esc(T('Används')) + '</span>' : '<button class="btn btn-sm btn-outline-secondary" data-conn-action="activate" data-id="' + c.id + '" type="button">' + esc(T('Aktivera')) + '</button>') + '</td>' +
        '<td class="text-end text-nowrap">' +
        '<button class="btn btn-sm btn-outline-primary" data-conn-action="edit" data-id="' + c.id + '" type="button">' + esc(T('Redigera')) + '</button> ' +
        '<button class="btn btn-sm btn-outline-danger" data-conn-action="delete" data-id="' + c.id + '" type="button">' + esc(T('Ta bort')) + '</button></td></tr>';
    }).join('') || '<tr><td colspan="5" class="text-body-secondary">' + esc(T('Inga anslutningar är konfigurerade.')) + '</td></tr>';
  }

  function resetConnectionForm() {
    $('connectionForm').reset();
    $('connectionId').value = '';
    $('connectionFormTitle').textContent = T('Ny anslutning');
    $('connToken').required = true;
    $('connTokenHint').textContent = T('Token sparas krypterat på servern och visas aldrig igen.');
    $('connCancelBtn').classList.add('d-none');
  }

  function editConnection(id) {
    const c = state.connections.find(function (x) { return x.id === id; });
    if (!c) return;
    $('connectionId').value = String(c.id);
    $('connName').value = c.name;
    $('connUrl').value = c.url;
    $('connOrg').value = c.org;
    $('connToken').value = '';
    $('connToken').required = false;
    $('connTokenHint').textContent = T('Lämna token tom för att behålla den sparade token. Den visas aldrig i klartext.');
    $('connectionFormTitle').textContent = T('Redigera anslutning');
    $('connCancelBtn').classList.remove('d-none');
    $('connName').focus();
  }

  function connectionFormPayload() {
    const payload = {
      name: $('connName').value.trim(),
      url: $('connUrl').value.trim(),
      org: $('connOrg').value.trim(),
      token: $('connToken').value
    };
    if ($('connectionId').value) payload.id = Number($('connectionId').value);
    return payload;
  }

  function bindConnectionUi() {
    if (!isAdmin || !$('connectionForm')) return;
    $('connectionForm').addEventListener('submit', async function (ev) {
      ev.preventDefault();
      const payload = connectionFormPayload();
      try {
        const res = await withBusy(function () { return api('connections.save', payload, 'POST'); }, T('Sparar anslutningen…'));
        await refreshConnections();
        if (res.id) await loadOrganizations().then(function () { return loadBuckets(); });
        resetConnectionForm();
        notify(T('Anslutningen sparades. InfluxDB-token är krypterad och exponeras inte i klienten.'), 'success');
      } catch (e) { showError(e); }
    });
    $('connTestBtn').addEventListener('click', async function () {
      const payload = connectionFormPayload();
      // Native required validation only applies on submit; check fields needed for a test.
      if (!payload.url || !payload.org || (!payload.token && !payload.id)) {
        notify(T('Fyll i URL, organisation och token (eller redigera en befintlig anslutning) för att testa.'), 'warning');
        return;
      }
      try {
        const res = await withBusy(function () { return api('connections.test', payload, 'POST'); }, T('Testar anslutningen…'));
        notify(res.message || T('Anslutningen fungerar.'), 'success');
      } catch (e) { showError(e); }
    });
    $('connCancelBtn').addEventListener('click', resetConnectionForm);
    $('connectionsBody').addEventListener('click', async function (ev) {
      const btn = ev.target.closest('button[data-conn-action]');
      if (!btn) return;
      const id = Number(btn.dataset.id);
      const action = btn.dataset.connAction;
      if (action === 'edit') { editConnection(id); return; }
      if (action === 'activate') {
        try {
          await withBusy(function () { return activateConnection(id); }, T('Byter anslutning…'));
          $('connectionSelect').value = String(id);
        } catch (e) { showError(e); }
        return;
      }
      if (action === 'delete') {
        const c = state.connections.find(function (x) { return x.id === id; });
        if (!c) return;
        if (!window.confirm(T('Ta bort anslutningen "{name}"? API-token raderas från databasen och kan inte återställas utan backup.', { name: c.name }))) return;
        try {
          await withBusy(function () { return api('connections.delete', { id: id }, 'POST'); }, T('Tar bort anslutningen…'));
          await refreshConnections();
          if (state.connections.length) await loadOrganizations().then(function () { return loadBuckets(); });
          if ($('connectionId').value === String(id)) resetConnectionForm();
          notify(T('Anslutningen togs bort.'), 'success');
        } catch (e) { showError(e); }
      }
    });
  }

  // ---------------------------------------------------------------------
  // Admin: users UI
  // ---------------------------------------------------------------------

  function renderUsers() {
    if (!isAdmin || !$('usersBody')) return;
    $('usersBody').innerHTML = state.users.map(function (u) {
      return '<tr>' +
        '<td><strong>' + esc(u.username) + '</strong>' + (u.id === currentUserId ? ' <span class="badge text-bg-secondary">' + esc(T('du')) + '</span>' : '') + '</td>' +
        '<td><span class="badge text-bg-primary">' + esc(u.role) + '</span></td>' +
        '<td class="small">' + esc(fmtTime(u.created_at)) + '</td>' +
        '<td class="small">' + esc(u.last_login_at ? fmtTime(u.last_login_at) : '–') + '</td>' +
        '<td class="text-end text-nowrap"><button class="btn btn-sm btn-outline-primary" data-user-action="edit" data-id="' + u.id + '" type="button">' + esc(T('Redigera')) + '</button> ' +
        (u.id === currentUserId ? '' : '<button class="btn btn-sm btn-outline-danger" data-user-action="delete" data-id="' + u.id + '" type="button">' + esc(T('Ta bort')) + '</button>') +
        '</td></tr>';
    }).join('');
  }

  async function loadUsers() {
    const j = await api('users');
    state.users = j.users || [];
    renderUsers();
  }

  function openUserModal(user) {
    $('userForm').reset();
    $('userId').value = user ? String(user.id) : '';
    $('userUsername').value = user ? user.username : '';
    $('userUsername').disabled = !!user;
    $('userRole').value = user ? user.role : T('viewer');
    $('userPassword').value = '';
    $('userPassword').required = !user;
    $('userPasswordHint').textContent = user ? T('Lämna tomt för att behålla nuvarande lösenord. Minst 10 tecken vid byte.') : T('Minst 10 tecken.');
    $('userModalTitle').textContent = user ? T('Redigera användare') : T('Ny användare');
    bootstrap.Modal.getOrCreateInstance($('userModal')).show();
  }

  function bindUserUi() {
    if (!isAdmin || !$('userForm')) return;
    $('newUserBtn').addEventListener('click', function () { openUserModal(null); });
    $('userForm').addEventListener('submit', async function (ev) {
      ev.preventDefault();
      const id = $('userId').value;
      const password = $('userPassword').value;
      if (!id && password.length < 10) { notify(T('Lösenordet måste vara minst 10 tecken.'), 'warning'); return; }
      if (id && password && password.length < 10) { notify(T('Lösenordet måste vara minst 10 tecken.'), 'warning'); return; }
      const payload = { role: $('userRole').value };
      if (password) payload.password = password;
      try {
        if (id) {
          payload.id = Number(id);
          await withBusy(function () { return api('users.update', payload, 'POST'); }, T('Uppdaterar användaren…'));
        } else {
          payload.username = $('userUsername').value.trim();
          await withBusy(function () { return api('users.create', payload, 'POST'); }, T('Skapar användaren…'));
        }
        bootstrap.Modal.getOrCreateInstance($('userModal')).hide();
        await loadUsers();
        notify(T('Användaren sparades.'), 'success');
        if (id && Number(id) === currentUserId) setTimeout(function () { window.location.reload(); }, 600);
      } catch (e) { showError(e); }
    });
    $('usersBody').addEventListener('click', async function (ev) {
      const btn = ev.target.closest('button[data-user-action]');
      if (!btn) return;
      const id = Number(btn.dataset.id);
      const user = state.users.find(function (u) { return u.id === id; });
      if (!user) return;
      if (btn.dataset.userAction === 'edit') { openUserModal(user); return; }
      if (btn.dataset.userAction === 'delete') {
        if (!window.confirm(T('Ta bort användaren "{username}"? Sessioner och inställningar för användaren raderas.', { username: user.username }))) return;
        try {
          await withBusy(function () { return api('users.delete', { id: id }, 'POST'); }, T('Tar bort användaren…'));
          await loadUsers();
          notify(T('Användaren togs bort.'), 'success');
        } catch (e) { showError(e); }
      }
    });
  }

  // ---------------------------------------------------------------------
  // Admin: backup and audit
  // ---------------------------------------------------------------------

  function bindBackupUi() {
    if (!isAdmin || !$('backupExportBtn')) return;
    $('backupExportBtn').addEventListener('click', async function () {
      const pass = $('backupPassphrase').value;
      if (pass.length < 10) { notify(T('Lösenfrasen måste vara minst 10 tecken.'), 'warning'); return; }
      try {
        const res = await withBusy(function () { return postForBlob('backup.export', { passphrase: pass }); }, T('Krypterar backupen…'));
        saveBlob(res.blob, res.filename || 'influxdb-manager-config.backup.json');
        $('backupPassphrase').value = '';
        notify(T('Den krypterade konfigurationsbackupen laddades ner. Förvara lösenfrasen separat.'), 'success');
      } catch (e) { showError(e); }
    });
    $('sqliteBackupBtn').addEventListener('click', async function () {
      if (!window.confirm(T('SQLite-backupen innehåller lösenordshashar och krypterade tokens. Förvara filen säkert. Fortsätta?'))) return;
      try {
        const res = await withBusy(function () { return postForBlob('backup.sqlite', {}); }, T('Skapar SQLite-ögonblicksbild…'));
        saveBlob(res.blob, res.filename || 'influxdb-manager.sqlite');
        notify(T('SQLite-backupen laddades ner.'), 'success');
      } catch (e) { showError(e); }
    });
    function updateRestoreButton() {
      $('restoreBtn').disabled = !($('restoreConfirm').checked && $('restoreFile').files.length && $('restorePassphrase').value.length > 0);
    }
    ['change', 'input'].forEach(function (evt) {
      $('restoreConfirm').addEventListener(evt, updateRestoreButton);
      $('restoreFile').addEventListener(evt, updateRestoreButton);
      $('restorePassphrase').addEventListener(evt, updateRestoreButton);
    });
    $('restoreBtn').addEventListener('click', async function () {
      const file = $('restoreFile').files[0];
      if (!file) return;
      if (!window.confirm(T('Återställningen ersätter nuvarande användare, anslutningar och inställningar. Fortsätta?'))) return;
      let backup;
      try { backup = await file.text(); } catch (e) { showError(e); return; }
      try {
        const res = await withBusy(function () {
          return api('backup.restore', { backup: backup, passphrase: $('restorePassphrase').value }, 'POST');
        }, T('Återställer konfigurationen…'));
        window.alert(res.message || T('Återställt. Logga in igen.'));
        window.location.reload();
      } catch (e) { showError(e); }
    });
  }

  async function loadAudit() {
    const j = await api('audit', { limit: 150, offset: 0 });
    $('auditTotal').textContent = T('({total} händelser, visar senaste {shown})', { total: j.total, shown: (j.items || []).length });
    $('auditBody').innerHTML = (j.items || []).map(function (a) {
      return '<tr><td class="text-nowrap">' + esc(fmtTime(a.created_at)) + '</td><td>' + esc(a.username || '–') +
        '</td><td><code>' + esc(a.action) + '</code></td><td><code>' + esc(JSON.stringify(a.details || {})) + '</code></td><td>' + esc(a.ip || '') + '</td></tr>';
    }).join('') || '<tr><td colspan="5" class="text-body-secondary">' + esc(T('Ingen aktivitet loggad ännu.')) + '</td></tr>';
    state.auditLoaded = true;
  }

  // ---------------------------------------------------------------------
  // Guarded measurement rebuild (staging + validation + explicit cutover)
  // ---------------------------------------------------------------------

  const REBUILD_STATUS_LABELS = {
    running: 'Körs', failed: 'Misslyckades', verified: 'Verifierad – redo att aktivera',
    activated: 'Aktiverad – staging används', done: 'Klar', cancelled: 'Avbruten'
  };
  const REBUILD_STATUS_CLASSES = {
    running: 'text-bg-primary', failed: 'text-bg-danger', verified: 'text-bg-success',
    activated: 'text-bg-info', done: 'text-bg-secondary', cancelled: 'text-bg-secondary'
  };

  function rebuildStatusBadge(status) {
    return '<span class="badge ' + (REBUILD_STATUS_CLASSES[status] || 'text-bg-secondary') + '">' +
      esc(T(REBUILD_STATUS_LABELS[status] || status)) + '</span>';
  }

  function rebuildDefaultStaging(source) {
    const stamp = new Date().toISOString().replace(/[-:]/g, '').replace(/\.\d+Z$/, 'Z');
    const suffix = '__rebuild_' + stamp;
    const base = String(source || 'measurement');
    return base.slice(0, Math.max(1, 255 - suffix.length)) + suffix;
  }

  function rebuildSourceKey() {
    return (state.activeConnectionId || '') + '|' + (state.org || '') + '|' + (state.bucket || '') + '|' + (state.measurement || '');
  }

  function rebuildTypeOptions(selected) {
    return ['float', 'int', 'uint', 'bool', 'string'].map(function (type) {
      const label = { float: 'Float', int: 'Integer', uint: 'Unsigned integer', bool: 'Boolean', string: 'String' }[type];
      return '<option value="' + type + '"' + (type === (selected || 'float') ? ' selected' : '') + '>' + esc(T(label)) + '</option>';
    }).join('');
  }

  function addRebuildConversionRow(field, targetType) {
    const wrap = $('rebuildConversions');
    if (!wrap) return;
    const row = document.createElement('div');
    row.className = 'rebuild-conversion-row d-flex gap-2 align-items-center';
    row.innerHTML = '<input class="form-control form-control-sm rebuild-conversion-field" list="rebuildFieldList" maxlength="255" autocomplete="off" placeholder="' +
      esc(T('Välj eller skriv field')) + '" aria-label="' + esc(T('Field att konvertera')) + '" value="' + esc(field || '') + '">' +
      '<select class="form-select form-select-sm rebuild-conversion-type" aria-label="' + esc(T('Ny datatyp')) + '">' + rebuildTypeOptions(targetType) + '</select>' +
      '<button class="btn btn-sm btn-outline-danger rebuild-remove-conversion" type="button" aria-label="' + esc(T('Ta bort konvertering')) + '" title="' + esc(T('Ta bort konvertering')) + '">×</button>';
    wrap.appendChild(row);
    row.querySelector('.rebuild-remove-conversion').addEventListener('click', function () { row.remove(); });
  }

  function collectRebuildConversions() {
    const map = {};
    let error = '';
    document.querySelectorAll('#rebuildConversions .rebuild-conversion-row').forEach(function (row) {
      const field = row.querySelector('.rebuild-conversion-field').value.trim();
      const type = row.querySelector('.rebuild-conversion-type').value;
      if (!field) return;
      if (Object.prototype.hasOwnProperty.call(map, field)) {
        error = T('Fieldet "{field}" finns redan i konverteringslistan.', { field: field });
        return;
      }
      map[field] = type;
    });
    return { map: map, error: error };
  }

  function rebuildConversionsSummary(job) {
    const entries = Object.entries(job.conversions || {});
    if (!entries.length) return T('Inga typkonverteringar');
    const shown = entries.slice(0, 3).map(function (entry) { return entry[0] + ' → ' + entry[1]; });
    return shown.join(', ') + (entries.length > 3 ? ' +' + (entries.length - 3) : '');
  }

  function updateRebuildStartState() {
    if (!$('rebuildStartBtn')) return;
    $('rebuildStartBtn').disabled = !(state.bucket && state.measurement) || !$('rebuildSourceStopped').checked;
  }

  function syncRebuildSourceSelectors() {
    if (!isAdmin || !$('rebuildBucketSelect')) return;
    const bsel = $('rebuildBucketSelect');
    bsel.innerHTML = (state.buckets || []).length
      ? state.buckets.map(function (b) { return '<option value="' + esc(b.name) + '">' + esc(b.name) + '</option>'; }).join('')
      : '<option value="">' + esc(T('Inga buckets')) + '</option>';
    if (state.bucket) bsel.value = state.bucket;
    const msel = $('rebuildMeasurementSelect');
    msel.innerHTML = (state.measurements || []).length
      ? state.measurements.map(function (name) { return '<option value="' + esc(name) + '">' + esc(name) + '</option>'; }).join('')
      : '<option value="">' + esc(T('Inga measurements')) + '</option>';
    if (state.measurement) msel.value = state.measurement;
  }

  function refreshRebuildForm() {
    if (!isAdmin || !$('rebuildBucketSelect')) return;
    syncRebuildSourceSelectors();
    const hasSource = !!(state.bucket && state.measurement);
    $('rebuildSourceLabel').textContent = hasSource ? state.bucket + ' / ' + state.measurement : T('Välj bucket och measurement först.');
    $('rebuildFieldList').innerHTML = state.fields.map(function (f) {
      return '<option value="' + esc(f) + '"></option>';
    }).join('');
    const key = rebuildSourceKey();
    if (state.rebuild.formSource !== key) {
      state.rebuild.formSource = key;
      $('rebuildConversions').innerHTML = '';
      $('rebuildStaging').value = state.measurement ? rebuildDefaultStaging(state.measurement) : '';
      $('rebuildSourceStopped').checked = false;
    }
    updateRebuildStartState();
  }

  function renderRebuildJobs() {
    if (!isAdmin || !$('rebuildJobsBody')) return;
    const jobs = state.rebuild.jobs || [];
    $('rebuildJobsBody').innerHTML = jobs.map(function (job) {
      const active = state.rebuild.job && state.rebuild.job.id === job.id ? ' table-active' : '';
      return '<tr class="' + active.trim() + '">' +
        '<td class="text-nowrap small">' + esc(fmtTime(job.created_at)) + '</td>' +
        '<td class="small">' + esc(job.source_measurement) + ' → ' + esc(job.staging_measurement) + '</td>' +
        '<td class="small">' + esc(rebuildConversionsSummary(job)) + '</td>' +
        '<td>' + rebuildStatusBadge(job.status) + '</td>' +
        '<td class="text-end"><button class="btn btn-sm btn-outline-secondary" type="button" data-rebuild-action="view" data-rebuild-id="' + esc(job.id) + '">' + esc(T('Visa')) + '</button></td></tr>';
    }).join('') || '<tr><td colspan="5" class="text-body-secondary small">' + esc(T('Inga rebuild-jobb ännu.')) + '</td></tr>';
  }

  function renderRebuildSteps(job) {
    const ids = ['rebuildStepCopy', 'rebuildStepValidate', 'rebuildStepVerified', 'rebuildStepActivated'];
    const states = ['', '', '', ''];
    if (job.status === 'running') {
      if (job.phase === 'copy') states[0] = 'is-active';
      else { states[0] = 'is-done'; states[1] = 'is-active'; }
    } else if (job.status === 'verified') {
      states[0] = 'is-done'; states[1] = 'is-done'; states[2] = 'is-active';
    } else if (job.status === 'activated') {
      states[0] = 'is-done'; states[1] = 'is-done'; states[2] = 'is-done'; states[3] = 'is-active';
    } else if (job.status === 'done') {
      states.fill('is-done');
    } else if (job.status === 'failed') {
      if (job.phase === 'copy') states[0] = 'is-error';
      else { states[0] = 'is-done'; states[1] = 'is-error'; }
    }
    ids.forEach(function (id, index) {
      const el = $(id);
      if (!el) return;
      el.classList.remove('is-done', 'is-active', 'is-error');
      if (states[index]) el.classList.add(states[index]);
      if (states[index] === 'is-active') el.setAttribute('aria-current', 'step');
      else el.removeAttribute('aria-current');
    });
  }

  function renderRebuildJob(job) {
    if (!isAdmin || !$('rebuildJobDetail')) return;
    if (!job) {
      $('rebuildJobDetail').classList.add('d-none');
      $('rebuildNoJob').classList.remove('d-none');
      $('rebuildJobStatusBadge').classList.add('d-none');
      return;
    }
    $('rebuildNoJob').classList.add('d-none');
    $('rebuildJobDetail').classList.remove('d-none');
    renderRebuildSteps(job);
    const badge = $('rebuildJobStatusBadge');
    badge.className = 'badge ' + (REBUILD_STATUS_CLASSES[job.status] || 'text-bg-secondary');
    badge.textContent = T(REBUILD_STATUS_LABELS[job.status] || job.status);

    $('rebuildJobTitle').textContent = job.source_measurement + ' → ' + job.staging_measurement;
    $('rebuildProgressBar').style.width = (job.progress || 0) + '%';
    $('rebuildProgressBar').className = 'progress-bar' +
      (job.status === 'failed' ? ' bg-danger' : job.status === 'running' ? ' progress-bar-striped progress-bar-animated' : ' bg-success');
    let progressText = '';
    if (job.status === 'running') {
      progressText = (job.phase === 'copy' ? T('Kopierar') : T('Validerar')) + ' · ' +
        T('fönster {current} av {total} · {rows} källrader · {converted} konverterade', {
          current: Math.min(job.total_windows, job.window_index + 1), total: job.total_windows,
          rows: job.source_rows, converted: job.converted_rows
        });
    } else if (job.status === 'verified' || job.status === 'activated' || job.status === 'done') {
      progressText = T('Validering klar · {rows} källrader · {converted} konverterade', {
        rows: job.source_rows, converted: job.converted_rows
      });
    } else if (job.status === 'failed') {
      progressText = T('Stannade i fasen {phase} · {rows} källrader lästa', {
        phase: job.phase === 'copy' ? T('Kopierar') : T('Validerar'), rows: job.source_rows
      });
    } else {
      progressText = T('Staging-measurementen är borttagen. Källan är oförändrad.');
    }
    $('rebuildProgressText').textContent = progressText;

    const conversionBadges = Object.keys(job.conversions || {}).map(function (field) {
      return '<span class="badge text-bg-light"><code>' + esc(field) + '</code> → ' + esc(job.conversions[field]) + '</span>';
    }).join('');
    $('rebuildJobMeta').innerHTML =
      '<div class="d-flex flex-wrap gap-2 mb-2">' +
      '<span class="badge text-bg-light">' + esc(job.bucket) + '</span>' +
      (conversionBadges || '<span class="badge text-bg-light">' + esc(T('Inga typkonverteringar')) + '</span>') +
      '<span class="badge text-bg-light">' + esc(T('fönster')) + ' ' + esc(job.window_seconds) + ' s</span></div>' +
      '<div class="text-body-secondary">' + esc(T('Intervall: ')) + esc(fmtTime(job.range_start)) + ' – ' + esc(fmtTime(job.range_end)) +
      ' · ' + esc(job.total_windows) + esc(T(' tidsfönster')) + '</div>';

    const err = $('rebuildJobError');
    if (job.error) {
      err.textContent = job.error;
      err.classList.remove('d-none');
    } else {
      err.classList.add('d-none');
      err.textContent = '';
    }

    if (job.field_counts && job.field_counts.length) {
      const shown = job.field_counts.slice(0, 24);
      $('rebuildJobCounts').innerHTML = '<div class="fw-semibold mb-1">' + esc(T('Rader per field (källa / staging)')) + '</div>' +
        '<div class="d-flex flex-wrap gap-1">' + shown.map(function (c) {
          const cls = (c.expected === c.actual) ? 'text-bg-light' : 'text-bg-danger';
          return '<span class="badge ' + cls + '"><code>' + esc(c.field) + '</code>: ' + esc(c.expected) + ' / ' + esc(c.actual) + '</span>';
        }).join('') + (job.field_counts.length > shown.length ? ' <span class="text-body-secondary">+' + (job.field_counts.length - shown.length) + ' fields</span>' : '') + '</div>';
    } else {
      $('rebuildJobCounts').innerHTML = '';
    }

    const driving = state.rebuild.driving && state.rebuild.job && state.rebuild.job.id === job.id;
    const show = function (id, visible) {
      const el = $(id);
      if (el) el.classList.toggle('d-none', !visible);
    };
    show('rebuildResumeBtn', job.status === 'running' && !driving);
    show('rebuildStopBtn', job.status === 'running' && driving);
    show('rebuildActivateBtn', job.status === 'verified');
    show('rebuildDeleteStagingBtn', job.status === 'failed' || job.status === 'verified' ||
      (job.status === 'running' && !driving));
    show('rebuildDeleteSourceBtn', job.status === 'activated');
    $('rebuildResumeBtn').disabled = false;
    $('rebuildActivateBtn').disabled = false;
    $('rebuildDeleteStagingBtn').disabled = false;
    $('rebuildDeleteSourceBtn').disabled = false;

    let hint = '';
    if (job.status === 'running') {
      hint = driving ? T('Jobbet kör ett tidsfönster i taget. Håll sidan öppen; om du lämnar sidan kan du fortsätta jobbet från listan.') :
        T('Jobbet är pausat mellan två steg. Klicka Fortsätt jobbet för att bearbeta nästa tidsfönster.');
    } else if (job.status === 'verified') {
      hint = T('Kontrollera gärna staging-measurementen i Utforska innan du aktiverar. Källan är oförändrad tills du tar bort den.');
    } else if (job.status === 'activated') {
      hint = T('Staging är verifierad och vald i Utforska. Kontrollera data och ta sedan bort den gamla measurementen med namnbekräftelse.');
    } else if (job.status === 'failed') {
      hint = T('Inget har aktiverats; källan är oförändrad. Ta bort staging-measurementen innan du eventuellt försöker igen.');
    } else if (job.status === 'done') {
      hint = T('Klart. Den gamla measurementen är borttagen och staging-measurementen används.');
    } else if (job.status === 'cancelled') {
      hint = T('Staging-measurementen är borttagen. Källan är oförändrad.');
    }
    $('rebuildJobHint').textContent = hint;
  }

  function setRebuildJob(job) {
    state.rebuild.job = job;
    renderRebuildJob(job);
    renderRebuildJobs();
  }

  async function loadRebuildJobs() {
    const res = await api('rebuild.jobs');
    state.rebuild.jobs = res.jobs || [];
    if (state.rebuild.job) {
      const fresh = state.rebuild.jobs.find(function (j) { return j.id === state.rebuild.job.id; });
      if (fresh) state.rebuild.job = fresh;
    }
    renderRebuildJobs();
    if (state.rebuild.job) renderRebuildJob(state.rebuild.job);
  }

  async function enterMigrationSection() {
    if (!isAdmin) return;
    refreshRebuildForm();
    try { await loadRebuildJobs(); } catch (e) { showError(e); }
  }

  async function driveRebuild(id) {
    if (state.rebuild.driving) return;
    if (!state.rebuild.job || state.rebuild.job.id !== id) return;
    state.rebuild.driving = true;
    state.rebuild.stopRequested = false;
    renderRebuildJob(state.rebuild.job);
    try {
      while (state.rebuild.job && state.rebuild.job.id === id && state.rebuild.job.status === 'running') {
        if (state.rebuild.stopRequested) {
          try {
            const cancelled = await api('rebuild.delete-staging', { id: id }, 'POST');
            setRebuildJob(cancelled);
            notify(T('Rebuild-jobbet stoppades och staging-measurementen togs bort. Källan är oförändrad.'), 'warning');
          } catch (e) { showError(e); }
          break;
        }
        let job;
        try {
          job = await api('rebuild.step', { id: id }, 'POST');
        } catch (e) {
          showError(e);
          try { job = await api('rebuild.status', { id: id }); } catch (e2) { /* ignore */ }
          if (job) setRebuildJob(job);
          break;
        }
        setRebuildJob(job);
      }
      const finalJob = state.rebuild.job;
      if (finalJob && finalJob.id === id) {
        if (finalJob.status === 'verified') {
          notify(T('Staging-measurementen är verifierad. Granska den och aktivera när du är redo.'), 'success', 9000);
        } else if (finalJob.status === 'failed') {
          notify(T('Rebuild-jobbet misslyckades: {error}', { error: finalJob.error || T('okänt fel') }), 'danger', 15000);
        } else if (finalJob.status === 'cancelled') {
          notify(T('Staging-measurementen togs bort.'), 'info');
        } else if (finalJob.status === 'activated' || finalJob.status === 'done') {
          notify(T('Rebuild-jobbet är klart.'), 'success');
        }
      }
    } finally {
      state.rebuild.driving = false;
      if (state.rebuild.job) renderRebuildJob(state.rebuild.job);
      loadRebuildJobs().catch(function () { /* non-fatal */ });
    }
  }

  function bindRebuildUi() {
    if (!isAdmin) return;
    const openBtn = $('openMigrationBtn');
    if (openBtn) openBtn.addEventListener('click', function () { showSection('migration'); window.scrollTo({ top: 0, behavior: 'smooth' }); });
    $('rebuildBucketSelect').addEventListener('change', function () {
      setActiveBucket(this.value || null).catch(showError);
    });
    $('rebuildMeasurementSelect').addEventListener('change', async function () {
      const measurement = this.value;
      if (!measurement || measurement === state.measurement) return;
      state.measurement = measurement;
      $('measurementSelect').value = measurement;
      clearTagFilters();
      state.selected.clear();
      state.rows = [];
      if (state.table) state.table.clear().draw();
      updateSelectionUi();
      destroyChart();
      try {
        await withBusy(async function () { await loadFieldsAndTags(); await loadData(); }, T('Hämtar fields och data…'));
      } catch (e) { showError(e); }
      finally { refreshRebuildForm(); }
    });
    $('rebuildRefreshJobsBtn').addEventListener('click', function () { loadRebuildJobs().catch(showError); });
    $('rebuildAddConversionBtn').addEventListener('click', function () { addRebuildConversionRow('', 'float'); });
    $('rebuildSourceStopped').addEventListener('change', updateRebuildStartState);
    $('rebuildStartBtn').addEventListener('click', async function () {
      if (!state.bucket || !state.measurement) {
        notify(T('Välj bucket och measurement först.'), 'warning');
        return;
      }
      if (state.rebuild.driving) {
        notify(T('Ett rebuild-jobb körs redan. Vänta tills det är klart.'), 'warning');
        return;
      }
      const staging = $('rebuildStaging').value.trim();
      if (!staging) {
        notify(T('Ange en staging-measurement.'), 'warning');
        return;
      }
      if (staging === state.measurement) {
        notify(T('Staging-measurementen måste ha ett annat namn än källan.'), 'warning');
        return;
      }
      if (!$('rebuildSourceStopped').checked) {
        notify(T('Bekräfta att datainsamlingen är stoppad innan du startar.'), 'warning');
        return;
      }
      const conversionResult = collectRebuildConversions();
      if (conversionResult.error) {
        notify(conversionResult.error, 'warning');
        return;
      }
      const conversions = conversionResult.map;
      const conversionSummary = Object.keys(conversions).map(function (field) {
        return field + ' → ' + conversions[field];
      }).join(', ') || T('Inga typkonverteringar');
      if (!window.confirm(T('Starta en staging-ombyggnad av "{source}" till "{staging}"?\n\nHar du stoppat datainsamlingen?\n{conversions}\n\nAlla fields, taggar och tidsstämplar kopieras. Källan ändras inte.', {
        source: state.measurement, staging: staging, conversions: conversionSummary
      }))) return;
      $('rebuildStartBtn').disabled = true;
      try {
        const job = await withBusy(function () {
          return api('rebuild.start', {
            connection_id: state.activeConnectionId, org: state.org, bucket: state.bucket,
            source_measurement: state.measurement, staging_measurement: staging,
            conversions: conversions, window_seconds: Number($('rebuildWindow').value)
          }, 'POST');
        }, T('Skapar rebuild-jobb…'));
        $('rebuildSourceStopped').checked = false;
        setRebuildJob(job);
        await loadRebuildJobs();
        driveRebuild(job.id).catch(showError);
      } catch (e) {
        showError(e);
      } finally {
        updateRebuildStartState();
      }
    });
    $('rebuildJobsBody').addEventListener('click', function (ev) {
      const btn = ev.target.closest('button[data-rebuild-action="view"]');
      if (!btn) return;
      if (state.rebuild.driving) {
        notify(T('Ett rebuild-jobb körs redan. Vänta tills det är klart.'), 'warning');
        return;
      }
      const job = state.rebuild.jobs.find(function (j) { return j.id === btn.dataset.rebuildId; });
      if (job) setRebuildJob(job);
    });
    $('rebuildResumeBtn').addEventListener('click', function () {
      if (state.rebuild.job) driveRebuild(state.rebuild.job.id).catch(showError);
    });
    $('rebuildStopBtn').addEventListener('click', function () {
      state.rebuild.stopRequested = true;
      $('rebuildStopBtn').disabled = true;
      notify(T('Stoppar efter att det pågående tidsfönstret är klart…'), 'info');
    });
    $('rebuildActivateBtn').addEventListener('click', async function () {
      const job = state.rebuild.job;
      if (!job) return;
      if (!window.confirm(T('Aktivera staging-measurementen "{staging}" i appen? Käll-measurementen finns kvar tills du tar bort den.', { staging: job.staging_measurement }))) return;
      $('rebuildActivateBtn').disabled = true;
      try {
        const activated = await withBusy(function () { return api('rebuild.activate', { id: job.id }, 'POST'); }, T('Aktiverar staging…'));
        setRebuildJob(activated);
        await loadMeasurements(activated.staging_measurement);
        refreshRebuildForm();
        await loadRebuildJobs();
        notify(T('Staging-measurementen är aktiverad och vald i Utforska.'), 'success');
      } catch (e) { showError(e); }
      finally { $('rebuildActivateBtn').disabled = false; }
    });
    $('rebuildDeleteStagingBtn').addEventListener('click', async function () {
      const job = state.rebuild.job;
      if (!job) return;
      if (!window.confirm(T('Ta bort staging-measurementen "{staging}"? All data i staging raderas. Källan är oförändrad.', { staging: job.staging_measurement }))) return;
      $('rebuildDeleteStagingBtn').disabled = true;
      try {
        await withBusy(function () { return api('rebuild.delete-staging', { id: job.id }, 'POST'); }, T('Tar bort staging…'));
        const fresh = await api('rebuild.status', { id: job.id });
        setRebuildJob(fresh);
        if (state.measurement === job.staging_measurement) await loadMeasurements();
        await loadRebuildJobs();
        notify(T('Staging-measurementen togs bort.'), 'success');
      } catch (e) { showError(e); }
      finally { $('rebuildDeleteStagingBtn').disabled = false; }
    });
    $('rebuildDeleteSourceBtn').addEventListener('click', function () {
      const job = state.rebuild.job;
      if (!job) return;
      state.rebuild.deleteJobId = job.id;
      $('rebuildDeleteExpectedName').textContent = job.source_measurement;
      $('rebuildDeleteInput').value = '';
      $('rebuildDeleteConfirmBtn').disabled = true;
      bootstrap.Modal.getOrCreateInstance($('rebuildDeleteModal')).show();
      setTimeout(function () { $('rebuildDeleteInput').focus(); }, 300);
    });
    $('rebuildDeleteInput').addEventListener('input', function () {
      const job = state.rebuild.job;
      $('rebuildDeleteConfirmBtn').disabled = !job || $('rebuildDeleteInput').value !== job.source_measurement;
    });
    $('rebuildDeleteConfirmBtn').addEventListener('click', async function () {
      const job = state.rebuild.job;
      if (!job || $('rebuildDeleteInput').value !== job.source_measurement) return;
      $('rebuildDeleteConfirmBtn').disabled = true;
      try {
        const done = await withBusy(function () {
          return api('rebuild.delete-source', { id: job.id, confirm_name: job.source_measurement }, 'POST');
        }, T('Tar bort den gamla measurementen…'));
        bootstrap.Modal.getOrCreateInstance($('rebuildDeleteModal')).hide();
        setRebuildJob(done);
        await loadRebuildJobs();
        if (state.measurement === job.source_measurement) await loadMeasurements();
        notify(T('Den gamla measurementen togs bort. Staging-measurementen är kvar och används.'), 'success', 9000);
      } catch (e) {
        showError(e);
        $('rebuildDeleteConfirmBtn').disabled = false;
      }
    });

    function updateDeleteMeasurementConfirmState() {
      const target = state.deleteMeasurement;
      $('deleteMeasurementConfirmBtn').disabled = !target ||
        $('deleteMeasurementInput').value !== target.measurement ||
        !$('deleteMeasurementStopped').checked;
    }

    function openDeleteMeasurementDialog() {
      if (!state.bucket || !state.measurement) {
        notify(T('Välj bucket och measurement först.'), 'warning');
        return;
      }
      if (state.rebuild.driving) {
        notify(T('Ett rebuild-jobb körs redan. Vänta tills det är klart.'), 'warning');
        return;
      }
      state.deleteMeasurement = {
        connectionId: state.activeConnectionId, org: state.org,
        bucket: state.bucket, measurement: state.measurement
      };
      $('deleteMeasurementNameLabel').textContent = state.measurement;
      $('deleteMeasurementBucketLabel').textContent = state.bucket;
      $('deleteMeasurementExpectedName').textContent = state.measurement;
      $('deleteMeasurementInput').value = '';
      $('deleteMeasurementStopped').checked = false;
      updateDeleteMeasurementConfirmState();
      bootstrap.Modal.getOrCreateInstance($('deleteMeasurementModal')).show();
      setTimeout(function () { $('deleteMeasurementInput').focus(); }, 300);
    }
    $('openDeleteMeasurementBtn').addEventListener('click', openDeleteMeasurementDialog);
    $('rebuildDeleteMeasurementBtn').addEventListener('click', openDeleteMeasurementDialog);
    $('deleteMeasurementInput').addEventListener('input', updateDeleteMeasurementConfirmState);
    $('deleteMeasurementStopped').addEventListener('change', updateDeleteMeasurementConfirmState);
    $('deleteMeasurementConfirmBtn').addEventListener('click', async function () {
      const target = state.deleteMeasurement;
      if (!target || $('deleteMeasurementInput').value !== target.measurement || !$('deleteMeasurementStopped').checked) return;
      $('deleteMeasurementConfirmBtn').disabled = true;
      try {
        const result = await withBusy(function () {
          return api('measurement.delete', {
            connection_id: target.connectionId, org: target.org, bucket: target.bucket,
            measurement: target.measurement, confirm_name: target.measurement
          }, 'POST');
        }, T('Tar bort measurementen…'));
        bootstrap.Modal.getOrCreateInstance($('deleteMeasurementModal')).hide();
        state.deleteMeasurement = null;
        await loadMeasurements();
        refreshRebuildForm();
        const stillThere = Array.from($('measurementSelect').options).some(function (option) {
          return option.value === target.measurement;
        });
        if (stillThere) {
          notify(T('Measurementen finns kvar – troligen skriver en datakälla fortfarande till den. Stoppa datainsamlingen och försök igen.'), 'warning', 15000);
        } else {
          notify(result.message || T('Measurementen "{measurement}" har tagits bort.', { measurement: target.measurement }), 'success', 9000);
        }
      } catch (e) {
        showError(e);
        updateDeleteMeasurementConfirmState();
      }
    });
  }

  // ---------------------------------------------------------------------
  // Account, logout, binding everything
  // ---------------------------------------------------------------------

  function bindAccountAndSession() {
    $('logoutBtn').addEventListener('click', async function () {
      try {
        await api('logout', {}, 'POST');
        window.location.reload();
      } catch (e) { showError(e); }
    });
    if ($('passwordForm')) {
      $('passwordForm').addEventListener('submit', async function (ev) {
        ev.preventDefault();
        const current = $('currentPassword').value;
        const next = $('newPassword').value;
        const confirm = $('confirmPassword').value;
        if (next !== confirm) { notify(T('De nya lösenorden matchar inte.'), 'warning'); return; }
        if (next.length < 10) { notify(T('Det nya lösenordet måste vara minst 10 tecken.'), 'warning'); return; }
        try {
          const res = await withBusy(function () {
            return api('password.change', { current_password: current, new_password: next }, 'POST');
          }, T('Byter lösenord…'));
          csrf = res.csrf || csrf;
          const title = document.querySelector('meta[name="csrf-token"]');
          if (title) title.content = csrf;
          $('passwordForm').reset();
          notify(res.message || T('Lösenordet har ändrats.'), 'success');
        } catch (e) { showError(e); }
      });
    }
  }

  function bindFilters() {
    document.querySelectorAll('[data-time-range]').forEach(function (button) {
      button.addEventListener('click', function () { applyTimePreset(button.dataset.timeRange); });
    });
    $('shiftTimeBack').addEventListener('click', function () { shiftTimeRange(-1); });
    $('shiftTimeForward').addEventListener('click', function () { shiftTimeRange(1); });
    $('addTagFilter').addEventListener('click', addTagFilterRow);
    $('loadDataBtn').addEventListener('click', loadData);
    $('resetFiltersBtn').addEventListener('click', async function () {
      $('valueFilter').value = '';
      $('lookbackSelect').value = '-30d';
      $('limitSelect').value = '500';
      setDefaultTimes();
      clearTagFilters();
      try {
        await withBusy(async function () {
          await loadMeasurements();
        }, T('Uppdaterar…'));
      } catch (e) { showError(e); }
    });
    $('bucketSelect').addEventListener('change', function () {
      setActiveBucket(this.value || null).catch(showError);
    });
    $('measurementSelect').addEventListener('change', async function () {
      state.measurement = this.value || null;
      updateExploreScope();
      clearTagFilters();
      state.selected.clear();
      state.rows = [];
      if (state.table) state.table.clear().draw();
      updateSelectionUi();
      destroyChart();
      try { await withBusy(async function () { await loadFieldsAndTags(); await loadData(); }, T('Hämtar fields och data…')); } catch (e) { showError(e); }
    });
    $('fieldSelect').addEventListener('change', function () { if (state.measurement) loadData(); });
    $('limitSelect').addEventListener('change', function () { if (state.measurement) loadData(); });
    $('lookbackSelect').addEventListener('change', async function () {
      try { await withBusy(loadMeasurements, T('Uppdaterar metadata…')); } catch (e) { showError(e); }
    });
    $('chartResolution').addEventListener('change', buildChart);
    $('chartNormalize').addEventListener('change', buildChart);
    $('connectionSelect').addEventListener('change', function () { onConnectionSelectChanged().catch(showError); });
    $('orgSelect').addEventListener('change', function () { onOrganizationChanged().catch(showError); });
    $('exportCsvBtn').addEventListener('click', function () { startExport('csv'); });
    $('exportJsonBtn').addEventListener('click', function () { startExport('json'); });
  }

  function startExport(format) {
    let params;
    try { params = currentFilters(false); } catch (e) { showError(e); return; }
    params.format = format;
    const q = new URLSearchParams();
    Object.entries(params).forEach(function (entry) {
      if (entry[1] !== undefined && entry[1] !== null && entry[1] !== '') q.append(entry[0], String(entry[1]));
    });
    window.location.href = 'api.php?action=export&' + q.toString();
    notify(T('Exporten laddas ner. Den är begränsad till serverns maxgräns – minska tidsintervallet för fullständig export av stora data.'), 'info', 7000);
  }

  function bindTabs() {
    const syncTopbarHeight = function () {
      if ($('appTopbar')) document.documentElement.style.setProperty('--idm-topbar-height', $('appTopbar').offsetHeight + 'px');
    };
    syncTopbarHeight();
    window.addEventListener('resize', syncTopbarHeight);
    $('sidebarToggle').addEventListener('click', function () {
      setSidebarOpen(!document.body.classList.contains('app-sidebar-open'));
    });
    $('sidebarBackdrop').addEventListener('click', function () { setSidebarOpen(false); });
    $('sidebarClose').addEventListener('click', function () { setSidebarOpen(false); });
    document.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape' && document.body.classList.contains('app-sidebar-open')) setSidebarOpen(false);
    });
    $('brandHome').addEventListener('click', function (ev) {
      ev.preventDefault();
      showSection('explore');
      window.scrollTo({ top: 0, behavior: 'smooth' });
    });
    document.querySelectorAll('#mainTabs [data-section]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        showSection(btn.dataset.section);
        window.scrollTo({ top: 0, behavior: 'smooth' });
      });
    });
  }

  async function boot() {
    await loadLocaleData();
    bindLanguageLinks();
    setDefaultTimes();
    updateAccountInfo();
    bindTheme();
    bindTabs();
    bindFilters();
    bindDataTableEvents();
    bindTransformModal();
    bindPointModals();
    bindPreviewModal();
    bindImport();
    bindConnectionUi();
    bindUserUi();
    bindBackupUi();
    bindRebuildUi();
    bindAccountAndSession();
    if ($('auditRefreshBtn')) $('auditRefreshBtn').addEventListener('click', function () { loadAudit().catch(showError); });
    initTable();

    await withBusy(async function () {
      try {
        const hasConnections = await refreshConnections();
        if (hasConnections) {
          await loadOrganizations();
          await loadBuckets();
        }
      } catch (e) {
        showError(e);
      }
    }, T('Laddar applikationen…'));

    const hash = (window.location.hash || '').replace('#', '');
    if (hash && document.querySelector('#mainTabs [data-section="' + hash.replace(/[^a-z-]/g, '') + '"]')) {
      showSection(hash.replace(/[^a-z-]/g, ''));
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () { boot().catch(showError); });
  } else {
    boot().catch(showError);
  }
})();
