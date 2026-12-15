/**
 * ShifaCare UI (violet editorial design).
 * All dynamic text is inserted with textContent - user/AI text is never parsed as HTML.
 * Talks to the backend only through window.ShifaAPI (api.js).
 */
(function () {
  'use strict';
  const api = window.ShifaAPI;
  const $ = (id) => document.getElementById(id);
  const PASSWORD = 'Demo123!';
  const PROFILES = [
    ['reception@shifacare.example', 'Reception Admin', 'RECEPTION'],
    ['bilal@shifacare.example', 'Bilal Hassan', 'PATIENT'],
    ['usama@shifacare.example', 'Usama Tariq', 'PATIENT'],
    ['rabia@shifacare.example', 'Rabia Anwar', 'PATIENT'],
    ['hira@shifacare.example', 'Hira Siddiqui', 'PATIENT'],
  ];
  const DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
  const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

  const state = { user: null, clinic: null, doctors: [], pending: null, busy: false, appointments: [], allAppointments: [] };

  // ---------------------------------------------------------------- helpers
  function el(tag, className, text) {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined && text !== null) node.textContent = text;
    return node;
  }
  function withIcon(node, name, size) { node.prepend(window.icon(name, size)); return node; }
  function show(id, visible) { $(id).classList.toggle('hidden', !visible); }
  function initials(name) { return name.replace(/^Dr\.?\s+/i, '').split(/\s+/).map((p) => p[0]).join('').slice(0, 2).toUpperCase(); }
  function parseDT(s) { const [d, t] = s.split(' '); const [y, m, day] = d.split('-').map(Number); const [h, mi] = t.split(':').map(Number); return new Date(y, m - 1, day, h, mi); }
  function shortDate(s) { const d = parseDT(s); return `${DAYS[d.getDay()]}, ${d.getDate()} ${MONTHS[d.getMonth()]}`; }
  function longDate(s) { const d = parseDT(s); return `${DAYS[d.getDay()]}, ${d.getDate()} ${MONTHS[d.getMonth()]} ${d.getFullYear()}`; }
  function time24(s) { return s.slice(11, 16); }

  function hydrateStatic(root) {
    (root || document).querySelectorAll('[data-icon]').forEach((n) => {
      if (n.dataset.done) return;
      n.appendChild(window.icon(n.dataset.icon, n.dataset.size || 'w-4 h-4'));
      n.dataset.done = '1';
    });
    (root || document).querySelectorAll('[data-slot="logo"]').forEach((n) => { if (!n.firstChild) n.appendChild($('tpl-logo').content.cloneNode(true)); });
    (root || document).querySelectorAll('[data-slot="leaf"]').forEach((n) => { if (!n.firstChild) n.appendChild($('tpl-leaf').content.cloneNode(true)); });
  }

  function showView(name) {
    show('view-login', name === 'login');
    show('view-app', name !== 'login');
    show('view-patient', name === 'patient');
    show('view-reception', name === 'reception');
    closeDrawer();
    window.scrollTo(0, 0);
  }
  function globalError(message) { $('global-error-text').textContent = message || ''; show('global-error', !!message); }
  function handleAuthError(res) {
    if (res && res.status === 401) { globalError(res.error.message); enterLogin(); return true; }
    return false;
  }

  // ---------------------------------------------------------------- boot
  async function boot() {
    hydrateStatic();
    renderProfiles();
    const res = await api.state();
    if (!res.ok) { globalError(res.error ? res.error.message : 'Cannot load the app.'); enterLogin(); return; }
    state.clinic = res.data.clinic;
    if (res.data.authenticated) enterApp(res.data);
    else {
      if (res.data.session_expired) globalError('Your session expired. Please sign in again.');
      enterLogin();
    }
  }

  function enterLogin() {
    state.user = null;
    showView('login');
    setTimeout(() => $('login-email').focus(), 50);
  }

  function enterApp(data) {
    globalError('');
    state.user = data.user;
    state.clinic = data.clinic || state.clinic;
    state.doctors = data.doctors || [];
    $('clinic-date').textContent = state.clinic.display;
    $('user-avatar').textContent = initials(data.user.name);
    $('user-name').textContent = data.user.name;
    $('user-sub').textContent = data.user.role === 'RECEPTION' ? 'Clinic staff' : 'Patient profile';
    buildNav(data.user.role);
    if (data.user.role === 'RECEPTION') {
      showView('reception');
      show('reception-msg', false);
      fillFilters();
      loadReception();
    } else {
      showView('patient');
      const first = data.user.name.split(' ')[0];
      const hour = parseInt(state.clinic.time, 10);
      const part = hour < 12 ? 'morning' : hour < 17 ? 'afternoon' : 'evening';
      const day = new Date(state.clinic.today + 'T00:00:00').toLocaleDateString('en-GB', { weekday: 'long' });
      $('greet-eyebrow').textContent = `${day} ${part} at ShifaCare`;
      $('greet-title').textContent = `Good ${part}, ${first}.`;
      $('ai-status').textContent = data.ai_enabled ? 'AI assistant online' : 'Offline scheduler';
      $('ai-dot').className = 'w-2 h-2 rounded-full ' + (data.ai_enabled ? 'bg-green-600' : 'bg-amber-500');
      renderDoctors();
      renderAppointments(data.appointments || []);
      renderHistory(data.chat_history || []);
      if (data.pending_confirmation) addConfirmCard(data.pending_confirmation);
      $('chat-input').focus();
    }
  }

  // ---------------------------------------------------------------- navigation
  function buildNav(role) {
    const items = role === 'RECEPTION'
      ? [['house', 'Overview', null], ['calendar', 'Appointments', 'appointments-section'], ['history', 'Change History', 'history-section']]
      : [['house', 'Home', null], ['calendar', 'My Appointments', 'my-appointments-card'], ['stethoscope', 'Find a Doctor', 'doctors-card']];
    const nav = $('nav-list');
    nav.replaceChildren();
    items.forEach(([ic, label, target], i) => {
      const b = el('button', 'nav-item w-full' + (i === 0 ? ' active' : ''));
      b.type = 'button';
      b.append(window.icon(ic), el('span', '', label));
      b.addEventListener('click', () => {
        nav.querySelectorAll('.nav-item').forEach((n) => n.classList.remove('active'));
        b.classList.add('active');
        closeDrawer();
        if (target) $(target).scrollIntoView({ behavior: 'smooth', block: 'start' });
        else window.scrollTo({ top: 0, behavior: 'smooth' });
      });
      nav.appendChild(b);
    });
  }
  function closeDrawer() { document.body.classList.remove('drawer-open'); show('drawer-overlay', false); }
  $('menu-btn').addEventListener('click', () => { document.body.classList.add('drawer-open'); show('drawer-overlay', true); });
  $('drawer-overlay').addEventListener('click', closeDrawer);

  // ---------------------------------------------------------------- login
  function renderProfiles() {
    const box = $('demo-buttons');
    box.replaceChildren();
    PROFILES.forEach(([email, name, role], i) => {
      const b = el('button', 'profile-row demo-btn');
      b.type = 'button';
      b.dataset.email = email;
      b.append(
        el('span', 'text-lg font-semibold text-violet-300 w-6', String(i + 1).padStart(2, '0')),
        el('span', 'avatar w-8 h-8 text-[10px]', initials(name)),
      );
      const who = el('span', 'flex-1 min-w-0');
      who.append(el('span', 'block text-sm font-semibold text-plum', name), el('span', 'block text-[11px] text-muted truncate', email));
      b.append(who, el('span', 'text-[10px] font-semibold uppercase tracking-[.14em] text-muted', role), window.icon('chevron-right', 'w-4 h-4 text-violet-300'));
      b.addEventListener('click', () => {
        $('login-email').value = email;
        $('login-password').value = PASSWORD;
        doLogin();
      });
      box.appendChild(b);
    });
  }

  async function doLogin() {
    if (state.busy) return;
    const email = $('login-email').value.trim();
    const password = $('login-password').value;
    show('login-error', false);
    if (!email || !password) {
      $('login-error').textContent = 'Please enter your email and password, or choose a demo profile.';
      show('login-error', true);
      return;
    }
    state.busy = true;
    $('login-btn').disabled = true;
    $('login-btn-text').textContent = 'Signing in...';
    document.querySelectorAll('.demo-btn').forEach((b) => { b.disabled = true; });
    const res = await api.login(email, password);
    state.busy = false;
    $('login-btn').disabled = false;
    $('login-btn-text').textContent = 'Sign in to ShifaCare';
    document.querySelectorAll('.demo-btn').forEach((b) => { b.disabled = false; });
    if (!res.ok) {
      $('login-error').textContent = res.error.message;
      show('login-error', true);
      return;
    }
    $('login-password').value = '';
    enterApp(res.data);
  }
  $('login-form').addEventListener('submit', (e) => { e.preventDefault(); doLogin(); });

  $('logout-btn').addEventListener('click', async () => {
    await api.logout();
    $('chat-log').replaceChildren();
    state.pending = null;
    enterLogin();
  });

  // ---------------------------------------------------------------- chat
  const SOURCE_LABELS = { ai: 'AI assistant', local: 'Clinic scheduler (offline rules)', safety: 'Safety check', system: 'Clinic system' };

  function scrollChat() { const log = $('chat-log'); log.scrollTop = log.scrollHeight; }

  function addBubble(role, text, opts = {}) {
    const row = el('div', 'flex flex-col ' + (role === 'user' ? 'items-end' : 'items-start'));
    const cls = { emergency: 'bubble-emergency', error: 'bubble-error', amber: 'bubble-amber', success: 'bubble-success' }[opts.kind] || (role === 'user' ? 'bubble-user' : 'bubble-assistant');
    const bubble = el('div', 'bubble ' + cls);
    if (opts.title) {
      const head = el('div', 'flex items-center gap-2 font-bold');
      const iconName = { success: 'circle-check', amber: 'circle-x', emergency: 'triangle-alert', error: 'circle-alert' }[opts.kind];
      if (iconName) head.appendChild(window.icon(iconName, 'w-4 h-4'));
      head.appendChild(el('span', '', opts.title));
      bubble.appendChild(head);
      bubble.appendChild(el('div', 'mt-0.5 font-normal', text));
    } else {
      bubble.appendChild(document.createTextNode(text));
    }
    if (role !== 'user' && (opts.sourceLabel || opts.notice)) {
      bubble.appendChild(el('span', 'bubble-meta', [opts.sourceLabel, opts.notice].filter(Boolean).join(' · ')));
    }
    row.appendChild(bubble);
    if (opts.alternatives && opts.alternatives.length) {
      const chips = el('div', 'flex flex-wrap gap-1.5 mt-2');
      opts.alternatives.forEach((alt) => {
        const chip = el('button', 'chip slot-chip', alt.display);
        chip.type = 'button';
        chip.addEventListener('click', () => sendMessage(alt.reply_text));
        chips.appendChild(chip);
      });
      row.appendChild(chips);
    }
    $('chat-log').appendChild(row);
    scrollChat();
    return row;
  }

  function renderHistory(history) {
    $('chat-log').replaceChildren();
    const first = state.user ? state.user.name.split(' ')[0] : '';
    addBubble('assistant', `Assalam-o-Alaikum, ${first}. I can help you book, reschedule or cancel an appointment. Try "Move my appointment to Friday, same time" or "Kal dentist ki appointment book kar do".`);
    history.forEach((m) => addBubble(m.role, m.content, { sourceLabel: m.role === 'assistant' ? SOURCE_LABELS[m.source] : null }));
  }

  // Loading bubble with rotating, descriptive steps
  let loadingTimer = null;
  function startLoading(steps) {
    let row = $('typing');
    if (!row) {
      row = el('div', 'flex items-start');
      row.id = 'typing';
      const b = el('div', 'bubble bubble-assistant flex items-center gap-2 text-violet-700 font-medium');
      b.append(window.icon('loader-circle', 'w-4 h-4 spin'), el('span', '', ''));
      b.lastChild.id = 'loading-text';
      row.appendChild(b);
      $('chat-log').appendChild(row);
    }
    let index = 0;
    $('loading-text').textContent = steps[0];
    clearInterval(loadingTimer);
    loadingTimer = setInterval(() => {
      index = Math.min(index + 1, steps.length - 1);
      const t = $('loading-text');
      if (t) t.textContent = steps[index];
    }, 1400);
    scrollChat();
  }
  function stopLoading() { clearInterval(loadingTimer); const t = $('typing'); if (t) t.remove(); }

  function setBusy(busy) {
    state.busy = busy;
    $('chat-send').disabled = busy;
    $('chat-input').disabled = busy;
    document.querySelectorAll('.chip, #confirm-card button, #next-appointment button').forEach((b) => { b.disabled = busy; });
  }

  async function sendMessage(text) {
    text = (text || '').trim();
    if (!text || state.busy || !state.user) return;
    removeConfirmCard();
    setBusy(true);
    addBubble('user', text);
    $('chat-input').value = '';
    startLoading(['Understanding your request...']);
    api.interpret(text).then((p) => { if (p.ok && state.busy) startLoading(p.data.loading_steps); });

    const res = await api.chat(text);
    stopLoading();
    setBusy(false);
    if (!res.ok) {
      if (handleAuthError(res)) return;
      addBubble('assistant', res.error.message, { kind: 'error', title: 'Something went wrong' });
      $('chat-input').focus();
      return;
    }
    const d = res.data;
    const opts = { sourceLabel: d.source_label, notice: d.notice, alternatives: d.alternatives };
    if (d.kind === 'emergency') Object.assign(opts, { kind: 'emergency', title: 'Medical emergency' });
    else if (d.changed) Object.assign(opts, { kind: 'success', title: successTitle(d.confirmed_action) });
    else if (d.error_code) Object.assign(opts, { kind: 'amber', title: 'Not possible' });
    addBubble('assistant', d.reply, opts);
    if (d.pending_confirmation) addConfirmCard(d.pending_confirmation);
    renderAppointments(d.appointments || [], d.changed);
    $('chat-input').focus();
  }

  function successTitle(action) {
    return { BOOK: 'Appointment booked', RESCHEDULE: 'Appointment rescheduled', CANCEL: 'Appointment cancelled' }[action] || 'Done';
  }

  $('chat-form').addEventListener('submit', (e) => { e.preventDefault(); sendMessage($('chat-input').value); });
  document.querySelectorAll('#prompt-chips .chip').forEach((chip) => {
    chip.addEventListener('click', () => { $('chat-input').value = chip.dataset.prompt; $('chat-input').focus(); });
  });

  // ---------------------------------------------------------------- confirmation card (inline)
  function removeConfirmCard() { const c = $('confirm-card'); if (c) c.remove(); state.pending = null; }

  function addConfirmCard(card) {
    removeConfirmCard();
    state.pending = card;
    const box = el('div', 'confirm-card');
    box.id = 'confirm-card';
    const eyebrow = { BOOK: 'New booking - confirmation required', RESCHEDULE: 'Confirmation required', CANCEL: 'Cancellation - confirmation required' }[card.action];
    box.appendChild(el('p', 'eyebrow text-[10px]', eyebrow));

    const grid = el('div', 'mt-3 flex items-center gap-3 flex-wrap');
    const col = (label, value, strong) => {
      const c = el('div', 'min-w-[150px]');
      c.append(el('div', 'text-[11px] text-muted', label), el('div', 'text-[13px] font-bold ' + (strong ? 'text-violet-700' : 'text-plum'), value));
      return c;
    };
    if (card.action === 'BOOK') {
      grid.append(col('Doctor', card.doctor_name), window.icon('arrow-right', 'w-4 h-4 text-violet-300'), col('Proposed', shortDate(card.new_datetime) + ' · ' + time24(card.new_datetime), true));
    } else if (card.action === 'RESCHEDULE') {
      grid.append(col('Current', shortDate(card.old_datetime) + ' · ' + time24(card.old_datetime)), window.icon('arrow-right', 'w-4 h-4 text-violet-300'), col('Proposed', shortDate(card.new_datetime) + ' · ' + time24(card.new_datetime), true));
    } else {
      grid.append(col('Appointment', shortDate(card.old_datetime) + ' · ' + time24(card.old_datetime)), window.icon('arrow-right', 'w-4 h-4 text-violet-300'), col('Proposed', 'Cancelled', true));
    }
    box.appendChild(grid);
    box.appendChild(el('p', 'mt-2 text-[11.5px] text-muted', card.doctor_name + ' · ' + card.specialty));

    const actions = el('div', 'mt-3 flex flex-wrap gap-2');
    const labels = { BOOK: ['Confirm booking', 'Don\'t book'], RESCHEDULE: ['Confirm change', 'Keep original'], CANCEL: ['Confirm cancellation', 'Keep appointment'] }[card.action];
    const yes = el('button', 'btn-primary h-8 px-3.5 text-xs', labels[0]);
    const no = el('button', 'btn-secondary h-8 px-3.5 text-xs', labels[1]);
    yes.type = 'button'; no.type = 'button';
    yes.dataset.role = 'confirm'; no.dataset.role = 'reject';
    yes.addEventListener('click', () => decide(true));
    no.addEventListener('click', () => decide(false));
    actions.append(yes, no);
    box.appendChild(actions);
    box.appendChild(el('p', 'mt-2 text-[10.5px] text-muted', 'Nothing changes until you confirm. You can also reply "Yes" or "No".'));
    $('chat-log').appendChild(box);
    scrollChat();
  }

  async function decide(confirm) {
    if (!state.pending || state.busy) return;
    const card = state.pending;
    setBusy(true);
    startLoading([confirm ? 'Re-checking the slot and saving your change...' : 'Keeping your original appointment...']);
    const res = confirm ? await api.confirm(card) : await api.rejectProposal(card);
    stopLoading();
    setBusy(false);
    removeConfirmCard();
    if (handleAuthError(res)) return;
    if (res.ok && confirm) {
      addBubble('assistant', res.message, { kind: 'success', title: successTitle(card.action), sourceLabel: 'Clinic system' });
      renderAppointments(res.data.appointments || [], true);
    } else if (res.ok) {
      const sub = card.action === 'BOOK' ? 'Nothing was booked.' : 'Your original appointment remains unchanged.';
      addBubble('assistant', sub, { kind: 'amber', title: 'Change cancelled', sourceLabel: 'Clinic system' });
    } else {
      addBubble('assistant', res.error.message, { kind: 'amber', title: 'Could not confirm', alternatives: (res.data && res.data.alternatives) || [], sourceLabel: 'Clinic system' });
      if (res.data && res.data.appointments) renderAppointments(res.data.appointments);
    }
  }

  // ---------------------------------------------------------------- patient panels
  function renderAppointments(list, flash) {
    state.appointments = list;
    const booked = list.filter((a) => a.status === 'BOOKED').sort((a, b) => a.slot_datetime.localeCompare(b.slot_datetime));
    $('my-count').textContent = booked.length + ' booked';

    const ul = $('my-appointments');
    ul.replaceChildren();
    if (!list.length) {
      const li = el('li', 'py-6 text-center');
      li.append(el('p', 'text-sm font-semibold', 'No appointments yet'), el('p', 'text-xs text-muted mt-1', 'Ask the assistant, e.g. "Book Dr. Nadia on Friday at 11".'));
      ul.appendChild(li);
    }
    list.forEach((a) => {
      const li = el('li', 'py-3 flex items-center gap-3' + (flash ? ' flash' : ''));
      li.appendChild(el('span', 'w-1.5 h-1.5 rounded-full shrink-0 ' + (a.status === 'BOOKED' ? 'bg-green-600' : 'bg-red-500')));
      const text = el('div', 'flex-1 min-w-0');
      text.append(el('div', 'text-[13px] font-bold' + (a.status === 'CANCELLED' ? ' line-through text-muted' : ''), shortDate(a.slot_datetime) + ' · ' + a.time),
        el('div', 'text-[11.5px] text-muted', a.doctor_name + ' · ' + a.specialty));
      li.append(text, el('span', 'badge badge-' + a.status, a.status === 'BOOKED' ? 'Booked' : 'Cancelled'));
      ul.appendChild(li);
    });
    renderNext(booked[0] || null, flash);
  }

  function renderNext(a, flash) {
    const box = $('next-appointment');
    box.replaceChildren();
    if (!a) {
      box.append(el('p', 'text-sm font-semibold', 'No upcoming appointment'), el('p', 'text-xs text-muted mt-1', 'Use the assistant to book one in seconds.'));
      return;
    }
    const row = el('div', 'flex items-start gap-3' + (flash ? ' flash rounded-md' : ''));
    const tile = el('span', 'w-12 h-12 rounded-lg bg-violet-100 text-violet-700 flex items-center justify-center shrink-0');
    tile.appendChild(window.icon('stethoscope', 'w-5 h-5'));
    const who = el('div', 'flex-1 min-w-0');
    who.append(el('div', 'text-lg font-bold leading-tight', a.doctor_name), el('div', 'text-[11.5px] text-muted', a.specialty));
    row.append(tile, who, el('span', 'badge badge-BOOKED', 'Booked'));
    box.appendChild(row);
    const meta = el('div', 'mt-4 pt-3 border-t border-line flex gap-6 text-[12.5px]');
    meta.append(withIcon(el('span', 'flex items-center gap-1.5', longDate(a.slot_datetime)), 'calendar', 'w-4 h-4 text-muted'),
      withIcon(el('span', 'flex items-center gap-1.5', a.time), 'clock', 'w-4 h-4 text-muted'));
    box.appendChild(meta);
    const actions = el('div', 'mt-4 grid grid-cols-2 gap-2');
    const re = el('button', 'btn-primary h-10 text-[13px]', 'Reschedule');
    const cancel = el('button', 'btn-secondary h-10 text-[13px]', 'Cancel appointment');
    re.type = 'button'; cancel.type = 'button';
    re.addEventListener('click', () => { $('chat-input').value = `Move appointment #${a.id} to `; $('chat-input').focus(); $('chat-card').scrollIntoView({ behavior: 'smooth', block: 'center' }); });
    cancel.addEventListener('click', () => sendMessage(`Cancel appointment #${a.id} with ${a.doctor_name}`));
    actions.append(re, cancel);
    box.appendChild(actions);
  }

  function renderDoctors() {
    const box = $('doctor-list');
    box.replaceChildren();
    const hours = (h) => { const n = parseInt(h, 10); const suf = n >= 12 ? 'PM' : 'AM'; return `${((n + 11) % 12) + 1} ${suf}`; };
    state.doctors.forEach((d) => {
      const c = el('div', 'rounded-lg border border-line bg-[#FDFCFD] p-4 hover:border-violet-300 transition-colors');
      c.append(el('span', 'avatar avatar-soft w-9 h-9 text-xs', initials(d.name)), el('div', 'mt-3 text-[16px] font-bold leading-tight', d.name), el('div', 'text-[11.5px] text-muted', d.specialty));
      const sched = el('div', 'mt-3 pt-3 border-t border-line text-[11.5px]');
      sched.append(el('div', 'font-bold', d.days_label), el('div', 'text-muted', `${hours(d.start_time)} to ${hours(d.end_time)} · last slot ${d.last_slot}`));
      c.appendChild(sched);
      box.appendChild(c);
    });
  }

  // ---------------------------------------------------------------- reception
  function fillFilters() {
    const sel = $('filter-doctor');
    sel.replaceChildren(new Option('All doctors', ''));
    state.doctors.forEach((d) => sel.appendChild(new Option(d.name, String(d.id))));
    const dateSel = $('filter-date');
    dateSel.replaceChildren(new Option('Any date', ''));
    const start = new Date(state.clinic.today + 'T00:00:00');
    for (let i = 0; i < 21; i++) {
      const d = new Date(start); d.setDate(start.getDate() + i);
      if (d.getDay() === 0 || d.getDay() === 6) continue;
      const iso = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
      dateSel.appendChild(new Option(`${DAYS[d.getDay()]}, ${d.getDate()} ${MONTHS[d.getMonth()]} ${d.getFullYear()}` + (i === 0 ? ' (today)' : ''), iso));
    }
  }

  async function loadReception() {
    const [appts, hist] = await Promise.all([api.appointments(), api.history()]);
    if (handleAuthError(appts) || handleAuthError(hist)) return;
    if (appts.ok) { state.allAppointments = appts.data.appointments; renderKpis(); renderTable(); }
    if (hist.ok) renderChangeHistory(hist.data.history);
  }

  function renderKpis() {
    const all = state.allAppointments;
    const booked = all.filter((a) => a.status === 'BOOKED');
    const cancelled = all.length - booked.length;
    const today = booked.filter((a) => a.date === state.clinic.today).length;
    const rate = all.length ? Math.round((booked.length / all.length) * 100) : 0;
    const cards = [
      ['Total appointments', all.length, 'All records'],
      ['Today', today, 'Booked for ' + shortDate(state.clinic.today + ' 00:00')],
      ['Booked', booked.length, rate + '% of total'],
      ['Cancelled', cancelled, 'Slots released'],
    ];
    const box = $('kpis');
    box.replaceChildren();
    cards.forEach(([label, value, note]) => {
      const c = el('div', 'card py-4');
      c.appendChild(el('div', 'meta-label', label));
      const row = el('div', 'mt-1 flex items-end justify-between gap-2');
      row.append(el('div', 'text-[28px] font-bold leading-none', String(value)), el('div', 'text-[10.5px] text-muted text-right', note));
      c.appendChild(row);
      box.appendChild(c);
    });
  }

  function renderTable() {
    const q = $('filter-search').value.trim().toLowerCase();
    const doctor = $('filter-doctor').value;
    const date = $('filter-date').value;
    const status = $('filter-status').value;
    const rows = state.allAppointments.filter((a) =>
      (!doctor || String(a.doctor_id) === doctor) && (!date || a.date === date) && (!status || a.status === status) &&
      (!q || a.patient_name.toLowerCase().includes(q) || a.doctor_name.toLowerCase().includes(q)));
    $('record-count').textContent = rows.length + (rows.length === 1 ? ' record' : ' records');
    $('showing-count').textContent = `Showing ${rows.length} of ${state.allAppointments.length} appointments`;
    const tbody = $('reception-table');
    tbody.replaceChildren();
    if (!rows.length) {
      const tr = el('tr'); const td = el('td', 'td pl-5 py-8 text-center text-muted', 'No appointments match these filters.'); td.colSpan = 6; tr.appendChild(td); tbody.appendChild(tr);
      return;
    }
    rows.forEach((a) => {
      const tr = el('tr', 'hover:bg-canvas/60');
      const p = el('td', 'td pl-5');
      const pWrap = el('div', 'flex items-center gap-2.5');
      pWrap.append(el('span', 'avatar w-7 h-7 text-[10px]', initials(a.patient_name)), el('span', 'font-bold', a.patient_name));
      p.appendChild(pWrap);
      const st = el('td', 'td pr-5');
      st.appendChild(el('span', 'badge badge-' + a.status, a.status === 'BOOKED' ? 'Booked' : 'Cancelled'));
      tr.append(p, el('td', 'td', a.doctor_name), el('td', 'td text-muted', a.specialty), el('td', 'td', longDate(a.slot_datetime)), el('td', 'td', a.time), st);
      tbody.appendChild(tr);
    });
  }

  function renderChangeHistory(list) {
    const ul = $('history-list');
    ul.replaceChildren();
    if (!list.length) {
      ul.appendChild(el('li', 'sm:col-span-2 text-sm text-muted py-2', 'No changes yet. Patient bookings, reschedules and cancellations appear here.'));
      return;
    }
    const dot = { RESCHEDULED: 'bg-violet-700', BOOKED: 'bg-green-600', CANCELLED: 'bg-amber-600' };
    const title = { RESCHEDULED: 'Appointment rescheduled', BOOKED: 'Appointment booked', CANCELLED: 'Appointment cancelled' };
    list.forEach((h) => {
      const li = el('li', 'rounded-md bg-tile p-3 flex gap-2.5');
      li.appendChild(el('span', 'w-1.5 h-1.5 rounded-full mt-1.5 shrink-0 ' + (dot[h.action] || 'bg-violet-700')));
      const body = el('div', 'min-w-0');
      body.append(el('div', 'text-[12.5px] font-bold', title[h.action] || h.action),
        el('div', 'text-[11.5px] text-plum/80', h.patient_name + ' · ' + h.doctor_name),
        el('div', 'text-[11.5px] text-muted', h.summary),
        el('div', 'mt-1 text-[9.5px] font-semibold uppercase tracking-[.12em] text-muted', h.created_at.slice(5, 16).replace('-', '/') + ' · ' + h.changed_by_role));
      li.appendChild(body);
      ul.appendChild(li);
    });
  }

  ['filter-doctor', 'filter-date', 'filter-status'].forEach((id) => $(id).addEventListener('change', renderTable));
  $('filter-search').addEventListener('input', renderTable);
  $('filter-clear').addEventListener('click', () => { ['filter-doctor', 'filter-date', 'filter-status', 'filter-search'].forEach((id) => { $(id).value = ''; }); renderTable(); });
  $('refresh-btn').addEventListener('click', loadReception);
  $('reset-btn').addEventListener('click', async () => {
    if (state.busy) return;
    if (!window.confirm('Reset demo data? This restores the 3 seed appointments and clears history and all chats.')) return;
    state.busy = true;
    $('reset-btn').disabled = true;
    $('reset-btn-text').textContent = 'Resetting...';
    const res = await api.reset();
    state.busy = false;
    $('reset-btn').disabled = false;
    $('reset-btn-text').textContent = 'Reset Demo Data';
    if (handleAuthError(res)) return;
    const msg = $('reception-msg');
    msg.textContent = res.ok ? res.message : res.error.message;
    msg.className = 'mt-3 text-[13px] rounded-md px-3 py-2 ' + (res.ok ? 'bg-green-50 text-green-700 border border-green-200' : 'bg-red-50 text-red-700 border border-red-200');
    show('reception-msg', true);
    loadReception();
  });

  // Reception refreshes itself so patient changes appear without reloading.
  setInterval(() => { if (state.user && state.user.role === 'RECEPTION' && !state.busy && !document.hidden) loadReception(); }, 10000);

  boot();
})();
