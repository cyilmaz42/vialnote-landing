// Web-Konto: dieselben Daten wie in der App (GET/POST /api/app/sync.php). Nutzertext nur über textContent.
'use strict';
(() => {
  const app = document.getElementById('app'), tabs = document.getElementById('tabs'), sheet = document.getElementById('sheet');
  let tab = sessionStorage.getItem('vn_tab') || 'heute';
  let token = sessionStorage.getItem('vn_token') || '', email = sessionStorage.getItem('vn_email') || '';
  let state = null; // { data, version }

  // --- helpers ---------------------------------------------------------
  function h(tag, attrs, ...kids) {
    const el = document.createElement(tag);
    for (const [k, v] of Object.entries(attrs || {})) {
      if (v == null || v === false) continue;
      if (k.startsWith('on')) el.addEventListener(k.slice(2), v);
      else if (k === 'style') el.style.cssText = v;
      else el.setAttribute(k, v === true ? '' : v);
    }
    for (const c of kids.flat()) if (c != null && c !== false) el.append(c instanceof Node ? c : String(c));
    return el;
  }
  const SVG = 'http://www.w3.org/2000/svg';
  const s = (tag, attrs) => { const el = document.createElementNS(SVG, tag); for (const [k, v] of Object.entries(attrs)) el.setAttribute(k, v); return el; };
  const de = (n) => String(Math.round(n * 100) / 100).replace('.', ',');
  const pad = (n) => String(n).padStart(2, '0');
  const when = (iso) => { const d = new Date(iso); return `${pad(d.getDate())}.${pad(d.getMonth() + 1)}. ${pad(d.getHours())}:${pad(d.getMinutes())}`; };
  const uid = () => Math.random().toString(36).slice(2, 10) + Date.now().toString(36);
  const wd = ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'];
  const hsl = (hue) => `hsl(${hue},90%,60%)`;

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
  const moods = ['😣', '😕', '😐', '🙂', '😄'];
  const levels = ['', 'leicht', 'mittel', 'stark'];
  function metricText(m) {
    switch (m.kind) {
      case 'weight': return `Gewicht ${de(m.kg)} kg`;
      case 'bp': return `Blutdruck ${m.sys}/${m.dia}${m.pulse ? ` · Puls ${m.pulse}` : ''}`;
      case 'mood': return `Befinden ${moods[(m.mood || 3) - 1]}${m.text ? ` · ${m.text}` : ''}`;
      case 'symptom': return `${(m.tags || []).join(', ')}${m.level ? ` (${levels[m.level]})` : ''}${m.text ? ` · ${m.text}` : ''}`;
      case 'measure': return [m.waist ? `Taille ${de(m.waist)} cm` : '', m.fat ? `Körperfett ${de(m.fat)} %` : ''].filter(Boolean).join(', ');
      case 'photo': return 'Fortschrittsfoto (nur auf dem Handy)';
      default: return m.text || '';
    }
  }
  const kindName = { weight: 'Gewicht', bp: 'Blutdruck', mood: 'Befinden', note: 'Tagebuch', symptom: 'Nebenwirkung', measure: 'Körpermaße', photo: 'Foto' };
  const kindColor = { note: '#B08CFF', photo: '#B08CFF', symptom: '#FFB547', mood: '#22D3EE' };

  /** Change the data and save; on a conflict (app saved in between) apply the same change to the newer copy. */
  async function change(fn) {
    for (let i = 0; i < 3; i++) {
      const next = fn(JSON.parse(JSON.stringify(state.data)));
      try {
        const r = await api('sync.php', { data: next, baseVersion: state.version });
        state = { data: next, version: r.version };
        sheet.replaceChildren();
        return render(true);
      } catch (e) {
        if (e.status !== 409) throw e;
        state = { data: e.body.data, version: e.body.version };
      }
    }
    throw new Error('Speichern hat nicht geklappt. Bitte neu laden.');
  }

  // --- screens ---------------------------------------------------------
  function signOut() {
    if (token) fetch('/api/app/logout.php', { method: 'POST', headers: { Authorization: 'Bearer ' + token } }).catch(() => {});
    token = ''; state = null; sessionStorage.clear(); loginView();
  }

  const aur = { heute: ['#4C82FF', '#22D3EE'], vials: ['#22D3EE', '#10E0A0'], ich: ['#10E0A0', '#2E9BFF'], konto: ['#6B5BFF', '#22D3EE'] };
  function setAurora(t) { const [a, b] = aur[t] || aur.heute; document.documentElement.style.setProperty('--a1', a); document.documentElement.style.setProperty('--a2', b); }

  function loginView() {
    tabs.hidden = true; setAurora('heute');
    const err = h('div', { class: 'err', role: 'alert' });
    const mail = h('input', { class: 'inp', type: 'email', autocomplete: 'email', required: true, placeholder: 'E-Mail', 'aria-label': 'E-Mail' });
    const pw = h('input', { class: 'inp', type: 'password', autocomplete: 'current-password', required: true, placeholder: 'Passwort', 'aria-label': 'Passwort', style: 'margin-top:10px' });
    const btn = h('button', { class: 'grad', type: 'submit', style: 'margin-top:16px' }, 'Anmelden');
    const form = h('form', { class: 'in', style: 'margin-top:8vh', onsubmit: async (ev) => {
      ev.preventDefault(); err.textContent = ''; btn.disabled = true;
      try {
        const r = await api('login.php', { email: mail.value, password: pw.value });
        token = r.token; email = r.user.email;
        sessionStorage.setItem('vn_token', token); sessionStorage.setItem('vn_email', email);
        await load();
      } catch (e) { err.textContent = e.message; } finally { btn.disabled = false; }
    } },
      orb(64),
      h('div', { class: 'kick', style: 'margin-top:22px;color:var(--cyan);font-family:JetBrains Mono,monospace;letter-spacing:1.2px' }, 'Vialnote am PC'),
      h('h1', { class: 'h1', style: 'font-size:30px;margin:10px 0 12px' }, 'Willkommen zurück.'),
      h('p', { class: 'muted', style: 'line-height:1.6;margin:0 0 22px' }, 'Melde dich mit deinem App-Konto an. Du siehst deine Vials, deinen Plan und deinen Verlauf und kannst Werte eintragen. Die App gleicht alles ab.'),
      mail, pw, btn, err,
      h('p', { class: 'muted small', style: 'margin-top:16px' }, 'Passwort vergessen? In der App unter Einstellungen → Konto zurücksetzen.'),
      foot());
    app.replaceChildren(form);
    mail.focus();
  }

  const foot = () => h('p', { class: 'muted small', style: 'margin-top:34px;line-height:1.6' }, 'Vialnote ist ein Tagebuch, kein Medizinprodukt, und gibt keine Dosierempfehlungen. ',
    h('a', { href: '/datenschutz.html' }, 'Datenschutz'), ' · ', h('a', { href: '/nutzungsbedingungen.html' }, 'Nutzungsbedingungen'), ' · ', h('a', { href: '/impressum.html' }, 'Impressum'));

  function orb(size) {
    const svg = s('svg', { width: size, height: size, viewBox: '0 0 100 100', class: 'orb', 'aria-hidden': 'true' });
    const defs = s('defs', {}), g = s('radialGradient', { id: 'og' + size, cx: '35%', cy: '30%', r: '75%' });
    g.append(s('stop', { offset: '0', 'stop-color': '#9DE8FF' }), s('stop', { offset: '.45', 'stop-color': '#22D3EE' }), s('stop', { offset: '1', 'stop-color': '#4C82FF' }));
    defs.append(g); svg.append(defs, s('circle', { cx: 50, cy: 50, r: 46, fill: `url(#og${size})` }));
    svg.animate([{ transform: 'scale(.92)' }, { transform: 'scale(1.06)' }, { transform: 'scale(.92)' }], { duration: 3600, iterations: Infinity, easing: 'ease-in-out' });
    svg.style.filter = 'drop-shadow(0 0 18px rgba(34,211,238,.6))';
    return svg;
  }

  async function load() {
    app.replaceChildren(h('div', { class: 'in', style: 'margin-top:20vh;display:grid;place-items:center;gap:16px' }, orb(56), h('p', { class: 'muted' }, 'Lade deine Daten …')));
    const r = await api('sync.php');
    state = { data: Object.assign({ peptides: [], schedules: [], logs: [], metrics: [] }, r.data || {}), version: r.version, updatedAt: r.updatedAt };
    render();
  }

  // --- small shared pieces ------------------------------------------------
  const icons = {
    heute: '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
    vials: '<rect x="8" y="3" width="8" height="18" rx="3"/><path d="M8 13h8"/>',
    ich: '<circle cx="12" cy="8" r="4"/><path d="M4 21c1.5-4 4.5-6 8-6s6.5 2 8 6"/>',
    konto: '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M5 5l2 2M17 17l2 2M5 19l2-2M17 7l2-2"/>',
  };
  const icon = (k) => { const el = s('svg', { viewBox: '0 0 24 24', 'aria-hidden': 'true' }); el.innerHTML = icons[k]; return el; }; // static markup, no user text
  function drawTabs() {
    const btn = (k, label) => h('button', { class: 'tab', role: 'tab', 'aria-selected': tab === k ? 'true' : 'false', onclick: () => { tab = k; sessionStorage.setItem('vn_tab', k); render(); window.scrollTo({ top: 0, behavior: 'smooth' }); } }, icon(k), label);
    const plus = h('button', { class: 'plus', 'aria-label': 'Neuen Wert eintragen', onclick: () => openAdd() });
    plus.innerHTML = '<svg width="24" height="24" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14" stroke="#05060F" stroke-width="2.6" stroke-linecap="round"/></svg>';
    tabs.hidden = false;
    tabs.setAttribute('role', 'tablist');
    tabs.replaceChildren(btn('heute', 'Heute'), btn('vials', 'Vials'), plus, btn('ich', 'Ich'), btn('konto', 'Konto'));
  }
  /** Numbers count up like in the app. */
  function countUp(el, to, fmt) {
    const t0 = performance.now(), dur = 900;
    const step = (t) => { const k = Math.min(1, (t - t0) / dur), e = 1 - Math.pow(1 - k, 3); el.textContent = fmt(to * e); if (k < 1) requestAnimationFrame(step); };
    requestAnimationFrame(step);
    return el;
  }
  const dayKey = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
  function plannedOn(sc, day) {
    if (!sc.every) return sc.days.includes(day.getDay());
    const [y, m, dd] = (sc.from || dayKey(day)).split('-').map(Number);
    const diff = Math.round((new Date(day.getFullYear(), day.getMonth(), day.getDate()) - new Date(y, m - 1, dd)) / 864e5);
    return diff >= 0 && diff % sc.every === 0;
  }
  const doseText = (p, units) => (p.pen ? `${de(units * mgPerUnit(p))} mg` : `${de(units)} Units`);

  function render(again) {
    if (!state) return;
    setAurora(tab); drawTabs();
    const view = { heute: viewHeute, vials: viewVials, ich: viewIch, konto: viewKonto }[tab] || viewHeute;
    const el = h('div', { class: again ? '' : 'in' }, view(), foot());
    app.replaceChildren(el);
  }

  // --- Heute: day ring like the app --------------------------------------
  function viewHeute() {
    const d = state.data, now = new Date(), key = dayKey(now);
    const planned = d.schedules.filter((sc) => plannedOn(sc, now)).map((sc) => ({ sc, p: d.peptides.find((p) => p.id === sc.peptideId), log: d.logs.find((l) => l.scheduleId === sc.id && dayKey(new Date(l.at)) === key) }))
      .filter((x) => x.p).sort((a, b) => a.sc.time.localeCompare(b.sc.time));
    const mins = (t) => +t.slice(0, 2) * 60 + +t.slice(3, 5), nowMin = now.getHours() * 60 + now.getMinutes();
    const S = 300, r = 124, C = 2 * Math.PI * r;
    const pt = (m, rr = r) => { const a = (m / 1440) * 2 * Math.PI - Math.PI / 2; return [S / 2 + rr * Math.cos(a), S / 2 + rr * Math.sin(a)]; };
    const ring = s('svg', { width: S, height: S, viewBox: `0 0 ${S} ${S}`, role: 'img', 'aria-label': `Tagesring: ${planned.filter((x) => x.log).length} von ${planned.length} erledigt` });
    const defs = s('defs', {}), lg = s('linearGradient', { id: 'arc', x1: 0, y1: 0, x2: 1, y2: 1 });
    lg.append(s('stop', { offset: 0, 'stop-color': '#4C82FF' }), s('stop', { offset: 1, 'stop-color': '#22D3EE' })); defs.append(lg);
    const arc = s('circle', { cx: S / 2, cy: S / 2, r, stroke: 'url(#arc)', 'stroke-width': 14, fill: 'none', 'stroke-linecap': 'round', 'stroke-dasharray': `0 ${C}`, transform: `rotate(-90 ${S / 2} ${S / 2})` });
    arc.animate([{ strokeDasharray: `0 ${C}` }, { strokeDasharray: `${(nowMin / 1440) * C} ${C}` }], { duration: 1100, easing: 'cubic-bezier(.2,.8,.2,1)', fill: 'forwards' });
    ring.append(defs, s('circle', { cx: S / 2, cy: S / 2, r, stroke: 'rgba(255,255,255,.08)', 'stroke-width': 14, fill: 'none' }), arc,
      s('circle', { cx: S / 2, cy: S / 2, r: 100, fill: 'rgba(255,255,255,.03)', stroke: 'rgba(255,255,255,.06)' }));
    planned.forEach((x, i) => {
      const [cx, cy] = pt(mins(x.sc.time)), g = s('g', {});
      if (x.log) g.append(s('circle', { cx, cy, r: 13, fill: '#10E0A0' }), s('path', { d: `M${cx - 6} ${cy}l4 4 8-8`, stroke: '#05060F', 'stroke-width': 2.4, fill: 'none' }));
      else g.append(s('circle', { cx, cy, r: 20, fill: 'rgba(34,211,238,.18)' }), s('circle', { cx, cy, r: 11, fill: '#05060F', stroke: hsl(x.p.hue || 200), 'stroke-width': 3 }));
      g.animate([{ opacity: 0, transform: 'scale(.4)' }, { opacity: 1, transform: 'scale(1)' }], { duration: 500, delay: 300 + i * 90, easing: 'cubic-bezier(.3,1.6,.5,1)', fill: 'backwards' });
      g.style.transformBox = 'fill-box'; g.style.transformOrigin = 'center';
      ring.append(g);
    });
    const [nx, ny] = pt(nowMin); ring.append(s('circle', { cx: nx, cy: ny, r: 5, fill: '#F2F3FA' }));
    const next = planned.find((x) => !x.log);
    const late = next ? nowMin - mins(next.sc.time) : 0;
    const dur = (m) => (m >= 60 ? `${Math.floor(m / 60)} Std.${m % 60 ? ` ${m % 60} Min.` : ''}` : `${m} Min.`);
    const center = h('div', { style: 'position:absolute;inset:0;display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center;padding:0 60px' },
      next ? [h('div', { class: 'kick', style: 'font-size:11px;letter-spacing:1px' }, 'Nächster Eintrag'),
        h('div', { class: 'h1', style: 'font-size:21px;margin-top:6px;max-width:180px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap' }, next.p.name),
        h('div', { class: 'mono', style: 'margin-top:4px' }, `${next.sc.time} · ${doseText(next.p, next.sc.units)}`),
        h('span', { class: 'pill', style: late > 0 ? 'background:rgba(255,181,71,.16);color:var(--warn)' : 'background:rgba(34,211,238,.14);color:var(--cyan)' }, late > 0 ? `seit ${dur(late)} fällig` : late === 0 ? 'jetzt' : `in ${dur(-late)}`)]
        : [h('div', { class: 'h1', style: 'font-size:20px' }, planned.length ? 'Alles erledigt' : 'Heute frei'), h('div', { class: 'muted small', style: 'margin-top:6px' }, planned.length ? 'Stark.' : 'Nichts geplant.')]);
    const wdLong = now.toLocaleDateString('de-DE', { weekday: 'long', day: 'numeric', month: 'long' });
    const low = d.peptides.map((p) => { const u = dailyUse(p, d.schedules); return { p, days: u > 0 ? Math.floor(totalLeft(p) / u) : null }; }).filter((x) => x.days !== null && x.days <= x.p.reorderDays);
    return h('div', {},
      h('div', { class: 'kick' }, wdLong), h('div', { class: 'h1' }, 'Heute'),
      h('div', { style: 'position:relative;width:300px;height:300px;margin:18px auto 0' }, ring, center),
      low.length ? h('div', { class: 'card', style: 'border-color:rgba(255,181,71,.35)' }, low.map((x) => h('div', { class: 'row between' }, h('b', {}, `Vorrat knapp: ${x.p.name}`), h('span', { class: 'mono', style: 'color:var(--warn)' }, `~${x.days} Tage`)))) : null,
      planned.length ? h('div', { class: 'card' }, h('div', { class: 'h2' }, 'Heute geplant'),
        planned.map((x) => h('div', { class: 'plan' }, h('span', { style: `width:10px;height:10px;border-radius:5px;background:${hsl(x.p.hue || 200)}` }),
          h('span', { class: 'mono muted', style: 'width:46px;font-size:13px' }, x.sc.time), h('b', { style: 'flex:1' }, x.p.name),
          h('span', { class: 'mono muted small' }, doseText(x.p, x.sc.units)), h('span', { class: 'ok' + (x.log ? ' done' : '') }, x.log ? '✓' : '·'))),
        h('p', { class: 'muted small', style: 'margin:10px 0 0' }, 'Abhaken geht in der App, dann stimmt dein Vorrat.')) : null);
  }

  // --- Vials: shelf with animated liquid ------------------------------------
  let selVial = '';
  function vialSvg(p, size) {
    const w = size, H = size * 2, top = H * 0.22, bh = H - top - 2, fill = p.mgPerVial > 0 ? Math.max(0, Math.min(1, p.currentLeft / p.mgPerVial)) : 0;
    const body = `M${w * 0.14} ${top} H${w * 0.86} V${H - w * 0.2} Q${w * 0.86} ${H - 2} ${w * 0.6} ${H - 2} H${w * 0.4} Q${w * 0.14} ${H - 2} ${w * 0.14} ${H - w * 0.2} Z`;
    const id = 'v' + p.id.replace(/\W/g, '') + size, hue = p.hue || 200;
    const svg = s('svg', { width: w, height: H, viewBox: `0 0 ${w} ${H}`, 'aria-hidden': 'true' });
    const defs = s('defs', {}), clip = s('clipPath', { id: id + 'c' }), lg = s('linearGradient', { id: id + 'l', x1: 0, y1: 0, x2: 0, y2: 1 });
    clip.append(s('path', { d: body }));
    lg.append(s('stop', { offset: 0, 'stop-color': `hsl(${hue},95%,70%)`, 'stop-opacity': .95 }), s('stop', { offset: 1, 'stop-color': `hsl(${hue + 30},90%,45%)`, 'stop-opacity': .9 }));
    defs.append(clip, lg);
    const g = s('g', { 'clip-path': `url(#${id}c)` });
    const liq = s('rect', { class: 'liq', x: 0, width: w, y: top + bh * (1 - fill), height: bh * fill + 2, fill: `url(#${id}l)` });
    g.append(liq);
    svg.append(defs, s('rect', { x: w * 0.24, y: 2, width: w * 0.52, height: H * 0.11, rx: 4, fill: `hsl(${hue},30%,30%)` }),
      s('rect', { x: w * 0.2, y: H * 0.11, width: w * 0.6, height: H * 0.08, rx: 3, fill: '#C9CEDF', opacity: .75 }), g,
      s('path', { d: body, fill: 'rgba(255,255,255,.06)', stroke: 'rgba(255,255,255,.35)', 'stroke-width': 1.2 }),
      s('rect', { x: w * 0.24, y: top + 6, width: w * 0.07, height: bh * 0.6, rx: 3, fill: '#fff', opacity: .22 }));
    requestAnimationFrame(() => requestAnimationFrame(() => { liq.style.transform = 'scaleY(1)'; }));
    return svg;
  }
  function viewVials() {
    const d = state.data;
    const inStock = d.peptides.reduce((n, p) => n + stockCount(p), 0);
    const sel = d.peptides.find((p) => p.id === selVial) || d.peptides[0];
    const head = [h('div', { class: 'kick' }, `${d.peptides.length} aktiv · ${inStock} im Lager`), h('div', { class: 'h1' }, 'Deine Vials')];
    if (!sel) return h('div', {}, head, h('div', { class: 'card' }, h('p', { class: 'muted', style: 'margin:0' }, 'Noch keine Vials. Du legst sie in der App an, dann erscheinen sie hier.')));
    const daysOf = (p) => { const u = dailyUse(p, d.schedules); return u > 0 ? Math.floor(totalLeft(p) / u) : null; };
    const shelf = h('div', { class: 'shelf' }, d.peptides.map((p) => {
      const on = p.id === sel.id, days = daysOf(p);
      return h('button', { class: 'vial', 'aria-pressed': on ? 'true' : 'false', onclick: () => { selVial = p.id; render(true); } },
        vialSvg(p, on ? 58 : 48), h('b', {}, p.name),
        h('span', { class: 'mono small', style: days !== null && days <= p.reorderDays ? 'color:var(--warn)' : 'color:var(--muted)' }, days === null ? 'kein Plan' : `~${days} Tage`));
    }));
    const days = daysOf(sel), use = dailyUse(sel, d.schedules);
    const cost = sel.price && sel.mgPerVial > 0 && use > 0 ? (sel.price / sel.mgPerVial) * use * 30 : null;
    const statDays = h('b', {}, '–'); if (days !== null) countUp(statDays, days, (n) => String(Math.round(n)));
    const plans = d.schedules.filter((x) => x.peptideId === sel.id);
    return h('div', {}, head, shelf,
      h('div', { style: 'height:2px;margin-top:6px;background:linear-gradient(90deg,transparent,rgba(255,255,255,.35),transparent)' }),
      h('div', { class: 'card', style: 'padding:20px' },
        h('div', { class: 'row between', style: 'align-items:baseline' }, h('div', { class: 'h1', style: 'font-size:18px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap' }, sel.name), h('span', { class: 'mono muted small' }, `${de(sel.mgPerVial)} mg · ${de(sel.waterMl)} ml`)),
        sel.pen ? h('div', { class: 'mono small', style: 'color:var(--cyan);margin-top:6px' }, 'Fertigpen') : null,
        (sel.parts || []).length ? h('div', { class: 'mono small', style: 'color:var(--cyan);margin-top:6px' }, sel.parts.map((x) => `${de(x.mg)} mg ${x.name}`).join(' + ')) : null,
        h('div', { class: 'stats' }, h('div', {}, statDays, h('span', {}, 'Tage Vorrat')), h('div', {}, h('b', {}, String(stockCount(sel))), h('span', {}, sel.pen ? 'Pens im Lager' : 'Vials im Lager')),
          h('div', {}, h('b', {}, cost !== null ? `${Math.round(cost)} €` : '–'), h('span', {}, 'pro Monat'))),
        h('div', { class: 'mono muted small', style: 'margin-top:10px' }, `Offen: ${de(sel.currentLeft)} von ${de(sel.mgPerVial)} mg${stockCount(sel) ? ` · Lager ${sel.stock.map((g) => `${g.count}×${de(g.mg)}`).join(', ')} mg` : ''}`),
        sel.lot || sel.vendor ? h('div', { class: 'mono muted small', style: 'margin-top:4px' }, [sel.lot ? `Charge ${sel.lot}` : '', sel.vendor || ''].filter(Boolean).join(' · ')) : null),
      h('div', { class: 'card' }, h('div', { class: 'h2' }, 'Plan'),
        plans.length ? plans.map((x) => h('div', { class: 'plan' }, h('span', { class: 'mono', style: 'width:52px' }, x.time), h('span', { style: 'flex:1' }, planText(x)),
          h('span', { class: 'mono muted small' }, sel.pen ? doseText(sel, x.units) : `${de(x.units)} Units = ${de(x.units * mgPerUnit(sel))} mg`)))
        : h('p', { class: 'muted', style: 'margin:0' }, 'Kein Plan.'),
        h('p', { class: 'muted small', style: 'margin:12px 0 0' }, 'Vials, Plan und Injektionen änderst du in der App, damit dein Vorrat stimmt.')));
  }

  // --- Ich: tiles and timeline -------------------------------------------
  function viewIch() {
    const d = state.data, m = d.metrics, now = Date.now();
    const weights = m.filter((x) => x.kind === 'weight').sort((a, b) => a.at.localeCompare(b.at)).slice(-30);
    const bp = m.filter((x) => x.kind === 'bp').sort((a, b) => b.at.localeCompare(a.at))[0];
    const mood7 = m.filter((x) => x.kind === 'mood' && now - new Date(x.at) < 7 * 864e5);
    const moodAvg = mood7.length ? mood7.reduce((n, x) => n + x.mood, 0) / mood7.length : 0;
    const sym7 = m.filter((x) => x.kind === 'symptom' && now - new Date(x.at) < 7 * 864e5).length;
    const lastMeasure = m.filter((x) => x.kind === 'measure').sort((a, b) => b.at.localeCompare(a.at))[0];
    const spark = h('div', { style: 'height:26px;margin-top:6px' });
    if (weights.length > 1) {
      const vals = weights.map((w) => w.kg), lo = Math.min(...vals), hi = Math.max(...vals), span = hi - lo || 1, W = 130, H = 26;
      const pts = vals.map((v, i) => [(i / (vals.length - 1)) * W, H - 4 - ((v - lo) / span) * (H - 8)]);
      const line = pts.map(([x, y], i) => `${i ? 'L' : 'M'}${x.toFixed(1)} ${y.toFixed(1)}`).join(' ');
      const svg = s('svg', { viewBox: `0 0 ${W} ${H}`, width: '100%', height: H, preserveAspectRatio: 'none', 'aria-hidden': 'true' });
      const defs = s('defs', {}), lg = s('linearGradient', { id: 'sp', x1: 0, y1: 0, x2: 0, y2: 1 });
      lg.append(s('stop', { offset: 0, 'stop-color': '#10E0A0', 'stop-opacity': .35 }), s('stop', { offset: 1, 'stop-color': '#10E0A0', 'stop-opacity': 0 })); defs.append(lg);
      const area = s('path', { d: `${line} L${W} ${H} L0 ${H} Z`, fill: 'url(#sp)' }), path = s('path', { d: line, stroke: '#10E0A0', 'stroke-width': 2, fill: 'none', pathLength: 1, 'stroke-dasharray': 1 });
      path.animate([{ strokeDashoffset: 1 }, { strokeDashoffset: 0 }], { duration: 1200, easing: 'cubic-bezier(.2,.8,.2,1)', fill: 'backwards' });
      area.animate([{ opacity: 0 }, { opacity: 1 }], { duration: 900, delay: 400, fill: 'backwards' });
      svg.append(defs, area, path); spark.append(svg);
    }
    const kgDelta = weights.length > 1 ? weights.at(-1).kg - weights[0].kg : 0;
    const tile = (title, value, foot, extra, kindStart, i, footColor) => h('button', { class: 'tile in', style: `animation-delay:${i * 60}ms`, onclick: () => openAdd(kindStart), 'aria-label': `${title} ${value}, neuen Wert eintragen` },
      h('div', { class: 't' }, title), value instanceof Node ? value : h('div', { class: 'v' }, value), extra || null, h('div', { class: 'f', style: footColor ? `color:${footColor}` : '' }, foot));
    const kgEl = h('div', { class: 'v' }, '–'); if (weights.length) countUp(kgEl, weights.at(-1).kg, (n) => n.toFixed(1).replace('.', ','));
    const dots = h('div', { style: 'display:flex;gap:4px;margin-top:8px' }, [1, 2, 3, 4, 5].map((i) => h('span', { style: `width:10px;height:10px;border-radius:5px;background:${i <= Math.round(moodAvg) ? 'var(--cyan)' : 'rgba(255,255,255,.15)'}` })));
    const name = (id) => (d.peptides.find((p) => p.id === id) || {}).name || 'Peptid';
    const items = [
      ...d.logs.map((l) => { const p = d.peptides.find((x) => x.id === l.peptideId) || {}; return { id: l.id, at: l.at, color: '#22D3EE', title: `${name(l.peptideId)} · ${p.pen ? `${de(l.mg)} mg` : `${de(l.units)} Units`}`, sub: l.site || 'Injektion' }; }),
      ...m.map((x) => ({ id: x.id, at: x.at, color: kindColor[x.kind] || '#10E0A0', title: metricText(x), sub: ['note', 'symptom'].includes(x.kind) ? kindName[x.kind] : '', del: true })),
    ].sort((a, b) => b.at.localeCompare(a.at)).slice(0, 80);
    const dayLabel = (iso) => { const dd = new Date(iso), diff = Math.round((new Date().setHours(0, 0, 0, 0) - new Date(dd).setHours(0, 0, 0, 0)) / 864e5); return (diff === 0 ? 'Heute' : diff === 1 ? 'Gestern' : `${pad(dd.getDate())}.${pad(dd.getMonth() + 1)}.`) + ` · ${pad(dd.getHours())}:${pad(dd.getMinutes())}`; };
    return h('div', {},
      h('div', { class: 'kick' }, 'Körper & Tagebuch'),
      h('div', { class: 'row between' }, h('div', { class: 'h1' }, 'Dein Verlauf'), h('button', { class: 'rbtn', 'aria-label': 'Neuen Wert eintragen', onclick: () => openAdd() }, '+')),
      h('div', { class: 'tiles' },
        tile('Gewicht', kgEl, weights.length > 1 ? `${kgDelta <= 0 ? '−' : '+'}${Math.abs(kgDelta).toFixed(1).replace('.', ',')} kg` : 'kg', spark, 'weight', 0, kgDelta < 0 ? 'var(--emerald)' : ''),
        tile('Blutdruck', bp ? `${bp.sys}/${bp.dia}` : '–', bp && bp.pulse ? `Puls ${bp.pulse}` : ' ', null, 'bp', 1),
        tile('Befinden', moodAvg ? `${de(moodAvg)}/5` : '–', '7-Tage-Schnitt', dots, 'mood', 2)),
      h('div', { class: 'tiles two' },
        tile('Nebenwirkungen', sym7 ? `${sym7} in 7 Tagen` : '+ eintragen', ' ', null, 'symptom', 3),
        tile('Körpermaße', lastMeasure ? metricText(lastMeasure) : '+ eintragen', ' ', null, 'measure', 4)),
      h('div', { class: 'h2', style: 'margin-top:26px' }, 'Alles an einem Ort'),
      items.length ? items.map((e, i) => h('div', { class: 'feed in', style: `animation-delay:${Math.min(i, 12) * 35}ms` },
        h('span', { class: 'dot', style: `background:${e.color}` }), h('div', { class: 'when' }, dayLabel(e.at)),
        h('div', { class: 'row between', style: 'align-items:flex-start' }, h('div', { style: 'min-width:0' }, h('div', { class: 'ti' }, e.title), e.sub ? h('div', { class: 'muted', style: 'font-size:13px' }, e.sub) : null),
          e.del ? h('button', { class: 'del', 'aria-label': `${e.title} löschen`, onclick: async (ev) => {
            const b = ev.currentTarget;
            if (b.dataset.sure !== '1') { b.dataset.sure = '1'; b.textContent = 'Wirklich löschen?'; return; }
            b.disabled = true;
            try { await change((x) => ({ ...x, metrics: x.metrics.filter((mm) => mm.id !== e.id), deleted: [...(x.deleted || []), e.id].slice(-2000) })); } catch (er) { b.textContent = er.message; }
          } }, 'Löschen') : null)))
        : h('p', { class: 'muted' }, 'Noch keine Einträge. Tippe auf +.'));
  }

  // --- Konto ----------------------------------------------------------------
  function viewKonto() {
    const st = state.updatedAt ? new Date(state.updatedAt).toLocaleString('de-DE', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' }) : 'noch nie';
    return h('div', {},
      h('div', { class: 'kick' }, 'Einstellungen'), h('div', { class: 'h1' }, 'Konto'),
      h('div', { class: 'card' }, h('div', { class: 'row', style: 'gap:14px' }, orb(44), h('div', { style: 'min-width:0' }, h('b', { style: 'overflow-wrap:anywhere' }, email), h('div', { class: 'muted small' }, `Zuletzt abgeglichen: ${st}`))),
        h('div', { class: 'row', style: 'margin-top:16px;gap:10px;flex-wrap:wrap' }, h('button', { class: 'ghost', onclick: () => load().catch(() => {}) }, 'Neu laden'), h('button', { class: 'ghost', onclick: signOut }, 'Abmelden'))),
      h('div', { class: 'card' }, h('div', { class: 'h2' }, 'So hängt es zusammen'),
        h('p', { class: 'muted', style: 'margin:0;line-height:1.6' }, 'Was du hier einträgst, holt sich die App beim nächsten Öffnen. Vials, Plan und Injektionen änderst du in der App, damit dein Vorrat stimmt. Fotos bleiben nur auf deinem Handy. Passwort und Konto-Löschung findest du in der App unter Einstellungen → Konto.')));
  }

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
    const close = () => sheet.replaceChildren();
    const btn = h('button', { class: 'grad', type: 'button', onclick: async () => { btn.disabled = true; await save(); btn.disabled = false; } }, 'Speichern');
    sheet.replaceChildren(h('div', { class: 'veil', onclick: (e) => e.target === e.currentTarget && close() },
      h('div', { class: 'panel', role: 'dialog', 'aria-modal': 'true', 'aria-label': 'Neuer Wert' },
        h('div', { class: 'row between', style: 'margin-bottom:14px' }, h('div', { class: 'h1', style: 'font-size:20px' }, 'Neuer Wert'), h('button', { class: 'ghost', onclick: close }, 'Schließen')),
        body, btn, err)));
    const first = sheet.querySelector('input,textarea'); if (first) first.focus();
  }

  if (token) load().catch((e) => { if (token) app.replaceChildren(h('p', { class: 'err' }, e.message)); });
  else loginView();
})();
