// Web-Konto als Desktop-Arbeitsbereich: dieselben Daten wie in der App (GET/POST /api/app/sync.php). Nutzertext nur über textContent.
'use strict';
(() => {
  const shell = document.getElementById('shell'), side = document.getElementById('side'), app = document.getElementById('app'), sheet = document.getElementById('sheet');
  let page = sessionStorage.getItem('vn_page') || 'start';
  let range = +sessionStorage.getItem('vn_range') || 30;
  let token = sessionStorage.getItem('vn_token') || '', email = sessionStorage.getItem('vn_email') || '';
  let state = null; // { data, version, updatedAt }
  const THEMES = [['', 'Kobalt', '#4C82FF', '#22D3EE'], ['ember', 'Glut', '#FF7A1A', '#3BA4FF'], ['volt', 'Volt', '#14F1D9', '#B6FF3B'], ['nacht', 'Nacht', '#8B6BFF', '#4FD8FF'], ['warm', 'Warm', '#E35F29', '#3FA89C']];
  const setTheme = (k) => { if (k) document.documentElement.setAttribute('data-theme', k); else document.documentElement.removeAttribute('data-theme'); try { localStorage.setItem('vn_theme', k); } catch (e) {} };
  try { setTheme(localStorage.getItem('vn_theme') || ''); } catch (e) {}

  // --- helpers ---------------------------------------------------------
  function h(tag, attrs, ...kids) {
    const el = document.createElement(tag);
    for (const [k, v] of Object.entries(attrs || {})) {
      if (v == null || v === false) continue;
      if (k.startsWith('on')) el.addEventListener(k.slice(2), v);
      else if (k === 'style') el.style.cssText = v;
      else el.setAttribute(k, v === true ? '' : v);
    }
    for (const c of kids.flat(3)) if (c != null && c !== false) el.append(c instanceof Node ? c : String(c));
    return el;
  }
  const fill = (el, ...k) => el.replaceChildren(...k.flat(3).filter((c) => c != null && c !== false));
  const tage = (n) => `${n} ${n === 1 ? 'Tag' : 'Tage'}`;
  const SVG = 'http://www.w3.org/2000/svg';
  const s = (tag, attrs, ...kids) => { const el = document.createElementNS(SVG, tag); for (const [k, v] of Object.entries(attrs || {})) el.setAttribute(k, v); for (const c of kids) if (c != null) el.append(c instanceof Node ? c : String(c)); return el; };
  const de = (n, d = 2) => (Math.round(n * 10 ** d) / 10 ** d).toLocaleString('de-DE');
  const pad = (n) => String(n).padStart(2, '0');
  const dm = (t) => { const d = new Date(t); return `${pad(d.getDate())}.${pad(d.getMonth() + 1)}.`; };
  const when = (iso) => { const d = new Date(iso); return `${dm(d)}${d.getFullYear()} ${pad(d.getHours())}:${pad(d.getMinutes())}`; };
  const uid = () => Math.random().toString(36).slice(2, 10) + Date.now().toString(36);
  const wd = ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'];
  const hsl = (hue) => `hsl(${hue},90%,60%)`;
  const DAY = 864e5;
  const startOfDay = (t) => { const d = new Date(t); d.setHours(0, 0, 0, 0); return d; };
  const dayKey = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;

  async function api(path, body) {
    const r = await fetch('/api/app/' + path, {
      method: body ? 'POST' : 'GET',
      headers: Object.assign({ 'Content-Type': 'application/json' }, token ? { Authorization: 'Bearer ' + token } : {}),
      body: body ? JSON.stringify(body) : undefined,
    });
    const j = await r.json().catch(() => ({}));
    if (r.status === 401 && token) { signOut(); throw new Error('Bitte neu anmelden.'); }
    if (!r.ok) { const e = new Error(j.error || 'Etwas ist schiefgelaufen.'); e.status = r.status; e.body = j; throw e; }
    return j;
  }

  // --- data logic (same rules as the app) -----------------------------
  const VNF = window.VNF, { counted, wraps } = VNF;
  const mgPerUnit = (p) => (counted(p) ? 1 : p.waterMl > 0 ? p.mgPerVial / (p.waterMl * 100) : 0);
  const perWeek = (sc) => (sc.every ? 7 / sc.every : sc.days.length);
  const planText = (sc) => (sc.every ? (sc.every === 1 ? 'täglich' : `alle ${sc.every} Tage`) : sc.days.length === 7 ? 'täglich' : sc.days.map((x) => wd[x]).join(' ')) + (sc.until ? ` bis ${fmtDe(sc.until)}` : '');
  const dailyUse = (p, sch) => sch.filter((x) => VNZ.running(p, x, new Date())).reduce((n, x) => n + (x.units * mgPerUnit(p) * perWeek(x)) / 7, 0);
  const totalLeft = (p) => p.currentLeft + (p.stock || []).reduce((n, g) => n + g.mg * g.count, 0);
  const stockCount = (p) => (p.stock || []).reduce((n, g) => n + g.count, 0);
  const fmtDe = (k) => (k ? k.split('-').reverse().join('.') : '');
  /** Days until the batch expires (negative = expired), null without a date. */
  const expiryDays = (p) => { if (!p.expiresAt) return null; const [y, m, dd] = p.expiresAt.split('-').map(Number), n = new Date(); return Math.round((new Date(y, m - 1, dd) - new Date(n.getFullYear(), n.getMonth(), n.getDate())) / 864e5); };
  const expiryNote = (p) => { const x = expiryDays(p); if (x === null) return null; if (x < 0) return { text: `Abgelaufen seit ${fmtDe(p.expiresAt)}`, warn: true }; if (x <= 30) return { text: x === 0 ? 'Läuft heute ab' : `Läuft in ${x} ${x === 1 ? 'Tag' : 'Tagen'} ab (${fmtDe(p.expiresAt)})`, warn: true }; return { text: `Haltbar bis ${fmtDe(p.expiresAt)}`, warn: false }; };
  const daysLeft = (p, sch) => { const u = dailyUse(p, sch); return u > 0 ? Math.floor(totalLeft(p) / u) : null; };
  const isLow = (p, sch) => { const n = daysLeft(p, sch); return n !== null && n <= p.reorderDays && !VNZ.lastsToEnd(p, sch, n, new Date()); };
  const monthCost = (p, sch) => { const u = dailyUse(p, sch); return p.price && p.mgPerVial > 0 && u > 0 ? (p.price / p.mgPerVial) * u * 30 : null; };
  const plannedFor = (day) => VNZ.plannedFor(day, state.data);
  const inUse = (d) => d.peptides.filter((p) => !p.archived);
  /** mg with the mcg value next to it, e.g. "1,25 mg (1.250 mcg)". */
  const SYM = { EUR: '€', CHF: 'CHF', USD: '$', GBP: '£', PLN: 'zł', TRY: '₺' };
  const cur = () => (state && state.data.settings && state.data.settings.currency) || 'EUR';
  const money = (n, digits = 0) => `${n.toFixed(digits).replace('.', ',')} ${SYM[cur()] || cur()}`;
  const mgx = (mg) => `${de(mg, 3)} mg (${de(mg * 1000, 1)} mcg)`;
  /** Inhalt: "30 Tabletten" oder "10 mg". */
  const cont = (p, n) => (counted(p) ? counted(p).say(n) : `${de(n)} mg`);
  const doseText = (p, units) => (counted(p) ? VNF.count(p, units, p.strength) : p.pen ? mgx(units * mgPerUnit(p)) : `${de(units)} Units`);
  const moods = ['😣', '😕', '😐', '🙂', '😄'];
  const levels = ['', 'leicht', 'mittel', 'stark'];
  function metricText(m) {
    switch (m.kind) {
      case 'health': return VNZ.healthValue(m);
      case 'weight': return `${de(m.kg, 1)} kg`;
      case 'lab': return `${m.text || ''} ${de(m.val, 2)}${m.note ? ` ${m.note}` : ''}`.trim(); // Blutwert wie eingetippt, ohne Bewertung
      case 'bp': return `${m.sys}/${m.dia}${m.pulse ? ` · Puls ${m.pulse}` : ''}`;
      case 'mood': return `${moods[(m.mood || 3) - 1]} ${m.mood}/5${m.text ? ` · ${m.text}` : ''}`;
      case 'symptom': return `${(m.tags || []).join(', ')}${m.level ? ` (${levels[m.level]})` : ''}${m.text ? ` · ${m.text}` : ''}`;
      case 'measure': return [m.spot ? `${(MEASURES.find((x) => x[0] === m.spot) || [0, m.spot])[1]} ${de(m.cm, 1)} cm` : '', m.waist ? `Taille ${de(m.waist, 1)} cm` : '', m.fat ? `Körperfett ${de(m.fat, 1)} %` : ''].filter(Boolean).join(', ');
      case 'intake': return [m.water ? `${de(m.water)} ml Wasser` : '', m.protein ? `${de(m.protein)} g Eiweiß` : '', m.kcal ? `${de(m.kcal)} kcal` : ''].filter(Boolean).join(', ');
      case 'workout': return `${m.text || 'Workout'}: ${(m.ex || []).map((e) => `${e.name} ${(e.sets || []).filter((x) => x.reps || x.kg).map((x) => [x.reps, x.kg ? `${de(x.kg, 1)} kg` : ''].filter(Boolean).join('×')).join(' ')}`).join(', ')}${m.dur ? ` (${m.dur} Min.)` : ''}`;
      case 'photo': return m.cloud ? 'Fortschrittsfoto (im Konto)' : 'Fortschrittsfoto (nur auf dem Handy)';
      default: return m.text || '';
    }
  }
  const kindName = { dose: 'Injektion', intakeDose: 'Einnahme', weight: 'Gewicht', bp: 'Blutdruck', mood: 'Befinden', note: 'Tagebuch', symptom: 'Nebenwirkung', measure: 'Körpermaße', photo: 'Foto', intake: 'Zufuhr', workout: 'Training', health: 'Health', lab: 'Blutwert' };
  const kindColor = { dose: '#22D3EE', intakeDose: '#22D3EE', weight: '#10E0A0', bp: '#4C82FF', mood: '#22D3EE', note: '#B08CFF', photo: '#B08CFF', symptom: '#FFB547', measure: '#10E0A0', intake: '#4C82FF', workout: '#FFB547', health: '#FF7A9A', lab: '#10E0A0' };
  // same measuring points as the app (src/logic.ts MEASURES)
  const MEASURES = [['hals', 'Hals'], ['schultern', 'Schultern'], ['brust', 'Brust'], ['unterbrust', 'Unterbrust'], ['taille', 'Taille'], ['bauch', 'Bauch'], ['huefte', 'Hüfte'], ['gesaess', 'Gesäß'], ['oberarm_l', 'Linker Oberarm'], ['oberarm_r', 'Rechter Oberarm'], ['unterarm_l', 'Linker Unterarm'], ['unterarm_r', 'Rechter Unterarm'], ['handgelenk', 'Handgelenk'], ['oberschenkel_l', 'Linker Oberschenkel'], ['oberschenkel_r', 'Rechter Oberschenkel'], ['wade_l', 'Linke Wade'], ['wade_r', 'Rechte Wade'], ['knoechel', 'Knöchel']];
  const measureOf = (m, spot) => (m.kind !== 'measure' ? null : m.spot ? (m.spot === spot ? m.cm : null) : spot === 'taille' ? m.waist || null : null);
  const intakeOn = (day) => { const k = dayKey(day), o = { water: 0, protein: 0, kcal: 0 }; for (const m of VNF.eaten(state.data)) if (m.kind === 'intake' && dayKey(new Date(m.at)) === k) { o.water += m.water || 0; o.protein += m.protein || 0; o.kcal += m.kcal || 0; } return o; };
  let spotSel = sessionStorage.getItem('vn_spot') || 'taille';
  const pepName = (id) => (state.data.peptides.find((p) => p.id === id) || {}).name || 'Peptid';
  const inRange = (iso) => Date.parse(iso) >= Date.now() - range * DAY;
  const byAt = (a, b) => a.at.localeCompare(b.at);
  const metricsOf = (k) => state.data.metrics.filter((m) => m.kind === k).sort(byAt);

  /** Change the data and save; on a conflict (app saved in between) apply the same change to the newer copy. */
  async function change(fn) {
    for (let i = 0; i < 3; i++) {
      const next = fn(JSON.parse(JSON.stringify(state.data)));
      try {
        const r = await api('sync.php', { data: next, baseVersion: state.version });
        state = { data: next, version: r.version, updatedAt: new Date().toISOString() };
        sheet.replaceChildren();
        webReminders();
        return render(true);
      } catch (e) {
        if (e.status !== 409) throw e;
        state = { data: e.body.data, version: e.body.version, updatedAt: state.updatedAt };
      }
    }
    throw new Error('Speichern hat nicht geklappt. Bitte neu laden.');
  }
  /** Saves a setting without re-rendering (an open dialog stays open). Best effort: a conflict is skipped. */
  function saveSettingQuiet(patch) {
    const next = { ...state.data, settings: { ...(state.data.settings || {}), ...patch } };
    api('sync.php', { data: next, baseVersion: state.version }).then((r) => { state = { data: next, version: r.version, updatedAt: new Date().toISOString() }; }, () => {});
  }
  const removeMetric = (id) => change((x) => ({ ...x, metrics: x.metrics.filter((m) => m.id !== id), deleted: [...(x.deleted || []), id].slice(-2000) }));

  // --- login / load ----------------------------------------------------
  function signOut() {
    if (token) fetch('/api/app/logout.php', { method: 'POST', headers: { Authorization: 'Bearer ' + token } }).catch(() => {});
    token = ''; state = null; sessionStorage.clear(); photoList = null; for (const k of Object.keys(photoUrls)) { URL.revokeObjectURL(photoUrls[k]); delete photoUrls[k]; } loginView();
  }

  function orb(size) {
    const svg = s('svg', { width: size, height: size, viewBox: '0 0 100 100', class: 'orb', 'aria-hidden': 'true' });
    const defs = s('defs'), g = s('radialGradient', { id: 'og' + size, cx: '35%', cy: '30%', r: '75%' });
    g.append(s('stop', { offset: '0', 'stop-color': '#9DE8FF' }), s('stop', { offset: '.45', 'stop-color': '#22D3EE' }), s('stop', { offset: '1', 'stop-color': '#4C82FF' }));
    defs.append(g); svg.append(defs, s('circle', { cx: 50, cy: 50, r: 46, fill: `url(#og${size})` }));
    svg.animate([{ transform: 'scale(.92)' }, { transform: 'scale(1.06)' }, { transform: 'scale(.92)' }], { duration: 3600, iterations: Infinity, easing: 'ease-in-out' });
    svg.style.filter = 'drop-shadow(0 0 14px rgba(34,211,238,.55))';
    return svg;
  }
  const foot = () => h('p', { class: 'muted small foot' }, 'Vialnote ist ein Tagebuch, kein Medizinprodukt, und gibt keine Dosierempfehlungen. ',
    h('a', { href: '/datenschutz.html' }, 'Datenschutz'), ' · ', h('a', { href: '/nutzungsbedingungen.html' }, 'Nutzungsbedingungen'), ' · ', h('a', { href: '/impressum.html' }, 'Impressum'));

  // Öffentliche Kennungen, dieselben wie in private/social_lib.php.
  const GOOGLE_ID = '515684019714-elkoo5lhmtgfvragdteioclau1ad87q3.apps.googleusercontent.com';
  const APPLE_ID = 'de.vialnote.web';
  const signedIn = (r) => { token = r.token; email = r.user.email; sessionStorage.setItem('vn_token', token); sessionStorage.setItem('vn_email', email); return load(); };
  const unb64 = (x) => Uint8Array.from(atob(x.replace(/-/g, '+').replace(/_/g, '/')), (c) => c.charCodeAt(0));
  const b64 = (buf) => btoa(String.fromCharCode(...new Uint8Array(buf))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  async function passkeyLogin() {
    const { options } = await api('passkey.php', { op: 'options_get' });
    let c;
    try { c = await navigator.credentials.get({ publicKey: { ...options, challenge: unb64(options.challenge) } }); }
    catch (e) { throw new Error('Es wurde kein Passkey benutzt. Noch keinen? Richte ihn in der App unter Einstellungen → Konto ein.'); } // Browser verraten nicht, ob abgebrochen oder keiner da
    await signedIn(await api('passkey.php', { op: 'login', credential: { id: c.id, response: { clientDataJSON: b64(c.response.clientDataJSON), authenticatorData: b64(c.response.authenticatorData), signature: b64(c.response.signature) } } }));
  }
  /** Weiter zur Anmeldeseite von Apple/Google; zurück kommt der Ausweis als #id_token. Kein fremdes Skript auf unserer Seite. */
  async function socialStart(provider) {
    const state = crypto.randomUUID(), web = location.origin;
    const [url, q] = provider === 'apple'
      ? ['https://appleid.apple.com/auth/authorize', { client_id: APPLE_ID, redirect_uri: web + '/api/app/apple.php', response_type: 'code id_token', response_mode: 'form_post', scope: 'email', nonce: (await api('social.php', { op: 'nonce' })).nonce }]
      : ['https://accounts.google.com/o/oauth2/v2/auth', { client_id: GOOGLE_ID, redirect_uri: web + '/konto/', response_type: 'id_token', scope: 'openid email', prompt: 'select_account', nonce: crypto.randomUUID() }];
    sessionStorage.setItem('vn_oauth', JSON.stringify({ provider, state }));
    location.assign(url + '?' + new URLSearchParams({ ...q, state }));
  }
  /** Zurück von Apple/Google: nur annehmen, was dieser Tab selbst angefragt hat. */
  async function socialBack(q) {
    const asked = JSON.parse(sessionStorage.getItem('vn_oauth') || 'null'); sessionStorage.removeItem('vn_oauth');
    const cancelled = ['access_denied', 'user_cancelled_authorize'].includes(q.get('error'));
    if (!asked || asked.state !== q.get('state') || !q.get('id_token')) return loginView(cancelled ? '' : 'Die Anmeldung hat nicht geklappt. Bitte versuch es noch einmal.');
    app.replaceChildren(h('div', { class: 'login muted' }, 'Melde dich an …'));
    try { await signedIn(await api('social.php', { op: 'login', provider: asked.provider, token: q.get('id_token'), code: q.get('code') || undefined })); }
    catch (e) { if (token) throw e; loginView(e.body && e.body.code === 'consent' ? 'Zu diesem Zugang gibt es noch kein Vialnote-Konto. Leg es zuerst in der App an, dann kommst du auch hier rein.' : e.message); }
  }
  // Farben und Wortlaut nach den Vorgaben von Google und Apple
  const G_LOGO = '<path fill="#EA4335" d="M24 9.5c3.54 0 6.71 1.22 9.21 3.6l6.85-6.85C35.9 2.38 30.47 0 24 0 14.62 0 6.51 5.38 2.56 13.22l7.98 6.19C12.43 13.72 17.74 9.5 24 9.5z"/><path fill="#4285F4" d="M46.98 24.55c0-1.57-.15-3.09-.38-4.55H24v9.02h12.94c-.58 2.96-2.26 5.48-4.78 7.18l7.73 6c4.51-4.18 7.09-10.36 7.09-17.65z"/><path fill="#FBBC05" d="M10.53 28.59c-.48-1.45-.76-2.99-.76-4.59s.27-3.14.76-4.59l-7.98-6.19C.92 16.46 0 20.12 0 24c0 3.88.92 7.54 2.56 10.78l7.97-6.19z"/><path fill="#34A853" d="M24 48c6.48 0 11.93-2.13 15.89-5.81l-7.73-6c-2.15 1.45-4.92 2.3-8.16 2.3-6.26 0-11.57-4.22-13.47-9.91l-7.98 6.19C6.51 42.62 14.62 48 24 48z"/>';
  const A_LOGO = '<path d="M318.7 268.7c-.2-36.7 16.4-64.4 50-84.8-18.8-26.9-47.2-41.7-84.7-44.6-35.5-2.8-74.3 20.7-88.5 20.7-15 0-49.4-19.7-76.4-19.7C63.3 141.2 4 184.8 4 273.5q0 39.3 14.4 81.2c12.8 36.7 59 126.7 107.2 125.2 25.2-.6 43-17.9 75.8-17.9 31.8 0 48.3 17.9 76.4 17.9 48.6-.7 90.4-82.5 102.6-119.3-65.2-30.7-61.7-90-61.7-91.9zm-56.6-164.2c27.3-32.4 24.8-61.9 24-72.5-24.1 1.4-52 16.4-67.9 34.9-17.5 19.8-27.8 44.3-25.6 71.9 26.1 2 49.9-11.4 69.5-34.3z"/>';
  const KEY_ICON = '<circle cx="8" cy="15" r="4"/><path d="M11 12l9-9M16 7l3 3"/>';

  function loginView(msg = '') {
    side.hidden = true; shell.classList.add('solo');
    const err = h('div', { class: 'err', role: 'alert' }, msg);
    const mail = h('input', { class: 'inp', type: 'email', autocomplete: 'username', required: true, placeholder: 'E-Mail', 'aria-label': 'E-Mail' });
    const pw = h('input', { class: 'inp', type: 'password', autocomplete: 'current-password', required: true, placeholder: 'Passwort', 'aria-label': 'Passwort', style: 'margin-top:10px' });
    const btn = h('button', { class: 'grad', type: 'submit', style: 'margin-top:16px' }, 'Anmelden');
    const run = async (fn) => {
      const all = form.querySelectorAll('button'); err.textContent = ''; all.forEach((b) => (b.disabled = true));
      try { await fn(); } catch (e) { err.textContent = e.message; } finally { all.forEach((b) => (b.disabled = false)); }
    };
    const way = (cls, box, icon, label, fn) => { const ic = svgIcon(icon); ic.setAttribute('viewBox', box); return h('button', { type: 'button', class: 'sso ' + cls, onclick: () => run(fn) }, ic, label); };
    const ways = [
      window.PublicKeyCredential && way('pk', '0 0 24 24', KEY_ICON, 'Mit Passkey anmelden', passkeyLogin),
      APPLE_ID && way('ap', '0 0 384 512', A_LOGO, 'Mit Apple anmelden', () => socialStart('apple')),
      GOOGLE_ID && way('go', '0 0 48 48', G_LOGO, 'Mit Google anmelden', () => socialStart('google')),
    ].filter(Boolean);
    const form = h('form', { class: 'login in', onsubmit: (ev) => { ev.preventDefault(); run(async () => signedIn(await api('login.php', { email: mail.value, password: pw.value }))); } },
      orb(60),
      h('div', { class: 'kick', style: 'margin-top:22px;color:var(--cyan)' }, 'Vialnote Konto'),
      h('h1', { class: 'h1', style: 'font-size:30px;margin:10px 0 12px' }, 'Dein Arbeitsbereich.'),
      h('p', { class: 'muted', style: 'line-height:1.6;margin:0 0 22px' }, 'Melde dich mit deinem App-Konto an. Hier siehst du deine Verläufe als Grafiken, deinen Plan, deinen Vorrat und alle Einträge als Tabelle. Die App gleicht alles ab.'),
      mail, pw, btn, err,
      ways.length ? [h('div', { class: 'or muted small' }, 'oder'), ways] : null,
      h('p', { class: 'muted small', style: 'margin-top:16px' }, 'Passwort vergessen? In der App unter Einstellungen → Konto zurücksetzen.'),
      foot());
    app.replaceChildren(form);
    mail.focus();
  }

  async function load() {
    app.replaceChildren(h('div', { class: 'login', style: 'display:grid;place-items:center;gap:16px;margin-top:20vh' }, orb(56), h('p', { class: 'muted' }, 'Lade deine Daten …')));
    const [r, me] = await Promise.all([api('sync.php'), api('me.php').catch(() => null)]);
    account = me; locked = !!me && me.plan === 'free'; // Tarif gerade nicht lesbar: nicht sperren, wer bezahlt hat soll eintragen können
    state = { data: Object.assign({ peptides: [], schedules: [], logs: [], metrics: [] }, r.data || {}), version: r.version, updatedAt: r.updatedAt };
    render();
    webReminders();
  }

  // --- ohne Pro: ansehen, exportieren, löschen; eintragen und ändern nicht (App: requirePro) ---
  // shortcut: nur im Portal gesperrt. sync.php nimmt weiter alles an, weil auch die App ohne Pro darüber abgleicht.
  let locked = false, account = null; // account = me.php, null wenn gerade nicht lesbar
  /** Paket als [Name, Erklärung], z. B. ['Pro · Jahresabo', 'Verlängert sich am 06.01.2027.']. */
  function planLabel() {
    if (!account) return ['nicht abrufbar', 'Dein Paket lässt sich gerade nicht abrufen. Bitte später neu laden.'];
    const i = account.planInfo || {}, name = account.plan === 'pro' ? 'Pro' : 'Lifetime', on = i.until && new Date(i.until).toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric' });
    if (account.plan === 'free') return ['Ohne Pro', 'Du kannst alles ansehen und exportieren. Pro oder Lifetime buchst du in der App.'];
    if (i.source === 'gift') return [name, `Ohne Kauf freigeschaltet, ${on ? `gültig bis ${on}` : 'ohne Ablaufdatum'}.`];
    if (name === 'Lifetime') return [name, 'Einmal gekauft, läuft nicht ab.'];
    return [`Pro${i.trial ? ' · Testphase' : i.period ? (i.period === 'year' ? ' · Jahresabo' : ' · Monatsabo') : ''}`,
      !on ? 'In der App gebucht.' : i.ends ? `Gekündigt, läuft noch bis ${on}.` : i.trial ? `Kostenlos bis ${on}, danach startet das bezahlte Abo.` : `Verlängert sich am ${on}.`];
  }
  function proHint() {
    const msg = h('span', { class: 'muted small', role: 'status' });
    return h('div', {}, h('p', { style: 'margin:0 0 12px;line-height:1.6' }, 'Ohne Pro kannst du hier alles ansehen, exportieren und löschen. Zum Eintragen und Ändern brauchst du Pro oder Lifetime. Beides buchst du in der App.'),
      h('div', { class: 'row', style: 'gap:10px;flex-wrap:wrap' }, h('button', { type: 'button', class: 'ghost sm', onclick: async (e) => {
        const b = e.currentTarget; b.disabled = true; msg.textContent = 'Prüfe …';
        try {
          account = await api('me.php?refresh=1'); locked = account.plan === 'free';
          if (!locked) { coachMe = null; sheet.replaceChildren(); render(true); return toast('Eintragen ist freigeschaltet'); }
          msg.textContent = 'Für dieses Konto finden wir gerade weder Pro noch Lifetime. Prüfe, ob du in der App mit demselben Konto angemeldet bist, und versuch es dann noch einmal.';
        } catch (er) { msg.textContent = er.message; }
        b.disabled = false;
      } }, 'Schon gebucht? Neu prüfen'), msg));
  }
  /** Vor jedem neuen Eintrag: true = gesperrt, der Hinweis ist offen. */
  const wall = () => locked && !!modal('Eintragen mit Pro', proHint());

  // --- shell -------------------------------------------------------------
  const pages = [
    ['start', 'Übersicht', '<rect x="3" y="3" width="7" height="9" rx="2"/><rect x="14" y="3" width="7" height="5" rx="2"/><rect x="14" y="12" width="7" height="9" rx="2"/><rect x="3" y="16" width="7" height="5" rx="2"/>'],
    ['body', 'Körperwerte', '<path d="M3 17l5-6 4 4 8-9"/><path d="M14 6h6v6"/>'],
    ['vials', 'Vials & Plan', '<rect x="8" y="3" width="8" height="18" rx="3"/><path d="M8 13h8"/>'],
    ['log', 'Verlauf', '<path d="M4 6h16M4 12h16M4 18h10"/>'],
    ['wissen', 'Wissen', '<path d="M4 5a2 2 0 0 1 2-2h13v16H6a2 2 0 0 0-2 2z"/><path d="M4 19V5"/><path d="M9 7h6"/>'],
    ['calc', 'Rechner', '<rect x="5" y="3" width="14" height="18" rx="3"/><path d="M8 7h8M8 12h2M14 12h2M8 16h2M14 16h2"/>'],
    ['coach', 'KI-Coach', '<path d="M12 3l1.8 4.6L18 9l-4.2 1.4L12 15l-1.8-4.6L6 9l4.2-1.4z"/><path d="M18 15l.8 2 2 .8-2 .8-.8 2-.8-2-2-.8 2-.8z"/>'],
    ['acct', 'Konto', '<circle cx="12" cy="8" r="4"/><path d="M4 21c1.5-4 4.5-6 8-6s6.5 2 8 6"/>'],
  ];
  const svgIcon = (markup) => { const el = s('svg', { viewBox: '0 0 24 24', 'aria-hidden': 'true' }); el.innerHTML = markup; return el; }; // static markup, no user text
  function drawSide() {
    side.hidden = false; shell.classList.remove('solo');
    side.replaceChildren(
      h('div', { class: 'brand' }, orb(30), h('b', {}, 'Vialnote')),
      h('div', { class: 'nav' }, pages.map(([k, label, ic]) => h('button', { class: 'navi', title: label, 'aria-current': page === k ? 'page' : null, onclick: () => go(k) }, svgIcon(ic), h('span', {}, label)))),
      h('div', { class: 'adds' }, h('button', { class: 'grad addbtn', title: 'Eintragen', 'aria-label': 'Eintragen', onclick: () => openDose() }, svgIcon('<path d="M18 2l4 4M17 7l3-3M5 15l-3 3v4h4l3-3M14 4l6 6-9 9-6-6z"/><path d="M10 8l2 2M7 11l2 2"/>'), h('span', { class: 'tx' }, 'Eintragen')), h('button', { class: 'ghost addbtn2', title: 'Körperwert eintragen', 'aria-label': 'Körperwert eintragen', onclick: () => openAdd() }, svgIcon('<path d="M12 5v14M5 12h14"/>'), h('span', { class: 'tx' }, 'Körperwert'))),
      h('div', { class: 'who' }, h('div', { class: 'muted small' }, 'Angemeldet als'), h('div', { class: 'small mail' }, email)));
    side.querySelector('[aria-current=page]')?.scrollIntoView({ block: 'nearest', inline: 'center' }); // schmale Leiste: aktiver Bereich bleibt sichtbar
  }
  function go(k) { page = k; sessionStorage.setItem('vn_page', k); render(); window.scrollTo({ top: 0 }); }

  function rangeSwitch() {
    return h('div', { class: 'seg', role: 'group', 'aria-label': 'Zeitraum' }, [[7, '7 Tage'], [30, '30 Tage'], [90, '90 Tage'], [365, '1 Jahr']].map(([n, l]) =>
      h('button', { 'aria-pressed': range === n ? 'true' : 'false', onclick: () => { range = n; sessionStorage.setItem('vn_range', n); render(true); } }, l)));
  }
  const top = (kick, title, ...right) => h('header', { class: 'top' }, h('div', {}, h('div', { class: 'kick' }, kick), h('h1', { class: 'h1' }, title)), h('div', { class: 'row', style: 'flex-wrap:wrap' }, right));
  const card = (cls, title, sub, ...body) => h('section', { class: 'card ' + cls }, title ? h('div', { class: 'ch' }, h('h2', { class: 'h2' }, title), sub ? h('span', { class: 'muted small' }, sub) : null) : null, body);
  const empty = (t) => h('div', { class: 'empty muted' }, t);

  function render(again) {
    if (!state) return;
    drawSide();
    const view = { start: viewStart, body: viewBody, vials: viewVials, log: viewLog, wissen: viewWissen, calc: viewRechner, coach: viewCoach, acct: viewAcct }[page] || viewStart;
    app.replaceChildren(h('div', { class: again ? '' : 'in' }, locked ? h('div', { class: 'card', style: 'margin-bottom:18px' }, proHint()) : null, view(), foot()));
  }

  // --- 3D body (lazy: three.js only loads when a figure is shown) ----------
  let body3d = null;
  const loadBody = () => (body3d ||= import('/konto/body3d.js?v=2'));
  /** Figure with Mann/Frau and Vorne/Hinten switches. opts as body3d.mountBody; returns { el, ready }. */
  function bodyBox(opts) {
    let sex = (state.data.settings || {}).body === 'female' ? 'female' : 'male', back = false, view = null, mod = null;
    const stage = h('div', { class: 'bodystage' }, h('div', { class: 'muted small', style: 'padding:40px 0;text-align:center' }, 'Lade 3D-Figur …'));
    const seg = (items, get, setv) => { const el = h('div', { class: 'seg', role: 'group' }); const draw = () => el.replaceChildren(...items.map(([k, l]) => h('button', { type: 'button', 'aria-pressed': get() === k ? 'true' : 'false', onclick: () => { setv(k); draw(); } }, l))); draw(); return el; };
    const el = h('div', { class: 'bodybox' }, h('div', { class: 'row between', style: 'gap:8px;flex-wrap:wrap' },
      seg([[false, 'Vorne'], [true, 'Hinten']], () => back, (k) => { back = k; view && view.set({ back }); }),
      seg([['male', 'Mann'], ['female', 'Frau']], () => sex, (k) => { sex = k; view && view.set({ sex, dots: opts.dots ? opts.dots(sex, mod) : [], picked: null }); opts.onSex && opts.onSex(sex); saveSettingQuiet({ body: sex }); })), stage);
    const ready = loadBody().then((m) => { mod = m; view = m.mountBody(stage, { ...opts, sex, back, dots: opts.dots ? opts.dots(sex, m) : [] }); return m; })
      .catch(() => { stage.replaceChildren(h('div', { class: 'muted small', style: 'padding:24px 0' }, 'Die 3D-Figur braucht WebGL. Dein Browser hat es gerade nicht.')); return null; });
    return { el, ready };
  }

  // --- charts ------------------------------------------------------------
  /** Line chart with grid, date axis and hover readout. series: [{name, color, points:[[ms, value]]}] */
  function lineChart(series, o = {}) {
    const all = series.flatMap((x) => x.points);
    if (!all.length) return empty(o.empty || 'Noch keine Werte in diesem Zeitraum.');
    const H = o.h || 220, P = { l: 44, r: 16, t: 12, b: 26 };
    const x1 = o.to || Date.now(), x0 = o.from || x1 - range * DAY;
    const lines = o.lines || [], vs = [...all.map((p) => p[1]), ...lines.map((x) => x.v)];
    let lo = Math.min(...vs), hi = Math.max(...vs);
    const padv = (hi - lo) * 0.18 || Math.max(1, hi * 0.02);
    lo = o.min != null ? o.min : lo - padv; hi = o.max != null ? o.max : hi + padv;
    const fmt = o.fmt || ((v) => de(v, 1)), axis = o.fmt || ((v) => de(v, hi - lo > 20 ? 0 : 1));
    P.l = Math.max(P.l, ...[lo, hi].map((v) => axis(v).length * 6.7 + 10)); // breite Zahlen (Schritte) brauchen mehr Rand
    const tip = h('div', { class: 'tip', hidden: true }), wrap = h('div', { class: 'chartwrap' }, tip);
    // drawn at the real pixel width, so labels keep their size on wide and narrow cards
    const draw = (W, anim) => {
    const X = (t) => P.l + ((t - x0) / (x1 - x0)) * (W - P.l - P.r), Y = (v) => H - P.b - ((v - lo) / (hi - lo || 1)) * (H - P.t - P.b);
    const svg = s('svg', { width: W, height: H, viewBox: `0 0 ${W} ${H}`, class: 'chart', role: 'img', 'aria-label': o.label || series.map((x) => x.name).join(', ') });
    const defs = s('defs'); svg.append(defs);
    for (let i = 0; i <= 4; i++) {
      const v = lo + ((hi - lo) * i) / 4, y = Y(v);
      svg.append(s('line', { x1: P.l, x2: W - P.r, y1: y, y2: y, class: 'gl' }), s('text', { x: P.l - 8, y: y + 4, 'text-anchor': 'end', class: 'ax' }, axis(v)));
    }
    for (const x of lines) svg.append(s('line', { x1: P.l, x2: W - P.r, y1: Y(x.v), y2: Y(x.v), stroke: x.end ? '#22D3EE' : '#10E0A0', 'stroke-width': x.end ? 1.6 : 1, 'stroke-dasharray': '5 5', opacity: x.end ? 0.9 : x.done ? 0.6 : 0.3 }), ...(x.end ? [s('text', { x: W - P.r, y: Y(x.v) - 5, 'text-anchor': 'end', class: 'ax goal' }, `Ziel ${fmt(x.v)}`)] : []));
    const ticks = W < 300 ? 2 : W < 520 ? 3 : 5;
    for (let i = 0; i <= ticks; i++) { const t = x0 + ((x1 - x0) * i) / ticks; svg.append(s('text', { x: X(t), y: H - 6, 'text-anchor': i === 0 ? 'start' : i === ticks ? 'end' : 'middle', class: 'ax' }, dm(t))); }
    series.forEach((ser, si) => {
      const pts = ser.points.slice().sort((a, b) => a[0] - b[0]);
      if (!pts.length) return;
      const d = pts.map(([t, v], i) => `${i ? 'L' : 'M'}${X(t).toFixed(1)} ${Y(v).toFixed(1)}`).join(' ');
      if (si === 0 && !o.noArea && pts.length > 1) {
        const id = 'g' + Math.random().toString(36).slice(2, 8), lg = s('linearGradient', { id, x1: 0, y1: 0, x2: 0, y2: 1 });
        lg.append(s('stop', { offset: 0, 'stop-color': ser.color, 'stop-opacity': 0.28 }), s('stop', { offset: 1, 'stop-color': ser.color, 'stop-opacity': 0 })); defs.append(lg);
        const area = s('path', { d: `${d} L${X(pts.at(-1)[0]).toFixed(1)} ${H - P.b} L${X(pts[0][0]).toFixed(1)} ${H - P.b} Z`, fill: `url(#${id})` });
        if (anim) area.animate([{ opacity: 0 }, { opacity: 1 }], { duration: 900, delay: 300, fill: 'backwards' }); svg.append(area);
      }
      const line = s('path', { d, stroke: ser.color, 'stroke-width': 2.4, fill: 'none', 'stroke-linejoin': 'round', pathLength: 1, 'stroke-dasharray': 1, 'stroke-dashoffset': 0 });
      if (anim) line.animate([{ strokeDashoffset: 1 }, { strokeDashoffset: 0 }], { duration: 1100, easing: 'cubic-bezier(.2,.8,.2,1)', fill: 'backwards' });
      svg.append(line);
      if (pts.length <= 60) pts.forEach(([t, v]) => svg.append(s('circle', { cx: X(t), cy: Y(v), r: 3.2, fill: '#05060F', stroke: ser.color, 'stroke-width': 2 })));
    });
    // hover readout: nearest point of each series
    const cross = s('line', { y1: P.t, y2: H - P.b, class: 'cross', visibility: 'hidden' }); svg.append(cross);
    svg.addEventListener('mousemove', (e) => {
      const r = svg.getBoundingClientRect(), vx = ((e.clientX - r.left) / r.width) * W;
      const t = x0 + ((vx - P.l) / (W - P.l - P.r)) * (x1 - x0);
      let best = null;
      for (const ser of series) for (const p of ser.points) if (!best || Math.abs(p[0] - t) < Math.abs(best[0] - t)) best = p;
      if (!best) return;
      const rows = series.map((ser) => { const p = ser.points.find((q) => q[0] === best[0]); return p ? `${ser.name}: ${fmt(p[1])}${o.unit ? ' ' + o.unit : ''}` : null; }).filter(Boolean);
      tip.replaceChildren(h('b', {}, when(new Date(best[0]).toISOString())), ...rows.map((x) => h('div', {}, x)));
      tip.hidden = false;
      const px = (X(best[0]) / W) * r.width;
      tip.style.left = Math.min(Math.max(px, 70), r.width - 70) + 'px';
      cross.setAttribute('x1', X(best[0])); cross.setAttribute('x2', X(best[0])); cross.setAttribute('visibility', 'visible');
    });
    svg.addEventListener('mouseleave', () => { tip.hidden = true; cross.setAttribute('visibility', 'hidden'); });
    return svg;
    };
    let lastW = 0, first = true;
    new ResizeObserver(() => {
      const W = Math.round(wrap.clientWidth);
      if (!W || Math.abs(W - lastW) < 4) return;
      lastW = W; const svg = draw(W, first); first = false;
      const old = wrap.querySelector('svg'); if (old) old.replaceWith(svg); else wrap.prepend(svg);
    }).observe(wrap);
    return wrap;
  }

  /** Horizontal bars: [{label, value, color, text}] */
  function bars(items, o = {}) {
    if (!items.length) return empty(o.empty || 'Keine Daten.');
    const max = o.max || Math.max(...items.map((x) => x.value), 1);
    return h('div', { class: 'bars' }, items.map((x, i) => {
      const fill = h('i', { style: `background:${x.color};width:0` });
      requestAnimationFrame(() => requestAnimationFrame(() => { fill.style.width = Math.max(2, Math.min(100, (x.value / max) * 100)) + '%'; }));
      fill.style.transitionDelay = i * 60 + 'ms';
      return h('div', { class: 'bar' }, h('span', { class: 'bl' }, x.label), h('span', { class: 'bt' }, fill, x.mark != null ? h('em', { style: `left:${Math.min(100, (x.mark / max) * 100)}%`, title: 'Nachbestellen ab hier' }) : null), h('span', { class: 'bv mono' }, x.text));
    }));
  }

  /** Days in range: planned vs. done per day (from the plan and the logged entries). */
  function adherence() {
    const d = state.data, today = startOfDay(Date.now());
    // a plan counts from its start day, else from the first entry of that vial (plans have no creation date)
    const since = new Map(d.schedules.map((sc) => [sc.id, startOfDay(sc.from ? new Date(sc.from + 'T00:00') : Math.min(Date.now(), ...d.logs.filter((l) => l.peptideId === sc.peptideId).map((l) => Date.parse(l.at))))]));
    const days = [];
    for (let i = range - 1; i >= 0; i--) {
      const day = new Date(today); day.setDate(day.getDate() - i);
      const key = dayKey(day);
      const planned = plannedFor(day).filter((x) => day >= since.get(x.sc.id));
      const done = planned.filter((x) => x.log).length;
      const doses = d.logs.filter((l) => dayKey(new Date(l.at)) === key).length;
      days.push({ day, planned: planned.length, done, doses, today: i === 0 });
    }
    return days;
  }
  function heatmap(days) {
    const firstDow = (days[0].day.getDay() + 6) % 7; // Monday first
    const cells = [...Array(firstDow).fill(null), ...days];
    return h('div', {},
      h('div', { class: 'heat', style: `grid-template-columns:24px repeat(${Math.ceil(cells.length / 7)},minmax(10px,30px))` },
        ['Mo', '', 'Mi', '', 'Fr', '', 'So'].map((l, i) => h('span', { class: 'hl', style: `grid-row:${i + 1};grid-column:1` }, l)),
        cells.map((c, i) => {
          if (!c) return h('span', { style: `grid-row:${(i % 7) + 1};grid-column:${Math.floor(i / 7) + 2}` });
          const k = c.planned ? c.done / c.planned : null;
          const bg = k === null ? (c.doses ? 'rgba(34,211,238,.35)' : 'rgba(255,255,255,.05)') : k >= 1 ? '#10E0A0' : k > 0 ? 'rgba(16,224,160,.45)' : c.today ? 'rgba(255,255,255,.12)' : 'rgba(255,181,71,.55)';
          const title = `${c.day.toLocaleDateString('de-DE', { weekday: 'short', day: '2-digit', month: '2-digit' })}: ${c.planned ? `${c.done} von ${c.planned} erledigt` : c.doses ? `${c.doses} Einträge` : 'nichts geplant'}`;
          return h('span', { class: 'hc' + (c.today ? ' now' : ''), title, 'aria-label': title, style: `grid-row:${(i % 7) + 1};grid-column:${Math.floor(i / 7) + 2};background:${bg};animation-delay:${Math.min(i, 120) * 6}ms` });
        })),
      h('div', { class: 'legend muted small' }, h('span', {}, h('i', { style: 'background:#10E0A0' }), 'alles erledigt'), h('span', {}, h('i', { style: 'background:rgba(16,224,160,.45)' }), 'teilweise'), h('span', {}, h('i', { style: 'background:rgba(255,181,71,.55)' }), 'ausgelassen'), h('span', {}, h('i', { style: 'background:rgba(255,255,255,.05)' }), 'frei')));
  }

  function countUp(el, to, fmt) {
    const t0 = performance.now(), dur = 900;
    const step = (t) => { const k = Math.min(1, (t - t0) / dur), e = 1 - Math.pow(1 - k, 3); el.textContent = fmt(to * e); if (k < 1) requestAnimationFrame(step); };
    requestAnimationFrame(step);
    return el;
  }
  function kpi(label, value, fmt, sub, subColor, i) {
    const v = h('div', { class: 'kv mono' }, value == null ? '–' : '');
    if (value != null) countUp(v, value, fmt);
    return h('section', { class: 'card kpi c3 in', style: `animation-delay:${i * 60}ms` }, h('div', { class: 'muted small' }, label), v, h('div', { class: 'small', style: `color:${subColor || 'var(--muted)'}` }, sub || ' '));
  }

  // --- Übersicht ---------------------------------------------------------
  function viewStart() {
    const d = state.data;
    const days = adherence(), planned = days.reduce((n, x) => n + x.planned, 0), done = days.reduce((n, x) => n + x.done, 0);
    const doses = d.logs.filter((l) => inRange(l.at));
    const w = metricsOf('weight').filter((m) => inRange(m.at));
    const wAll = metricsOf('weight');
    const delta = w.length > 1 ? w.at(-1).kg - w[0].kg : null;
    const mood = metricsOf('mood').filter((m) => inRange(m.at));
    const moodAvg = mood.length ? mood.reduce((n, x) => n + x.mood, 0) / mood.length : null;
    const bp = metricsOf('bp').filter((m) => inRange(m.at));
    const cost = d.peptides.reduce((n, p) => n + (monthCost(p, d.schedules) || 0), 0);
    const low = inUse(d).map((p) => ({ p, days: daysLeft(p, d.schedules) })).filter((x) => isLow(x.p, d.schedules));
    const perPep = d.peptides.map((p) => ({ p, n: doses.filter((l) => l.peptideId === p.id).length })).filter((x) => x.n).sort((a, b) => b.n - a.n);
    const sym = {}; d.metrics.filter((m) => m.kind === 'symptom' && inRange(m.at)).forEach((m) => (m.tags || []).forEach((t) => (sym[t] = (sym[t] || 0) + 1)));
    const now = new Date();
    const todayPlan = plannedFor(now), todayLogs = d.logs.filter((l) => dayKey(new Date(l.at)) === dayKey(now)), nutri = VNF.nutrientsOf(todayLogs, d.peptides, todayPlan.filter((x) => !x.log).map((x) => ({ peptideId: x.p.id, units: x.sc.units })));
    const noNut = d.peptides.filter((p) => p.kind === 'supplement' && counted(p) && !p.nutrients && !p.macros && todayLogs.some((l) => l.peptideId === p.id)).map((p) => p.name);
    const recent = feed().filter((e) => e.kind !== 'health').slice(0, 8);
    return h('div', {},
      top(now.toLocaleDateString('de-DE', { weekday: 'long', day: 'numeric', month: 'long' }), 'Übersicht', h('button', { class: 'ghost sm', title: 'Dein Paket ansehen', onclick: () => go('acct') }, `Paket: ${planLabel()[0]}`), rangeSwitch()),
      low.length ? h('div', { class: 'alert in' }, h('b', {}, 'Vorrat knapp: '), low.map((x) => `${x.p.name} (~${tage(x.days)})`).join(', ')) : null,
      h('div', { class: 'grid' },
        kpi('Plan eingehalten', planned ? (done / planned) * 100 : null, (n) => `${Math.round(n)} %`, planned ? `${done} von ${planned} geplanten Einträgen` : 'kein Plan im Zeitraum', planned && done / planned >= 0.9 ? 'var(--emerald)' : null, 0),
        kpi(d.peptides.some(counted) ? 'Einträge' : 'Injektionen', doses.length, (n) => String(Math.round(n)), `in ${range} Tagen`, null, 1),
        kpi('Gewicht', wAll.length ? wAll.at(-1).kg : null, (n) => `${de(n, 1)} kg`, delta != null ? `${delta <= 0 ? '−' : '+'}${de(Math.abs(delta), 1)} kg im Zeitraum` : 'noch kein Verlauf', delta != null && delta < 0 ? 'var(--emerald)' : null, 2),
        kpi(cost ? 'Kosten pro Monat' : 'Befinden', cost ? cost : moodAvg, cost ? (n) => money(n) : (n) => `${de(n, 1)}/5`, cost ? 'nach deinem Plan und Preis' : 'Durchschnitt im Zeitraum', null, 3),
        card('c8', 'Gewicht', w.length ? `${w.length} Messungen` : null, lineChart([{ name: 'Gewicht', color: '#10E0A0', points: w.map((m) => [Date.parse(m.at), m.kg]) }], { unit: 'kg', empty: 'Noch kein Gewicht im Zeitraum. Trag es mit „+ Wert eintragen“ ein.' })),
        card('c4', 'Heute', todayPlan.length ? `${todayPlan.filter((x) => x.log).length} von ${todayPlan.length} erledigt` : null,
          todayPlan.length ? todayPlan.map((x) => h('div', { class: 'plan' }, h('span', { class: 'dot', style: `background:${hsl(x.p.hue || 200)}` }), h('span', { class: 'mono muted' }, x.sc.time), h('b', { style: 'flex:1' }, x.p.name), h('span', { class: 'mono muted small' }, doseText(x.p, x.log?.units ?? x.sc.units)), x.log ? h('span', { class: 'ok done' }, '✓') : h('button', { class: 'ok', title: 'Abhaken', 'aria-label': `${x.p.name} ${x.sc.time} abhaken`, onclick: (e) => { e.currentTarget.disabled = true; tick(x); } }, '✓')))
            : empty('Heute ist nichts geplant.'),
          h('button', { class: 'ghost sm', onclick: () => openDose() }, d.peptides.some(counted) ? '+ Anderes eintragen' : '+ Andere Injektion eintragen')),
        d.peptides.some((p) => p.nutrients && !p.archived) || nutri.length || noNut.length ? card('c12', 'Nährstoffe heute', null, nutri.length ? h('div', { class: 'nutri' }, nutri.map((x) => h('div', {}, h('div', { class: 'row' }, h('b', { style: 'flex:1;min-width:0;overflow-wrap:anywhere' }, x.n), h('span', { class: 'mono' }, VNF.nutrientAmount(x.v, x.u))), x.from.length ? h('div', { class: 'muted small' }, x.from.length > 1 ? x.from.map((y) => `${y.name}\u00a0${VNF.nutrientAmount(y.v, x.u)}`).join(' + ') : `aus ${x.from[0].name}`) : null, VNF.nrvText(x) ? h('div', { class: 'muted small' }, VNF.nrvText(x)) : null, x.open > 0 ? h('div', { class: 'muted small' }, `noch geplant: ${VNF.nutrientAmount(x.open, x.u)}`) : null))) : noNut.length ? null : empty('Sobald du eine Einnahme einträgst, steht hier, wie viel drin war.'),
          noNut.length ? h('p', { class: 'small', style: 'margin:12px 0 0' }, `Nicht mitgezählt, weil die Nährwerte fehlen: ${noNut.join(', ')}.`) : null,
          h('p', { class: 'muted small', style: 'margin:12px 0 0' }, 'Aus deinen Einträgen und den Angaben auf der Packung. Was im Essen steckt, ist nicht dabei. NRV ist der EU-Referenzwert für einen Tag, wie er auf Packungen steht. Er ist kein persönliches Ziel und keine Obergrenze.')) : null,
        card('c6', 'Plan-Kalender', `${range} Tage`, heatmap(days)),
        card('c6', 'Blutdruck', bp.length ? `${bp.length} Messungen` : null, lineChart([{ name: 'Oben', color: '#4C82FF', points: bp.map((m) => [Date.parse(m.at), m.sys]) }, { name: 'Unten', color: '#22D3EE', points: bp.map((m) => [Date.parse(m.at), m.dia]) }], { noArea: true, h: 200, fmt: (v) => String(Math.round(v)), empty: 'Noch kein Blutdruck im Zeitraum.' })),
        card('c4', 'Vorrat', 'Tage bei deinem Plan', bars(inUse(d).map((p) => ({ p, days: daysLeft(p, d.schedules) })).filter((x) => x.days !== null).sort((a, b) => a.days - b.days)
          .map((x) => ({ label: x.p.name, value: x.days, mark: x.p.reorderDays, color: isLow(x.p, d.schedules) ? 'var(--warn)' : hsl(x.p.hue || 200), text: `${x.days} T` })), { max: 90, empty: 'Kein Plan, darum keine Vorratsrechnung.' })),
        card('c4', d.peptides.some(counted) ? 'Einträge je Präparat' : 'Injektionen je Peptid', `${range} Tage`, bars(perPep.map((x) => ({ label: x.p.name, value: x.n, color: hsl(x.p.hue || 200), text: String(x.n) })), { empty: 'Keine Einträge im Zeitraum.' })),
        card('c4', 'Nebenwirkungen', `${range} Tage`, bars(Object.entries(sym).sort((a, b) => b[1] - a[1]).map(([t, n]) => ({ label: t, value: n, color: 'var(--warn)', text: `${n}×` })), { empty: 'Keine Nebenwirkungen eingetragen.' })),
        card('c12', 'Zuletzt', null, recent.length ? table(recent, false) : empty('Noch keine Einträge.'),
          h('button', { class: 'ghost', style: 'margin-top:12px', onclick: () => go('log') }, 'Ganzen Verlauf öffnen →'))));
  }

  // --- Körperwerte ---------------------------------------------------------
  function viewBody() {
    const pts = (k, f) => metricsOf(k).filter((m) => inRange(m.at) && f(m) != null).map((m) => [Date.parse(m.at), f(m)]);
    const stat = (arr, unit, d1 = 1) => arr.length ? `Ø ${de(arr.reduce((n, p) => n + p[1], 0) / arr.length, d1)} ${unit} · min ${de(Math.min(...arr.map((p) => p[1])), d1)} · max ${de(Math.max(...arr.map((p) => p[1])), d1)}` : null;
    const w = pts('weight', (m) => m.kg), sys = pts('bp', (m) => m.sys), dia = pts('bp', (m) => m.dia), pulse = pts('bp', (m) => m.pulse || null);
    const mood = pts('mood', (m) => m.mood), spotPts = pts('measure', (m) => measureOf(m, spotSel)), fat = pts('measure', (m) => m.fat || null);
    const spotName = (MEASURES.find((x) => x[0] === spotSel) || MEASURES[4])[1];
    const cmIn = h('input', { class: 'inp', inputmode: 'decimal', placeholder: 'cm', 'aria-label': `${spotName} in cm`, style: 'width:110px' }), cmErr = h('span', { class: 'err', role: 'alert' });
    const addCm = async () => { if (wall()) return; const v = Number(cmIn.value.replace(',', '.')); if (!(v >= 5 && v <= 250)) return (cmErr.textContent = 'Bitte 5 bis 250 cm eingeben.'); await change((d) => ({ ...d, metrics: [{ id: uid(), at: new Date().toISOString(), kind: 'measure', spot: spotSel, cm: v }, ...(d.metrics || [])] })); };
    const spotPick = h('select', { class: 'inp', 'aria-label': 'Messstelle', style: 'width:auto', onchange: (e) => { spotSel = e.target.value; sessionStorage.setItem('vn_spot', spotSel); render(); } }, MEASURES.map(([k, n]) => h('option', { value: k, selected: k === spotSel ? true : null }, n)));
    const goals = (state.data.settings || {}).goals || {}, today = intakeOn(new Date()), shakes = VNF.eaten(state.data).filter((m) => m.logId && dayKey(new Date(m.at)) === dayKey(new Date()));
    const addIntake = (k, n) => wall() || change((d) => ({ ...d, metrics: [{ id: uid(), at: new Date().toISOString(), kind: 'intake', [k]: n }, ...(d.metrics || [])] }));
    const intakeRow = (k, label, unit, quick) => { const own = h('input', { class: 'inp', inputmode: 'decimal', placeholder: unit, 'aria-label': `${label} in ${unit}`, style: 'width:90px' });
      return h('div', { class: 'irow' }, h('div', {}, h('b', {}, label), h('div', { class: 'mono' }, `${de(today[k])} ${unit}${goals[k] ? ` von ${de(goals[k])}` : ''}`), goals[k] ? h('div', { class: 'bar' }, h('i', { style: `width:${Math.min(100, (today[k] / goals[k]) * 100)}%` })) : null),
        h('div', { class: 'row', style: 'gap:6px;flex-wrap:wrap' }, quick.map((q) => h('button', { type: 'button', class: 'ghost sm', onclick: () => addIntake(k, q) }, `+${de(q)}`)), own, h('button', { type: 'button', class: 'ghost sm', onclick: () => { const v = Number(own.value.replace(',', '.')); if (v > 0 && v <= 10000) addIntake(k, v); } }, '+'))); };
    const water14 = Array.from({ length: 7 }, (_, i) => { const d = new Date(); d.setDate(d.getDate() - 6 + i); return { label: `${pad(d.getDate())}.${pad(d.getMonth() + 1)}.`, value: intakeOn(d).water }; });
    const workouts = state.data.metrics.filter((m) => m.kind === 'workout' && !m.open).sort((a, b) => b.at.localeCompare(a.at)).slice(0, 8);
    const sym = {}; state.data.metrics.filter((m) => m.kind === 'symptom' && inRange(m.at)).forEach((m) => (m.tags || []).forEach((x) => (sym[x] = (sym[x] || 0) + 1)));
    const addBtn = (k) => h('button', { class: 'ghost sm', onclick: () => openAdd(k) }, '+ Eintragen');
    return h('div', {},
      top('Körper & Befinden', 'Körperwerte', rangeSwitch(), h('button', { class: 'grad sm', onclick: () => openAdd() }, '+ Körperwert')),
      h('div', { class: 'grid' },
        goalsCard(), healthCard(),
        card('c12', 'Gewicht', stat(w, 'kg'), lineChart([{ name: 'Gewicht', color: '#10E0A0', points: w }], { unit: 'kg', h: 240, lines: goalLines('weight') }), addBtn('weight')),
        card('c6', 'Blutdruck', stat(sys, '', 0) && `Ø ${Math.round(sys.reduce((n, p) => n + p[1], 0) / sys.length)}/${Math.round(dia.reduce((n, p) => n + p[1], 0) / dia.length)}`,
          lineChart([{ name: 'Oben', color: '#4C82FF', points: sys }, { name: 'Unten', color: '#22D3EE', points: dia }], { noArea: true, fmt: (v) => String(Math.round(v)) }), addBtn('bp')),
        card('c6', 'Puls', stat(pulse, '', 0), lineChart([{ name: 'Puls', color: '#B08CFF', points: pulse }], { fmt: (v) => String(Math.round(v)), empty: 'Noch kein Puls im Zeitraum (wird beim Blutdruck mit eingetragen).' })),
        card('c6', 'Befinden', stat(mood, '/5'), lineChart([{ name: 'Befinden', color: '#22D3EE', points: mood }], { min: 1, max: 5, fmt: (v) => de(v, 1) }), addBtn('mood')),
        card('c6', 'Nebenwirkungen', `${range} Tage`, bars(Object.entries(sym).sort((a, b) => b[1] - a[1]).map(([t, n]) => ({ label: t, value: n, color: 'var(--warn)', text: `${n}×` })), { empty: 'Keine Nebenwirkungen im Zeitraum.' }), addBtn('symptom')),
        card('c6', 'Körpermaße', stat(spotPts, 'cm'), h('div', { class: 'row', style: 'gap:8px;margin-bottom:10px;flex-wrap:wrap' }, spotPick, cmIn, h('button', { type: 'button', class: 'ghost sm', onclick: addCm }, '+ Messung'), cmErr),
          lineChart([{ name: spotName, color: '#10E0A0', points: spotPts }], { unit: 'cm', h: 180, lines: goalLines('measure', spotSel) })),
        card('c6', 'Körperfett', stat(fat, '%'), lineChart([{ name: 'Körperfett', color: '#FFB547', points: fat }], { unit: '%', h: 180, lines: goalLines('fat') }), addBtn('measure')),
        card('c6', 'Zufuhr heute', 'Ziele legst du in der App fest', intakeRow('water', 'Wasser', 'ml', [250, 500]), intakeRow('protein', 'Eiweiß', 'g', [10, 20, 30]), intakeRow('kcal', 'Kalorien', 'kcal', []),
          shakes.length ? h('div', { class: 'muted small', style: 'margin-top:10px' }, `Aus deinen Einnahmen mitgezählt: ${shakes.map((m) => `${m.text} (${VNF.macroLine({ kcal: m.kcal, protein: m.protein })})`).join(', ')}. Trag sie nicht noch einmal ein.`) : null,
          h('div', { class: 'muted small', style: 'margin:12px 0 6px' }, 'Wasser, letzte 7 Tage'), bars(water14.map((x) => ({ label: x.label, value: x.value, color: '#4C82FF', text: x.value ? `${de(x.value)} ml` : '–' })), { empty: 'Noch nichts eingetragen.' })),
        card('c6', 'Injektionsstellen', 'letzte 30 Tage · heller = neuer', siteFigure()),
        card('c6', 'Fortschrittsfotos', 'nur in deinem Konto, nie öffentlich', photoCard()),
        card('c6', 'Training', 'eintragen in der App', workouts.length ? h('div', {}, workouts.map((m) => h('div', { class: 'wrow' }, h('span', { class: 'mono small muted' }, new Date(m.at).toLocaleDateString('de-DE', { weekday: 'short', day: '2-digit', month: '2-digit' })), h('div', {}, h('b', {}, m.text || 'Workout'), h('div', { class: 'muted small' }, metricText(m).replace(/^[^:]*: ?/, '') || '–'))))) : empty('Noch keine Workouts. Starte eins in der App unter „Ich“ → „Training“.'))));
  }

  // --- Ziele (Ziel = Vial, das sich füllt; gleiche Daten wie in der App: settings.targets) -----------
  const targets = () => (state.data.settings || {}).targets || [];
  const n1 = (x) => de(x, 1);
  const goalName = (g) => (g.kind === 'measure' ? (MEASURES.find((x) => x[0] === g.spot) || [0, 'Maße'])[1] : VNZ.KINDS[g.kind][0]);
  const shown = (g, v) => `${n1(g.kind === 'sleep' ? v / 60 : v)} ${VNZ.KINDS[g.kind][2]}`.trim(); // Schlaf liegt in Minuten
  const vialOf = (g, level, size) => vialSvg({ mgPerVial: 1, currentLeft: level, hue: VNZ.KINDS[g.kind][1], cap: level >= 1 ? '#4C82FF' : null }, size);
  function nextText(g, st) {
    const next = st.stages[st.hits.length], left = next - st.now;
    if (next === undefined) return 'Ziel erreicht';
    if (!VNZ.isDaily(g.kind)) return `Noch ${shown(g, Math.abs(left))} bis zur nächsten Etappe`;
    return `Noch ${left} ${g.kind === 'sleep' ? (left === 1 ? 'Nacht' : 'Nächte') : left === 1 ? 'Tag' : 'Tage'} bis zur nächsten Etappe`;
  }
  /** Ziellinien für das Diagramm eines Werts (neuestes Ziel dieser Art). */
  function goalLines(kind, spot) {
    const g = targets().filter((x) => x.kind === kind && x.spot === spot).at(-1);
    if (!g) return [];
    if (VNZ.isDaily(kind)) return [{ v: kind === 'sleep' ? g.target / 60 : g.target, end: true }];
    const st = VNZ.goalState(g, VNF.eaten(state.data));
    return st.stages.map((v, i) => ({ v, end: i === st.stages.length - 1, done: i < st.hits.length }));
  }
  function goalsCard() {
    const all = targets().filter((g) => VNZ.KINDS[g.kind]).map((g) => ({ g, st: VNZ.goalState(g, VNF.eaten(state.data)) })); // unbekannte Art = neuere App, bleibt unangetastet
    const shelf = all.flatMap(({ g, st }) => st.hits.map((x, i) => ({ g, at: x.at, text: VNZ.isDaily(g.kind) ? `${st.stages[i]} / ${g.days}` : `${st.stages[i] < g.start ? '−' : '+'}${shown(g, Math.abs(st.stages[i] - g.start))}` }))).sort((a, b) => b.at.localeCompare(a.at));
    return card('c12', 'Deine Ziele', h('button', { class: 'grad sm', onclick: () => openGoal() }, '+ Neues Ziel'),
      all.length ? h('div', { class: 'goals' }, all.map(({ g, st }) => h('button', { type: 'button', class: 'goal vial', title: 'Ziel ändern', onclick: () => openGoal(g) }, vialOf(g, st.level, 40),
        h('div', { class: 'gt' }, h('span', { class: 'muted small' }, goalName(g)),
          h('span', { class: 'mono gv' }, VNZ.isDaily(g.kind) ? `${g.days} ${g.kind === 'sleep' ? 'Nächte' : 'Tage'} ab ${shown(g, g.target)}` : `${n1(st.now)} → ${shown(g, g.target)}`),
          h('span', { class: 'muted small' }, `${st.hits.length} von ${g.stages} Etappen · ${nextText(g, st)}`)),
        h('span', { class: 'mono', style: `color:hsl(${VNZ.KINDS[g.kind][1]},85%,66%)` }, `${Math.round(st.level * 100)} %`))))
        : empty('Jedes Ziel ist ein Vial, das sich füllt. Die Etappen legst du selbst fest.'),
      shelf.length ? [h('div', { class: 'sec' }, 'Erreicht'), h('div', { class: 'shelf goalshelf' }, shelf.map((x) => h('div', { class: 'vial' }, vialOf(x.g, 1, 28), h('b', {}, x.text), h('span', { class: 'muted small' }, `${goalName(x.g)} · ${dm(x.at)}`))))] : null);
  }
  function openGoal(g) {
    if (!g && wall()) return;
    const set = state.data.settings || {}, id = g ? g.id : uid();
    let kind = g ? g.kind : 'weight', spot = (g && g.spot) || 'taille', days = (g && g.days) || 10, stages = (g && g.stages) || 4;
    const day = () => VNZ.isDaily(kind), k = () => (kind === 'sleep' ? 60 : 1);
    const latest = () => { const x = VNZ.goalSeries(VNF.eaten(state.data), { kind, spot }).at(-1); return x && x.v; };
    const chips = (label, items, get, pick) => { const el = h('div', { class: 'chips', role: 'group', 'aria-label': label }); const draw = () => fill(el, items.map(([v, l]) => h('button', { type: 'button', class: 'chip', 'aria-pressed': get() === v ? 'true' : 'false', onclick: () => { pick(v); draw(); upd(); } }, l))); draw(); return el; };
    const from = field('', { inputmode: 'decimal' }), to = field('', { inputmode: 'decimal' }), cm = field('Deine Körpergröße (cm)', { inputmode: 'decimal', value: val(set.height), placeholder: 'z. B. 178' });
    const spotSelEl = h('select', { class: 'inp', 'aria-label': 'Messstelle', onchange: (e) => { spot = e.target.value; prefill(); upd(); } }, MEASURES.map(([v, n]) => h('option', { value: v, selected: v === spot ? true : null }, n)));
    const now = h('p', { class: 'muted small', style: 'margin:0 0 12px' }), cmBox = h('div', {}, cm.el, h('p', { class: 'muted small', style: 'margin:6px 0 12px' }, 'Nur, damit dein Ziel nicht im Untergewicht landet.'));
    const dayBox = h('div', {}, h('span', { class: 'lbl' }, 'An wie vielen Tagen (Nächten)?'), chips('Tage', [5, 10, 20, 30, 50].map((n) => [n, n]), () => days, (n) => (days = n)));
    const list = h('div', { class: 'stages' }), loud = h('input', { type: 'checkbox', role: 'switch', checked: g && g.quiet ? null : true });
    const draft = () => { const t = num(to.inp.value) * k(); return clean({ kind, spot: kind === 'measure' ? spot : undefined, start: day() ? 0 : num(from.inp.value), target: kind === 'steps' ? Math.round(t) : t, days: day() ? days : undefined, stages }); };
    const losing = () => kind === 'weight' && num(from.inp.value) > num(to.inp.value);
    // Beim Zielwert steht nie ein Vorschlag, nur was der Nutzer selbst schon als Tagesziel gesetzt hat
    const prefill = () => { from.inp.value = val(latest()); to.inp.value = val((set.goals || {})[kind]); };
    const upd = () => {
      const unit = VNZ.KINDS[kind][2], d = draft(), last = latest();
      from.lbl.textContent = `Start (${unit})`; from.el.hidden = day(); dayBox.hidden = !day(); spotSelEl.hidden = kind !== 'measure' || !!g;
      to.lbl.textContent = kind === 'sleep' ? 'Stunden pro Nacht' : day() ? `${unit || 'Schritte'} pro Tag` : `Ziel (${unit})`;
      now.textContent = last ? `Zuletzt: ${shown({ kind }, last)}` : kind === 'sleep' || kind === 'steps' ? 'Diese Werte kommen aus Apple Health oder Health Connect. Schalte sie in der App ein, damit sich das Vial füllt.' : 'Noch keine Werte eingetragen.';
      cmBox.hidden = !(num(to.inp.value) > 0 && losing());
      fill(list, d.target > 0 && (day() || (d.start > 0 && d.start !== d.target)) ? VNZ.goalStages(d).map((v, i) => h('div', { class: i === stages - 1 ? 'end' : '' }, h('span', { class: 'muted small' }, i === stages - 1 ? 'Ziel' : `${i + 1}.`), h('span', { class: 'mono' }, n1(v)))) : []);
    };
    if (g) { from.inp.value = val(g.start); to.inp.value = val(g.target / k()); } else prefill();
    [from, to].forEach((f) => (f.inp.oninput = upd));
    const del = g && h('button', { type: 'button', class: 'del', style: 'opacity:1;margin-top:14px', onclick: async () => {
      if (del.dataset.sure !== '1') { del.dataset.sure = '1'; del.textContent = 'Ja, Ziel und volle Vials löschen'; return; }
      del.disabled = true;
      try { await change((d) => ({ ...d, settings: { ...d.settings, targets: ((d.settings || {}).targets || []).filter((x) => x.id !== id) }, deleted: forget(d, [id]) })); toast('Ziel gelöscht'); } catch (e) { del.disabled = false; del.textContent = e.message; }
    } }, 'Ziel löschen');
    const title = g ? (locked ? goalName(g) : `Ziel ändern: ${goalName(g)}`) : 'Neues Ziel';
    const kinds = g ? null : chips('Art', Object.entries(VNZ.KINDS).map(([v, x]) => [v, x[0]]), () => kind, (v) => { kind = v; prefill(); });
    const stageChips = chips('Etappen', [2, 3, 4, 5].map((n) => [n, n]), () => stages, (n) => (stages = n));
    upd();
    modal(title, h('div', {}, kinds, spotSelEl, h('div', { class: 'fields', style: 'margin-top:12px' }, from.el, to.el), now, cmBox, dayBox, h('span', { class: 'lbl' }, 'Etappen'), stageChips, list,
      h('label', { class: 'swrow', style: 'border:0;margin-bottom:12px' }, h('div', {}, h('b', {}, 'Highlight beim Öffnen der App'), h('div', { class: 'muted small' }, 'Wenn eine Etappe geschafft ist')), loud)),
    async () => {
      const dr = draft(), height = num(cm.inp.value), bad = VNZ.goalProblem(dr, set.body, height);
      if (bad) return bad;
      const lose = losing();
      await change((d) => {
        const old = (d.settings || {}).targets || [], prev = old.find((x) => x.id === id);
        if (g && !prev) throw new Error('Dieses Ziel wurde inzwischen in der App gelöscht.');
        const next = { ...prev, ...dr, id, at: prev ? prev.at : new Date().toISOString() };
        next.seen = VNZ.goalState(next, VNF.eaten(d)).hits.length; // was schon geschafft ist, feiert die App nicht noch einmal
        if (loud.checked) delete next.quiet; else next.quiet = true;
        return { ...d, settings: { ...d.settings, ...(lose ? { height } : {}), targets: prev ? old.map((x) => (x.id === id ? next : x)) : [...old, next] } };
      });
      toast('Ziel gespeichert');
    }, { save: 'Ziel speichern', after: del });
  }

  // --- Werte aus Apple Health / Health Connect (nur lesen, Schalter liegen in der App) -----------------
  const healthLabel = (t) => (VNZ.HEALTH.find((x) => x[0] === t) || [0, 'Health'])[1];
  const healthOf = (t) => metricsOf('health').filter((m) => m.type === t);
  function healthCard() {
    const tiles = VNZ.HEALTH.map(([t, name]) => [t, name, healthOf(t)]).filter((x) => x[2].length);
    if (!tiles.length) return null;
    return card('c12', 'Aus Apple Health / Health Connect', 'übernommen von deinem Handy', h('div', { class: 'tiles' }, tiles.map(([t, name, ms]) => h('button', { type: 'button', class: 'tile', onclick: () => openHealth(t) },
      h('span', { class: 'muted small' }, name), h('b', { class: 'mono' }, VNZ.healthValue(ms.at(-1))), t === 'cycle' || t === 'training' ? null : spark(ms.slice(-30).map((m) => m.val || 0)), h('span', { class: 'muted small' }, dm(ms.at(-1).at))))));
  }
  function spark(v) {
    if (v.length < 2) return null;
    const lo = Math.min(...v), hi = Math.max(...v);
    return s('svg', { viewBox: '0 0 100 24', preserveAspectRatio: 'none', class: 'spark', 'aria-hidden': 'true' }, s('polyline', { points: v.map((x, i) => `${((i / (v.length - 1)) * 100).toFixed(1)},${(22 - ((x - lo) / (hi - lo || 1)) * 20).toFixed(1)}`).join(' ') }));
  }
  function openHealth(t) {
    const all = healthOf(t), k = t === 'sleep' ? 60 : 1, unit = VNZ.HEALTH.find((x) => x[0] === t)[2];
    const within = (n) => all.filter((m) => Date.parse(m.at) >= Date.now() - n * DAY), ranges = [[7, '7 Tage'], [30, '30 Tage'], [90, '90 Tage'], [365, '1 Jahr']];
    let sel = (ranges.find(([n]) => within(n).length > 1) || [365])[0]; // kürzester Zeitraum, der schon eine Linie ergibt
    const txt = (v) => (t === 'training' ? `${de(v, 0)} min` : VNZ.healthValue({ type: t, val: v * k }));
    const hm = (x) => `${Math.floor(x / 60)}:${pad(Math.round(x % 60))}`, phases = (p) => [['deep', 'Tief'], ['rem', 'REM'], ['core', 'Kern'], ['awake', 'Wach']].filter(([x]) => p[x] != null).map(([x, l]) => `${l} ${hm(p[x])}`).join(' · ');
    const body = h('div'), draw = () => {
      const ms = within(sel), v = ms.map((m) => (m.val || 0) / k);
      fill(body, h('p', { class: 'muted small', style: 'margin:0 0 12px' }, 'Hier nur zum Ansehen. An- und ausschalten kannst du den Wert in der App.'),
        h('div', { class: 'seg', role: 'group', 'aria-label': 'Zeitraum', style: 'margin-bottom:14px' }, ranges.map(([n, l]) => h('button', { type: 'button', 'aria-pressed': n === sel ? 'true' : 'false', onclick: () => { sel = n; draw(); } }, l))),
        t === 'cycle' ? null : lineChart([{ name: healthLabel(t), color: '#10E0A0', points: ms.map((m, i) => [Date.parse(m.at), v[i]]) }], { from: Date.now() - sel * DAY, unit, lines: ['fat', 'sleep', 'steps'].includes(t) ? goalLines(t) : [] }),
        t !== 'cycle' && v.length > 1 ? h('div', { class: 'stages' }, [['Durchschnitt', v.reduce((a, b) => a + b, 0) / v.length], ['Niedrigster', Math.min(...v)], ['Höchster', Math.max(...v)]].map(([l, x]) => h('div', {}, h('span', { class: 'muted small' }, l), h('span', { class: 'mono' }, txt(x))))) : null,
        h('div', { class: 'hlist' }, ms.slice().reverse().map((m) => h('div', { class: 'wrow' }, h('span', { class: 'mono small muted' }, new Date(m.at).toLocaleDateString('de-DE', { weekday: 'short', day: '2-digit', month: '2-digit' })), h('div', {}, h('b', {}, VNZ.healthValue(m)), m.ph ? h('div', { class: 'muted small' }, phases(m.ph)) : null)))));
    };
    draw();
    modal(healthLabel(t), body, null, { wide: true });
  }

  function siteFigure() {
    const recent = state.data.logs.filter((l) => Date.parse(l.at) >= Date.now() - 30 * DAY).sort(byAt);
    const dots = (sex, mod) => recent.map((l, i) => {
      const p = l.pt || (mod && mod.anchor(sex, l.site));
      const k = recent.length > 1 ? i / (recent.length - 1) : 1; // older = dimmer
      return p ? { p, color: k > 0.8 ? 0xffffff : k > 0.4 ? 0x22d3ee : 0x4c82ff } : null;
    }).filter(Boolean);
    const box = bodyBox({ dots, height: 340 });
    const last = recent.at(-1);
    return h('div', {}, box.el, h('div', { class: 'muted small', style: 'margin-top:8px' }, recent.length ? `${recent.length} Injektionen${last && last.site ? ` · zuletzt ${last.site}, ${when(last.at)}` : ''}` : 'Noch keine Injektion in den letzten 30 Tagen.'));
  }

  // Photos: listed from the account (photos.php), shown via blob URLs because the image needs the login token.
  let photoList = null;
  const photoUrls = {};
  async function photoBlob(id) {
    if (photoUrls[id]) return photoUrls[id];
    const r = await fetch('/api/app/photos.php?id=' + encodeURIComponent(id), { headers: { Authorization: 'Bearer ' + token } });
    if (!r.ok) throw new Error('Foto nicht gefunden');
    return (photoUrls[id] = URL.createObjectURL(await r.blob()));
  }
  /** Shrinks a picked image to max 1600 px as JPEG, base64 without prefix. */
  const shrink = (file) => new Promise((ok, bad) => {
    const img = new Image(), url = URL.createObjectURL(file);
    img.onload = () => {
      const k = Math.min(1, 1600 / Math.max(img.width, img.height)), c = document.createElement('canvas');
      c.width = Math.round(img.width * k); c.height = Math.round(img.height * k);
      const g = c.getContext('2d'); g.fillStyle = '#fff'; g.fillRect(0, 0, c.width, c.height); g.drawImage(img, 0, 0, c.width, c.height); URL.revokeObjectURL(url);
      ok(c.toDataURL('image/jpeg', 0.82).split(',')[1]);
    };
    img.onerror = () => bad(new Error('Das Bild lässt sich nicht öffnen.'));
    img.src = url;
  });
  function photoCard() {
    const grid = h('div', { class: 'photos' }), msg = h('div', { class: 'muted small', role: 'status' });
    const file = h('input', { type: 'file', accept: 'image/jpeg,image/png,image/webp', hidden: true, onchange: async () => {
      const f = file.files[0]; file.value = '';
      if (!f) return;
      msg.textContent = 'Lade hoch …';
      try {
        const id = uid(), at = new Date().toISOString();
        await api('photos.php', { id, at, data: await shrink(f) });
        photoList = null;
        await change((d) => ({ ...d, metrics: [{ id, at, kind: 'photo', cloud: true }, ...(d.metrics || [])] }));
        toast('Foto gespeichert');
      } catch (e) { msg.textContent = e.message; }
    } });
    const show = (list) => {
      const known = new Map(state.data.metrics.filter((m) => m.kind === 'photo').map((m) => [m.id, m]));
      const items = list.filter((x) => known.has(x.id));
      if (!items.length) return grid.replaceChildren(empty('Noch keine Fotos im Konto. Lade hier eins hoch, oder schalte in der App unter Einstellungen → Konto „Fortschrittsfotos im Konto sichern“ ein.'));
      grid.replaceChildren(...items.map((x) => {
        const img = h('img', { alt: `Fortschrittsfoto vom ${new Date(x.at).toLocaleDateString('de-DE')}`, loading: 'lazy' });
        photoBlob(x.id).then((u) => (img.src = u), () => img.remove());
        const m = known.get(x.id);
        return h('figure', {}, h('button', { type: 'button', class: 'ph', 'aria-label': 'Foto groß ansehen', onclick: () => openPhoto(x, m) }, img), h('figcaption', { class: 'mono small muted' }, dm(x.at)));
      }));
    };
    (photoList ? Promise.resolve(photoList) : api('photos.php').then((r) => (photoList = r.photos))).then(show, () => grid.replaceChildren(empty('Fotos lassen sich gerade nicht laden.')));
    return h('div', {}, grid, h('div', { class: 'row', style: 'margin-top:12px;gap:10px;flex-wrap:wrap' }, h('button', { type: 'button', class: 'ghost sm', onclick: () => wall() || file.click() }, '+ Foto hochladen'), msg), file);
  }
  function openPhoto(x, m) {
    const img = h('img', { alt: 'Fortschrittsfoto', class: 'bigphoto' });
    photoBlob(x.id).then((u) => (img.src = u), () => {});
    const del = h('button', { type: 'button', class: 'ghost danger', onclick: async () => {
      if (del.dataset.sure !== '1') { del.dataset.sure = '1'; del.textContent = 'Wirklich löschen?'; return; }
      await api('photos.php', { delete: x.id }); photoList = null; delete photoUrls[x.id];
      await removeMetric(x.id); toast('Foto gelöscht');
    } }, 'Foto löschen');
    modal(`Foto vom ${new Date(x.at).toLocaleDateString('de-DE')}`, h('div', {}, img, m && m.text ? h('p', { class: 'muted' }, m.text) : null), null, { wide: true, after: del });
  }

  // --- Vials & Plan ---------------------------------------------------------
  function viewVials() {
    const d = state.data;
    const newBtn = h('button', { class: 'grad sm', onclick: () => openVial() }, '+ Neu anlegen');
    if (!d.peptides.length) return h('div', {}, top('Vorrat & Plan', 'Vials & Plan', newBtn), h('div', { class: 'grid' }, card('c12', null, null, empty('Noch keine Vials. Leg dein erstes Vial an.'), newBtn.cloneNode(true)), waterCard(d)));
    const total = d.peptides.reduce((n, p) => n + (monthCost(p, d.schedules) || 0), 0);
    const todayKey = dayKey(new Date()), use = inUse(d), away = d.peptides.filter((p) => p.archived);
    const rows = use.map((p) => {
      const days = daysLeft(p, d.schedules), cost = monthCost(p, d.schedules), plans = d.schedules.filter((x) => x.peptideId === p.id);
      return h('tr', {},
        h('td', {}, h('div', { class: 'row' }, h('span', { class: 'dot', style: `background:${hsl(p.hue || 200)}` }), h('b', {}, p.name)), VNF.kindText(p) ? h('div', { class: 'muted small' }, VNF.kindText(p)) : p.pen ? h('div', { class: 'muted small' }, 'Fertigpen') : (p.parts || []).length ? h('div', { class: 'muted small' }, p.parts.map((x) => `${de(x.mg)} mg ${x.name}`).join(' + ')) : null),
        h('td', { class: 'mono' }, cont(p, p.mgPerVial), counted(p) ? (p.strength ? h('div', { class: 'muted small' }, `${VNF.strengthText(p.strength)} je ${counted(p).per}`) : null) : p.pen ? (p.form ? h('div', { class: 'muted small' }, `in ${de(p.waterMl)} ml`) : null) : h('div', { class: 'muted small' }, `${de(p.waterMl)} ml Wasser`)),
        h('td', { class: 'mono' }, cont(p, p.currentLeft), h('div', { class: 'meter' }, h('i', { style: `width:${p.mgPerVial > 0 ? Math.min(100, (p.currentLeft / p.mgPerVial) * 100) : 0}%;background:${hsl(p.hue || 200)}` }))),
        h('td', { class: 'mono' }, String(stockCount(p)), stockCount(p) ? h('div', { class: 'muted small' }, p.stock.map((g) => `${g.count}×${cont(p, g.mg)}`).join(', ')) : null),
        h('td', { class: 'mono', style: isLow(p, d.schedules) ? 'color:var(--warn)' : '' }, days === null ? '–' : tage(days)),
        h('td', { style: 'min-width:170px' }, plans.length ? plans.map((x) => h('div', { class: 'small' }, h('span', { class: 'mono' }, x.time), ` · ${planText(x)} · `, h('span', { class: 'mono' }, p.pen ? doseText(p, x.units) : `${de(x.units)} U = ${mgx(x.units * mgPerUnit(p))}`))) : h('span', { class: 'muted' }, 'kein Plan'), (() => { const x = VNZ.pausedOn(p, todayKey); return x ? h('div', { class: 'small', style: 'color:var(--warn);font-weight:600' }, x.to ? `Pausiert bis ${fmtDe(x.to)}` : 'Pausiert') : null; })()),
        h('td', { class: 'mono' }, cost !== null ? money(cost) : '–'),
        h('td', { class: 'small muted' }, [p.lot ? `Charge ${p.lot}` : '', p.vendor || ''].filter(Boolean).join(' · ') || '–', (() => { const e = expiryNote(p); return e ? h('div', { style: e.warn ? 'color:var(--warn);font-weight:600' : '' }, e.text) : null; })()),
        h('td', { class: 'nowrap' }, h('button', { class: 'ghost sm0', onclick: () => openDose({ peptideId: p.id }) }, counted(p) ? '+ Einnahme' : '+ Injektion'), ' ', h('button', { class: 'ghost sm0', onclick: () => openVial(p) }, locked ? 'Ansehen' : 'Bearbeiten')));
    });
    // week grid: which peptide on which weekday
    const monday = startOfDay(Date.now()); monday.setDate(monday.getDate() - ((monday.getDay() + 6) % 7));
    const week = [...Array(7)].map((_, i) => { const day = new Date(monday); day.setDate(day.getDate() + i); return day; });
    return h('div', {},
      top('Vorrat & Plan', 'Vials & Plan', newBtn),
      h('div', { class: 'shelf' }, use.map((p, i) => h('button', { class: 'vial in', style: `animation-delay:${i * 70}ms`, onclick: () => openVial(p), 'aria-label': `${p.name} bearbeiten` }, vialSvg(p, 46), h('b', {}, p.name), h('span', { class: 'mono small muted' }, `${de(p.currentLeft)} / ${cont(p, p.mgPerVial)}`)))),
      h('div', { class: 'grid' },
        kpi(use.some((p) => p.form || p.kind) ? 'Aktiv' : 'Aktive Vials', use.length, (n) => String(Math.round(n)), null, null, 0),
        kpi('Im Lager', use.reduce((n, p) => n + stockCount(p), 0), (n) => String(Math.round(n)), 'ungeöffnet', null, 1),
        kpi('Einträge pro Woche', d.schedules.filter((x) => use.some((p) => VNZ.running(p, x, new Date()))).reduce((n, x) => n + perWeek(x), 0), (n) => de(n, 1), 'laut Plan', null, 2),
        kpi('Kosten pro Monat', total || null, (n) => money(n), total ? 'aus Preis je Stück' : 'Preis in der App eintragen', null, 3),
        vorratCard(d),
        card('c12', use.some((p) => p.form || p.kind) ? 'Alle Präparate' : 'Alle Vials', null, h('div', { class: 'tw' }, h('table', { class: 'tbl' }, h('thead', {}, h('tr', {}, ['Name', 'Inhalt', 'Angebrochen', 'Lager', 'Reicht noch', 'Plan', 'Monat', 'Charge / Händler', ''].map((t) => h('th', {}, t)))), h('tbody', {}, rows))),
          away.length ? h('p', { class: 'muted small', style: 'margin:14px 0 0' }, `Archiviert: ${away.map((p) => p.name).join(', ')}. In der App kannst du sie zurückholen, der Verlauf bleibt.`) : null),
        card('c12', 'Diese Woche', null, h('div', { class: 'week' }, week.map((day) => h('div', { class: 'wd' + (dayKey(day) === todayKey ? ' now' : '') },
          h('div', { class: 'muted small' }, day.toLocaleDateString('de-DE', { weekday: 'short', day: '2-digit', month: '2-digit' })),
          plannedFor(day).map(({ sc, p }) => h('div', { class: 'wi', style: `border-color:${hsl(p.hue || 200)}` }, h('span', { class: 'mono small' }, sc.time), h('b', {}, p.name), h('span', { class: 'mono muted small' }, doseText(p, sc.units))))))),
          h('p', { class: 'muted small', style: 'margin:14px 0 0' }, 'Plan ändern: beim Vial auf „Bearbeiten“.')),
        waterCard(d)));
  }

  function waterCard(d) {
    const w = d.water, per = waterPerDay(d), days = w && per > 0 ? Math.floor(w.ml / per) : null;
    const drop = s('svg', { width: 44, height: 56, viewBox: '0 0 44 56', 'aria-hidden': 'true' });
    const lvl = w ? Math.min(1, w.ml / 30) : 0, id = 'dr' + uid();
    const cp = s('clipPath', { id }); cp.append(s('path', { d: 'M22 3C22 3 5 24 5 36a17 17 0 0 0 34 0C39 24 22 3 22 3z' }));
    const fill = s('rect', { x: 0, y: 56 - 53 * lvl, width: 44, height: 56, fill: '#22D3EE', opacity: 0.75, 'clip-path': `url(#${id})`, class: 'dropfill' });
    drop.append(s('defs', {}, cp), fill, s('path', { d: 'M22 3C22 3 5 24 5 36a17 17 0 0 0 34 0C39 24 22 3 22 3z', fill: 'none', stroke: 'rgba(255,255,255,.5)', 'stroke-width': 1.5 }));
    return card('c12', 'Backwasser', null, h('div', { class: 'row', style: 'gap:18px;flex-wrap:wrap' }, drop,
      h('div', { style: 'flex:1;min-width:180px' }, h('div', { class: 'kv mono' }, w ? `${de(w.ml)} ml` : 'noch nicht eingetragen'),
        h('div', { class: 'small', style: days !== null && w && days <= (w.reorderDays ?? 7) ? 'color:var(--warn)' : 'color:var(--muted)' }, days !== null ? `reicht bei deinem Plan ca. ${days} Tage` : 'Verbrauch ergibt sich aus deinem Plan')),
      h('button', { class: 'ghost', onclick: openWater }, w ? 'Bearbeiten' : 'Eintragen')));
  }

  /** Vial with liquid that fills up on show, like the app's shelf. */
  function vialSvg(p, size) {
    if (counted(p)) { const el = VNF.pack(p, size); requestAnimationFrame(() => requestAnimationFrame(() => el.querySelectorAll('.liq').forEach((x) => { x.style.transform = 'scaleY(1)'; }))); return el; }
    const w = size, H = size * 2, top0 = H * 0.22, bh = H - top0 - 2, fill = p.mgPerVial > 0 ? Math.max(0, Math.min(1, p.currentLeft / p.mgPerVial)) : 0;
    const body = `M${w * 0.14} ${top0} H${w * 0.86} V${H - w * 0.2} Q${w * 0.86} ${H - 2} ${w * 0.6} ${H - 2} H${w * 0.4} Q${w * 0.14} ${H - 2} ${w * 0.14} ${H - w * 0.2} Z`;
    const id = 'v' + uid(), hue = p.hue || 200;
    const svg = s('svg', { width: w, height: H, viewBox: `0 0 ${w} ${H}`, 'aria-hidden': 'true' });
    const defs = s('defs'), clip = s('clipPath', { id: id + 'c' }), lg = s('linearGradient', { id: id + 'l', x1: 0, y1: 0, x2: 0, y2: 1 });
    clip.append(s('path', { d: body }));
    lg.append(s('stop', { offset: 0, 'stop-color': `hsl(${hue},95%,70%)`, 'stop-opacity': 0.95 }), s('stop', { offset: 1, 'stop-color': `hsl(${hue + 30},90%,45%)`, 'stop-opacity': 0.9 }));
    defs.append(clip, lg);
    const g = s('g', { 'clip-path': `url(#${id}c)` });
    const liq = s('rect', { class: 'liq', x: 0, width: w, y: top0 + bh * (1 - fill), height: bh * fill + 2, fill: `url(#${id}l)` });
    g.append(liq);
    svg.append(defs, s('rect', { x: w * 0.24, y: 2, width: w * 0.52, height: H * 0.11, rx: 4, fill: p.cap || `hsl(${hue},30%,30%)` }),
      s('rect', { x: w * 0.2, y: H * 0.11, width: w * 0.6, height: H * 0.08, rx: 3, fill: '#C9CEDF', opacity: 0.75 }), g,
      s('path', { d: body, fill: 'rgba(255,255,255,.06)', stroke: 'rgba(255,255,255,.35)', 'stroke-width': 1.2 }),
      s('rect', { x: w * 0.24, y: top0 + 6, width: w * 0.07, height: bh * 0.6, rx: 3, fill: '#fff', opacity: 0.22 }));
    requestAnimationFrame(() => requestAnimationFrame(() => { liq.style.transform = 'scaleY(1)'; }));
    return svg;
  }

  // --- Verlauf: table with filter, search and CSV ---------------------------
  function feed() {
    const d = state.data;
    return [
      ...d.logs.map((l) => { const p = d.peptides.find((x) => x.id === l.peptideId) || {}; return { id: l.id, at: l.at, kind: counted(p) ? 'intakeDose' : 'dose', del: true, what: pepName(l.peptideId), detail: `${counted(p) ? VNF.count(p, l.units, l.strength) : p.pen ? mgx(l.mg || 0) : `${de(l.units)} Units${l.mg ? ` = ${mgx(l.mg)}` : ''}`}${l.site ? ` · ${l.site}` : ''}${VNF.logMacros(p, l.units) ? ` · ${VNF.macroLine(VNF.logMacros(p, l.units))}` : ''}` }; }),
      ...d.metrics.map((m) => ({ id: m.id, at: m.at, kind: m.kind, what: m.kind === 'health' ? healthLabel(m.type) : kindName[m.kind] || m.kind, detail: metricText(m), del: m.kind !== 'photo' && m.kind !== 'health' })),
    ].sort((a, b) => b.at.localeCompare(a.at));
  }
  function table(rows, withDelete) {
    return h('div', { class: 'tw' }, h('table', { class: 'tbl hist' },
      h('thead', {}, h('tr', {}, h('th', {}, 'Datum'), h('th', {}, 'Art'), h('th', {}, 'Eintrag'), h('th', {}, 'Details'), withDelete ? h('th', {}, '') : null)),
      h('tbody', {}, rows.map((e) => h('tr', {},
        h('td', { class: 'mono small nowrap' }, when(e.at)),
        h('td', {}, h('span', { class: 'tag', style: `color:${kindColor[e.kind] || 'var(--text)'};border-color:${kindColor[e.kind] || 'var(--line)'}` }, kindName[e.kind] || e.kind)),
        h('td', {}, h('b', {}, e.what)),
        h('td', { class: 'wrap' }, e.detail),
        withDelete ? h('td', { class: 'nowrap' }, e.del ? h('button', { class: 'del', 'aria-label': `Eintrag vom ${when(e.at)} löschen`, onclick: async (ev) => {
          const b = ev.currentTarget;
          if (b.dataset.sure !== '1') { b.dataset.sure = '1'; b.textContent = 'Wirklich?'; return; }
          b.disabled = true;
          try { await (e.kind === 'dose' || e.kind === 'intakeDose' ? deleteDose(e.id) : removeMetric(e.id)); toast('Gelöscht'); } catch (er) { b.textContent = er.message; }
        } }, 'Löschen') : h('span', { class: 'muted small' }, 'nur App')) : null)))));
  }
  let logKind = 'all', logQuery = '';
  function viewLog() {
    const body = h('div');
    const rowsNow = () => feed().filter((e) => inRange(e.at) && (logKind === 'all' ? e.kind !== 'health' : e.kind === logKind) && (!logQuery || `${e.what} ${e.detail}`.toLowerCase().includes(logQuery.toLowerCase())));
    const draw = () => { const r = rowsNow(); count.textContent = `${r.length} Einträge`; body.replaceChildren(r.length ? table(r.slice(0, 500), true) : empty('Keine Einträge für diese Auswahl.')); };
    const count = h('span', { class: 'muted small' });
    const csv = () => {
      const q = (v) => `"${String(v).replace(/"/g, '""')}"`;
      const text = '﻿Datum;Art;Eintrag;Details\n' + rowsNow().map((e) => [when(e.at), kindName[e.kind] || e.kind, e.what, e.detail].map(q).join(';')).join('\n');
      const a = h('a', { href: URL.createObjectURL(new Blob([text], { type: 'text/csv;charset=utf-8' })), download: `vialnote-verlauf-${dayKey(new Date())}.csv` });
      document.body.append(a); a.click(); a.remove();
    };
    const kinds = ['all', 'dose', ...(state.data.peptides.some(counted) ? ['intakeDose'] : []), 'weight', 'bp', 'mood', 'note', 'symptom', 'measure', 'intake', 'workout', 'health'];
    const chips = h('div', { class: 'chips', role: 'group', 'aria-label': 'Art filtern' }, kinds.map((k) => h('button', { type: 'button', class: 'chip', 'aria-pressed': logKind === k ? 'true' : 'false', onclick: (ev) => {
      logKind = k; chips.querySelectorAll('.chip').forEach((b) => b.setAttribute('aria-pressed', 'false')); ev.currentTarget.setAttribute('aria-pressed', 'true'); draw();
    } }, k === 'all' ? 'Alle' : kindName[k])));
    const search = h('input', { class: 'inp sm', type: 'search', placeholder: 'Suchen …', 'aria-label': 'Einträge durchsuchen', value: logQuery, oninput: (e) => { logQuery = e.target.value; draw(); } });
    draw();
    return h('div', {},
      top('Alles an einem Ort', 'Verlauf', rangeSwitch(), h('button', { class: 'ghost', onclick: csv }, 'Als CSV laden'), h('button', { class: 'ghost', onclick: () => openAdd() }, '+ Körperwert'), h('button', { class: 'grad sm', onclick: () => openDose() }, '+ Eintrag')),
      h('div', { class: 'grid' }, card('c12', null, null, h('div', { class: 'row between', style: 'flex-wrap:wrap;gap:12px;margin-bottom:6px' }, chips, h('div', { class: 'row' }, count, search)), body)));
  }

  // --- Konto ----------------------------------------------------------------
  function viewAcct() {
    const st = state.updatedAt ? new Date(state.updatedAt).toLocaleString('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : 'noch nie';
    const d = state.data;
    return h('div', {},
      top('Einstellungen', 'Konto'),
      h('div', { class: 'grid' },
        card('c6', 'Dein Konto', null, h('div', { class: 'row', style: 'gap:14px' }, orb(44), h('div', { style: 'min-width:0' }, h('b', { style: 'overflow-wrap:anywhere' }, email), h('div', { class: 'muted small' }, `Zuletzt abgeglichen: ${st}`))),
          h('div', { class: 'row', style: 'margin-top:16px;gap:10px;flex-wrap:wrap' }, h('button', { class: 'ghost', onclick: () => load().catch(() => {}) }, 'Neu laden'), h('button', { class: 'ghost', onclick: signOut }, 'Abmelden'))),
        card('c6', 'Dein Paket', null, h('div', { class: 'kv mono' }, planLabel()[0]), h('p', { class: 'muted', style: 'margin:6px 0 0;line-height:1.6' }, planLabel()[1])),
        card('c6', 'Deine Daten', null, h('div', { class: 'stats' },
          h('div', {}, h('b', {}, String(d.logs.length)), h('span', {}, 'Injektionen')), h('div', {}, h('b', {}, String(d.metrics.length)), h('span', {}, 'Körperwerte & Notizen')), h('div', {}, h('b', {}, String(d.peptides.length)), h('span', {}, 'Vials')))),
        card('c6', 'Bericht für dich oder deine Ärztin', null, h('p', { class: 'muted', style: 'margin:0 0 12px' }, 'Alle Einträge als Bericht. Im Druckfenster kannst du „Als PDF speichern“ wählen.'),
          h('div', { class: 'row', style: 'flex-wrap:wrap' }, h('button', { class: 'ghost', onclick: () => printReport(30) }, 'Bericht 30 Tage'), h('button', { class: 'ghost', onclick: () => printReport(90) }, 'Bericht 90 Tage'))),
        card('c6', 'Erinnerungen', 'gelten für die App auf deinem Handy', reminderCard()),
        card('c6', 'Nächste Termine', '7 Tage', upcoming()),
        card('c6', 'Farbthema', 'für diese Seite in diesem Browser', h('div', { class: 'themes', role: 'radiogroup', 'aria-label': 'Farbthema' }, THEMES.map(([k, name, a, b]) => {
          const on = (document.documentElement.getAttribute('data-theme') || '') === k;
          return h('button', { type: 'button', role: 'radio', 'aria-checked': on ? 'true' : 'false', class: 'theme', onclick: () => { setTheme(k); render(true); } }, h('i', { style: `background:linear-gradient(135deg,${a} 50%,${b} 50%)` }), h('span', {}, name));
        }))),
        card('c6', 'Währung', 'für Preise und Kosten', h('div', { class: 'seg', role: 'group', 'aria-label': 'Währung' }, Object.keys(SYM).map((k) => h('button', { type: 'button', 'aria-pressed': cur() === k ? 'true' : 'false', onclick: () => change((x) => ({ ...x, settings: { ...(x.settings || {}), currency: k } })) }, k)))),
        card('c6', 'So hängt es zusammen', null, h('p', { class: 'muted', style: 'margin:0;line-height:1.6' }, 'Was du hier einträgst oder änderst, holt sich die App beim nächsten Öffnen. Werte aus Apple Health oder Health Connect siehst du unter „Körperwerte“, wenn du sie in der App eingeschaltet hast. Fotos sind nur im Konto, wenn du sie hier hochlädst oder in der App das Sichern einschaltest. Passwort und Konto-Löschung findest du in der App unter Einstellungen → Konto.'))));
  }

  function reminderCard() {
    const set = state.data.settings || {};
    const sw = (k, label, sub, dflt) => {
      const on = dflt ? set[k] !== false : !!set[k];
      return h('label', { class: 'swrow' }, h('div', {}, h('b', {}, label), h('div', { class: 'muted small' }, sub)),
        h('input', { type: 'checkbox', role: 'switch', checked: on ? true : null, onchange: (e) => change((x) => ({ ...x, settings: { ...(x.settings || {}), [k]: e.target.checked } })) }));
    };
    const perm = typeof Notification === 'undefined' ? 'none' : Notification.permission;
    return h('div', {},
      sw('reminders', 'Zu jedem geplanten Eintrag', 'Zur Uhrzeit aus deinem Plan', true),
      sw('overdue', 'Wenn ein Eintrag überfällig ist', 'Eine Stunde nach der geplanten Zeit', true),
      sw('discreet', 'Unauffällige Mitteilungen', 'Ohne Peptidnamen und Mengen', false),
      sw('reorder', 'Rechtzeitig nachbestellen', 'Wenn der Vorrat bald nicht mehr reicht', true),
      h('div', { class: 'row', style: 'margin-top:12px;gap:10px;flex-wrap:wrap' },
        perm === 'granted' ? h('span', { class: 'muted small' }, '✓ Dieser Browser erinnert dich auch, solange die Seite offen ist.')
          : perm === 'default' ? h('button', { type: 'button', class: 'ghost sm', onclick: () => Notification.requestPermission().then(() => { webReminders(); render(true); }) }, 'Auch im Browser erinnern')
          : h('span', { class: 'muted small' }, perm === 'denied' ? 'Browser-Mitteilungen sind für diese Seite blockiert.' : '')));
  }
  function upcoming() {
    const rows = [];
    for (let i = 0; i < 7; i++) {
      const day = startOfDay(Date.now()); day.setDate(day.getDate() + i);
      const key = dayKey(day);
      for (const { sc, p, log } of plannedFor(day)) {
        rows.push(h('div', { class: 'wrow' }, h('span', { class: 'mono small muted' }, `${i === 0 ? 'Heute' : i === 1 ? 'Morgen' : day.toLocaleDateString('de-DE', { weekday: 'short', day: '2-digit', month: '2-digit' })} ${sc.time}`),
          h('div', {}, h('b', {}, p.name), h('div', { class: 'muted small' }, log ? '✓ eingetragen' : doseText(p, sc.units)))));
      }
    }
    return rows.length ? h('div', {}, rows.slice(0, 14)) : empty('Kein Plan in den nächsten 7 Tagen.');
  }
  // Browser reminders for today's open doses while this page is open (the phone app has its own).
  let remTimers = [];
  function webReminders() {
    remTimers.forEach(clearTimeout); remTimers = [];
    if (!state || typeof Notification === 'undefined' || Notification.permission !== 'granted') return;
    const set = state.data.settings || {}, now = Date.now(), key = dayKey(new Date());
    if (set.reminders === false) return;
    for (const { sc, p, log } of plannedFor(new Date())) {
      const at = startOfDay(now).getTime() + mins(sc.time) * 60000;
      if (at <= now || log) continue;
      remTimers.push(setTimeout(() => new Notification(set.discreet ? 'Vialnote' : `${p.name} · ${sc.time}`, { body: set.discreet ? 'Erinnerung zu deinem Plan' : `Eintrag fällig: ${doseText(p, sc.units)}`, tag: sc.id }), at - now));
    }
  }

  // --- stock logic (same rules as the app's logic.ts) ----------------------------
  const r3 = (n) => Math.round(n * 1000) / 1000;
  const num = (v) => Number(String(v).trim().replace(',', '.'));
  function consume(p, mg) {
    let cur = p.currentLeft - mg, per = p.mgPerVial, next;
    const stock = (p.stock || []).map((g) => ({ ...g }));
    while (cur < 0 && (next = stock.find((g) => g.count > 0))) { next.count -= 1; per = next.mg; cur += next.mg; }
    return { ...p, mgPerVial: per, ...(counted(p) && { waterMl: per / 100 }), currentLeft: Math.max(0, r3(cur)), stock: stock.filter((g) => g.count > 0) };
  }
  const addVials = (stock, mg, count) => { const i = stock.findIndex((g) => g.mg === mg); return i < 0 ? [{ mg, count }, ...stock] : stock.map((g, j) => (j === i ? { ...g, count: g.count + count } : g)); };
  function restore(p, mg) {
    let cur = p.currentLeft + mg, stock = p.stock || [];
    while (cur > p.mgPerVial && p.mgPerVial > 0) { stock = addVials(stock, p.mgPerVial, 1); cur -= p.mgPerVial; }
    return { ...p, currentLeft: r3(cur), stock };
  }
  /** Everything on hand per peptide: open vial (mixed when), unmixed vials, batch, expiry. */
  function vorratCard(d) {
    const add = h('button', { class: 'grad sm', onclick: () => openStock() }, '+ Vorrat eintragen');
    return card('c12', 'Vorrat', add, h('div', { class: 'vorrat' }, inUse(d).map((p) => {
      const e = expiryNote(p), batch = [p.lot && `Charge ${p.lot}`, p.vendor, p.purity && `${de(p.purity)} %${p.lab ? ` (${p.lab})` : ''}`, !p.purity && p.lab].filter(Boolean).join(' · ');
      return h('div', { class: 'vr' },
        h('div', { class: 'row' }, h('span', { class: 'dot', style: `background:${hsl(p.hue || 200)}` }), h('b', {}, p.name), h('span', { class: 'muted small', style: 'margin-left:auto' }, `${stockCount(p)} ${p.pen ? 'im Lager' : 'ungemischt'}`)),
        h('div', { class: 'kv' }, h('span', { class: 'muted' }, wraps(p).open), h('span', { class: 'mono' }, `noch ${de(p.currentLeft)} von ${cont(p, p.mgPerVial)}`)),
        !p.pen && p.mixedAt ? h('div', { class: 'muted small' }, `Gemischt am ${fmtDe(p.mixedAt)}`) : null,
        h('div', { class: 'kv' }, h('span', { class: 'muted' }, p.pen ? wraps(p).stock : 'Ungemischt'), h('span', { class: 'mono' }, (p.stock || []).length ? p.stock.map((g) => `${g.count} × ${cont(p, g.mg)}`).join(', ') : 'keine')),
        p.addedAt || p.boughtAt ? h('div', { class: 'muted small' }, [p.addedAt && `Angelegt am ${fmtDe(p.addedAt)}`, p.boughtAt && `gekauft am ${fmtDe(p.boughtAt)}`].filter(Boolean).join(' · ')) : null,
        batch ? h('div', { class: 'muted small' }, batch) : null,
        e ? h('div', { class: 'small', style: e.warn ? 'color:var(--warn);font-weight:600' : 'color:var(--muted)' }, e.text) : null,
        p.reportUrl && /^https?:\/\//.test(p.reportUrl) ? h('a', { class: 'small', href: p.reportUrl, target: '_blank', rel: 'noopener noreferrer' }, 'Prüfbericht öffnen ↗') : null,
        h('div', { class: 'acts' }, h('button', { class: 'ghost sm0', onclick: () => openStock(p) }, wraps(p).add), h('button', { class: 'ghost sm0', onclick: () => openVial(p) }, 'Charge & Prüfbericht')));
    })));
  }
  /** Add unopened vials to a peptide's stock; a new peptide goes to "Neues Vial". */
  function openStock(pre) {
    if (wall()) return;
    const d = state.data;
    const list = inUse(d);
    let p = pre || list[0];
    if (!p) return openVial();
    const sel = h('select', { class: 'inp', 'aria-label': 'Wofür' }, list.map((x) => h('option', { value: x.id, selected: x.id === p.id ? true : null }, x.name)));
    const mg = field(`${counted(p) ? counted(p).unit : 'mg'} pro Stück`, { value: val(p.mgPerVial), inputmode: 'decimal' }), n = field('Anzahl', { value: 1, inputmode: 'numeric' });
    sel.onchange = () => { p = d.peptides.find((x) => x.id === sel.value); mg.inp.value = val(p.mgPerVial); mg.lbl.textContent = `${counted(p) ? counted(p).unit : 'mg'} pro ${wraps(p).one}`; };
    modal('Vorrat eintragen', h('div', {},
      pre ? h('p', { style: 'margin:0 0 12px' }, h('b', {}, p.name)) : h('label', { class: 'fld' }, h('span', { class: 'lbl' }, 'Wofür?'), sel),
      h('div', { class: 'fields' }, mg.el, n.el),
      pre ? null : h('button', { type: 'button', class: 'ghost sm', onclick: () => openVial() }, '+ Etwas Neues anlegen'),
      h('p', { class: 'muted small' }, 'Charge, Ablaufdatum und Prüfbericht trägst du unter „Charge & Prüfbericht“ ein.')),
    async () => {
      const m = num(mg.inp.value), c = Math.round(num(n.inp.value));
      if (!(m > 0)) return 'Bitte den Inhalt pro Stück eintragen.';
      if (!(c >= 1 && c <= 500)) return 'Bitte eine Anzahl von 1 bis 500 eintragen.';
      await addStock(p.id, m, c);
      toast(`${c} × ${cont(p, m)} ${p.name} im Vorrat`);
    }, { save: 'Hinzufügen' });
  }

  function waterAfter(w, before, after) { if (!w || before.pen) return w; const opened = stockCount(before) - stockCount(after); return opened ? { ...w, ml: Math.max(0, r3(w.ml - opened * before.waterMl)) } : w; }
  const forget = (d, ids) => [...(d.deleted || []), ...ids].slice(-2000);
  const clean = (o) => JSON.parse(JSON.stringify(o)); // drops undefined fields

  function logDose(pid, units, at, site, scheduleId, pt) {
    const id = uid();
    return change((d) => {
      const before = d.peptides.find((p) => p.id === pid);
      if (!before) throw new Error('Vial nicht gefunden.');
      const mg = r3(units * mgPerUnit(before));
      let after = consume(before, mg);
      if (stockCount(after) < stockCount(before)) after = { ...after, mixedAt: dayKey(new Date(at)) }; // a stock vial was opened
      const log = clean({ id, peptideId: pid, scheduleId, units: r3(units), mg, site: site || undefined, pt: pt || undefined, at, strength: counted(before) ? before.strength : undefined });
      return { ...d, peptides: d.peptides.map((p) => (p.id === pid ? after : p)), logs: [...d.logs, log], water: waterAfter(d.water, before, after) };
    });
  }
  /** Remove an injection and give its mg back to the stock. */
  function deleteDose(id) {
    return change((d) => {
      const log = d.logs.find((l) => l.id === id);
      if (!log) return d;
      const before = d.peptides.find((p) => p.id === log.peptideId), after = before && restore(before, log.mg);
      return { ...d, peptides: d.peptides.map((p) => (after && p.id === after.id ? after : p)), logs: d.logs.filter((l) => l.id !== id), deleted: forget(d, [id]), water: before && after ? waterAfter(d.water, before, after) : d.water };
    });
  }
  function savePeptide(p, schedules) {
    return change((d) => {
      const isNew = !d.peptides.some((x) => x.id === p.id), today = dayKey(new Date());
      if (isNew) p = clean({ ...p, addedAt: p.addedAt || today, mixedAt: p.mixedAt || (p.pen ? undefined : today) });
      return {
        ...d,
        // a new vial was just mixed: its water comes out of the water stock
        water: d.water && isNew && !p.pen ? { ...d.water, ml: Math.max(0, r3(d.water.ml - p.waterMl)) } : d.water,
        peptides: isNew ? [...d.peptides, p] : d.peptides.map((x) => (x.id === p.id ? p : x)),
        schedules: [...d.schedules.filter((x) => x.peptideId !== p.id), ...schedules],
        deleted: forget(d, d.schedules.filter((x) => x.peptideId === p.id && !schedules.some((y) => y.id === x.id)).map((x) => x.id)),
      };
    });
  }
  function addStock(id, mg, count) {
    return change((d) => ({ ...d, peptides: d.peptides.map((p) => (p.id !== id ? p : { ...p, stock: (p.stock || []).some((g) => g.mg === mg) ? p.stock.map((g) => (g.mg === mg ? { ...g, count: g.count + count } : g)) : [{ mg, count }, ...(p.stock || [])] })) }));
  }
  function deletePeptide(id) {
    return change((d) => {
      const ids = [id, ...d.schedules.filter((x) => x.peptideId === id).map((x) => x.id), ...d.logs.filter((l) => l.peptideId === id).map((l) => l.id)];
      return { ...d, peptides: d.peptides.filter((p) => p.id !== id), schedules: d.schedules.filter((x) => x.peptideId !== id), logs: d.logs.filter((l) => l.peptideId !== id), deleted: forget(d, ids) };
    });
  }
  const waterPerDay = (d) => d.peptides.reduce((n, p) => n + (p.mgPerVial > 0 && !p.pen ? (dailyUse(p, d.schedules) / p.mgPerVial) * p.waterMl : 0), 0);

  // --- small UI pieces ------------------------------------------------------------
  function toast(text) {
    const t = h('div', { class: 'toast', role: 'status' }, h('span', { class: 'tick' }, '✓'), text);
    document.body.append(t);
    setTimeout(() => t.classList.add('out'), 2200); setTimeout(() => t.remove(), 2700);
  }
  /** Dialog with a save button; onSave returns a text to show it as an error. */
  function modal(title, body, onSave, opts = {}) {
    if (locked && onSave) { onSave = null; body = h('div', {}, h('fieldset', { class: 'ro', disabled: true }, body), proHint()); } // nur ansehen
    const err = h('div', { class: 'err', role: 'alert' });
    const esc = (e) => { if (e.key === 'Escape') close(); };
    const close = () => { sheet.replaceChildren(); document.removeEventListener('keydown', esc); };
    document.addEventListener('keydown', esc);
    const btn = onSave ? h('button', { class: 'grad', type: 'button', onclick: async () => {
      err.textContent = ''; btn.disabled = true;
      try { const m = await onSave(); if (typeof m === 'string') err.textContent = m; else document.removeEventListener('keydown', esc); } catch (e) { err.textContent = e.message; }
      btn.disabled = false;
    } }, opts.save || 'Speichern') : null;
    sheet.replaceChildren(h('div', { class: 'veil', onclick: (e) => e.target === e.currentTarget && close() },
      h('div', { class: 'panel' + (opts.wide ? ' wide' : ''), role: 'dialog', 'aria-modal': 'true', 'aria-label': title },
        h('div', { class: 'row between', style: 'margin-bottom:14px' }, h('div', { class: 'h1', style: 'font-size:20px' }, title), h('button', { class: 'ghost', onclick: close }, 'Schließen')),
        body, btn, opts.after || null, err)));
    const first = body.querySelector('input:not([disabled]),select,textarea'); if (first) setTimeout(() => first.focus());
    return { close, err };
  }
  const field = (label, attrs = {}) => { const lbl = h('span', { class: 'lbl' }, label), inp = h(attrs.tag || 'input', Object.assign({ class: 'inp', 'aria-label': label }, attrs, { tag: null })); return { el: h('label', {}, lbl, inp), lbl, inp }; };
  const val = (v) => (v == null || v === '' ? '' : String(v).replace('.', ','));

  /** Insulin syringe (U-100) that draws up to the given units, with bubbles; like the app. */
  let syrN = 0;
  function syringe(max) {
    const W = 470, H = 78, x0 = 64, len = 330, y = 18, bh = 34, id = 'syr' + ++syrN;
    const svg = s('svg', { viewBox: `0 0 ${W} ${H}`, class: 'syr', 'aria-hidden': 'true' });
    svg.style.maxWidth = `${{ 30: 300, 50: 400 }[max] || 520}px`; // smaller syringes drawn shorter
    const defs = s('defs'), cp = s('clipPath', { id: id + 'c' }), lg = s('linearGradient', { id: id + 'l', x1: 0, y1: 0, x2: 0, y2: 1 });
    cp.append(s('rect', { x: x0, y, width: len, height: bh, rx: 5 }));
    lg.append(s('stop', { offset: 0, 'stop-color': '#9DE8FF' }), s('stop', { offset: 1, 'stop-color': '#22D3EE' }));
    defs.append(cp, lg);
    const liq = s('rect', { x: x0, y, width: len, height: bh, fill: `url(#${id}l)`, opacity: 0.85, class: 'syr-liq' });
    const bubbles = s('g', { 'clip-path': `url(#${id}c)` });
    const bub = [0.2, 0.5, 0.8].map((k, i) => { const c = s('circle', { cx: x0, cy: y + bh - 6, r: 2 + i, fill: '#fff', opacity: 0, class: 'bub', style: `animation-delay:${i * 0.7}s` }); bubbles.append(c); return [c, k]; });
    const step = max === 30 ? 1 : 2, label = max === 30 ? 5 : 10;
    const ticks = s('g', {});
    for (let u = 0; u <= max; u += step) {
      const x = x0 + (u / max) * len, big = u % label === 0;
      ticks.append(s('line', { x1: x, x2: x, y1: y, y2: y + (big ? 12 : 6), stroke: 'rgba(255,255,255,.55)', 'stroke-width': big ? 1.4 : 0.8 }));
      if (big) ticks.append(s('text', { x, y: y + bh + 16, 'text-anchor': 'middle', class: 'ax' }, String(u)));
    }
    const plunger = s('g', { class: 'syr-pl' });
    plunger.append(s('rect', { x: x0 - 1, y: y + 2, width: 9, height: bh - 4, rx: 2, fill: '#2B3150' }), s('rect', { x: x0 + 8, y: y + bh / 2 - 3, width: len + 30, height: 6, fill: '#C9CEDF', opacity: 0.8 }), s('rect', { x: x0 + len + 36, y: y - 4, width: 8, height: bh + 8, rx: 3, fill: '#C9CEDF' }));
    svg.append(defs,
      s('line', { x1: 6, x2: x0 - 16, y1: y + bh / 2, y2: y + bh / 2, stroke: '#C9CEDF', 'stroke-width': 2 }), s('rect', { x: x0 - 16, y: y + bh / 2 - 6, width: 16, height: 12, rx: 2, fill: '#FF9F43', opacity: 0.85 }),
      liq, bubbles, plunger,
      s('rect', { x: x0, y, width: len, height: bh, rx: 5, fill: 'rgba(255,255,255,.05)', stroke: 'rgba(255,255,255,.45)', 'stroke-width': 1.4 }), ticks,
      s('rect', { x: x0 + len, y: y - 7, width: 6, height: bh + 14, rx: 2, fill: 'rgba(255,255,255,.5)' }));
    const set = (u) => {
      const f = Math.max(0, Math.min(1, (u || 0) / max));
      liq.style.transform = `scaleX(${f})`; plunger.style.transform = `translateX(${f * len}px)`;
      bub.forEach(([c, k]) => { c.setAttribute('cx', x0 + f * len * k); c.style.display = f > 0.04 ? '' : 'none'; });
    };
    set(0);
    return { el: svg, set: (u) => requestAnimationFrame(() => requestAnimationFrame(() => set(u))) };
  }

  /** Still picture of the user's syringe: the same drawing as in the dose dialog, empty. */
  const syringeIcon = (n) => { const el = syringe(n).el; el.classList.add('syr-ico'); el.style.width = `${{ 30: 190, 50: 255, 100: 340 }[n]}px`; return el; }; // smaller syringes drawn shorter
  const syrMl = { 30: '0,3 ml', 50: '0,5 ml', 100: '1 ml' };
  /** Dropdown for the user's own syringe, each option drawn as a syringe (like the app). */
  function syringePicker(value, onChange) {
    const wrap = h('div', { class: 'spick' });
    const line = (n) => [syringeIcon(n), h('span', { class: 'st' }, h('b', {}, `${n} Units`), h('span', { class: 'muted small' }, `${syrMl[n]} · U-100`))];
    const btn = h('button', { type: 'button', class: 'spbtn', 'aria-haspopup': 'listbox', 'aria-expanded': 'false', onclick: () => toggle() });
    const list = h('div', { class: 'splist', role: 'listbox', hidden: true });
    const draw = () => {
      btn.replaceChildren(...line(value), h('span', { class: 'chev', 'aria-hidden': 'true' }, '▾'));
      btn.setAttribute('aria-label', `Spritze: ${value} Units, ${syrMl[value]}. Ändern`);
      list.replaceChildren(...[30, 50, 100].map((n) => h('button', { type: 'button', role: 'option', class: 'spopt', 'aria-selected': n === value ? 'true' : 'false', onclick: () => { value = n; onChange(n); toggle(false); draw(); } }, ...line(n), n === value ? h('span', { class: 'chk' }, '✓') : null)));
    };
    const toggle = (open = list.hidden) => { list.hidden = !open; btn.setAttribute('aria-expanded', String(open)); wrap.classList.toggle('open', open); };
    draw();
    wrap.append(btn, list);
    return wrap;
  }

  // --- Injektion eintragen ------------------------------------------------------
  const sites = ['Bauch links', 'Bauch rechts', 'Oberschenkel links', 'Oberschenkel rechts', 'Oberarm links', 'Oberarm rechts', 'Gesäß links', 'Gesäß rechts'];
  const localInput = (t) => { const d = new Date(t); return `${dayKey(d)}T${pad(d.getHours())}:${pad(d.getMinutes())}`; };
  function openDose(pre = {}) {
    if (wall()) return;
    const d = state.data;
    const list = inUse(d);
    if (!list.length) return modal('Injektion eintragen', h('p', { class: 'muted', style: 'margin:0 0 14px' }, 'Leg zuerst ein Vial an.'), () => openVial(), { save: '+ Neues Vial' });
    let p = list.find((x) => x.id === pre.peptideId) || list[0];
    const sel = h('select', { class: 'inp', 'aria-label': 'Vial' }, list.map((x) => h('option', { value: x.id, selected: x.id === p.id ? true : null }, x.name)));
    const amt = field('Units', { inputmode: 'decimal' });
    const at = field('Zeitpunkt', { type: 'datetime-local', value: localInput(Date.now()) });
    const site = field('Stelle (optional)', { list: 'vn-sites', placeholder: 'z. B. Bauch links' });
    let pt = null;
    const fig = bodyBox({ pick: true, height: 320, onPick: (p, name) => { pt = p; site.inp.value = name; }, onSex: () => { if (pt) { pt = null; site.inp.value = ''; } } });
    site.inp.addEventListener('input', () => { pt = null; });
    const body = h('div', {}, site.el, h('div', { class: 'muted small', style: 'margin:10px 0 6px' }, 'Oder klick die Stelle am Körper an:'), fig.el);
    const out = h('div', { class: 'mono conv' }), info = h('div', { class: 'muted small' }), syrBox = h('div', { class: 'syrbox' });
    let syr = null;
    const units = () => { const v = num(amt.inp.value); return !(v > 0) ? 0 : p.pen ? v / (mgPerUnit(p) || 1) : v; };
    const upd = () => {
      const u = units(), max = p.syringe || 100, k = counted(p);
      if (k) syrBox.replaceChildren(VNF.amount(p.form, u, p.hue));
      out.textContent = u > 0 ? (k ? VNF.strengthText(p.strength, u) || ' ' : p.form === 'solution' ? `= ${de(u / 100, 3)} ml` : p.pen ? `= ${mgx(u * mgPerUnit(p))}` : `${de(u)} Units = ${de(u / 100, 3)} ml = ${mgx(u * mgPerUnit(p))}`) : ' ';
      out.style.color = !p.pen && u > max ? 'var(--warn)' : '';
      if (syr) syr.set(u);
    };
    const setP = () => {
      const k = counted(p);
      body.hidden = !!k;
      amt.lbl.textContent = k ? `Menge (${k.unit})` : p.pen ? 'Menge (mg)' : `Units auf der Spritze (${p.syringe || 100}er)`;
      info.textContent = `${wraps(p).open}: noch ${de(p.currentLeft)} von ${cont(p, p.mgPerVial)}${stockCount(p) ? ` · ${stockCount(p)} im Lager` : ''}`;
      syr = p.pen ? null : syringe(p.syringe || 100);
      syrBox.replaceChildren(...(syr ? [syr.el] : []));
      if (pre.units && pre.peptideId === p.id) amt.inp.value = val(p.pen ? r3(pre.units * mgPerUnit(p)) : pre.units);
      upd();
    };
    sel.onchange = () => { p = d.peptides.find((x) => x.id === sel.value); amt.inp.value = ''; setP(); };
    amt.inp.oninput = upd;
    setP();
    modal(list.some(counted) ? 'Eintragen' : 'Injektion eintragen', h('div', {}, h('datalist', { id: 'vn-sites' }, sites.map((x) => h('option', { value: x }))),
      list.length > 1 ? h('label', {}, h('span', { class: 'lbl' }, list.some(counted) ? 'Präparat' : 'Vial'), sel) : h('div', { class: 'h2' }, p.name),
      h('div', { style: 'margin:8px 0 12px' }, info),
      h('div', { class: 'fields' }, amt.el, at.el), syrBox, out, body),
    async () => {
      const u = units(), max = p.syringe || 100;
      if (!(u > 0)) return counted(p) ? 'Bitte die Menge eintragen.' : p.pen ? 'Bitte die Menge in mg eintragen.' : 'Bitte die Units eintragen.';
      if (!p.pen && u > max) return `Mehr als deine Spritze fasst (${max} Units).`;
      const t = new Date(at.inp.value);
      if (isNaN(t)) return 'Bitte Datum und Uhrzeit eintragen.';
      if (t - Date.now() > 36e5) return 'Der Zeitpunkt liegt in der Zukunft.';
      const sc = pre.scheduleId || VNZ.planFor(state.data, p.id, t);
      await logDose(p.id, u, t.toISOString(), counted(p) ? '' : site.inp.value.trim(), sc, counted(p) ? null : pt);
      toast(`${p.name} eingetragen`);
    }, { save: 'Eintragen' });
  }
  const mins = (t) => +t.slice(0, 2) * 60 + +t.slice(3, 5);
  async function tick(x) {
    if (wall()) return;
    try { await logDose(x.p.id, x.sc.units, new Date().toISOString(), '', x.sc.id); toast(`${x.p.name} abgehakt`); } catch (e) { toast(e.message); }
  }

  // --- Vial anlegen / bearbeiten ------------------------------------------------
  const knownNames = () => Object.values((window.VN || {}).groups || {}).flat();
  function openVial(orig) {
    if (!orig && wall()) return;
    const d = state.data, isNew = !orig, mix = !!(orig && (orig.parts || []).length);
    const p = orig ? clean(orig) : { id: uid(), name: '', mgPerVial: 0, waterMl: 0, syringe: 100, stock: [], currentLeft: 0, reorderDays: 7, hue: Math.floor(Math.random() * 360) };
    let form = p.form || (p.pen ? 'pen' : 'vial'), kind = p.kind || '', pen = !!p.pen, syr = p.syringe || 100, st = { n: val((p.strength || {}).n || ''), unit: (p.strength || {}).unit || 'mg' };
    const used = d.logs.some((l) => l.peptideId === p.id), k0 = () => counted({ form }), real = () => (form === 'vial' || form === 'pen' ? undefined : form);
    const name = field('Name', { value: p.name, list: 'vn-names', placeholder: 'z. B. BPC-157', autocomplete: 'off' });
    const mg = field('', { value: val((p.form === 'solution' ? r3(p.mgPerVial / p.waterMl) : p.mgPerVial) || ''), inputmode: 'decimal', disabled: mix ? true : null });
    const ml = field('', { value: val(p.waterMl || ''), inputmode: 'decimal' });
    const left = field('', { value: isNew ? '' : val(p.currentLeft), inputmode: 'decimal', placeholder: 'leer = voll' });
    const re = field('Warnen ab … Tagen Vorrat', { value: p.reorderDays, inputmode: 'numeric' });
    const price = field(`Preis pro Stück (${cur()}, optional)`, { value: val(p.price || ''), inputmode: 'decimal' });
    const lot = field('Charge / Lot', { value: p.lot || '' }), ven = field('Händler', { value: p.vendor || '' });
    const bought = field('Gekauft am', { type: 'date', value: p.boughtAt || '' }), exp = field('Läuft ab am', { type: 'date', value: p.expiresAt || '' });
    const pur = field('Reinheit (%)', { value: val(p.purity || ''), inputmode: 'decimal', placeholder: 'z. B. 99,1' }), lab = field('Prüflabor', { value: p.lab || '', placeholder: 'z. B. Janoshik' });
    const rep = field('Link zum Prüfbericht', { value: p.reportUrl || '', type: 'url', placeholder: 'https://… (optional)' });
    const hl = h('div', { class: 'muted small hlnote' });
    const CAPS = [['Rot', '#D9363E'], ['Orange', '#F08A24'], ['Gelb', '#F2C230'], ['Grün', '#2FA35B'], ['Türkis', '#1FB5B0'], ['Blau', '#2F6FDB'], ['Lila', '#8A4FD1'], ['Pink', '#E65A9E'], ['Weiß', '#E8EAF0'], ['Grau', '#8A8F9E'], ['Schwarz', '#22252E']];
    const capSel = h('select', { class: 'inp', 'aria-label': 'Kappenfarbe' }, h('option', { value: '' }, 'keine Angabe'), CAPS.map(([n, col]) => h('option', { value: col, selected: p.cap === col ? true : null }, n)));
    const capEl = h('label', {}, h('span', { class: 'lbl' }, 'Kappenfarbe'), capSel);
    const conv = h('div', { class: 'mono conv' });
    const kindSel = h('select', { class: 'inp', 'aria-label': 'Art', onchange: (e) => { kind = e.target.value; labels(); } }, [['', 'Peptid'], ...Object.entries(VNF.KINDS)].map(([v, l]) => h('option', { value: v, selected: v === kind ? true : null }, l)));
    const stN = h('input', { class: 'inp', inputmode: 'decimal', value: st.n, placeholder: '–', 'aria-label': 'Stärke laut Packung', style: 'flex:1;min-width:0;width:0', oninput: (e) => { st.n = e.target.value; } });
    const stU = h('select', { class: 'inp', 'aria-label': 'Einheit der Stärke', style: 'width:auto', onchange: (e) => { st.unit = e.target.value; } }, VNF.UNITS.map((u) => h('option', { value: u, selected: u === st.unit ? true : null }, u)));
    const stLbl = h('span', { class: 'lbl' }), stEl = h('div', {}, stLbl, h('div', { class: 'row', style: 'gap:6px' }, stN, stU)), pic = h('div', { style: 'text-align:center;margin:4px 0 10px' });
    const syrChips = h('div', { style: 'margin-bottom:6px' });
    const kindChips = h('div', { class: 'chips', role: 'group', 'aria-label': 'Form' });
    const labels = () => {
      const k = k0(), sol = form === 'solution', w = wraps({ form: real(), pen });
      ml.el.hidden = capEl.hidden = !!k; stEl.hidden = !k || (kind === 'supplement' && !p.strength); /* sonst stünden zwei mg-Angaben nebeneinander */ nutSec.hidden = !k || (kind !== 'supplement' && !nut.length); macSec.hidden = !k || (kind !== 'supplement' && !p.macros); if (k) nutUnit.textContent = macUnit.textContent = k.unit;
      if (k) stLbl.textContent = `Stärke je ${k.per} laut Packung (optional)`;
      fill(pic, real() ? vialSvg({ form, hue: p.hue, cap: capSel.value, mgPerVial: 1, currentLeft: 0.7 }, 40) : null);
      mg.lbl.textContent = k ? `Inhalt einer Packung (${k.unit})` : sol ? 'Wirkstoff pro 1 ml (mg)' : pen ? 'mg pro Pen' : mix ? 'mg pro Vial (Mischung)' : 'mg pro Vial';
      ml.lbl.textContent = sol ? 'Inhalt des Vials (ml)' : pen ? 'ml im Pen' : 'Wasser (ml)';
      left.lbl.textContent = k || sol ? `${w.open}: noch (${k ? k.unit : 'mg'})` : pen ? 'Im angebrochenen Pen noch (mg)' : 'Im offenen Vial noch (mg)';
      kindChips.replaceChildren(...[['vial', 'Vial + Spritze'], ['pen', 'Fertigpen'], ['solution', VNF.SOLUTION], ...Object.entries(VNF.FORMS).map(([v, x]) => [v, x.name])]
        .filter(([v]) => (!mix || v === 'vial' || v === 'pen') && (!used || !!counted({ form: v }) === !!k && (!k || v === form))) // mit Einträgen bleibt die Zählweise
        .map(([v, l]) => h('button', { type: 'button', class: 'chip', 'aria-pressed': form === v ? 'true' : 'false', onclick: () => {
          const means = (f) => (counted({ form: f }) ? counted({ form: f }).unit : f === 'solution' ? f : 'mg');
          if (v !== form) plans.forEach((x) => (x.amount = ''));
          if (means(v) !== means(form)) { mg.inp.value = ml.inp.value = left.inp.value = ''; stock = []; } // aus 30 Tabletten werden keine 30 mg
          form = v; pen = v !== 'vial'; labels(); drawStock(); drawPlans();
        } }, l)));
      syrChips.hidden = pen;
      if (!syrChips.firstChild) syrChips.append(h('span', { class: 'lbl' }, 'Deine Spritze'), syringePicker(syr, (n) => (syr = n)));
      const per = num(ml.inp.value) > 0 ? num(mg.inp.value) / (num(ml.inp.value) * 100) : 0;
      conv.textContent = sol && per > 0 ? `Aus deinen Angaben: ${de(num(mg.inp.value) * num(ml.inp.value))} mg im Vial` : per > 0 && !pen ? `Aus deinen Angaben: 10 Units = ${mgx(10 * per)}` : ' ';
      const known = (window.VN || {}).k || {}, info = known[name.inp.value.trim()];
      hl.textContent = !k && info && info.hl ? `Halbwertszeit für die Kurve: ${fmtHL(info.hl.h)} (${window.VN.srcLabel[info.hl.src]})` : '';
    };
    name.inp.oninput = labels; mg.inp.oninput = labels; ml.inp.oninput = labels;
    // stock rows
    let stock = (p.stock || []).map((g) => ({ mg: g.mg, count: g.count }));
    const stockBox = h('div');
    const drawStock = () => fill(stockBox, 
      ...stock.map((g, i) => h('div', { class: 'srow' },
        h('input', { class: 'inp', inputmode: 'numeric', value: g.count, 'aria-label': 'Anzahl', oninput: (e) => (g.count = e.target.value) }), h('span', { class: 'muted' }, `${wraps({ form: real(), pen }).many} à`),
        h('input', { class: 'inp', inputmode: 'decimal', value: val(g.mg), 'aria-label': 'Inhalt je Stück', oninput: (e) => (g.mg = e.target.value) }), h('span', { class: 'muted' }, k0() ? k0().unit : 'mg'),
        h('button', { type: 'button', class: 'x', 'aria-label': 'Zeile entfernen', onclick: () => { stock.splice(i, 1); drawStock(); } }, '×'))),
      h('button', { type: 'button', class: 'ghost sm', onclick: () => { stock.push({ count: 1, mg: num(mg.inp.value) || '' }); drawStock(); } }, '+ Ungeöffnete ins Lager'));
    drawStock();
    // Kalorien und Eiweiß laut Packung: leer = steht nicht drauf, 0 ist ein Wert
    const macIn = Object.fromEntries([['per', 'Die Werte gelten für'], ...VNF.MACROS].map(([key, label]) => [key, h('input', { class: 'inp', inputmode: 'decimal', maxlength: 7, placeholder: '–', 'aria-label': key === 'per' ? 'Kalorien und Eiweiß gelten für' : label, value: (p.macros || {})[key] == null ? '' : val(p.macros[key]) })]));
    macIn.per.style.cssText = 'width:90px;flex:none';
    const macUnit = h('b'), macSec = h('div', {}, h('div', { class: 'sec' }, 'Kalorien und Eiweiß laut Packung (optional)'),
      h('p', { class: 'muted small', style: 'margin:0 0 10px' }, 'Für Shakes, Riegel und Drinks. Jede Einnahme geht dann vom Vorrat ab und zählt zugleich bei Eiweiß und Kalorien. Trag sie nicht zusätzlich als Essen ein.'),
      h('span', { class: 'lbl' }, 'Die Werte gelten für'), h('div', { class: 'row', style: 'gap:8px;margin-bottom:6px' }, macIn.per, macUnit),
      h('div', { class: 'muted small', style: 'margin-bottom:10px' }, 'Wie in der Nährwerttabelle auf der Packung, zum Beispiel je Portion oder je 100 g.'),
      h('div', { class: 'fields' }, VNF.MACROS.map(([key, label]) => h('label', {}, h('span', { class: 'lbl' }, label), macIn[key]))));
    // Nährwerte laut Packung
    let nut = ((p.nutrients || {}).list || []).map((x) => ({ n: x.n, v: val(x.v), u: x.u }));
    // „1.000“ und „1.234,5“ vom Etikett sind Tausender, „1.5“ bleibt 1,5
    const nutNum = (v) => { const t = String(v).replace(/\s/g, ''); return num(/^[1-9]\d{0,2}(\.\d{3})+(,\d+)?$/.test(t) ? t.replace(/\./g, '') : t); };
    const nutPer = h('input', { class: 'inp', style: 'width:90px;flex:none', value: val((p.nutrients || {}).per || ''), inputmode: 'decimal', 'aria-label': 'Die Werte gelten für', oninput: () => nutMark() }), nutUnit = h('b'), nutHint = h('div', { class: 'small', style: 'color:var(--warn);margin-top:6px' }, 'Bitte selbst eintragen.'), nutMark = () => { nutHint.hidden = num(nutPer.value) > 0; nutPer.style.borderColor = nutHint.hidden ? '' : 'var(--warn)'; }, nutBox = h('div'), nutSec = h('div', {}, h('div', { class: 'sec' }, 'Nährwerte laut Packung (optional)'), nutBox);
    const drawNut = () => fill(nutBox,
      h('datalist', { id: 'vn-nutrients' }, VNF.NUTRIENTS.map((n) => h('option', { value: n }))),
      nut.length ? h('div', { style: 'margin-bottom:14px' }, h('span', { class: 'lbl' }, 'Die Werte gelten für'), h('div', { class: 'row', style: 'gap:8px' }, nutPer, nutUnit), nutHint, h('div', { class: 'muted small', style: 'margin-top:6px' }, 'Steht über der Tabelle oder in der Fußnote, z.\u00a0B. „pro Tagesdosis (2 Kapseln)“.')) : null,
      ...nut.map((x, i) => h('div', { class: 'srow nrow' },
        h('input', { class: 'inp', value: x.n, list: 'vn-nutrients', maxlength: 60, placeholder: 'Nährstoff', autocomplete: 'off', 'aria-label': `Nährstoff ${i + 1}`, oninput: (e) => (x.n = e.target.value) }),
        h('input', { class: 'inp', inputmode: 'decimal', value: x.v, placeholder: '0', 'aria-label': `Menge Nährstoff ${i + 1}`, oninput: (e) => (x.v = e.target.value) }),
        h('select', { class: 'inp', 'aria-label': `Einheit Nährstoff ${i + 1}`, onchange: (e) => (x.u = e.target.value) }, VNF.UNITS.map((u) => h('option', { value: u, selected: u === x.u ? true : null }, u === 'mcg' ? 'µg' : u))),
        h('button', { type: 'button', class: 'x', 'aria-label': `Nährstoff ${i + 1} entfernen`, onclick: () => { nut.splice(i, 1); drawNut(); } }, '×'))),
      h('button', { type: 'button', class: 'ghost sm', onclick: () => { nut.push({ n: '', v: '', u: 'mg' }); drawNut(); nutBox.querySelectorAll('.nrow input')[nut.length * 2 - 2].focus(); } }, '+ Nährstoff'),
      h('p', { class: 'muted small', style: 'margin:8px 0 0' }, 'Aus der Tabelle auf der Packung. Daraus zählt Vialnote, wie viel du am Tag genommen hast. In der App kannst du die Tabelle auch fotografieren.'));
    drawNut(); nutMark();
    // plan rows
    let plans = d.schedules.filter((x) => x.peptideId === p.id).map((x) => ({ ...x, amount: val(p.pen ? r3(x.units * mgPerUnit(p)) : x.units), mode: x.every ? 'e' : 'w', days: [...(x.days || [])] }));
    const planBox = h('div');
    const drawPlans = () => fill(planBox, 
      ...plans.map((x, i) => h('div', { class: 'prow' },
        h('input', { class: 'inp', type: 'time', value: x.time, 'aria-label': 'Uhrzeit', oninput: (e) => (x.time = e.target.value) }),
        h('div', { class: 'row', style: 'gap:6px' }, h('input', { class: 'inp', inputmode: 'decimal', value: x.amount, 'aria-label': k0() ? `Menge (${k0().unit})` : pen ? 'Menge in mg' : 'Units', style: 'width:90px', oninput: (e) => (x.amount = e.target.value) }), h('span', { class: 'muted' }, k0() ? k0().unit : pen ? 'mg' : 'Units')),
        h('select', { class: 'inp', 'aria-label': 'Rhythmus', onchange: (e) => { x.mode = e.target.value; drawPlans(); } }, h('option', { value: 'w', selected: x.mode === 'w' ? true : null }, 'Wochentage'), h('option', { value: 'e', selected: x.mode === 'e' ? true : null }, 'Alle X Tage')),
        x.mode === 'w'
          ? h('div', { class: 'chips days' }, [1, 2, 3, 4, 5, 6, 0].map((n) => h('button', { type: 'button', class: 'chip', 'aria-pressed': x.days.includes(n) ? 'true' : 'false', onclick: (e) => { x.days = x.days.includes(n) ? x.days.filter((y) => y !== n) : [...x.days, n]; e.currentTarget.setAttribute('aria-pressed', x.days.includes(n) ? 'true' : 'false'); } }, wd[n])))
          : h('div', { class: 'row', style: 'gap:6px' }, h('span', { class: 'muted' }, 'alle'), h('input', { class: 'inp', inputmode: 'numeric', value: x.every || 2, 'aria-label': 'Abstand in Tagen', style: 'width:70px', oninput: (e) => (x.every = e.target.value) }), h('span', { class: 'muted' }, 'Tage')),
        h('label', { class: 'row', style: 'gap:6px' }, h('span', { class: 'muted' }, 'ab'), h('input', { class: 'inp', type: 'date', value: x.from || '', 'aria-label': 'Beginnt am', title: 'Beginnt am: erst ab diesem Tag in der Übersicht', oninput: (e) => (x.from = e.target.value) })),
        h('button', { type: 'button', class: 'x', 'aria-label': 'Zeit entfernen', onclick: () => { plans.splice(i, 1); drawPlans(); } }, '×'))),
      h('button', { type: 'button', class: 'ghost sm', onclick: () => { plans.push({ id: uid(), time: '08:00', amount: '', mode: 'w', days: [0, 1, 2, 3, 4, 5, 6], from: dayKey(new Date()) }); drawPlans(); } }, '+ Zeit hinzufügen'));
    drawPlans();
    labels();
    const delBtn = isNew ? null : h('button', { type: 'button', class: 'del', style: 'opacity:1;margin-top:14px', onclick: async (e) => {
      const b = e.currentTarget;
      if (b.dataset.sure !== '1') { b.dataset.sure = '1'; b.textContent = 'Wirklich löschen? Alle Einträge dazu werden auch gelöscht.'; return; }
      b.disabled = true;
      try { await deletePeptide(p.id); toast(`${p.name} gelöscht`); } catch (er) { b.textContent = er.message; }
    } }, p.form || p.kind ? 'Löschen' : 'Vial löschen');
    modal(isNew ? 'Neu anlegen' : locked ? p.name : `${p.name} bearbeiten`, h('div', {},
      h('datalist', { id: 'vn-names' }, knownNames().map((n) => h('option', { value: n }))),
      mix ? null : h('label', {}, h('span', { class: 'lbl' }, 'Art'), kindSel), h('div', { style: 'height:10px' }), kindChips, pic, name.el, hl, h('div', { class: 'fields', style: 'margin-top:12px' }, mg.el, ml.el, stEl, left.el, capEl), syrChips, conv,
      macSec, nutSec, h('div', { class: 'sec' }, 'Lager'), stockBox,
      h('div', { class: 'sec' }, 'Plan (deine eigenen Angaben, optional)'), planBox,
      h('div', { class: 'sec' }, 'Kauf, Charge & Prüfbericht'), h('div', { class: 'fields' }, re.el, price.el, lot.el, ven.el), h('div', { class: 'fields' }, bought.el, exp.el, pur.el, lab.el), rep.el,
      p.labPhoto ? h('p', { class: 'muted small' }, 'Das Foto vom Prüfbericht liegt nur auf deinem Handy.') : null,
      mix ? h('p', { class: 'muted small' }, 'Die Bestandteile einer Mischung änderst du in der App.') : null),
    async () => {
      const nm = name.inp.value.trim(), sol = form === 'solution', total = r3(num(mg.inp.value) * num(ml.inp.value)), same = p.form === 'solution' && Math.abs(total - p.mgPerVial) < 0.001 * p.waterMl, m = mix || (sol && same) ? p.mgPerVial : sol ? total : num(mg.inp.value), k = k0(), w = k ? m / 100 : num(ml.inp.value);
      if (!nm) return 'Bitte einen Namen eintragen.';
      if (!(m > 0) || m > 100000) return k ? 'Bitte den Packungsinhalt eintragen.' : 'Bitte die mg eintragen.';
      if (!k && (!(w > 0) || w > 100)) return pen ? 'Bitte die ml im Pen eintragen.' : 'Bitte die Wassermenge in ml eintragen.';
      const lv = left.inp.value.trim() === '' ? m : num(left.inp.value);
      if (!(lv >= 0) || lv > m) return k ? `In der offenen Packung können 0 bis ${k.say(m)} sein.` : `Im offenen Vial können 0 bis ${de(m)} mg sein.`;
      const rows = [];
      for (const g of stock) { const c = Math.round(num(g.count)), gm = num(g.mg); if (!c) continue; if (!(c > 0) || !(gm > 0)) return 'Bitte im Lager Anzahl und Inhalt prüfen.'; rows.push({ mg: gm, count: c }); }
      const macSet = k && !macSec.hidden ? VNF.MACROS.map((x) => x[0]).filter((x) => macIn[x].value.trim()) : [], macPer = nutNum(macIn.per.value), macV = (x) => (/^[\d.,\s]+$/.test(macIn[x].value.trim()) ? nutNum(macIn[x].value) : NaN);
      if (macSet.some((x) => !(macV(x) >= 0 && macV(x) <= 10000))) return 'Bitte bei Kalorien, Eiweiß, Kohlenhydraten und Fett nur Zahlen eintragen.';
      if (macSet.length && !(macPer > 0)) return `Bitte eintragen, für welche Menge die Nährwerte gelten (${k.unit}).`;
      if (macSet.length && (real() === 'powder' || real() === 'gel') && macSet.filter((x) => x !== 'kcal').reduce((n, x) => n + macV(x), 0) > macPer * 1.01) return 'Eiweiß, Kohlenhydrate und Fett sind zusammen mehr als die Menge, für die sie gelten. Bitte vergleiche beides mit der Packung.';
      const nl = k ? nut.filter((x) => x.n.trim() || String(x.v).trim()) : [], np1 = nutNum(nutPer.value);
      if (nl.some((x) => !x.n.trim() || !(nutNum(x.v) > 0))) return 'Bitte bei jedem Nährstoff Name und Menge eintragen.';
      if (nl.length && !(np1 > 0)) return `Bitte eintragen, für welche Menge die Nährwerte gelten (${k.unit}).`;
      const rd = Math.round(num(re.inp.value)), pv = pur.inp.value.trim(), ru = rep.inp.value.trim();
      if (pv && !(num(pv) > 0 && num(pv) <= 100)) return 'Reinheit bitte als Zahl zwischen 0 und 100 eintragen.';
      if (ru && !/^https?:\/\/\S+\.\S+$/.test(ru)) return 'Der Link zum Prüfbericht muss mit https:// beginnen.';
      const np = clean({ ...p, cap: capSel.value || undefined, name: nm, mgPerVial: m, waterMl: w, syringe: pen ? p.syringe || 100 : syr, pen: pen || undefined, form: real(), kind: kind || undefined, strength: k && num(st.n) > 0 ? { n: num(st.n), unit: st.unit } : undefined, nutrients: nl.length ? { per: np1, list: nl.map((x) => ({ n: VNF.nutrientKey(x.n), v: nutNum(x.v), u: x.u })) } : undefined, macros: macSet.length ? { per: macPer, ...Object.fromEntries(macSet.map((x) => [x, macV(x)])) } : undefined, currentLeft: r3(lv), stock: rows, reorderDays: rd >= 0 ? rd : 7,
        price: num(price.inp.value) > 0 ? num(price.inp.value) : undefined, lot: lot.inp.value.trim() || undefined, vendor: ven.inp.value.trim() || undefined,
        boughtAt: bought.inp.value || undefined, expiresAt: exp.inp.value || undefined, purity: pv ? num(pv) : undefined, lab: lab.inp.value.trim() || undefined, reportUrl: ru || undefined,
        halfLifeH: k ? undefined : p.halfLifeH || ((((window.VN || {}).k || {})[nm] || {}).hl || {}).h });
      const per = mgPerUnit(np), sch = [];
      for (const x of plans) {
        if (!/^([01]\d|2[0-3]):[0-5]\d$/.test(x.time || '')) return 'Bitte im Plan eine Uhrzeit wie 08:00 eintragen.';
        const a = num(x.amount);
        if (!(a > 0)) return k ? 'Bitte im Plan die Menge eintragen.' : pen ? 'Bitte im Plan die Menge in mg eintragen.' : 'Bitte im Plan die Units eintragen.';
        if (!pen && a > syr) return `Im Plan: mehr als deine Spritze fasst (${syr} Units).`;
        const every = x.mode === 'e' ? Math.round(num(x.every || 2)) : undefined;
        if (x.mode === 'e' && !(every >= 1 && every <= 365)) return 'Bitte im Plan alle 1 bis 365 Tage wählen.';
        if (x.mode === 'w' && !x.days.length) return 'Bitte im Plan mindestens einen Tag wählen.';
        if (x.from && !/^\d{4}-\d{2}-\d{2}$/.test(x.from)) return 'Bitte im Plan ein gültiges Beginndatum wählen.';
        const old = d.schedules.find((o) => o.id === x.id) || {}, days = every ? [] : x.days.sort(), from = x.from || (every ? dayKey(new Date()) : undefined), now = dayKey(new Date());
        // Enddatum, fester Kalender und verschobene Termine kommen aus der App und bleiben; ein neuer Rhythmus macht nur künftige Verschiebungen hinfällig
        const same = every === old.every && from === old.from && days.join() === [...(old.days || [])].sort().join();
        const moves = same || !old.moves ? old.moves : Object.fromEntries(Object.entries(old.moves).filter(([k, to]) => k < now && to <= now));
        sch.push(clean({ ...old, id: x.id || uid(), peptideId: np.id, time: x.time, units: pen ? r3(a / (per || 1)) : a, days, every, from, moves }));
      }
      await savePeptide(np, sch);
      toast(isNew ? `${nm} angelegt` : `${nm} gespeichert`);
    }, { wide: true, save: isNew ? 'Anlegen' : 'Speichern', after: delBtn });
  }

  // --- Backwasser --------------------------------------------------------------
  function openWater() {
    if (wall()) return;
    const w = state.data.water || { ml: 0, reorderDays: 7 };
    const total = field('Backwasser gesamt (ml)', { value: val(w.ml), inputmode: 'decimal' });
    const re = field('Warnen, wenn es unter … Tagen reicht', { value: w.reorderDays ?? 7, inputmode: 'numeric' });
    const sizes = w.sizes && w.sizes.length ? w.sizes : w.bottleMl ? [w.bottleMl] : [3, 10];
    modal('Backwasser', h('div', {},
      h('p', { class: 'muted', style: 'margin:0 0 12px' }, 'Neue Flasche gekauft? Einfach dazuzählen. Beim Anlegen eines Vials zieht Vialnote die Wassermenge selbst ab.'),
      h('div', { class: 'chips' }, sizes.map((n) => h('button', { type: 'button', class: 'chip', onclick: () => { total.inp.value = val(r3(num(total.inp.value || 0) + n)); } }, `+ ${de(n)} ml`))),
      h('div', { class: 'fields' }, total.el, re.el)),
    async () => {
      const t = num(total.inp.value), rd = Math.round(num(re.inp.value));
      if (!(t >= 0) || t > 10000) return 'Bitte die ml eintragen.';
      await change((d) => ({ ...d, water: clean({ ...(d.water || {}), sizes, ml: r3(t), reorderDays: rd >= 0 ? rd : 7 }) }));
      toast('Backwasser gespeichert');
    });
  }

  // --- Wissen + Halbwertszeit ----------------------------------------------------
  const fmtHL = (hh) => (hh < 1 ? `${Math.max(1, Math.round(hh * 60))} Min.` : hh < 48 ? `${de(hh, 1)} Std.` : `${de(hh / 24, 1)} Tage`);
  const statusName = { approved: 'In der EU zugelassen', abroad: 'Außerhalb der EU zugelassen', trial: 'In Studien', research: 'Forschungssubstanz', nutrient: 'Nährstoff' };
  const statusColor = { approved: 'var(--emerald)', abroad: 'var(--cyan)', trial: 'var(--kobalt)', research: 'var(--warn)', nutrient: '#B08CFF' };
  /** Knowledge for a vial name: exact entry, or the parts of a mix like "BPC-157 + TB-500". */
  function infosFor(name, parts) {
    const k = (window.VN || {}).k || {}, all = Object.keys(k);
    const inner = (name.match(/\(([^)]*\+[^)]*)\)/) || [])[1] || (name.includes(' + ') ? name : '');
    const names = parts && parts.length ? parts.map((x) => x.name) : k[name] ? [name] : inner ? inner.split('+').map((x) => x.trim()) : [name];
    return names.map((n) => (k[n] ? [n, k[n]] : (() => { const f = all.find((a) => a.startsWith(n + ' ') || a.startsWith(n)); return f ? [f, k[f]] : null; })())).filter(Boolean);
  }
  let wissenSel = '', wissenQ = '';
  function viewWissen() {
    const VN = window.VN || { groups: {}, k: {} }, d = state.data;
    const mine = d.peptides.map((p) => p.name);
    const sel = wissenSel || mine[0] || Object.keys(VN.k)[0];
    const list = h('div', { class: 'wlist' });
    const detail = h('div');
    const drawList = () => {
      const q = wissenQ.toLowerCase();
      fill(list, 
        mine.length && !q ? h('div', { class: 'sec' }, 'Deine Vials') : null,
        ...(!q ? mine : []).map((n) => item(n)),
        ...Object.entries(VN.groups).map(([g, names]) => { const f = names.filter((n) => !q || n.toLowerCase().includes(q)); return f.length ? [h('div', { class: 'sec' }, g), ...f.map((n) => item(n))] : null; }).flat());
    };
    const item = (n) => h('button', { class: 'wi2', 'aria-current': n === sel ? 'true' : null, onclick: () => { wissenSel = n; render(true); } }, n);
    drawList();
    const p = d.peptides.find((x) => x.name === sel);
    const infos = infosFor(sel, p && p.parts);
    const hl = p && p.halfLifeH ? { h: p.halfLifeH } : (infos.map((x) => x[1].hl).filter(Boolean).sort((a, b) => b.h - a.h)[0] || null);
    let curve = null;
    if (p && hl && !counted(p)) {
      const logs = d.logs.filter((l) => l.peptideId === p.id), from = Date.now() - 14 * DAY, to = Date.now() + 2 * DAY, pts = [];
      // grid plus points right at each entry and along its decay, so short half-lives still show the real peaks
      const ts = new Set();
      for (let t = from; t <= to; t += 2 * 36e5) ts.add(t);
      for (const l of logs) { const t0 = Date.parse(l.at); if (t0 < from - 10 * hl.h * 36e5) continue; ts.add(t0 - 1); for (let k = 0; k <= 8; k++) { const t = t0 + k * hl.h * 36e5 * 0.75; if (t >= from && t <= to) ts.add(t); } }
      for (const t of [...ts].sort((a, b) => a - b)) pts.push([t, logs.reduce((sum, l) => { const hh = (t - Date.parse(l.at)) / 36e5; return hh < 0 ? sum : sum + l.mg * 0.5 ** (hh / hl.h); }, 0)]);
      curve = card('c12', 'Geschätzt im Körper', 'letzte 14 Tage + 2 Tage Vorschau', logs.length ? lineChart([{ name: 'geschätzt', color: hsl(p.hue || 200), points: pts }], { from, to, unit: 'mg', min: 0, fmt: (v) => de(v, v < 0.1 ? 3 : 2), h: 220 }) : empty('Noch keine Injektionen, darum keine Kurve.'),
        h('p', { class: 'muted small', style: 'margin:10px 0 0' }, `Modell aus deinen eigenen Einträgen, Halbwertszeit ${fmtHL(hl.h)} angenommen. Keine Messung, keine Empfehlung.`));
    }
    detail.replaceChildren(h('div', { class: 'grid', style: 'margin-top:0' },
      card('c12', sel, p ? 'in deinen Vials' : null,
        infos.length ? infos.map(([n, i]) => h('div', { class: 'winfo' },
          infos.length > 1 ? h('h3', {}, n) : null,
          i.status ? h('span', { class: 'tag', style: `color:${statusColor[i.status]};border-color:${statusColor[i.status]}` }, statusName[i.status]) : null,
          i.what ? h('p', {}, i.what) : null,
          i.drug ? h('p', { class: 'muted' }, `Arzneimittel: ${i.drug}`) : null,
          i.line ? h('p', { class: 'muted' }, i.line) : null,
          i.hl ? h('p', { class: 'mono small' }, `Halbwertszeit: ${fmtHL(i.hl.h)} · ${VN.srcLabel[i.hl.src]}${i.hl.of ? ` (von ${i.hl.of})` : ''}`) : null,
          (i.links || []).length ? h('div', { class: 'row', style: 'flex-wrap:wrap;gap:8px;margin-top:8px' }, i.links.map((l) => h('a', { class: 'ghost lnk', href: l.url, target: '_blank', rel: 'noopener noreferrer' }, l.label + ' ↗'))) : null))
          : empty('Zu diesem Namen haben wir noch keine Einträge.'),
        h('p', { class: 'muted small', style: 'margin:14px 0 0' }, VN.wadaNote || '', ' ', VN.wadaUrl ? h('a', { href: VN.wadaUrl, target: '_blank', rel: 'noopener noreferrer' }, 'WADA-Liste ↗') : null)),
      curve));
    const search = h('input', { class: 'inp sm', type: 'search', placeholder: 'Peptid suchen …', 'aria-label': 'Peptid suchen', value: wissenQ, oninput: (e) => { wissenQ = e.target.value; drawList(); } });
    return h('div', {}, top('Status, Quellen, Halbwertszeit', 'Wissen'),
      h('div', { class: 'wgrid' }, h('div', { class: 'card wside' }, search, list), detail),
      h('p', { class: 'muted small', style: 'margin-top:14px' }, 'Neutraler Überblick mit Quellen. Keine Mengen, keine Anwendungshinweise.'));
  }

  // --- Rechner -------------------------------------------------------------------
  let calc = { mg: '', ml: '', size: 100, mode: 'units', unit: 'mg', v: '' };
  function viewRechner() {
    const mg = field('Peptid im Vial (mg)', { value: calc.mg, inputmode: 'decimal', placeholder: 'z. B. 10' });
    const ml = field('Wasser (ml)', { value: calc.ml, inputmode: 'decimal', placeholder: 'z. B. 2' });
    const v = field('', { value: calc.v, inputmode: 'decimal' });
    const res = h('div');
    let syr = null;
    const chipsRow = (items, cur, set) => h('div', { class: 'chips' }, items.map(([k, l]) => h('button', { type: 'button', class: 'chip', 'aria-pressed': cur === k ? 'true' : 'false', onclick: () => { set(k); render(true); } }, l)));
    const upd = () => {
      calc.mg = mg.inp.value; calc.ml = ml.inp.value; calc.v = v.inp.value;
      const conc = num(calc.mg) > 0 && num(calc.ml) > 0 ? num(calc.mg) / num(calc.ml) : 0, x = num(calc.v) > 0 ? num(calc.v) : 0;
      const units = !conc ? 0 : calc.mode === 'units' ? x : ((calc.unit === 'mcg' ? x / 1000 : x) / conc) * 100, out = (units / 100) * conc, over = units > calc.size;
      if (!syr || syr.max !== calc.size) { syr = syringe(calc.size); syr.max = calc.size; }
      syr.set(Math.min(units, calc.size));
      fill(res, ...(!conc ? [h('p', { class: 'muted', style: 'margin:0' }, 'Trag mg und ml ein, dann rechnet Vialnote.')] : [
        h('div', { class: 'big', style: over ? 'color:var(--warn)' : '' }, `${de(units)} Units`),
        h('div', { class: 'mono' }, `= ${de(units / 100, 3)} ml = ${de(out, 3)} mg (${de(out * 1000, 1)} mcg)`),
        h('div', { class: 'syrbox' }, syr.el),
        over ? h('p', { class: 'warnp' }, `Mehr als deine Spritze fasst (${calc.size} Units).`) : null,
        units > 0 && units < 2 ? h('p', { class: 'warnp' }, 'Sehr kleine Menge: unter 2 Units lässt sich kaum genau ablesen.') : null,
        h('div', { class: 'mono muted small', style: 'margin-top:10px' }, `Konzentration ${de(conc, 3)} mg/ml · 1 Unit = ${de(conc * 10, 2)} mcg${out > 0 ? ` · aus einem Vial ${Math.floor(num(calc.mg) / out)}×` : ''}`)]));
    };
    v.lbl.textContent = calc.mode === 'units' ? 'Units auf der Spritze' : `Menge (${calc.unit})`;
    [mg, ml, v].forEach((f) => (f.inp.oninput = upd));
    upd();
    return h('div', {}, top('Umrechnen ohne Speichern', 'Rechner'),
      h('div', { class: 'grid' },
        card('c6', 'Deine Angaben', null, h('div', { class: 'fields' }, mg.el, ml.el),
          h('span', { class: 'lbl' }, 'Spritze'), syringePicker(calc.size, (k) => { calc.size = k; render(true); }),
          chipsRow([['units', 'Ich kenne die Units'], ['amount', 'Ich kenne die Menge']], calc.mode, (k) => { calc.mode = k; calc.v = ''; }),
          h('div', { class: 'row', style: 'align-items:flex-end' }, h('div', { style: 'flex:1' }, v.el), calc.mode === 'amount' ? chipsRow([['mg', 'mg'], ['mcg', 'mcg']], calc.unit, (k) => (calc.unit = k)) : null)),
        card('c6', 'Ergebnis', null, res, h('p', { class: 'muted small', style: 'margin:12px 0 0' }, 'U-100-Skala: 100 Units = 1 ml. Rechnet nur deine eigenen Angaben um. Keine Dosierempfehlung.'))));
  }

  // --- KI-Coach --------------------------------------------------------------------
  let chat = JSON.parse(sessionStorage.getItem('vn_chat') || '[]'), coachMe = null, coachMem = null, coachBusy = false;
  function coachContext(d) {
    const now = new Date(), day = (iso) => iso.slice(0, 16).replace('T', ' '), recent = (a, n) => [...a].sort((x, y) => y.at.localeCompare(x.at)).slice(0, n);
    const lines = [`Heute: ${dayKey(now)} (${wd[now.getDay()]})`, 'Vials:'];
    for (const p of d.peptides) { const left = daysLeft(p, d.schedules), k = counted(p);
      if (k) { lines.push(`- ${p.name} (${VNF.kindText(p)}): Packung mit ${k.say(p.mgPerVial)}${p.strength ? `, ${VNF.strengthText(p.strength)} je ${k.per}` : ''}${p.macros ? `, ${VNF.macrosText(p)}` : ''}${p.nutrients ? `, ${VNF.nutrientsText(p)}` : ''}, offen noch ${k.say(p.currentLeft)}, Vorrat ${stockCount(p)} Packungen${left !== null ? `, reicht ca. ${left} Tage` : ''}${p.archived ? ', archiviert' : VNZ.pausedOn(p, dayKey(now)) ? ', pausiert' : ''}`); continue; }
      lines.push(`- ${p.name}${VNF.kindText(p) ? ` (${VNF.kindText(p)})` : ''}${(p.parts || []).length ? ` (Mischung: ${p.parts.map((x) => `${x.name} ${x.mg} mg`).join(', ')})` : ''}: ${p.mgPerVial} mg in ${p.waterMl} ml, offen noch ${p.currentLeft} mg, Vorrat ${stockCount(p)} Vials${left !== null ? `, reicht ca. ${left} Tage` : ''}${p.pen && !p.form ? ', Fertigpen' : ''}${p.archived ? ', archiviert' : VNZ.pausedOn(p, dayKey(now)) ? ', pausiert' : ''}`); }
    lines.push('Plan (vom Nutzer festgelegt):');
    const pep = (id) => d.peptides.find((p) => p.id === id);
    for (const x of d.schedules) lines.push(`- ${pepName(x.peptideId)} ${x.time} Uhr, ${counted(pep(x.peptideId)) ? doseText(pep(x.peptideId), x.units) : `${x.units} Units`}, ${planText(x)}`);
    lines.push('Letzte Einträge:');
    for (const l of recent(d.logs, 60)) lines.push(`- ${day(l.at)} ${pepName(l.peptideId)} ${counted(pep(l.peptideId)) ? VNF.count(pep(l.peptideId), l.units, l.strength) : `${l.units} Units = ${l.mg} mg`}${l.site ? `, ${l.site}` : ''}${VNF.logMacros(pep(l.peptideId), l.units) ? ` (${VNF.macroLine(VNF.logMacros(pep(l.peptideId), l.units))})` : ''}`);
    lines.push('Körperwerte:');
    for (const m of recent(d.metrics.filter((x) => x.kind !== 'health'), 40)) if (m.kind !== 'photo') lines.push(`- ${day(m.at)} ${kindName[m.kind]} ${metricText(m)}`);
    const hs = VNZ.healthSummary(d.metrics, new Date(now - 30 * DAY).toISOString()); // Health kommt täglich, darum nur als Übersicht
    if (hs.length) lines.push('Aus Apple Health / Health Connect, letzte 30 Tage:', ...hs.map((x) => `- ${x}`));
    if (d.water) lines.push(`Backwasser: ${d.water.ml} ml`);
    return lines.join('\n').slice(0, 12000);
  }
  function viewCoach() {
    if (!coachMe) {
      api('me.php').then((r) => { coachMe = r; return api('memory.php'); }).then((r) => { coachMem = r.memory; if (page === 'coach') render(true); }).catch((e) => { coachMe = { error: e.message }; if (page === 'coach') render(true); });
      return h('div', {}, top('Fragen zu deinem Verlauf', 'KI-Coach'), h('div', { class: 'grid' }, card('c12', null, null, h('div', { class: 'typing' }, h('i'), h('i'), h('i')))));
    }
    if (coachMe.error) return h('div', {}, top('Fragen zu deinem Verlauf', 'KI-Coach'), h('div', { class: 'grid' }, card('c12', null, null, h('p', { class: 'err' }, coachMe.error))));
    const ai = coachMe.ai || {};
    if (locked) {
      return h('div', {}, top('Fragen zu deinem Verlauf', 'KI-Coach'), h('div', { class: 'grid' }, card('c12', 'Der Coach ist Teil von Pro und Lifetime', null, h('p', { class: 'muted', style: 'margin:0' }, 'Sobald eins davon aktiv ist, kannst du ihm hier Fragen zu deinem Verlauf stellen.'))));
    }
    if (!ai.consent) {
      return h('div', {}, top('Fragen zu deinem Verlauf', 'KI-Coach'), h('div', { class: 'grid' }, card('c8', 'Bevor du startest', null,
        h('p', { style: 'line-height:1.6' }, 'Der Coach liest deinen Verlauf (Vials, Plan, Einträge, Körperwerte, Befinden, Symptome, Notizen, Trainings und Mahlzeiten, auch aus Apple Health oder Health Connect), nutzt sein Gedächtnis und beantwortet Fragen dazu. Dafür werden diese Daten bei jeder Frage an unseren KI-Anbieter ' + (ai.eu ? 'Amazon Web Services übertragen (Server in der EU)' : 'Anthropic übertragen (Server in den USA). Dort gilt kein gleichwertiger Datenschutz wie in der EU, und US-Behörden können unter Umständen zugreifen') + '. Fotos werden dabei nie übertragen. Details stehen in der Datenschutzerklärung.'),
        h('p', { class: 'muted', style: 'line-height:1.6' }, 'Der Coach gibt keine Dosierempfehlungen und stellt keine Diagnosen. Du kannst die Einwilligung jederzeit in der App widerrufen.'),
        h('button', { class: 'grad', style: 'max-width:320px', onclick: async (e) => { e.currentTarget.disabled = true; try { await api('consent.php', { ai: true }); coachMe = null; render(true); } catch (er) { toast(er.message); } } }, 'Einverstanden'))));
    }
    const box = h('div', { class: 'chat' });
    const drawChat = () => {
      fill(box, ...(chat.length ? chat.map((m) => h('div', { class: 'msg ' + m.role }, m.content)) : [h('div', { class: 'muted', style: 'padding:20px 0' }, 'Frag zum Beispiel: „Wie hat sich mein Gewicht seit Beginn entwickelt?“ oder „An welchen Tagen habe ich Einträge ausgelassen?“')]),
        coachBusy ? h('div', { class: 'msg assistant' }, h('div', { class: 'typing' }, h('i'), h('i'), h('i'))) : null);
      box.scrollTop = box.scrollHeight;
    };
    const ta = h('textarea', { class: 'inp', placeholder: 'Deine Frage …', 'aria-label': 'Frage an den Coach', rows: 2, onkeydown: (e) => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); send(); } } });
    const info = h('div', { class: 'muted small' }, `${ai.used ?? 0} von ${ai.limit ?? '–'} Fragen diesen Monat`);
    const send = async () => {
      const q = ta.value.trim();
      if (!q || coachBusy) return;
      chat.push({ role: 'user', content: q }); ta.value = ''; coachBusy = true; drawChat();
      try {
        const r = await api('coach.php', { messages: chat.slice(-20), context: coachContext(state.data) });
        chat.push({ role: 'assistant', content: r.reply }); ai.used = r.used; ai.limit = r.limit;
        if ((r.remembered || []).length) api('memory.php').then((m) => { coachMem = m.memory; drawMem(); }).catch(() => {});
      } catch (e) {
        chat.push({ role: 'assistant', content: e.body && (e.body.code === 'limit' || e.body.error === 'limit') ? (e.body.code ? e.body.error : 'Dein Fragen-Kontingent für diesen Monat ist aufgebraucht.') : e.body && e.body.error === 'consent' ? 'Bitte zuerst einwilligen.' : e.message });
      }
      coachBusy = false; sessionStorage.setItem('vn_chat', JSON.stringify(chat.slice(-40)));
      info.textContent = `${ai.used ?? 0} von ${ai.limit ?? '–'} Fragen diesen Monat`;
      drawChat(); ta.focus();
    };
    const memBox = h('div');
    const drawMem = () => fill(memBox, ...((coachMem || []).length ? coachMem.map((m) => h('div', { class: 'mem' }, h('span', {}, m.text), h('button', { class: 'x', 'aria-label': 'Vergessen', onclick: async () => { try { coachMem = (await api('memory.php', { delete: m.id })).memory; drawMem(); } catch (e) { toast(e.message); } } }, '×'))) : [h('p', { class: 'muted small', style: 'margin:0' }, 'Noch nichts. Erzählst du dem Coach etwas Dauerhaftes (z. B. ein Ziel), merkt er es sich hier.')]));
    drawChat(); drawMem();
    return h('div', {}, top('Fragen zu deinem Verlauf', 'KI-Coach', info, chat.length ? h('button', { class: 'ghost', onclick: () => { chat = []; sessionStorage.removeItem('vn_chat'); render(true); } }, 'Neues Gespräch') : null),
      h('div', { class: 'grid' },
        card('c8', null, null, box, h('div', { class: 'row', style: 'margin-top:12px;align-items:flex-end' }, h('div', { style: 'flex:1' }, ta), h('button', { class: 'grad sm', onclick: send }, 'Senden')),
          h('p', { class: 'muted small', style: 'margin:10px 0 0' }, 'KI, kein Medizinprodukt. Keine Dosierempfehlungen.')),
        card('c4', 'Das merkt sich der Coach', null, memBox)));
  }

  // --- PDF-Bericht (Drucken / als PDF speichern) -----------------------------------
  function printReport(days) {
    const d = state.data, since = new Date(Date.now() - days * DAY).toISOString();
    const pick = (a) => a.filter((x) => x.at >= since).sort((x, y) => y.at.localeCompare(x.at));
    const logs = pick(d.logs), metrics = pick(d.metrics).filter((m) => m.kind !== 'photo');
    const health = VNZ.healthSummary(d.metrics, since);
    const tbl = (head, rows) => (rows.length ? h('table', {}, h('tr', {}, head.map((x) => h('th', {}, x))), rows.map((r) => h('tr', {}, r.map((c) => h('td', {}, c))))) : h('p', { class: 'm' }, 'Keine Einträge in diesem Zeitraum.'));
    const pep = (id) => d.peptides.find((p) => p.id === id);
    const doc = h('div', { id: 'print' },
      h('h1', {}, 'Vialnote – Bericht'), h('p', { class: 'm' }, `Zeitraum: letzte ${days} Tage · erstellt am ${when(new Date().toISOString())}`),
      h('h2', {}, 'Mittel und Plan (vom Nutzer festgelegt)'),
      tbl(['Mittel', 'Inhalt', 'Plan', 'Charge'], d.peptides.map((p) => [p.name + (VNF.kindText(p) ? ` (${VNF.kindText(p)})` : p.pen ? ' (Pen)' : ''), counted(p) ? cont(p, p.mgPerVial) : `${de(p.mgPerVial)} mg in ${de(p.waterMl)} ml`, d.schedules.filter((x) => x.peptideId === p.id).map((x) => `${x.time} Uhr, ${counted(p) ? doseText(p, x.units) : `${p.pen ? '' : `${de(x.units)} Units = `}${mgx(x.units * mgPerUnit(p))}`}, ${planText(x)}`).join('; ') || 'kein Plan', p.lot ? `Charge ${p.lot}` : ''])),
      h('h2', {}, `Einträge (${logs.length})`),
      tbl(['Zeit', 'Mittel', 'Menge', 'Stelle'], logs.map((l) => [when(l.at), (pep(l.peptideId) || {}).name || '?', counted(pep(l.peptideId)) ? VNF.count(pep(l.peptideId), l.units, l.strength) : (pep(l.peptideId) || {}).pen ? mgx(l.mg) : `${de(l.units)} Units = ${mgx(l.mg)}`, l.site || ''])),
      h('h2', {}, 'Körperwerte'), tbl(['Zeit', 'Art', 'Wert'], metrics.filter((m) => ['weight', 'bp', 'measure'].includes(m.kind)).map((m) => [when(m.at), kindName[m.kind], metricText(m)])),
      h('h2', {}, 'Befinden, Nebenwirkungen, Notizen'), tbl(['Zeit', 'Art', 'Eintrag'], metrics.filter((m) => ['mood', 'symptom', 'note'].includes(m.kind)).map((m) => [when(m.at), kindName[m.kind], metricText(m)])),
      health.length ? [h('h2', {}, 'Aus Apple Health / Health Connect'), health.map((x) => h('p', { class: 'm' }, x))] : null,
      h('p', { class: 'note' }, 'Selbst geführtes Tagebuch aus der App Vialnote. Alle Angaben stammen vom Nutzer. Kein Medizinprodukt, keine Dosierempfehlung, keine Diagnose.'));
    document.body.append(doc);
    const done = () => { doc.remove(); window.removeEventListener('afterprint', done); };
    window.addEventListener('afterprint', done);
    window.print();
  }

  // --- add dialog -------------------------------------------------------------
  let kind = 'weight';
  const forms = {
    weight: [['kg', 'Gewicht (kg)', '86,4']],
    bp: [['sys', 'Oben', '125'], ['dia', 'Unten', '80'], ['pulse', 'Puls (optional)', '64']],
    mood: [],
    note: [],
    symptom: [],
    measure: [['waist', 'Taille (cm)', '88'], ['fat', 'Körperfett % (optional)', '18']], // Taille is stored as spot 'taille' like in the app
  };
  const symptomTags = ['Übelkeit', 'Kopfschmerzen', 'Müdigkeit', 'Rötung an der Stelle', 'Schlaf schlecht', 'Weniger Hunger', 'Wassereinlagerung', 'Sonstiges'];

  function openAdd(start) {
    if (wall()) return;
    if (start) kind = start;
    const err = h('div', { class: 'err', role: 'alert' });
    const num = (v) => Number(String(v).replace(',', '.'));
    let inputs = {};
    let mood = 0; const tags = new Map(); // side effect -> strength 0-3, each keeps its own like in the app
    const chip = (label, on, click) => h('button', { type: 'button', class: 'chip', 'aria-pressed': on ? 'true' : 'false', onclick: click }, label);
    // toggles in place, so typed text stays
    const press = (ev, on, only) => { if (only) ev.currentTarget.parentNode.querySelectorAll('.chip').forEach((b) => b.setAttribute('aria-pressed', 'false')); ev.currentTarget.setAttribute('aria-pressed', on ? 'true' : 'false'); };
    /** Own side effects are plain text in `tags`; every one logged before is offered again. A known spelling wins, so "übelkeit" opens no second history. */
    const knownTags = () => [...new Set([...symptomTags, ...(state.data.metrics || []).filter((m) => m.kind === 'symptom').flatMap((m) => m.tags || []), ...tags.keys()])];
    const addOwn = (typed) => { const t = typed.replace(/\s+/g, ' ').trim().slice(0, 40), low = t.toLocaleLowerCase('de'); const name = knownTags().find((k) => k.toLocaleLowerCase('de') === low) || t; if (name && !tags.has(name)) tags.set(name, 0); };
    function symptomFields() {
      const box = h('div');
      const own = inputs.own = h('input', { class: 'inp', maxlength: 40, placeholder: 'z. B. Kribbeln in den Händen', 'aria-label': 'Eigene Nebenwirkung', style: 'flex:1;min-width:0', onkeydown: (e) => { if (e.key === 'Enter') { e.preventDefault(); take(); } } });
      const take = () => { addOwn(own.value); own.value = ''; paint(); own.focus(); };
      const paint = () => {
        const at = [...box.querySelectorAll('button')].indexOf(document.activeElement); // keyboard users stay on the pressed button
        box.replaceChildren(
        h('div', { class: 'chips' }, knownTags().map((t) => chip(t, tags.has(t), () => { tags.has(t) ? tags.delete(t) : tags.set(t, 0); paint(); }))),
        ...[...tags].map(([t, lv]) => h('div', { role: 'group', 'aria-label': `Stärke: ${t}` }, h('div', { class: 'lbl' }, `Wie stark? ${t}`),
          h('div', { class: 'chips' }, [1, 2, 3].map((n) => chip(levels[n], lv === n, () => { tags.set(t, lv === n ? 0 : n); paint(); }))))));
        if (at >= 0) box.querySelectorAll('button')[at]?.focus();
      };
      paint();
      return [box, h('div', { class: 'row', style: 'gap:8px;margin-bottom:12px' }, own, h('button', { type: 'button', class: 'ghost sm', onclick: take }, '+ Eigene'))];
    }
    const body = h('div');
    function draw() {
      inputs = {};
      body.replaceChildren(...[
        h('div', { class: 'chips', role: 'group', 'aria-label': 'Art' }, Object.keys(forms).map((k) => chip(kindName[k], kind === k, () => { kind = k; mood = 0; tags.clear(); draw(); }))),
        forms[kind].length ? h('div', { class: 'fields' }, forms[kind].map(([k, label, ph]) => h('label', {}, h('span', { class: 'lbl' }, label), inputs[k] = h('input', { class: 'inp', inputmode: 'decimal', placeholder: ph })))) : null,
        kind === 'mood' ? h('div', { class: 'chips' }, moods.map((m, i) => chip(m, mood === i + 1, (ev) => { mood = i + 1; press(ev, true, true); }))) : null,
        kind === 'symptom' ? symptomFields() : null,
        ['note', 'mood', 'symptom'].includes(kind) ? (inputs.text = h('textarea', { class: 'inp', placeholder: kind === 'note' ? 'Wie geht es dir heute?' : 'Notiz (optional)', 'aria-label': 'Notiz', style: 'margin-bottom:12px' })) : null,
      ].flat().filter(Boolean));
      const first = body.querySelector('input,textarea'); if (first) setTimeout(() => first.focus());
    }
    draw();
    const save = async () => {
      err.textContent = '';
      const v = (k) => (inputs[k] ? inputs[k].value.trim() : '');
      const ok = (n, lo, hi) => Number.isFinite(n) && n >= lo && n <= hi;
      let m, more = [];
      if (kind === 'weight') { if (!ok(num(v('kg')), 20, 400)) return (err.textContent = 'Bitte ein Gewicht in kg eingeben.'); m = { kg: num(v('kg')) }; }
      else if (kind === 'bp') { if (!ok(num(v('sys')), 50, 260) || !ok(num(v('dia')), 30, 180)) return (err.textContent = 'Bitte oberen und unteren Wert eingeben.'); m = { sys: num(v('sys')), dia: num(v('dia')), pulse: ok(num(v('pulse')), 20, 250) ? num(v('pulse')) : undefined }; }
      else if (kind === 'mood') { if (!mood) return (err.textContent = 'Bitte ein Befinden wählen.'); m = { mood, text: v('text') || undefined }; }
      else if (kind === 'symptom') {
        addOwn(v('own')); // typed but not added yet
        if (!tags.size) return (err.textContent = 'Bitte mindestens ein Symptom wählen.');
        const by = {}; tags.forEach((lv, t) => (by[lv] = by[lv] || []).push(t)); // one entry per strength, the note goes on the first
        [m, ...more] = Object.entries(by).map(([lv, ts], i) => ({ tags: ts, level: Number(lv) || undefined, text: i ? undefined : v('text') || undefined }));
      }
      else if (kind === 'measure') { const w = num(v('waist')), f = num(v('fat')); if (!ok(w, 30, 250) && !ok(f, 2, 70)) return (err.textContent = 'Bitte Taille in cm oder Körperfett in % eingeben.'); m = ok(w, 30, 250) ? { spot: 'taille', cm: w, fat: ok(f, 2, 70) ? f : undefined } : { fat: f }; }
      else { if (!v('text')) return (err.textContent = 'Bitte etwas schreiben.'); m = { text: v('text') }; }
      const at = new Date().toISOString();
      const entries = JSON.parse(JSON.stringify([m, ...more].map((x) => Object.assign({ id: uid(), at, kind }, x)))); // drops undefined
      try { await change((d) => ({ ...d, metrics: [...entries, ...(d.metrics || [])] })); } catch (e) { err.textContent = e.message; }
    };
    const close = () => { sheet.replaceChildren(); document.removeEventListener('keydown', esc); };
    const esc = (e) => { if (e.key === 'Escape') close(); };
    document.addEventListener('keydown', esc);
    const btn = h('button', { class: 'grad', type: 'button', onclick: async () => { btn.disabled = true; await save(); btn.disabled = false; } }, 'Speichern');
    sheet.replaceChildren(h('div', { class: 'veil', onclick: (e) => e.target === e.currentTarget && close() },
      h('div', { class: 'panel', role: 'dialog', 'aria-modal': 'true', 'aria-label': 'Neuer Wert' },
        h('div', { class: 'row between', style: 'margin-bottom:14px' }, h('div', { class: 'h1', style: 'font-size:20px' }, 'Neuer Wert'), h('button', { class: 'ghost', onclick: close }, 'Schließen')),
        body, btn, err)));
  }

  const back = new URLSearchParams(location.hash.slice(1));
  if (back.has('state') || back.has('error')) history.replaceState(null, '', location.pathname); // der Ausweis soll nicht in Adresszeile und Verlauf bleiben
  if (token) load().catch((e) => { if (token) app.replaceChildren(h('p', { class: 'err' }, e.message)); });
  else if (back.has('state') || back.has('error')) socialBack(back).catch((e) => app.replaceChildren(h('p', { class: 'err' }, e.message)));
  else loginView();
})();
