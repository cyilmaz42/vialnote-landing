// Web-Konto als Desktop-Arbeitsbereich: dieselben Daten wie in der App (GET/POST /api/app/sync.php). Nutzertext nur über textContent.
'use strict';
(() => {
  const shell = document.getElementById('shell'), side = document.getElementById('side'), app = document.getElementById('app'), sheet = document.getElementById('sheet');
  let page = sessionStorage.getItem('vn_page') || 'start';
  let range = +sessionStorage.getItem('vn_range') || 30;
  let token = sessionStorage.getItem('vn_token') || '', email = sessionStorage.getItem('vn_email') || '';
  let state = null; // { data, version, updatedAt }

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
  const mgPerUnit = (p) => (p.waterMl > 0 ? p.mgPerVial / (p.waterMl * 100) : 0);
  const perWeek = (sc) => (sc.every ? 7 / sc.every : sc.days.length);
  const planText = (sc) => (sc.every ? (sc.every === 1 ? 'täglich' : `alle ${sc.every} Tage`) : sc.days.length === 7 ? 'täglich' : sc.days.map((x) => wd[x]).join(' '));
  const dailyUse = (p, sch) => sch.filter((x) => x.peptideId === p.id).reduce((n, x) => n + (x.units * mgPerUnit(p) * perWeek(x)) / 7, 0);
  const totalLeft = (p) => p.currentLeft + (p.stock || []).reduce((n, g) => n + g.mg * g.count, 0);
  const stockCount = (p) => (p.stock || []).reduce((n, g) => n + g.count, 0);
  const daysLeft = (p, sch) => { const u = dailyUse(p, sch); return u > 0 ? Math.floor(totalLeft(p) / u) : null; };
  const monthCost = (p, sch) => { const u = dailyUse(p, sch); return p.price && p.mgPerVial > 0 && u > 0 ? (p.price / p.mgPerVial) * u * 30 : null; };
  function plannedOn(sc, day) {
    if (!sc.every) return sc.days.includes(day.getDay());
    const [y, m, dd] = (sc.from || dayKey(day)).split('-').map(Number);
    const diff = Math.round((new Date(day.getFullYear(), day.getMonth(), day.getDate()) - new Date(y, m - 1, dd)) / DAY);
    return diff >= 0 && diff % sc.every === 0;
  }
  const doseText = (p, units) => (p.pen ? `${de(units * mgPerUnit(p))} mg` : `${de(units)} Units`);
  const moods = ['😣', '😕', '😐', '🙂', '😄'];
  const levels = ['', 'leicht', 'mittel', 'stark'];
  function metricText(m) {
    switch (m.kind) {
      case 'weight': return `${de(m.kg, 1)} kg`;
      case 'bp': return `${m.sys}/${m.dia}${m.pulse ? ` · Puls ${m.pulse}` : ''}`;
      case 'mood': return `${moods[(m.mood || 3) - 1]} ${m.mood}/5${m.text ? ` · ${m.text}` : ''}`;
      case 'symptom': return `${(m.tags || []).join(', ')}${m.level ? ` (${levels[m.level]})` : ''}${m.text ? ` · ${m.text}` : ''}`;
      case 'measure': return [m.waist ? `Taille ${de(m.waist, 1)} cm` : '', m.fat ? `Körperfett ${de(m.fat, 1)} %` : ''].filter(Boolean).join(', ');
      case 'photo': return 'Fortschrittsfoto (nur auf dem Handy)';
      default: return m.text || '';
    }
  }
  const kindName = { dose: 'Injektion', weight: 'Gewicht', bp: 'Blutdruck', mood: 'Befinden', note: 'Tagebuch', symptom: 'Nebenwirkung', measure: 'Körpermaße', photo: 'Foto' };
  const kindColor = { dose: '#22D3EE', weight: '#10E0A0', bp: '#4C82FF', mood: '#22D3EE', note: '#B08CFF', photo: '#B08CFF', symptom: '#FFB547', measure: '#10E0A0' };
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
        return render(true);
      } catch (e) {
        if (e.status !== 409) throw e;
        state = { data: e.body.data, version: e.body.version, updatedAt: state.updatedAt };
      }
    }
    throw new Error('Speichern hat nicht geklappt. Bitte neu laden.');
  }
  const removeMetric = (id) => change((x) => ({ ...x, metrics: x.metrics.filter((m) => m.id !== id), deleted: [...(x.deleted || []), id].slice(-2000) }));

  // --- login / load ----------------------------------------------------
  function signOut() {
    if (token) fetch('/api/app/logout.php', { method: 'POST', headers: { Authorization: 'Bearer ' + token } }).catch(() => {});
    token = ''; state = null; sessionStorage.clear(); loginView();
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

  function loginView() {
    side.hidden = true; shell.classList.add('solo');
    const err = h('div', { class: 'err', role: 'alert' });
    const mail = h('input', { class: 'inp', type: 'email', autocomplete: 'email', required: true, placeholder: 'E-Mail', 'aria-label': 'E-Mail' });
    const pw = h('input', { class: 'inp', type: 'password', autocomplete: 'current-password', required: true, placeholder: 'Passwort', 'aria-label': 'Passwort', style: 'margin-top:10px' });
    const btn = h('button', { class: 'grad', type: 'submit', style: 'margin-top:16px' }, 'Anmelden');
    const form = h('form', { class: 'login in', onsubmit: async (ev) => {
      ev.preventDefault(); err.textContent = ''; btn.disabled = true;
      try {
        const r = await api('login.php', { email: mail.value, password: pw.value });
        token = r.token; email = r.user.email;
        sessionStorage.setItem('vn_token', token); sessionStorage.setItem('vn_email', email);
        await load();
      } catch (e) { err.textContent = e.message; } finally { btn.disabled = false; }
    } },
      orb(60),
      h('div', { class: 'kick', style: 'margin-top:22px;color:var(--cyan)' }, 'Vialnote Konto'),
      h('h1', { class: 'h1', style: 'font-size:30px;margin:10px 0 12px' }, 'Dein Arbeitsbereich.'),
      h('p', { class: 'muted', style: 'line-height:1.6;margin:0 0 22px' }, 'Melde dich mit deinem App-Konto an. Hier siehst du deine Verläufe als Grafiken, deinen Plan, deinen Vorrat und alle Einträge als Tabelle. Die App gleicht alles ab.'),
      mail, pw, btn, err,
      h('p', { class: 'muted small', style: 'margin-top:16px' }, 'Passwort vergessen? In der App unter Einstellungen → Konto zurücksetzen.'),
      foot());
    app.replaceChildren(form);
    mail.focus();
  }

  async function load() {
    app.replaceChildren(h('div', { class: 'login', style: 'display:grid;place-items:center;gap:16px;margin-top:20vh' }, orb(56), h('p', { class: 'muted' }, 'Lade deine Daten …')));
    const r = await api('sync.php');
    state = { data: Object.assign({ peptides: [], schedules: [], logs: [], metrics: [] }, r.data || {}), version: r.version, updatedAt: r.updatedAt };
    render();
  }

  // --- shell -------------------------------------------------------------
  const pages = [
    ['start', 'Übersicht', '<rect x="3" y="3" width="7" height="9" rx="2"/><rect x="14" y="3" width="7" height="5" rx="2"/><rect x="14" y="12" width="7" height="9" rx="2"/><rect x="3" y="16" width="7" height="5" rx="2"/>'],
    ['body', 'Körperwerte', '<path d="M3 17l5-6 4 4 8-9"/><path d="M14 6h6v6"/>'],
    ['vials', 'Vials & Plan', '<rect x="8" y="3" width="8" height="18" rx="3"/><path d="M8 13h8"/>'],
    ['log', 'Verlauf', '<path d="M4 6h16M4 12h16M4 18h10"/>'],
    ['acct', 'Konto', '<circle cx="12" cy="8" r="4"/><path d="M4 21c1.5-4 4.5-6 8-6s6.5 2 8 6"/>'],
  ];
  const svgIcon = (markup) => { const el = s('svg', { viewBox: '0 0 24 24', 'aria-hidden': 'true' }); el.innerHTML = markup; return el; }; // static markup, no user text
  function drawSide() {
    side.hidden = false; shell.classList.remove('solo');
    side.replaceChildren(
      h('div', { class: 'brand' }, orb(30), h('b', {}, 'Vialnote')),
      h('div', { class: 'nav' }, pages.map(([k, label, ic]) => h('button', { class: 'navi', 'aria-current': page === k ? 'page' : null, onclick: () => go(k) }, svgIcon(ic), h('span', {}, label)))),
      h('button', { class: 'grad addbtn', onclick: () => openAdd() }, '+ Wert eintragen'),
      h('div', { class: 'who' }, h('div', { class: 'muted small' }, 'Angemeldet als'), h('div', { class: 'small mail' }, email)));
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
    const view = { start: viewStart, body: viewBody, vials: viewVials, log: viewLog, acct: viewAcct }[page] || viewStart;
    app.replaceChildren(h('div', { class: again ? '' : 'in' }, view(), foot()));
  }

  // --- charts ------------------------------------------------------------
  /** Line chart with grid, date axis and hover readout. series: [{name, color, points:[[ms, value]]}] */
  function lineChart(series, o = {}) {
    const all = series.flatMap((x) => x.points);
    if (!all.length) return empty(o.empty || 'Noch keine Werte in diesem Zeitraum.');
    const H = o.h || 220, P = { l: 44, r: 16, t: 12, b: 26 };
    const x1 = Date.now(), x0 = x1 - range * DAY;
    let lo = Math.min(...all.map((p) => p[1])), hi = Math.max(...all.map((p) => p[1]));
    const padv = (hi - lo) * 0.18 || Math.max(1, hi * 0.02);
    lo = o.min != null ? o.min : lo - padv; hi = o.max != null ? o.max : hi + padv;
    const fmt = o.fmt || ((v) => de(v, 1));
    const tip = h('div', { class: 'tip', hidden: true }), wrap = h('div', { class: 'chartwrap' }, tip);
    // drawn at the real pixel width, so labels keep their size on wide and narrow cards
    const draw = (W, anim) => {
    const X = (t) => P.l + ((t - x0) / (x1 - x0)) * (W - P.l - P.r), Y = (v) => H - P.b - ((v - lo) / (hi - lo || 1)) * (H - P.t - P.b);
    const svg = s('svg', { width: W, height: H, viewBox: `0 0 ${W} ${H}`, class: 'chart', role: 'img', 'aria-label': o.label || series.map((x) => x.name).join(', ') });
    const defs = s('defs'); svg.append(defs);
    for (let i = 0; i <= 4; i++) {
      const v = lo + ((hi - lo) * i) / 4, y = Y(v);
      svg.append(s('line', { x1: P.l, x2: W - P.r, y1: y, y2: y, class: 'gl' }), s('text', { x: P.l - 8, y: y + 4, 'text-anchor': 'end', class: 'ax' }, fmt(v)));
    }
    const ticks = W < 520 ? 3 : 5;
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
    const first = Math.min(...[...d.logs.map((l) => Date.parse(l.at)), ...d.schedules.map((sc) => (sc.from ? Date.parse(sc.from) : Infinity))].filter(Number.isFinite), Date.now());
    const days = [];
    for (let i = range - 1; i >= 0; i--) {
      const day = new Date(today); day.setDate(day.getDate() - i);
      const key = dayKey(day);
      const planned = day < startOfDay(first) ? [] : d.schedules.filter((sc) => plannedOn(sc, day) && d.peptides.some((p) => p.id === sc.peptideId));
      const done = planned.filter((sc) => d.logs.some((l) => l.scheduleId === sc.id && dayKey(new Date(l.at)) === key)).length;
      const doses = d.logs.filter((l) => dayKey(new Date(l.at)) === key).length;
      days.push({ day, planned: planned.length, done, doses, today: i === 0 });
    }
    return days;
  }
  function heatmap(days) {
    const firstDow = (days[0].day.getDay() + 6) % 7; // Monday first
    const cells = [...Array(firstDow).fill(null), ...days];
    return h('div', {},
      h('div', { class: 'heat', style: `grid-template-columns:24px repeat(${Math.ceil(cells.length / 7)},minmax(8px,22px))` },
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
    const low = d.peptides.map((p) => ({ p, days: daysLeft(p, d.schedules) })).filter((x) => x.days !== null && x.days <= x.p.reorderDays);
    const perPep = d.peptides.map((p) => ({ p, n: doses.filter((l) => l.peptideId === p.id).length })).filter((x) => x.n).sort((a, b) => b.n - a.n);
    const sym = {}; d.metrics.filter((m) => m.kind === 'symptom' && inRange(m.at)).forEach((m) => (m.tags || []).forEach((t) => (sym[t] = (sym[t] || 0) + 1)));
    const now = new Date();
    const todayPlan = d.schedules.filter((sc) => plannedOn(sc, now)).map((sc) => ({ sc, p: d.peptides.find((p) => p.id === sc.peptideId), log: d.logs.find((l) => l.scheduleId === sc.id && dayKey(new Date(l.at)) === dayKey(now)) })).filter((x) => x.p).sort((a, b) => a.sc.time.localeCompare(b.sc.time));
    const recent = feed().slice(0, 8);
    return h('div', {},
      top(now.toLocaleDateString('de-DE', { weekday: 'long', day: 'numeric', month: 'long' }), 'Übersicht', rangeSwitch()),
      low.length ? h('div', { class: 'alert in' }, h('b', {}, 'Vorrat knapp: '), low.map((x) => `${x.p.name} (~${x.days} Tage)`).join(', ')) : null,
      h('div', { class: 'grid' },
        kpi('Plan eingehalten', planned ? (done / planned) * 100 : null, (n) => `${Math.round(n)} %`, planned ? `${done} von ${planned} geplanten Einträgen` : 'kein Plan im Zeitraum', planned && done / planned >= 0.9 ? 'var(--emerald)' : null, 0),
        kpi('Injektionen', doses.length, (n) => String(Math.round(n)), `in ${range} Tagen`, null, 1),
        kpi('Gewicht', wAll.length ? wAll.at(-1).kg : null, (n) => `${de(n, 1)} kg`, delta != null ? `${delta <= 0 ? '−' : '+'}${de(Math.abs(delta), 1)} kg im Zeitraum` : 'noch kein Verlauf', delta != null && delta < 0 ? 'var(--emerald)' : null, 2),
        kpi(cost ? 'Kosten pro Monat' : 'Befinden', cost ? cost : moodAvg, cost ? (n) => `${Math.round(n)} €` : (n) => `${de(n, 1)}/5`, cost ? 'nach deinem Plan und Preis' : 'Durchschnitt im Zeitraum', null, 3),
        card('c8', 'Gewicht', w.length ? `${w.length} Messungen` : null, lineChart([{ name: 'Gewicht', color: '#10E0A0', points: w.map((m) => [Date.parse(m.at), m.kg]) }], { unit: 'kg', empty: 'Noch kein Gewicht im Zeitraum. Trag es mit „+ Wert eintragen“ ein.' })),
        card('c4', 'Heute', todayPlan.length ? `${todayPlan.filter((x) => x.log).length} von ${todayPlan.length} erledigt` : null,
          todayPlan.length ? todayPlan.map((x) => h('div', { class: 'plan' }, h('span', { class: 'dot', style: `background:${hsl(x.p.hue || 200)}` }), h('span', { class: 'mono muted' }, x.sc.time), h('b', { style: 'flex:1' }, x.p.name), h('span', { class: 'mono muted small' }, doseText(x.p, x.sc.units)), h('span', { class: 'ok' + (x.log ? ' done' : '') }, x.log ? '✓' : '·')))
            : empty('Heute ist nichts geplant.'),
          h('p', { class: 'muted small', style: 'margin:12px 0 0' }, 'Abhaken geht in der App, dann stimmt dein Vorrat.')),
        card('c6', 'Plan-Kalender', `${range} Tage`, heatmap(days)),
        card('c6', 'Blutdruck', bp.length ? `${bp.length} Messungen` : null, lineChart([{ name: 'Oben', color: '#4C82FF', points: bp.map((m) => [Date.parse(m.at), m.sys]) }, { name: 'Unten', color: '#22D3EE', points: bp.map((m) => [Date.parse(m.at), m.dia]) }], { noArea: true, h: 200, fmt: (v) => String(Math.round(v)), empty: 'Noch kein Blutdruck im Zeitraum.' })),
        card('c4', 'Vorrat', 'Tage bei deinem Plan', bars(d.peptides.map((p) => ({ p, days: daysLeft(p, d.schedules) })).filter((x) => x.days !== null).sort((a, b) => a.days - b.days)
          .map((x) => ({ label: x.p.name, value: x.days, mark: x.p.reorderDays, color: x.days <= x.p.reorderDays ? 'var(--warn)' : hsl(x.p.hue || 200), text: `${x.days} T` })), { max: 90, empty: 'Kein Plan, darum keine Vorratsrechnung.' })),
        card('c4', 'Injektionen je Peptid', `${range} Tage`, bars(perPep.map((x) => ({ label: x.p.name, value: x.n, color: hsl(x.p.hue || 200), text: String(x.n) })), { empty: 'Keine Injektionen im Zeitraum.' })),
        card('c4', 'Nebenwirkungen', `${range} Tage`, bars(Object.entries(sym).sort((a, b) => b[1] - a[1]).map(([t, n]) => ({ label: t, value: n, color: 'var(--warn)', text: `${n}×` })), { empty: 'Keine Nebenwirkungen eingetragen.' })),
        card('c12', 'Zuletzt', null, recent.length ? table(recent, false) : empty('Noch keine Einträge.'),
          h('button', { class: 'ghost', style: 'margin-top:12px', onclick: () => go('log') }, 'Ganzen Verlauf öffnen →'))));
  }

  // --- Körperwerte ---------------------------------------------------------
  function viewBody() {
    const pts = (k, f) => metricsOf(k).filter((m) => inRange(m.at) && f(m) != null).map((m) => [Date.parse(m.at), f(m)]);
    const stat = (arr, unit, d1 = 1) => arr.length ? `Ø ${de(arr.reduce((n, p) => n + p[1], 0) / arr.length, d1)} ${unit} · min ${de(Math.min(...arr.map((p) => p[1])), d1)} · max ${de(Math.max(...arr.map((p) => p[1])), d1)}` : null;
    const w = pts('weight', (m) => m.kg), sys = pts('bp', (m) => m.sys), dia = pts('bp', (m) => m.dia), pulse = pts('bp', (m) => m.pulse || null);
    const mood = pts('mood', (m) => m.mood), waist = pts('measure', (m) => m.waist || null), fat = pts('measure', (m) => m.fat || null);
    const sym = {}; state.data.metrics.filter((m) => m.kind === 'symptom' && inRange(m.at)).forEach((m) => (m.tags || []).forEach((x) => (sym[x] = (sym[x] || 0) + 1)));
    const addBtn = (k) => h('button', { class: 'ghost sm', onclick: () => openAdd(k) }, '+ Eintragen');
    return h('div', {},
      top('Körper & Befinden', 'Körperwerte', rangeSwitch(), h('button', { class: 'grad sm', onclick: () => openAdd() }, '+ Wert eintragen')),
      h('div', { class: 'grid' },
        card('c12', 'Gewicht', stat(w, 'kg'), lineChart([{ name: 'Gewicht', color: '#10E0A0', points: w }], { unit: 'kg', h: 240 }), addBtn('weight')),
        card('c6', 'Blutdruck', stat(sys, '', 0) && `Ø ${Math.round(sys.reduce((n, p) => n + p[1], 0) / sys.length)}/${Math.round(dia.reduce((n, p) => n + p[1], 0) / dia.length)}`,
          lineChart([{ name: 'Oben', color: '#4C82FF', points: sys }, { name: 'Unten', color: '#22D3EE', points: dia }], { noArea: true, fmt: (v) => String(Math.round(v)) }), addBtn('bp')),
        card('c6', 'Puls', stat(pulse, '', 0), lineChart([{ name: 'Puls', color: '#B08CFF', points: pulse }], { fmt: (v) => String(Math.round(v)), empty: 'Noch kein Puls im Zeitraum (wird beim Blutdruck mit eingetragen).' })),
        card('c6', 'Befinden', stat(mood, '/5'), lineChart([{ name: 'Befinden', color: '#22D3EE', points: mood }], { min: 1, max: 5, fmt: (v) => de(v, 1) }), addBtn('mood')),
        card('c6', 'Nebenwirkungen', `${range} Tage`, bars(Object.entries(sym).sort((a, b) => b[1] - a[1]).map(([t, n]) => ({ label: t, value: n, color: 'var(--warn)', text: `${n}×` })), { empty: 'Keine Nebenwirkungen im Zeitraum.' }), addBtn('symptom')),
        card('c6', 'Taille', stat(waist, 'cm'), lineChart([{ name: 'Taille', color: '#10E0A0', points: waist }], { unit: 'cm', h: 180 }), addBtn('measure')),
        card('c6', 'Körperfett', stat(fat, '%'), lineChart([{ name: 'Körperfett', color: '#FFB547', points: fat }], { unit: '%', h: 180 }), addBtn('measure'))));
  }

  // --- Vials & Plan ---------------------------------------------------------
  function viewVials() {
    const d = state.data;
    if (!d.peptides.length) return h('div', {}, top('Vorrat & Plan', 'Vials & Plan'), h('div', { class: 'grid' }, card('c12', null, null, empty('Noch keine Vials. Du legst sie in der App an, dann erscheinen sie hier.'))));
    const total = d.peptides.reduce((n, p) => n + (monthCost(p, d.schedules) || 0), 0);
    const rows = d.peptides.map((p) => {
      const days = daysLeft(p, d.schedules), cost = monthCost(p, d.schedules), plans = d.schedules.filter((x) => x.peptideId === p.id);
      return h('tr', {},
        h('td', {}, h('div', { class: 'row' }, h('span', { class: 'dot', style: `background:${hsl(p.hue || 200)}` }), h('b', {}, p.name)), p.pen ? h('div', { class: 'muted small' }, 'Fertigpen') : (p.parts || []).length ? h('div', { class: 'muted small' }, p.parts.map((x) => `${de(x.mg)} mg ${x.name}`).join(' + ')) : null),
        h('td', { class: 'mono' }, `${de(p.mgPerVial)} mg`, p.pen ? null : h('div', { class: 'muted small' }, `${de(p.waterMl)} ml Wasser`)),
        h('td', { class: 'mono' }, `${de(p.currentLeft)} mg`, h('div', { class: 'meter' }, h('i', { style: `width:${p.mgPerVial > 0 ? Math.min(100, (p.currentLeft / p.mgPerVial) * 100) : 0}%;background:${hsl(p.hue || 200)}` }))),
        h('td', { class: 'mono' }, String(stockCount(p)), stockCount(p) ? h('div', { class: 'muted small' }, p.stock.map((g) => `${g.count}×${de(g.mg)} mg`).join(', ')) : null),
        h('td', { class: 'mono', style: days !== null && days <= p.reorderDays ? 'color:var(--warn)' : '' }, days === null ? '–' : `${days} Tage`),
        h('td', {}, plans.length ? plans.map((x) => h('div', { class: 'small' }, h('span', { class: 'mono' }, x.time), ` · ${planText(x)} · `, h('span', { class: 'mono' }, p.pen ? doseText(p, x.units) : `${de(x.units)} U = ${de(x.units * mgPerUnit(p))} mg`))) : h('span', { class: 'muted' }, 'kein Plan')),
        h('td', { class: 'mono' }, cost !== null ? `${Math.round(cost)} €` : '–'),
        h('td', { class: 'small muted' }, [p.lot ? `Charge ${p.lot}` : '', p.vendor || ''].filter(Boolean).join(' · ') || '–'));
    });
    // week grid: which peptide on which weekday
    const monday = startOfDay(Date.now()); monday.setDate(monday.getDate() - ((monday.getDay() + 6) % 7));
    const week = [...Array(7)].map((_, i) => { const day = new Date(monday); day.setDate(day.getDate() + i); return day; });
    const todayKey = dayKey(new Date());
    return h('div', {},
      top('Vorrat & Plan', 'Vials & Plan'),
      h('div', { class: 'grid' },
        kpi('Aktive Vials', d.peptides.length, (n) => String(Math.round(n)), null, null, 0),
        kpi('Im Lager', d.peptides.reduce((n, p) => n + stockCount(p), 0), (n) => String(Math.round(n)), 'ungeöffnete Vials/Pens', null, 1),
        kpi('Einträge pro Woche', d.schedules.reduce((n, x) => n + perWeek(x), 0), (n) => de(n, 1), 'laut Plan', null, 2),
        kpi('Kosten pro Monat', total || null, (n) => `${Math.round(n)} €`, total ? 'aus Preis je Vial' : 'Preis in der App eintragen', null, 3),
        card('c12', 'Alle Vials', null, h('div', { class: 'tw' }, h('table', { class: 'tbl' }, h('thead', {}, h('tr', {}, ['Peptid', 'Inhalt', 'Offenes Vial', 'Lager', 'Reicht noch', 'Plan', 'Monat', 'Charge / Händler'].map((t) => h('th', {}, t)))), h('tbody', {}, rows)))),
        card('c12', 'Diese Woche', null, h('div', { class: 'week' }, week.map((day) => h('div', { class: 'wd' + (dayKey(day) === todayKey ? ' now' : '') },
          h('div', { class: 'muted small' }, day.toLocaleDateString('de-DE', { weekday: 'short', day: '2-digit', month: '2-digit' })),
          d.schedules.filter((sc) => plannedOn(sc, day)).sort((a, b) => a.time.localeCompare(b.time)).map((sc) => { const p = d.peptides.find((x) => x.id === sc.peptideId); return p ? h('div', { class: 'wi', style: `border-color:${hsl(p.hue || 200)}` }, h('span', { class: 'mono small' }, sc.time), h('b', {}, p.name), h('span', { class: 'mono muted small' }, doseText(p, sc.units))) : null; })))),
          h('p', { class: 'muted small', style: 'margin:14px 0 0' }, 'Vials, Plan und Injektionen änderst du in der App, damit dein Vorrat stimmt.'))));
  }

  // --- Verlauf: table with filter, search and CSV ---------------------------
  function feed() {
    const d = state.data;
    return [
      ...d.logs.map((l) => { const p = d.peptides.find((x) => x.id === l.peptideId) || {}; return { id: l.id, at: l.at, kind: 'dose', what: pepName(l.peptideId), detail: `${p.pen ? `${de(l.mg || 0)} mg` : `${de(l.units)} Units${l.mg ? ` = ${de(l.mg)} mg` : ''}`}${l.site ? ` · ${l.site}` : ''}` }; }),
      ...d.metrics.map((m) => ({ id: m.id, at: m.at, kind: m.kind, what: kindName[m.kind] || m.kind, detail: metricText(m), del: m.kind !== 'photo' })),
    ].sort((a, b) => b.at.localeCompare(a.at));
  }
  function table(rows, withDelete) {
    return h('div', { class: 'tw' }, h('table', { class: 'tbl' },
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
          try { await removeMetric(e.id); } catch (er) { b.textContent = er.message; }
        } }, 'Löschen') : h('span', { class: 'muted small', title: 'Injektionen löschst du in der App, damit der Vorrat stimmt.' }, 'in der App')) : null)))));
  }
  let logKind = 'all', logQuery = '';
  function viewLog() {
    const body = h('div');
    const rowsNow = () => feed().filter((e) => inRange(e.at) && (logKind === 'all' || e.kind === logKind) && (!logQuery || `${e.what} ${e.detail}`.toLowerCase().includes(logQuery.toLowerCase())));
    const draw = () => { const r = rowsNow(); count.textContent = `${r.length} Einträge`; body.replaceChildren(r.length ? table(r.slice(0, 500), true) : empty('Keine Einträge für diese Auswahl.')); };
    const count = h('span', { class: 'muted small' });
    const csv = () => {
      const q = (v) => `"${String(v).replace(/"/g, '""')}"`;
      const text = '﻿Datum;Art;Eintrag;Details\n' + rowsNow().map((e) => [when(e.at), kindName[e.kind] || e.kind, e.what, e.detail].map(q).join(';')).join('\n');
      const a = h('a', { href: URL.createObjectURL(new Blob([text], { type: 'text/csv;charset=utf-8' })), download: `vialnote-verlauf-${dayKey(new Date())}.csv` });
      document.body.append(a); a.click(); a.remove();
    };
    const kinds = ['all', 'dose', 'weight', 'bp', 'mood', 'note', 'symptom', 'measure'];
    const chips = h('div', { class: 'chips', role: 'group', 'aria-label': 'Art filtern' }, kinds.map((k) => h('button', { type: 'button', class: 'chip', 'aria-pressed': logKind === k ? 'true' : 'false', onclick: (ev) => {
      logKind = k; chips.querySelectorAll('.chip').forEach((b) => b.setAttribute('aria-pressed', 'false')); ev.currentTarget.setAttribute('aria-pressed', 'true'); draw();
    } }, k === 'all' ? 'Alle' : kindName[k])));
    const search = h('input', { class: 'inp sm', type: 'search', placeholder: 'Suchen …', 'aria-label': 'Einträge durchsuchen', value: logQuery, oninput: (e) => { logQuery = e.target.value; draw(); } });
    draw();
    return h('div', {},
      top('Alles an einem Ort', 'Verlauf', rangeSwitch(), h('button', { class: 'ghost', onclick: csv }, 'Als CSV laden'), h('button', { class: 'grad sm', onclick: () => openAdd() }, '+ Wert eintragen')),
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
        card('c6', 'Deine Daten', null, h('div', { class: 'stats' },
          h('div', {}, h('b', {}, String(d.logs.length)), h('span', {}, 'Injektionen')), h('div', {}, h('b', {}, String(d.metrics.length)), h('span', {}, 'Körperwerte & Notizen')), h('div', {}, h('b', {}, String(d.peptides.length)), h('span', {}, 'Vials')))),
        card('c12', 'So hängt es zusammen', null, h('p', { class: 'muted', style: 'margin:0;line-height:1.6' }, 'Was du hier einträgst, holt sich die App beim nächsten Öffnen. Vials, Plan und Injektionen änderst du in der App, damit dein Vorrat stimmt. Fotos bleiben nur auf deinem Handy. Passwort und Konto-Löschung findest du in der App unter Einstellungen → Konto.'))));
  }

  // --- add dialog -------------------------------------------------------------
  let kind = 'weight';
  const forms = {
    weight: [['kg', 'Gewicht (kg)', '86,4']],
    bp: [['sys', 'Oben', '125'], ['dia', 'Unten', '80'], ['pulse', 'Puls (optional)', '64']],
    mood: [],
    note: [],
    symptom: [],
    measure: [['waist', 'Taille (cm)', '88'], ['fat', 'Körperfett % (optional)', '18']],
  };
  const symptomTags = ['Übelkeit', 'Kopfschmerzen', 'Müdigkeit', 'Rötung an der Stelle', 'Schlaf schlecht', 'Weniger Hunger', 'Wassereinlagerung', 'Sonstiges'];

  function openAdd(start) {
    if (start) kind = start;
    const err = h('div', { class: 'err', role: 'alert' });
    const num = (v) => Number(String(v).replace(',', '.'));
    let inputs = {};
    let mood = 0, level = 0; const tags = new Set();
    const chip = (label, on, click) => h('button', { type: 'button', class: 'chip', 'aria-pressed': on ? 'true' : 'false', onclick: click }, label);
    // toggles in place, so typed text stays
    const press = (ev, on, only) => { if (only) ev.currentTarget.parentNode.querySelectorAll('.chip').forEach((b) => b.setAttribute('aria-pressed', 'false')); ev.currentTarget.setAttribute('aria-pressed', on ? 'true' : 'false'); };
    const body = h('div');
    function draw() {
      inputs = {};
      body.replaceChildren(...[
        h('div', { class: 'chips', role: 'group', 'aria-label': 'Art' }, Object.keys(forms).map((k) => chip(kindName[k], kind === k, () => { kind = k; mood = 0; level = 0; tags.clear(); draw(); }))),
        forms[kind].length ? h('div', { class: 'fields' }, forms[kind].map(([k, label, ph]) => h('label', {}, h('span', { class: 'lbl' }, label), inputs[k] = h('input', { class: 'inp', inputmode: 'decimal', placeholder: ph })))) : null,
        kind === 'mood' ? h('div', { class: 'chips' }, moods.map((m, i) => chip(m, mood === i + 1, (ev) => { mood = i + 1; press(ev, true, true); }))) : null,
        kind === 'symptom' ? [h('div', { class: 'chips' }, symptomTags.map((t) => chip(t, tags.has(t), (ev) => { tags.has(t) ? tags.delete(t) : tags.add(t); press(ev, tags.has(t)); }))),
          h('div', { class: 'chips' }, [1, 2, 3].map((n) => chip(levels[n], level === n, (ev) => { level = level === n ? 0 : n; press(ev, level === n, true); })))] : null,
        ['note', 'mood', 'symptom'].includes(kind) ? (inputs.text = h('textarea', { class: 'inp', placeholder: kind === 'note' ? 'Wie geht es dir heute?' : 'Notiz (optional)', 'aria-label': 'Notiz', style: 'margin-bottom:12px' })) : null,
      ].flat().filter(Boolean));
      const first = body.querySelector('input,textarea'); if (first) setTimeout(() => first.focus());
    }
    draw();
    const save = async () => {
      err.textContent = '';
      const v = (k) => (inputs[k] ? inputs[k].value.trim() : '');
      const ok = (n, lo, hi) => Number.isFinite(n) && n >= lo && n <= hi;
      let m;
      if (kind === 'weight') { if (!ok(num(v('kg')), 20, 400)) return (err.textContent = 'Bitte ein Gewicht in kg eingeben.'); m = { kg: num(v('kg')) }; }
      else if (kind === 'bp') { if (!ok(num(v('sys')), 50, 260) || !ok(num(v('dia')), 30, 180)) return (err.textContent = 'Bitte oberen und unteren Wert eingeben.'); m = { sys: num(v('sys')), dia: num(v('dia')), pulse: ok(num(v('pulse')), 20, 250) ? num(v('pulse')) : undefined }; }
      else if (kind === 'mood') { if (!mood) return (err.textContent = 'Bitte ein Befinden wählen.'); m = { mood, text: v('text') || undefined }; }
      else if (kind === 'symptom') { if (!tags.size) return (err.textContent = 'Bitte mindestens ein Symptom wählen.'); m = { tags: [...tags], level: level || undefined, text: v('text') || undefined }; }
      else if (kind === 'measure') { const w = num(v('waist')), f = num(v('fat')); if (!ok(w, 30, 250) && !ok(f, 2, 70)) return (err.textContent = 'Bitte Taille in cm oder Körperfett in % eingeben.'); m = { waist: ok(w, 30, 250) ? w : undefined, fat: ok(f, 2, 70) ? f : undefined }; }
      else { if (!v('text')) return (err.textContent = 'Bitte etwas schreiben.'); m = { text: v('text') }; }
      const entry = JSON.parse(JSON.stringify(Object.assign({ id: uid(), at: new Date().toISOString(), kind }, m))); // drops undefined
      try { await change((d) => ({ ...d, metrics: [entry, ...(d.metrics || [])] })); } catch (e) { err.textContent = e.message; }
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

  if (token) load().catch((e) => { if (token) app.replaceChildren(h('p', { class: 'err' }, e.message)); });
  else loginView();
})();
