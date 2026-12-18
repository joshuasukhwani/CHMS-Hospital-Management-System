/* CHMS front-end: navigation, session warning, validation, pending states and REST API client. No external libraries.
   Everything here only improves the page; the server enforces every rule again. */
(function () {
  'use strict';

  const resend = document.querySelector('[data-resend-delay]');
  if (resend && Number(resend.dataset.resendDelay) > 0) {
    const readyAt = Date.now() + Number(resend.dataset.resendDelay) * 1000;
    const tick = () => {
      const seconds = Math.max(0, Math.ceil((readyAt - Date.now()) / 1000));
      resend.disabled = seconds > 0;
      resend.textContent = seconds ? 'Resend in ' + seconds + 's' : 'Resend code';
      if (seconds) setTimeout(tick, 1000);
    };
    tick();
  }

  document.querySelectorAll('select[name="sort"]').forEach((select) => {
    select.addEventListener('change', () => select.form.requestSubmit());
  });

  const meta = (n) => (document.querySelector('meta[name="' + n + '"]') || {}).content || '';
  const BASE = meta('base-url');
  const CSRF = meta('csrf-token');
  const $ = (s, el) => (el || document).querySelector(s);
  const $$ = (s, el) => Array.from((el || document).querySelectorAll(s));
  const esc = (v) => String(v == null ? '' : v).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const fmt12 = (hm) => { const [h, m] = hm.split(':').map(Number); return ((h % 12) || 12) + ':' + String(m).padStart(2, '0') + (h < 12 ? ' AM' : ' PM'); };
  const fmtDate = (d) => new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' });

  // ---------------- API client ----------------
  let onActivity = () => {};
  async function api(method, path, body) {
    const opts = { method, headers: { Accept: 'application/json' }, credentials: 'same-origin' };
    if (method !== 'GET') {
      opts.headers['Content-Type'] = 'application/json';
      opts.headers['X-CSRF-Token'] = CSRF;
      if (body) opts.body = JSON.stringify(body);
    }
    let res;
    try { res = await fetch(BASE + '/api/' + path, opts); } catch (e) { throw new Error('The clinic server could not be reached. Check that Apache is running, then try again.'); }
    let data = {};
    try { data = await res.json(); } catch (e) { /* non-JSON */ }
    if (res.status === 401) { window.location = BASE + (data.reason === 'mfa_stepup' ? '/mfa.php' : '/login.php?m=timeout'); throw new Error('Signed out'); }
    onActivity();                               // any authenticated API call counts as activity on the server
    if (!res.ok) {
      const err = new Error(data.fields ? Object.values(data.fields).join(' ') : (data.error || ('Request failed (' + res.status + ')')));
      err.fields = data.fields || {};
      throw err;
    }
    return data;
  }
  window.chmsApi = api;

  // ---------------- Mobile navigation drawer ----------------
  const side = $('#sidebar'), menuBtn = $('#menuBtn'), closeBtn = $('#navClose'), backdrop = $('#navBackdrop');
  const narrow = window.matchMedia('(max-width: 900px)');
  const setInert = () => { if (side) { const hidden = narrow.matches && !document.body.classList.contains('nav-open'); side.inert = hidden; if (hidden) side.setAttribute('aria-hidden', 'true'); else side.removeAttribute('aria-hidden'); } };
  function openNav() {
    document.body.classList.add('nav-open'); menuBtn.setAttribute('aria-expanded', 'true'); setInert();
    const cur = $('.nav-link[aria-current="page"]', side) || $('.nav-link', side);
    if (cur) { cur.focus(); if (document.activeElement !== cur) requestAnimationFrame(() => cur.focus()); }
  }
  function closeNav(returnFocus) {
    if (!document.body.classList.contains('nav-open')) return;
    document.body.classList.remove('nav-open'); menuBtn.setAttribute('aria-expanded', 'false'); setInert();
    if (returnFocus) menuBtn.focus();
  }
  if (side && menuBtn) {
    setInert();
    narrow.addEventListener('change', () => { document.body.classList.remove('nav-open'); menuBtn.setAttribute('aria-expanded', 'false'); setInert(); });
    menuBtn.addEventListener('click', () => (document.body.classList.contains('nav-open') ? closeNav(true) : openNav()));
    if (closeBtn) closeBtn.addEventListener('click', () => closeNav(true));
    if (backdrop) backdrop.addEventListener('click', () => closeNav(true));
    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape' && document.body.classList.contains('nav-open')) { e.preventDefault(); closeNav(true); }
      if (e.key === 'Tab' && document.body.classList.contains('nav-open') && narrow.matches) {   // keep focus inside the open drawer
        const f = $$('a, button', side).filter((x) => x.offsetParent !== null);
        if (!f.length) return;
        if (e.shiftKey && document.activeElement === f[0]) { e.preventDefault(); f[f.length - 1].focus(); }
        else if (!e.shiftKey && document.activeElement === f[f.length - 1]) { e.preventDefault(); f[0].focus(); }
      }
    });
  }

  // ---------------- Command palette (Ctrl+K): jump to any page in the sidebar, or search patients ----------------
  const cmdk = $('#cmdk'), cmdkBtn = $('#cmdkOpen');
  if (cmdk && cmdkBtn) {
    const input = $('#cmdkInput'), list = $('#cmdkList');
    const searchIcon = $('svg', cmdkBtn).outerHTML;
    const pages = $$('#sidebar .nav-link').map((a) => ({
      label: a.textContent.trim(), group: (a.closest('.ws-group') || { getAttribute: () => '' }).getAttribute('aria-label') || '', href: a.href, icon: ($('svg', a) || { outerHTML: '' }).outerHTML,
    }));
    const patientUrl = cmdkBtn.dataset.patients;
    let items = [], sel = 0;
    const render = () => {
      const raw = input.value.trim(), q = raw.toLowerCase();
      items = pages.filter((p) => !q || (p.label + ' ' + p.group).toLowerCase().includes(q));
      if (patientUrl && raw) items.push({ label: 'Find patient “' + raw + '”', group: 'Patients', href: patientUrl + '?q=' + encodeURIComponent(raw), icon: searchIcon });
      sel = Math.max(0, Math.min(sel, items.length - 1));
      list.innerHTML = items.length
        ? items.map((it, i) => '<li role="option" id="cmdk-' + i + '" data-i="' + i + '" aria-selected="' + (i === sel) + '">' + it.icon + '<span>' + esc(it.label) + '</span><small>' + esc(it.group) + '</small></li>').join('')
        : '<li class="cmdk-empty" role="option" aria-disabled="true">No matching pages</li>';
      input.setAttribute('aria-activedescendant', items.length ? 'cmdk-' + sel : '');
      const cur = $('#cmdk-' + sel); if (cur) cur.scrollIntoView({ block: 'nearest' });
    };
    const open = () => { if (cmdk.open) return; input.value = ''; sel = 0; render(); cmdk.showModal(); input.focus(); };
    cmdkBtn.addEventListener('click', open);
    document.addEventListener('keydown', (e) => { if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); open(); } });
    input.addEventListener('input', () => { sel = 0; render(); });
    input.addEventListener('keydown', (e) => {
      if (e.key === 'ArrowDown') { e.preventDefault(); sel = (sel + 1) % Math.max(items.length, 1); render(); }
      else if (e.key === 'ArrowUp') { e.preventDefault(); sel = (sel - 1 + items.length) % Math.max(items.length, 1); render(); }
      else if (e.key === 'Enter' && items[sel]) { e.preventDefault(); window.location = items[sel].href; }
    });
    list.addEventListener('click', (e) => { const li = e.target.closest('li[data-i]'); if (li) window.location = items[+li.dataset.i].href; });
    cmdk.addEventListener('click', (e) => { if (e.target === cmdk) cmdk.close(); });
  }

  // ---------------- Flash messages as toasts: closable; success ones leave by themselves ----------------
  $$('.ws-main > .flash-region .alert').forEach((al) => {
    const dismiss = () => { al.classList.add('leaving'); setTimeout(() => { const reg = al.parentElement; al.remove(); if (reg && !reg.children.length) reg.remove(); }, 200); };
    const x = document.createElement('button');
    x.type = 'button'; x.className = 'toast-x'; x.setAttribute('aria-label', 'Dismiss message'); x.textContent = '×';
    x.addEventListener('click', dismiss);
    al.append(x);
    if (al.classList.contains('alert-success')) setTimeout(dismiss, 6000);
  });

  // ---------------- Account menu (top bar): close on outside click or Escape ----------------
  const acct = $('.ws-account');
  if (acct) {
    // a click inside a dialog opened from the menu (sign-out confirmation) is not an outside click
    document.addEventListener('click', (e) => { if (acct.open && !acct.contains(e.target) && !e.target.closest('dialog')) acct.open = false; });
    acct.addEventListener('keydown', (e) => { if (e.key === 'Escape' && acct.open) { acct.open = false; $('summary', acct).focus(); } });
  }

  // ---------------- Theme switch (sign-in pages). theme.js applies the saved choice before the first paint ----------------
  const themeBtns = $$('[data-set-theme]');
  const showTheme = () => themeBtns.forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.setTheme === document.documentElement.getAttribute('data-theme'))));
  themeBtns.forEach((b) => b.addEventListener('click', () => {
    document.documentElement.setAttribute('data-theme', b.dataset.setTheme);
    try { localStorage.setItem('chms-theme', b.dataset.setTheme); } catch (e) { /* storage blocked: theme lasts for this page only */ }
    showTheme();
  }));
  showTheme();

  // ---------------- Sign-in left side: spotlight follows the pointer (CSS drifts it when idle) ----------------
  const aside = $('.login-aside');
  if (aside && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
    aside.addEventListener('pointermove', (e) => {
      const r = aside.getBoundingClientRect();
      aside.classList.add('tracking');
      aside.style.setProperty('--mx', ((e.clientX - r.left) / r.width * 100).toFixed(1) + '%');
      aside.style.setProperty('--my', ((e.clientY - r.top) / r.height * 100).toFixed(1) + '%');
    });
    aside.addEventListener('pointerleave', () => { aside.classList.remove('tracking'); aside.style.removeProperty('--mx'); aside.style.removeProperty('--my'); });
  }

  // ---------------- Sign-in: password show/hide, Caps Lock hint ----------------
  $$('.pw-toggle').forEach((b) => b.addEventListener('click', () => {
    const input = b.previousElementSibling, show = input.type === 'password';
    input.type = show ? 'text' : 'password';
    b.textContent = show ? 'Hide' : 'Show';
    b.setAttribute('aria-pressed', String(show));
    b.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
    input.focus();
  }));
  $$('.caps-hint').forEach((hint) => {
    const input = $('input', hint.parentElement);
    const check = (e) => { if (e.getModifierState) hint.hidden = !e.getModifierState('CapsLock'); };
    input.addEventListener('keydown', check);
    input.addEventListener('keyup', check);
    input.addEventListener('blur', () => { hint.hidden = true; });
  });

  // ---------------- Session warning (follows the server's idle timer) ----------------
  const timer = $('#sessionTimer'), dlg = $('#sessionDialog');
  const timeout = parseInt(meta('session-timeout'), 10);
  if (timer && timeout) {
    let deadline = Date.now() + timeout * 1000, syncing = false;
    const left = () => Math.max(0, Math.round((deadline - Date.now()) / 1000));
    const show = (s) => Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0');
    onActivity = () => { deadline = Date.now() + timeout * 1000; if (dlg && dlg.open) dlg.close(); };
    async function sync() {                     // ask the server how long is really left (another tab may have kept it alive)
      if (syncing) return; syncing = true;
      try {
        const r = await fetch(BASE + '/api/session', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        const d = await r.json().catch(() => ({}));
        if (!r.ok || !d.authenticated) { window.location = BASE + '/login.php?m=timeout'; return; }
        deadline = Date.now() + d.remaining * 1000;
      } catch (e) { /* offline: keep the local estimate */ } finally { syncing = false; }
    }
    const tick = () => {
      const s = left();
      timer.textContent = 'Session ' + show(s);
      timer.classList.toggle('warn', s <= 60);
      if (s <= 60 && dlg && !dlg.open && !syncing) {
        sync().then(() => { if (left() <= 60 && !dlg.open) { dlg.showModal(); $('#sessionStay').focus(); } });
      }
      if (dlg && dlg.open) $('#sessionLeft').textContent = show(s);
      if (s <= 0 && !syncing) sync();
    };
    tick();
    setInterval(tick, 1000);
    if (dlg) {
      $('#sessionStay').addEventListener('click', async () => { try { await api('GET', 'me'); } catch (e) { /* handled by api() */ } dlg.close(); });
      dlg.addEventListener('cancel', (e) => { e.preventDefault(); $('#sessionStay').click(); });
    }
  }

  // ---------------- Field errors: link each message to its field, focus the first ----------------
  function fieldOf(errEl) {
    const lab = errEl.closest('label');
    return lab ? $('input:not([type=hidden]), select, textarea', lab) : null;
  }
  function wireError(errEl, input) {
    if (!input) return;
    if (!errEl.id) errEl.id = 'err-' + Math.random().toString(36).slice(2, 8);
    input.setAttribute('aria-invalid', 'true');
    const d = (input.getAttribute('aria-describedby') || '').split(' ').filter((x) => x && x !== errEl.id);
    input.setAttribute('aria-describedby', d.concat(errEl.id).join(' '));
  }
  $$('.field-error').forEach((el) => wireError(el, fieldOf(el)));
  const firstBad = $('[aria-invalid="true"]');
  if (firstBad) { firstBad.focus(); firstBad.scrollIntoView({ block: 'center' }); }

  // ---------------- Client-side validation (same messages style as the server) ----------------
  function fieldError(input, msg) {
    const label = input.closest('label') || input.parentElement;
    let el = $('.field-error.js', label);
    if (!msg) {
      if (el) el.remove();
      input.classList.remove('invalid');
      if (!$('.field-error', label)) input.removeAttribute('aria-invalid');
      return;
    }
    if (!el) { el = document.createElement('div'); el.className = 'field-error js'; label.appendChild(el); }
    el.textContent = msg;
    input.classList.add('invalid');
    wireError(el, input);
  }
  function validateInput(input) {
    const v = (input.value || '').trim();
    if (input.disabled || input.type === 'hidden' || input.type === 'submit' || input.type === 'button') return true;
    let msg = '';
    if (input.required && !v) msg = 'This field is required.';
    else if (v && input.type === 'email' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v)) msg = 'Enter a valid email address.';
    else if (v && input.minLength > 0 && v.length < input.minLength) msg = 'Use at least ' + input.minLength + ' characters.';
    else if (v && input.dataset.pattern && !new RegExp(input.dataset.pattern).test(v)) msg = input.dataset.msg || 'Check the format.';
    else if (v && input.type === 'number') {
      const n = parseFloat(v);
      if (isNaN(n)) msg = 'Enter a number.';
      else if (input.min !== '' && n < parseFloat(input.min)) msg = 'The minimum is ' + input.min + '.';
      else if (input.max !== '' && n > parseFloat(input.max)) msg = 'The maximum is ' + input.max + '.';
      else if (input.step === '0.01' && !/^\d+(\.\d{1,2})?$/.test(v)) msg = 'Use at most two decimal places.';
    } else if (v && input.type === 'date' && input.max && v > input.max) msg = 'The date cannot be after ' + input.max + '.';
    else if (v && input.type === 'date' && input.min && v < input.min) msg = 'The date cannot be before ' + input.min + '.';
    else if (input.dataset.match) {
      const other = input.form.querySelector('[name="' + input.dataset.match + '"]');
      if (other && other.value !== input.value) msg = 'This does not match.';
    } else if (input.type === 'file' && input.files.length && input.dataset.max && input.files[0].size > parseInt(input.dataset.max, 10)) {
      msg = 'The file is too large.';
    }
    fieldError(input, msg);
    return !msg;
  }
  function validateForm(form) {
    let ok = true;
    $$('input, select, textarea', form).forEach((i) => { if (!validateInput(i)) ok = false; });
    if (!ok) { const first = $('.invalid', form); if (first) first.focus(); }
    return ok;
  }
  window.chmsValidate = validateForm;
  $$('form.js-validate').forEach((form) => {
    form.addEventListener('submit', (e) => { if (!validateForm(form)) { e.preventDefault(); e.stopImmediatePropagation(); } }, true);
    $$('input, select, textarea', form).forEach((i) => i.addEventListener('blur', () => { if (i.value || i.classList.contains('invalid')) validateInput(i); }));
  });
  $$('input[type=file][data-max]').forEach((i) => i.addEventListener('change', () => validateInput(i)));

  // ---------------- Sign-out confirmation (forms marked data-signout; automatic expiry and "Sign out now" skip it) ----------------
  const so = $('#signoutDialog');
  let soForm = null, soReturn = null;
  if (so) {
    const soCancel = $('#signoutCancel'), soConfirm = $('#signoutConfirm');
    soCancel.addEventListener('click', () => so.close());
    soConfirm.addEventListener('click', () => {
      if (!soForm || soForm.dataset.confirmed) return;           // one sign-out request only
      soForm.dataset.confirmed = '1';
      soConfirm.disabled = soCancel.disabled = true;
      soConfirm.setAttribute('aria-busy', 'true');
      soConfirm.textContent = 'Signing out…';
      soForm.requestSubmit();                                     // the original form: POST logout.php with its CSRF token
    });
    so.addEventListener('cancel', (e) => { if (soForm && soForm.dataset.confirmed) e.preventDefault(); });   // Esc closes unless already signing out
    so.addEventListener('close', () => {   // back to the control that opened it, or its menu button if that menu has closed
      const t = soReturn && (soReturn.offsetParent ? soReturn : soReturn.closest('details')?.querySelector('summary'));
      if (t) t.focus();
      soForm = null;
    });
  }

  // ---------------- Confirmations and pending state ----------------
  document.addEventListener('submit', (e) => {
    const f = e.target, btn = e.submitter;
    if (so && f.hasAttribute('data-signout') && !f.dataset.confirmed) {
      e.preventDefault();
      if (so.open) return;
      soForm = f;
      soReturn = btn || document.activeElement;
      so.showModal();
      $('#signoutCancel').focus();                                // safe default
      return;
    }
    const msg = (btn && btn.dataset.confirm) || f.dataset.confirm;
    if (msg && !window.confirm(msg)) { e.preventDefault(); return; }
    if (e.defaultPrevented || f.method.toLowerCase() !== 'post') return;
    if (f.dataset.busy) { e.preventDefault(); return; }           // a second click does not post twice
    f.dataset.busy = '1';
    const b = btn || $('button[type=submit], button:not([type])', f);
    if (b) { b.setAttribute('aria-busy', 'true'); b.dataset.label = b.textContent; b.lastChild.textContent = f.hasAttribute('data-signout') ? ' Signing out…' : ' Saving…'; }
  });
  window.addEventListener('pageshow', () => $$('form[data-busy]').forEach((f) => {
    delete f.dataset.busy;
    $$('[aria-busy]', f).forEach((b) => { b.removeAttribute('aria-busy'); if (b.dataset.label) b.textContent = b.dataset.label; });
  }));

  // ---------------- Small helpers ----------------
  $$('.js-print').forEach((b) => b.addEventListener('click', () => window.print()));
  window.addEventListener('beforeprint', () => $$('details.data').forEach((d) => { d.dataset.wasOpen = d.open ? '1' : ''; d.open = true; }));
  window.addEventListener('afterprint', () => $$('details.data').forEach((d) => { d.open = d.dataset.wasOpen === '1'; }));
  $$('.meter-bar[data-width]').forEach((b) => { b.style.width = Math.min(100, parseFloat(b.dataset.width)) + '%'; });
  // filter panels stay open on wide screens and collapse behind their labelled control on phones
  if (window.matchMedia('(min-width: 901px)').matches) $$('details[data-open-wide]').forEach((d) => { d.open = true; });
  $$('.js-nav-select').forEach((s) => s.addEventListener('change', () => { window.location = s.dataset.base + encodeURIComponent(s.value); }));
  $$('.js-table-filter').forEach((inp) => {
    const table = document.getElementById(inp.dataset.table);
    const out = document.getElementById(inp.dataset.count || '');
    inp.addEventListener('input', () => {
      const q = inp.value.toLowerCase(); let n = 0;
      $$('tbody tr', table).forEach((tr) => { tr.hidden = !!q && !tr.textContent.toLowerCase().includes(q); if (!tr.hidden) n++; });
      if (out) out.textContent = n + ' shown';
    });
  });

  // Return to the same place in a list after opening a record
  const scrollKey = 'chms-scroll:' + location.pathname + location.search;
  window.addEventListener('pagehide', () => { try { sessionStorage.setItem(scrollKey, String(window.scrollY)); } catch (e) { /* private mode */ } });
  const navType = (performance.getEntriesByType('navigation')[0] || {}).type;
  const restoreScroll = () => { if (navType === 'back_forward') { const y = parseInt(sessionStorage.getItem(scrollKey) || '0', 10); if (y) window.scrollTo(0, y); } };
  if (!$('#appointmentsApp')) restoreScroll();

  // Password strength meter
  $$('input[data-strength]').forEach((inp) => {
    const out = $('#strength');
    inp.addEventListener('input', () => {
      const v = inp.value;
      const checks = [v.length >= 12, /[A-Z]/.test(v), /[a-z]/.test(v), /\d/.test(v), /[^A-Za-z0-9]/.test(v)];
      const score = checks.filter(Boolean).length;
      const labels = ['Very weak', 'Weak', 'Fair', 'Good', 'Strong', 'Strong'];
      if (out) { out.textContent = v ? 'Strength: ' + labels[score] : ''; out.className = 'strength s' + score; }
    });
  });

  // Users form: show the selected role's access and required clinic record.
  const roleSel = $('#roleSelect');
  if (roleSel) {
    const staff = $('.js-staff', roleSel.form);
    const patient = $('.js-patient', roleSel.form);
    const recordPrompt = $('#account-record-prompt');
    const name = $('#account-role-name');
    const description = $('#account-role-description');
    const mfa = $('#account-role-mfa');
    const showRecord = (label, show) => {
      label.hidden = !show;
      const field = $('input, select', label);
      field.disabled = !show;
      field.required = show;
      if (!show) fieldError(field, '');
    };
    const sync = () => {
      const option = roleSel.selectedOptions[0];
      const hasRole = Boolean(roleSel.value);
      const isPatient = roleSel.value === roleSel.dataset.patientRole;
      showRecord(staff, hasRole && !isPatient);
      showRecord(patient, hasRole && isPatient);
      recordPrompt.hidden = hasRole;
      name.textContent = hasRole ? option.textContent : 'Role permissions';
      description.textContent = option?.dataset.description || '';
      mfa.hidden = option?.dataset.requiresMfa !== '1';
    };
    roleSel.addEventListener('change', sync);
    sync();
  }

  // Prescription rows
  const addRx = $('#addRxRow');
  if (addRx) {
    addRx.addEventListener('click', () => {
      const rows = $('#rxRows');
      const clone = rows.querySelector('.rx-row').cloneNode(true);
      $$('input', clone).forEach((i) => { if (i.type !== 'number') i.value = ''; i.removeAttribute('aria-invalid'); });
      $$('.field-error', clone).forEach((x) => x.remove());
      clone.querySelector('select').selectedIndex = 0;
      rows.appendChild(clone);
      clone.querySelector('select').focus();
    });
    $('#rxRows').addEventListener('click', (e) => {
      const b = e.target.closest('.js-remove-row');
      if (b && $$('.rx-row').length > 1) { b.closest('tr').remove(); addRx.focus(); }
    });
  }

  // Cashier: show the balance after the payment before it is confirmed
  const payAmt = $('#payAmount');
  if (payAmt) {
    const out = $('#payPreview'), bal = parseFloat(payAmt.dataset.balance), peso = (n) => '₱' + n.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const upd = () => {
      const a = parseFloat(payAmt.value);
      out.textContent = isNaN(a) || a <= 0 ? 'Enter the amount received.'
        : a > bal + 1e-9 ? 'That is more than the balance of ' + peso(bal) + '. The clinic records at most the balance; give change for the rest.'
          : 'Balance after this payment: ' + peso(Math.round((bal - a) * 100) / 100) + (Math.abs(bal - a) < 0.005 ? ' (bill fully paid)' : '');
    };
    payAmt.addEventListener('input', upd); upd();
    const form = payAmt.form;
    form.dataset.confirm = '';
    form.addEventListener('submit', (e) => {
      const a = parseFloat(payAmt.value), m = form.querySelector('[name=payment_method]').value;
      if (!isNaN(a) && !window.confirm('Record ' + peso(a) + ' by ' + m + '? Balance after payment: ' + peso(Math.max(0, bal - a)) + '.')) e.preventDefault();
    }, true);
  }

  // ---------------- Slot picker (staff booking, rescheduling, patient portal) ----------------
  function slotPicker(doc, date, time, except) {
    const load = async () => {
      if (!doc() || !date.value) { time.innerHTML = '<option value="">Pick a doctor and date</option>'; return; }
      time.innerHTML = '<option value="">Loading free slots…</option>';
      try {
        const d = await api('GET', 'doctors/' + encodeURIComponent(doc()) + '/slots?date=' + encodeURIComponent(date.value) + (except ? '&except=' + except() : ''));
        time.innerHTML = d.slots.length
          ? '<option value="">— Select a time —</option>' + d.slots.map((s) => '<option value="' + esc(s) + '">' + esc(fmt12(s)) + '</option>').join('')
          : '<option value="">No free slots that day (not in clinic, fully booked or past)</option>';
      } catch (e) { time.innerHTML = '<option value="">' + esc(e.message) + '</option>'; }
    };
    date.addEventListener('change', load);
    return load;
  }
  const msgBox = (el, type, text) => { if (el) el.innerHTML = '<div class="alert alert-' + type + '">' + esc(text) + '</div>'; };
  const showFieldErrors = (form, fields, map) => Object.entries(fields || {}).forEach(([k, m]) => { const el = map[k] && $(map[k], form); if (el) fieldError(el, m); });

  // ---------------- Appointments page ----------------
  const appEl = $('#appointmentsApp');
  if (appEl) {
    const canManage = appEl.dataset.canManage === '1', today = appEl.dataset.today, canPatients = appEl.dataset.canPatients === '1';
    const rowsEl = $('#apptRows'), countEl = $('#apptCount'), chipsEl = $('#apptChips');
    const f = { from: $('#fFrom'), to: $('#fTo'), doctor: $('#fDoctor'), status: $('#fStatus'), q: $('#fSearch') };
    const badgeCls = { Scheduled: 'slate', 'Checked-In': 'amber', Completed: 'green', Cancelled: 'gray', 'No-Show': 'red' };
    let lastRows = [];

    const actionsFor = (a) => {
      const b = [];
      if (canManage && !a.consultation_id) {
        if (a.status === 'Scheduled' && a.appointment_date === today) b.push('<button class="btn btn-sm btn-primary" data-act="Checked-In" data-id="' + a.appointment_id + '">Check in</button>');
        if (a.status === 'Checked-In') b.push('<button class="btn btn-sm" data-act="Scheduled" data-id="' + a.appointment_id + '">Undo check-in</button>');
        if (a.status === 'Scheduled' && a.appointment_date >= today) b.push('<button class="btn btn-sm" data-act="resched" data-id="' + a.appointment_id + '">Reschedule</button>');
        if (a.status === 'Scheduled' && a.appointment_date <= today) b.push('<button class="btn btn-sm btn-ghost" data-act="No-Show" data-id="' + a.appointment_id + '">No-show</button>');
        if (a.status === 'Scheduled' || a.status === 'Checked-In') b.push('<button class="btn btn-sm btn-ghost" data-act="cancel" data-id="' + a.appointment_id + '">Cancel</button>');
      }
      if (appEl.dataset.canVisits === '1' && a.consultation_id) b.push('<a class="btn btn-sm" href="' + BASE + '/consultations.php?action=view&id=' + a.consultation_id + '">Open visit</a>');
      return b.join(' ') || '<span class="muted small">—</span>';
    };
    const params = () => {
      const p = new URLSearchParams();
      p.set('sort', $('#apptFilters select[name="sort"]').value);
      if (f.from.value) p.set('from', f.from.value);
      if (f.to.value) p.set('to', f.to.value < f.from.value ? f.from.value : f.to.value);
      if (f.doctor.value) p.set('doctor_id', f.doctor.value);
      if (f.status.value) p.set('status', f.status.value);
      if (f.q.value.trim()) p.set('q', f.q.value.trim());
      return p;
    };
    const renderChips = () => {
      const c = [];
      const rng = f.from.value === f.to.value ? fmtDate(f.from.value) : fmtDate(f.from.value) + ' – ' + fmtDate(f.to.value);
      c.push('<span class="chip">' + esc(rng) + '</span>');
      if (f.doctor.value) c.push('<button type="button" class="chip" data-clear="doctor">' + esc(f.doctor.options[f.doctor.selectedIndex].text) + ' ✕</button>');
      if (f.status.value) c.push('<button type="button" class="chip" data-clear="status">' + esc(f.status.options[f.status.selectedIndex].text) + ' ✕</button>');
      if (f.q.value.trim()) c.push('<button type="button" class="chip" data-clear="q">“' + esc(f.q.value.trim()) + '” ✕</button>');
      chipsEl.innerHTML = '<span>Showing</span>' + c.join('');
      const now = $('#apptFilterNow');           // the phone "Filters" control repeats what is applied
      if (now) now.textContent = [rng, f.doctor.value && f.doctor.options[f.doctor.selectedIndex].text, f.status.value && f.status.options[f.status.selectedIndex].text, f.q.value.trim() && '“' + f.q.value.trim() + '”'].filter(Boolean).join(', ');
    };
    const load = async () => {
      const p = params();
      history.replaceState(null, '', location.pathname + '?' + p.toString());   // the URL keeps the filters, so Back returns here
      renderChips();
      rowsEl.setAttribute('aria-busy', 'true');
      countEl.textContent = 'Loading…';
      try {
        const d = await api('GET', 'appointments?' + p.toString());
        lastRows = d.data;
        countEl.textContent = d.total + (d.total === 1 ? ' appointment' : ' appointments') + (d.truncated ? ', first 200 shown — narrow the filters' : '');
        rowsEl.innerHTML = d.data.length ? d.data.map((a) =>
          '<tr><td data-label="Patient ID">' + esc(a.patient_code) + '</td><td data-label="Date" class="nowrap">' + esc(fmtDate(a.appointment_date)) + '</td><td data-label="Time" class="time">' + esc(fmt12(a.appointment_time.slice(0, 5))) + '</td>' +
          '<td data-label="Patient">' + (canPatients ? '<a href="' + BASE + '/patients.php?action=view&id=' + a.patient_id + '">' + esc(a.patient_name) + '</a>' : esc(a.patient_name)) + '</td>' +
          '<td data-label="Doctor">' + esc(a.doctor_name) + '</td><td data-label="Reason">' + esc(a.reason) + '</td>' +
          '<td data-label="Status"><span class="badge badge-' + (badgeCls[a.status] || 'gray') + '">' + esc(a.status) + '</span></td>' +
          '<td class="actions-cell">' + actionsFor(a) + '</td></tr>').join('')
          : '<tr><td colspan="8" class="empty"><div class="empty"><strong>No appointments match these filters.</strong><p>Widen the date range or clear a filter.' + (canManage ? ' To add a visit, use Book appointment.' : '') + '</p></div></td></tr>';
        restoreScroll();
      } catch (e) {
        countEl.textContent = '';
        rowsEl.innerHTML = '<tr><td colspan="8" class="empty"><div class="unavailable" role="alert"><strong>The list could not be loaded.</strong> ' + esc(e.message) + ' <button type="button" class="btn btn-sm" id="apRetry">Try again</button></div></td></tr>';
        $('#apRetry').addEventListener('click', load);
      } finally { rowsEl.removeAttribute('aria-busy'); }
    };
    let t;
    [f.from, f.to, f.doctor, f.status].forEach((el) => el.addEventListener('change', load));
    f.q.addEventListener('input', () => { clearTimeout(t); t = setTimeout(load, 300); });
    $('#apptFilters').addEventListener('submit', (e) => { e.preventDefault(); load(); });
    chipsEl.addEventListener('click', (e) => { const c = e.target.closest('[data-clear]'); if (c) { f[c.dataset.clear].value = ''; load(); f[c.dataset.clear].focus(); } });

    // reschedule dialog
    const rd = $('#reschedDialog');
    let rsId = 0, rsDoc = 0;
    const rsLoad = rd ? slotPicker(() => rsDoc, $('#rsDate'), $('#rsTime'), () => rsId) : null;
    if (rd) {
      $('#rsCancel').addEventListener('click', () => rd.close());
      $('#reschedForm').addEventListener('submit', async (e) => {
        e.preventDefault();
        if (!validateForm(e.target)) return;
        try {
          await api('PUT', 'appointments/' + rsId, { appointment_date: $('#rsDate').value, appointment_time: $('#rsTime').value });
          rd.close(); load();
        } catch (err) { msgBox($('#rsMsg'), 'error', err.message); }
      });
    }

    rowsEl.addEventListener('click', async (e) => {
      const btn = e.target.closest('button[data-act]');
      if (!btn) return;
      const id = btn.dataset.id, act = btn.dataset.act, a = lastRows.find((x) => String(x.appointment_id) === id);
      if (act === 'resched') {
        rsId = id; rsDoc = a.doctor_id;
        $('#reschedWho').textContent = a.patient_name + ' with ' + a.doctor_name + ', now ' + fmtDate(a.appointment_date) + ' ' + fmt12(a.appointment_time.slice(0, 5));
        $('#rsDate').value = a.appointment_date; $('#rsMsg').innerHTML = '';
        rd.showModal(); rsLoad(); $('#rsDate').focus();
        return;
      }
      const label = { cancel: 'Cancel this appointment for ' + a.patient_name + '? The slot becomes free again.', 'No-Show': 'Mark ' + a.patient_name + ' as a no-show?' }[act];
      if (label && !confirm(label)) return;
      btn.setAttribute('aria-busy', 'true');
      try {
        if (act === 'cancel') await api('DELETE', 'appointments/' + id);
        else await api('PUT', 'appointments/' + id, { status: act });
        await load();
        const again = $('button[data-id="' + id + '"]', rowsEl) || $('a', rowsEl); if (again) again.focus();
      } catch (err) { alert(err.message); btn.removeAttribute('aria-busy'); }
    });

    // booking form
    const form = $('#apptForm');
    if (form) {
      const openBtn = $('#newApptBtn');
      openBtn.addEventListener('click', () => { form.classList.remove('hidden'); openBtn.setAttribute('aria-expanded', 'true'); $('#apPatientSearch').focus(); });
      $('#apCancel').addEventListener('click', () => { form.classList.add('hidden'); openBtn.setAttribute('aria-expanded', 'false'); openBtn.focus(); });
      const search = $('#apPatientSearch'), list = $('#patientList'), pid = $('#apPatientId');
      let found = [];
      search.addEventListener('input', () => {
        const match = found.find((p) => (p.patient_code + ' — ' + p.name) === search.value);
        pid.value = match ? match.patient_id : '';
        if (match) { fieldError(search, ''); return; }
        clearTimeout(t);
        t = setTimeout(async () => {
          if (search.value.trim().length < 2) return;
          try {
            const d = await api('GET', 'patients?search=' + encodeURIComponent(search.value.trim()));
            found = d.data;
            list.innerHTML = found.map((p) => '<option value="' + esc(p.patient_code + ' — ' + p.name) + '">' + esc(p.age + ' yrs, ' + p.sex) + '</option>').join('');
          } catch (err) { /* the field error below explains what to do */ }
        }, 250);
      });
      const loadSlots = slotPicker(() => $('#apDoctor').value, $('#apDate'), $('#apTime'));
      $('#apDoctor').addEventListener('change', loadSlots);
      loadSlots();
      if (!form.classList.contains('hidden') && !pid.value) search.focus();
      form.addEventListener('submit', async (e) => {
        e.preventDefault();
        if (!validateForm(form)) return;
        if (!pid.value || pid.value === '0') { fieldError(search, 'Select the patient from the suggestions.'); search.focus(); return; }
        const sb = $('button[type=submit]', form); sb.setAttribute('aria-busy', 'true');
        try {
          const r = await api('POST', 'appointments', { patient_id: parseInt(pid.value, 10), doctor_id: parseInt($('#apDoctor').value, 10),
            appointment_date: $('#apDate').value, appointment_time: $('#apTime').value, reason: $('#apReason').value.trim() });
          msgBox($('#apMsg'), 'success', 'Booked: ' + r.data.patient_name + ' with ' + r.data.doctor_name + ', ' + fmtDate(r.data.appointment_date) + ' at ' + fmt12(r.data.appointment_time.slice(0, 5)) + '.');
          f.from.value = f.to.value = $('#apDate').value; f.status.value = ''; f.q.value = '';
          $('#apReason').value = ''; search.value = ''; pid.value = '';
          loadSlots(); load();
        } catch (err) {
          msgBox($('#apMsg'), 'error', err.message);
          showFieldErrors(form, err.fields, { doctor_id: '#apDoctor', appointment_date: '#apDate', appointment_time: '#apTime', reason: '#apReason', patient_id: '#apPatientSearch' });
        } finally { sb.removeAttribute('aria-busy'); }
      });
    }
    load();
  }

  // ---------------- Patient portal ----------------
  const portal = $('#portalBook');
  if (portal) {
    const loadSlots = slotPicker(() => $('#apDoctor').value, $('#apDate'), $('#apTime'));
    $('#apDoctor').addEventListener('change', loadSlots);
    loadSlots();
    portal.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (!validateForm(portal)) return;
      const sb = $('button[type=submit]', portal); sb.setAttribute('aria-busy', 'true');
      try {
        await api('POST', 'appointments', { doctor_id: parseInt($('#apDoctor').value, 10),
          appointment_date: $('#apDate').value, appointment_time: $('#apTime').value, reason: $('#apReason').value.trim() });
        msgBox($('#apMsg'), 'success', 'Appointment booked. Updating your list…');
        setTimeout(() => window.location.reload(), 900);
      } catch (err) {
        msgBox($('#apMsg'), 'error', err.message);
        showFieldErrors(portal, err.fields, { doctor_id: '#apDoctor', appointment_date: '#apDate', appointment_time: '#apTime', reason: '#apReason' });
        sb.removeAttribute('aria-busy');
      }
    });
  }
  $$('.js-cancel-appt').forEach((b) => b.addEventListener('click', async () => {
    if (!confirm('Cancel your appointment on ' + b.dataset.when + '?')) return;
    try { await api('DELETE', 'appointments/' + b.dataset.id); window.location.reload(); } catch (e) { alert(e.message); }
  }));
})();

// Refresh only the nurse queue. Background reads do not extend the idle timeout.
(() => {
  let queue = document.getElementById('nurseQueue');
  if (!queue) return;
  let busy = false;
  async function refreshQueue() {
    if (busy || document.hidden || document.querySelector('dialog[open]')) return;
    busy = true;
    try {
      const response = await fetch('dashboard.php?watch=1', {cache:'no-store', signal:AbortSignal.timeout(12000)});
      if (!response.ok) throw Error();
      const fresh = new DOMParser().parseFromString(await response.text(), 'text/html').getElementById('nurseQueue');
      if (!fresh || fresh.dataset.account !== queue.dataset.account) return location.reload();
      const focus = document.activeElement;
      const link = queue.contains(focus) && focus.getAttribute('href');
      queue.replaceWith(fresh);
      queue = fresh;
      if (link) Array.from(queue.querySelectorAll('a')).find(a => a.getAttribute('href') === link)?.focus({preventScroll:true});
    } catch {
      document.getElementById('queueTime').textContent = 'Queue may be outdated. Reconnecting…';
    } finally { busy = false; }
  }
  setInterval(refreshQueue, 15000);
  document.addEventListener('visibilitychange', refreshQueue);
})();
