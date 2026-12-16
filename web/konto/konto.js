// Web-Konto: dieselben Daten wie in der App (GET/POST /api/app/sync.php). Nutzertext nur über textContent.
'use strict';
(() => {
  const app = document.getElementById('app'), who = document.getElementById('who');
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
        return render();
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

  function loginView() {
    who.textContent = '';
    const err = h('div', { class: 'k-err', role: 'alert' });
    const mail = h('input', { class: 'field', type: 'email', autocomplete: 'email', required: true, placeholder: 'E-Mail', 'aria-label': 'E-Mail' });
    const pw = h('input', { class: 'field', type: 'password', autocomplete: 'current-password', required: true, placeholder: 'Passwort', 'aria-label': 'Passwort', style: 'margin-top:10px' });
    const btn = h('button', { class: 'btn', type: 'submit', style: 'margin-top:14px;width:100%' }, 'Anmelden');
    const form = h('form', { class: 'glass k-card k-fade', style: 'max-width:420px;margin:60px auto 0;padding:28px', onsubmit: async (ev) => {
      ev.preventDefault(); err.textContent = ''; btn.disabled = true;
      try {
        const r = await api('login.php', { email: mail.value, password: pw.value });
        token = r.token; email = r.user.email;
        sessionStorage.setItem('vn_token', token); sessionStorage.setItem('vn_email', email);
        await load();
      } catch (e) { err.textContent = e.message; } finally { btn.disabled = false; }
    } },
      h('h1', { class: 'k-h', style: 'font-size:24px' }, 'Mein Vialnote'),
      h('p', { class: 'k-muted', style: 'line-height:1.6;margin:0 0 18px' }, 'Melde dich mit deinem App-Konto an. Hier siehst du deine Einträge und Werte am PC und kannst neue Werte eintragen. Die App gleicht sie automatisch ab.'),
      mail, pw, btn, err,
      h('p', { class: 'k-muted', style: 'font-size:13px;margin:14px 0 0' }, 'Passwort vergessen? In der App unter Einstellungen → Konto kannst du es zurücksetzen.'));
    app.replaceChildren(form);
    mail.focus();
  }

  async function load() {
    app.replaceChildren(h('p', { class: 'k-muted', style: 'margin-top:40px' }, 'Lade deine Daten …'));
    const r = await api('sync.php');
    state = { data: Object.assign({ peptides: [], schedules: [], logs: [], metrics: [] }, r.data || {}), version: r.version };
    render();
  }

  function render() {
    const d = state.data;
    who.replaceChildren(h('span', {}, email), h('button', { class: 'k-ghost', onclick: signOut }, 'Abmelden'));
    if (!d.peptides.length && !d.logs.length && !d.metrics.length) {
      app.replaceChildren(h('div', { class: 'glass k-card k-fade' }, h('h1', { class: 'k-h' }, 'Noch keine Daten'),
        h('p', { class: 'k-muted' }, 'Melde dich in der App mit demselben Konto an. Deine Daten erscheinen hier, sobald die App sie abgeglichen hat. Du kannst aber schon Werte eintragen.')), addCard(), feedCard());
      return;
    }
    app.replaceChildren(tiles(), h('div', { class: 'k-cols' }, h('div', {}, vialsCard(), addCard()), feedCard()));
  }

  function tiles() {
    const m = state.data.metrics, now = Date.now();
    const weights = m.filter((x) => x.kind === 'weight').sort((a, b) => a.at.localeCompare(b.at)).slice(-30);
    const bp = m.filter((x) => x.kind === 'bp').sort((a, b) => b.at.localeCompare(a.at))[0];
    const mood7 = m.filter((x) => x.kind === 'mood' && now - new Date(x.at) < 7 * 864e5);
    const sym7 = m.filter((x) => x.kind === 'symptom' && now - new Date(x.at) < 7 * 864e5).length;
    const logs30 = state.data.logs.filter((l) => now - new Date(l.at) < 30 * 864e5).length;
    const spark = h('div', { style: 'margin-top:8px' });
    if (weights.length > 1) {
      const vals = weights.map((w) => w.kg), lo = Math.min(...vals), hi = Math.max(...vals), span = hi - lo || 1, W = 160, H = 32;
      const pts = vals.map((v, i) => `${((i / (vals.length - 1)) * W).toFixed(1)},${(H - 3 - ((v - lo) / span) * (H - 6)).toFixed(1)}`).join(' ');
      const svg = s('svg', { viewBox: `0 0 ${W} ${H}`, width: '100%', height: H, preserveAspectRatio: 'none', 'aria-hidden': 'true' });
      const line = s('polyline', { points: pts, fill: 'none', stroke: '#10E0A0', 'stroke-width': 2, 'stroke-dasharray': 400, 'stroke-dashoffset': 400 });
      line.animate([{ strokeDashoffset: 400 }, { strokeDashoffset: 0 }], { duration: 1200, easing: 'cubic-bezier(.2,.8,.2,1)', fill: 'forwards' });
      svg.append(line); spark.append(svg);
    }
    const tile = (label, value, foot, extra, i) => h('div', { class: 'glass k-tile k-fade', style: `animation-delay:${i * 60}ms` }, h('small', {}, label), h('b', {}, value), extra || null, h('small', {}, foot));
    return h('div', { class: 'k-grid' },
      tile('Gewicht', weights.length ? `${de(weights.at(-1).kg)} kg` : '–', weights.length > 1 ? `${weights.at(-1).kg - weights[0].kg <= 0 ? '−' : '+'}${de(Math.abs(weights.at(-1).kg - weights[0].kg))} kg im Verlauf` : ' ', spark, 0),
      tile('Blutdruck', bp ? `${bp.sys}/${bp.dia}` : '–', bp && bp.pulse ? `Puls ${bp.pulse}` : ' ', null, 1),
      tile('Befinden', mood7.length ? `${de(mood7.reduce((n, x) => n + x.mood, 0) / mood7.length)}/5` : '–', '7-Tage-Schnitt', null, 2),
      tile('Einträge', String(logs30), 'in 30 Tagen', null, 3),
      tile('Nebenwirkungen', String(sym7), 'in 7 Tagen', null, 4));
  }

  function vialsCard() {
    const d = state.data;
    return h('section', { class: 'glass k-card k-fade' }, h('h2', { class: 'k-h' }, 'Deine Vials und Plan'),
      d.peptides.length ? d.peptides.map((p) => {
        const use = dailyUse(p, d.schedules), days = use > 0 ? Math.floor(totalLeft(p) / use) : null;
        const fill = p.mgPerVial > 0 ? Math.max(0, Math.min(1, p.currentLeft / p.mgPerVial)) : 0;
        const bar = h('div', { class: 'k-bar' }, h('i', { style: 'width:0' }));
        requestAnimationFrame(() => requestAnimationFrame(() => { bar.firstChild.style.width = `${Math.round(fill * 100)}%`; }));
        const plans = d.schedules.filter((x) => x.peptideId === p.id);
        return h('div', { class: 'k-row', style: 'display:block' },
          h('div', { style: 'display:flex;gap:10px;align-items:center;justify-content:space-between' },
            h('div', { style: 'display:flex;gap:10px;align-items:center' }, h('span', { class: 'k-dot', style: `background:${hsl(p.hue || 200)}` }), h('strong', {}, p.name), p.pen ? h('span', { class: 'k-mono' }, 'Pen') : null),
            h('span', { class: 'k-mono', style: days !== null && days <= p.reorderDays ? 'color:#FFB547' : '' }, days === null ? 'kein Plan' : `reicht ~${days} Tage`)),
          bar,
          h('div', { class: 'k-mono', style: 'margin-top:6px' }, `offen ${de(p.currentLeft)} von ${de(p.mgPerVial)} mg · Lager ${stockCount(p)}${p.lot ? ` · Charge ${p.lot}` : ''}`),
          plans.map((x) => h('div', { class: 'k-mono' }, `${x.time} Uhr · ${p.pen ? `${de(x.units * mgPerUnit(p))} mg` : `${de(x.units)} Units = ${de(x.units * mgPerUnit(p))} mg`} · ${planText(x)}`)));
      }) : h('p', { class: 'k-muted' }, 'Vials legst du in der App an.'),
      h('p', { class: 'k-muted', style: 'font-size:12px;margin:12px 0 0' }, 'Vials, Plan und Injektionen änderst du in der App, damit dein Vorrat stimmt.'));
  }

  const forms = {
    weight: [['kg', 'Gewicht (kg)', '86,4']],
    bp: [['sys', 'Oben', '125'], ['dia', 'Unten', '80'], ['pulse', 'Puls (optional)', '64']],
    mood: [],
    note: [],
    symptom: [],
    measure: [['waist', 'Taille (cm)', '88'], ['fat', 'Körperfett % (optional)', '18']],
  };
  const symptomTags = ['Übelkeit', 'Kopfschmerzen', 'Müdigkeit', 'Rötung an der Stelle', 'Schlaf schlecht', 'Weniger Hunger', 'Wassereinlagerung', 'Sonstiges'];
  let kind = 'weight';

  function addCard() {
    const err = h('div', { class: 'k-err', role: 'alert' });
    const num = (v) => Number(String(v).replace(',', '.'));
    let inputs = {};
    let mood = 0, level = 0; const tags = new Set();
    const chip = (label, on, click) => h('button', { type: 'button', class: 'k-chip', 'aria-pressed': on ? 'true' : 'false', onclick: click }, label);
    // toggles in place, so typed text stays
    const press = (ev, on, only) => { if (only) ev.currentTarget.parentNode.querySelectorAll('.k-chip').forEach((b) => b.setAttribute('aria-pressed', 'false')); ev.currentTarget.setAttribute('aria-pressed', on ? 'true' : 'false'); };
    const body = h('div');
    function draw() {
      inputs = {};
      body.replaceChildren(...[
        h('div', { class: 'k-chips', role: 'group', 'aria-label': 'Art' }, Object.keys(forms).map((k) => chip(kindName[k], kind === k, () => { kind = k; mood = 0; level = 0; tags.clear(); draw(); }))),
        forms[kind].length ? h('div', { class: 'k-fields' }, forms[kind].map(([k, label, ph]) => h('label', {}, label, inputs[k] = h('input', { class: 'field', inputmode: 'decimal', placeholder: ph })))) : null,
        kind === 'mood' ? h('div', { class: 'k-chips' }, moods.map((m, i) => chip(m, mood === i + 1, (ev) => { mood = i + 1; press(ev, true, true); }))) : null,
        kind === 'symptom' ? [h('div', { class: 'k-chips' }, symptomTags.map((t) => chip(t, tags.has(t), (ev) => { tags.has(t) ? tags.delete(t) : tags.add(t); press(ev, tags.has(t)); }))),
          h('div', { class: 'k-chips' }, [1, 2, 3].map((n) => chip(levels[n], level === n, (ev) => { level = level === n ? 0 : n; press(ev, level === n, true); })))] : null,
        ['note', 'mood', 'symptom'].includes(kind) ? (inputs.text = h('textarea', { class: 'field', placeholder: kind === 'note' ? 'Wie geht es dir heute?' : 'Notiz (optional)', 'aria-label': 'Notiz', style: 'margin-bottom:12px' })) : null,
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
    return h('section', { class: 'glass k-card k-fade', style: 'animation-delay:80ms' }, h('h2', { class: 'k-h' }, 'Neuer Wert'), body,
      h('button', { class: 'btn', type: 'button', onclick: save }, 'Speichern'), err);
  }

  function feedCard() {
    const d = state.data, name = (id) => (d.peptides.find((p) => p.id === id) || {}).name || 'Peptid';
    const items = [
      ...d.logs.map((l) => ({ id: l.id, at: l.at, color: '#22D3EE', title: `${name(l.peptideId)} · ${(d.peptides.find((p) => p.id === l.peptideId) || {}).pen ? `${de(l.mg)} mg` : `${de(l.units)} Units · ${de(l.mg)} mg`}`, sub: l.site || 'Injektion' })),
      ...d.metrics.map((m) => ({ id: m.id, at: m.at, color: kindColor[m.kind] || '#10E0A0', title: metricText(m), sub: kindName[m.kind], del: true })),
    ].sort((a, b) => b.at.localeCompare(a.at)).slice(0, 120);
    return h('section', { class: 'glass k-card k-fade', style: 'animation-delay:120ms' }, h('h2', { class: 'k-h' }, 'Verlauf'),
      items.length ? items.map((e) => h('div', { class: 'k-row' },
        h('div', { style: 'display:flex;gap:12px;align-items:flex-start;min-width:0' }, h('span', { class: 'k-dot', style: `background:${e.color};margin-top:5px` }),
          h('div', { style: 'min-width:0' }, h('div', { class: 'k-mono', style: 'font-size:11px' }, when(e.at)), h('div', { style: 'font-weight:600;overflow-wrap:anywhere' }, e.title), h('div', { class: 'k-muted', style: 'font-size:13px' }, e.sub))),
        e.del ? h('button', { class: 'k-del', 'aria-label': `${e.title} löschen`, onclick: async (ev) => {
          const b = ev.currentTarget;
          if (b.dataset.sure !== '1') { b.dataset.sure = '1'; b.textContent = 'Wirklich?'; return; }
          b.disabled = true;
          try { await change((x) => ({ ...x, metrics: x.metrics.filter((m) => m.id !== e.id), deleted: [...(x.deleted || []), e.id].slice(-2000) })); } catch (er) { alert(er.message); }
        } }, 'Löschen') : null)) : h('p', { class: 'k-muted' }, 'Noch keine Einträge.'),
      h('p', { class: 'k-muted', style: 'font-size:12px;margin:12px 0 0' }, 'Injektionen löschst du in der App, damit die Menge in deinen Vorrat zurückgeht.'));
  }

  if (token) load().catch((e) => { if (token) app.replaceChildren(h('p', { class: 'k-err' }, e.message)); });
  else loginView();
})();
