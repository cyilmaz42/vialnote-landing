const csrf = document.body.dataset.csrf;
// Rückfrage im Seitendesign statt Browser-Popup. Rote Knöpfe (class danger) löschen etwas: erst der ganz durchgezogene Regler gibt sie frei.
function ask(text, label, danger) {
  const make = (tag, cls, txt = '') => { const e = document.createElement(tag); e.className = cls; e.textContent = txt; return e; };
  const [, title, rest] = text.match(/^(.*?\?)(?:\s+([\s\S]*))?$/) || [, text];
  const d = make('dialog', 'ask'), head = make('h2', '', title), row = make('div', 'askrow');
  const no = make('button', 'btn ghost', 'Abbrechen'), yes = make('button', danger ? 'btn askdel' : 'btn', label);
  head.id = 'ask-h'; d.setAttribute('aria-labelledby', 'ask-h');
  d.append(head, ...(rest || '').split('\n\n').filter(Boolean).map(t => make('p', t.startsWith('ACHTUNG') ? 'askwarn' : '', t)));
  if (danger) {
    const r = make('input', 'askslide'), wrap = make('label', 'askwrap'), hint = make('span', '', 'Ganz nach rechts ziehen');
    Object.assign(r, { type: 'range', min: 0, max: 100, value: 0 });
    r.setAttribute('aria-label', 'Zum Freigeben ganz nach rechts schieben, mit der Tastatur Pfeil rechts');
    yes.disabled = true;
    const show = () => { const v = +r.value; wrap.style.setProperty('--v', v / 100); yes.disabled = v < 100; hint.textContent = v < 100 ? 'Ganz nach rechts ziehen' : 'Freigegeben'; };
    const back = () => { r.value = r.value < 95 ? 0 : 100; show(); };
    // Ein Klick auf die Leiste darf nicht ans Ende springen: nur der Griff (52 px) lässt sich ziehen
    const grip = e => { const b = r.getBoundingClientRect(), x = (e.touches ? e.touches[0] : e).clientX - b.left - r.value / 100 * (b.width - 52); if (x < 0 || x > 52) e.preventDefault(); };
    r.addEventListener('mousedown', grip); r.addEventListener('touchstart', grip, { passive: false });
    ['pointerup', 'pointercancel', 'touchend', 'blur'].forEach(n => r.addEventListener(n, () => setTimeout(back)));
    r.addEventListener('input', show);
    r.addEventListener('keydown', e => { const k = { ArrowRight: 10, ArrowUp: 10, ArrowLeft: -10, ArrowDown: -10 }[e.key]; if (k) { e.preventDefault(); r.value = +r.value + k; show(); } });
    wrap.append(r, hint); d.append(wrap);
  }
  row.append(no, yes); d.append(row); document.body.append(d);
  return new Promise(done => {
    no.onclick = () => d.close(); yes.onclick = () => d.close('ja');
    d.addEventListener('click', e => { if (e.target === d) { const b = d.getBoundingClientRect(); if (e.clientX < b.left || e.clientX > b.right || e.clientY < b.top || e.clientY > b.bottom) d.close(); } });
    d.addEventListener('close', () => { d.remove(); done(d.returnValue === 'ja'); });
    d.showModal(); no.focus();
  });
}
document.querySelectorAll('form[data-confirm]').forEach(f => f.addEventListener('submit', async e => {
  if (f.dataset.ok) return;
  e.preventDefault();
  const b = e.submitter;
  if (await ask(f.dataset.confirm, b?.textContent.trim() || 'Weiter', b?.classList.contains('danger'))) {
    f.dataset.ok = '1';
    try { f.requestSubmit(b); } finally { delete f.dataset.ok; } // Freigabe gilt nur für dieses eine Absenden
  }
}));
// Nach dem Absenden sperren (erst danach, sonst fehlt der Button-Wert im Formular)
document.querySelectorAll('form[data-once]').forEach(f => f.addEventListener('submit', e => { if (!e.defaultPrevented) setTimeout(() => f.querySelectorAll('button').forEach(b => { b.disabled = true; })); }));
document.querySelectorAll('[data-autosubmit]').forEach(s => s.addEventListener('change', () => s.form.submit()));
document.querySelectorAll('[data-copy]').forEach(b => b.addEventListener('click', async () => {
  await navigator.clipboard.writeText(document.getElementById(b.dataset.copy).value);
  const t = b.textContent; b.textContent = 'Kopiert ✓'; setTimeout(() => b.textContent = t, 1500);
}));
document.querySelectorAll('[data-theme-toggle]').forEach(b => b.addEventListener('click', () => {
  const t = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
  document.documentElement.dataset.theme = t; localStorage.setItem('vn-theme', t);
}));
document.querySelectorAll('[data-chip]').forEach(c => c.addEventListener('click', () => { const a = document.getElementById('ai-free'); a.value = c.textContent; a.focus(); }));

// Änderungen im Textfeld in den mailto-Link übernehmen
const mailto = document.getElementById('m-mailto');
const updMailto = () => { if (mailto) mailto.href = 'mailto:' + encodeURIComponent(mailto.dataset.to) + '?subject=' + encodeURIComponent(document.getElementById('m-subject').value) + '&body=' + encodeURIComponent(document.getElementById('m-body').value); };
['m-subject', 'm-body'].forEach(id => document.getElementById(id)?.addEventListener('input', updMailto));

// KI-Entwurf anfordern und ins Zielfeld schreiben
document.querySelectorAll('[data-ai]').forEach(btn => btn.addEventListener('click', async () => {
  const status = btn.closest('.card, label, form')?.querySelector('[data-ai-status]') || document.querySelector('[data-ai-status]');
  const out = document.getElementById(btn.dataset.aiOut);
  const payload = { kind: btn.dataset.ai, id: +(btn.dataset.aiId || 0), extra: document.getElementById(btn.dataset.aiExtra)?.value || '' };
  if ('aiForm' in btn.dataset) payload.fields = Object.fromEntries(new FormData(btn.form));
  const label = btn.textContent;
  btn.disabled = true; btn.textContent = 'Schreibt …'; btn.classList.add('busy');
  if (status) status.textContent = '';
  try {
    const res = await fetch('api.php?r=ai', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF': csrf }, body: JSON.stringify(payload) });
    const data = await res.json().catch(() => ({ ok: false, error: 'Unerwartete Antwort vom Server.' }));
    if (!data.ok) throw new Error(data.error || 'Fehler');
    let text = data.text;
    const subj = document.getElementById(btn.dataset.aiSubject || '');
    const m = text.match(/^Betreff:\s*(.+)\n+/);
    if (m) { if (subj) subj.value = m[1].trim(); text = text.slice(m[0].length); }
    out.value = text; out.dispatchEvent(new Event('input'));
    if (status) status.textContent = 'Entwurf erstellt. Bitte gegenlesen.';
  } catch (e) {
    if (status) status.textContent = e.message;
  } finally {
    btn.disabled = false; btn.textContent = label; btn.classList.remove('busy');
  }
}));

// Zahlen hochzählen lassen
if (!matchMedia('(prefers-reduced-motion: reduce)').matches) document.querySelectorAll('[data-count]').forEach(el => {
  const end = +el.dataset.count; if (!end) return;
  const t0 = performance.now(), dur = 900;
  const step = t => { const k = Math.min(1, (t - t0) / dur); el.textContent = Math.round(end * (1 - Math.pow(1 - k, 3))); if (k < 1) requestAnimationFrame(step); };
  requestAnimationFrame(step);
});

// Leiste einklappen
document.querySelectorAll('[data-rail]').forEach(b => b.addEventListener('click', () => {
  const on = document.documentElement.classList.toggle('rail'); localStorage.setItem('vn-rail', on ? '1' : '0');
}));
// Maus-Spotlight
document.addEventListener('pointermove', e => {
  const c = e.target.closest?.('.card'); if (!c) return;
  const r = c.getBoundingClientRect(); c.style.setProperty('--mx', (e.clientX - r.left) + 'px'); c.style.setProperty('--my', (e.clientY - r.top) + 'px');
}, { passive: true });

// Menü: gleitende Markierung
const list = document.querySelector('.navlist'), glide = list?.querySelector('.glide');
const moveGlide = a => {
  if (!glide) return;
  if (!a || a.classList.contains('hide')) { glide.classList.remove('show'); return; }
  glide.style.transform = `translateY(${a.offsetTop}px)`; glide.style.height = a.offsetHeight + 'px';
  glide.style.setProperty('--tc', getComputedStyle(a).getPropertyValue('--tc')); glide.classList.add('show');
};
const active = () => list?.querySelector('a.on');
if (list) {
  moveGlide(active());
  list.addEventListener('pointerover', e => { const a = e.target.closest('a'); if (a) moveGlide(a); });
  list.addEventListener('pointerleave', () => moveGlide(active()));
  addEventListener('resize', () => moveGlide(active()));
  new MutationObserver(() => setTimeout(() => moveGlide(active()), 50)).observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });
}
// Menü durchsuchen, Strg+K fokussiert, Enter öffnet den ersten Treffer
const ns = document.querySelector('[data-navsearch]');
ns?.addEventListener('input', () => {
  const q = ns.value.trim().toLowerCase();
  list.querySelectorAll('a').forEach(a => a.classList.toggle('hide', !!q && !a.textContent.toLowerCase().includes(q)));
  list.querySelectorAll('.group').forEach(g => { let n = g.nextElementSibling, any = false; while (n && n.tagName === 'A') { any ||= !n.classList.contains('hide'); n = n.nextElementSibling; } g.classList.toggle('hide', !any); });
  moveGlide(list.querySelector('a:not(.hide)') && q ? list.querySelector('a:not(.hide)') : active());
});
ns?.addEventListener('keydown', e => { if (e.key === 'Enter') { const a = list.querySelector('a:not(.hide)'); if (a) location.href = a.href; } if (e.key === 'Escape') { ns.value = ''; ns.dispatchEvent(new Event('input')); ns.blur(); } });
addEventListener('keydown', e => { if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k' && ns) { e.preventDefault(); if (document.documentElement.classList.contains('rail')) document.querySelector('[data-rail]').click(); ns.focus(); } });
// Neu-Menü bei Klick daneben schließen
addEventListener('click', e => document.querySelectorAll('.newmenu[open]').forEach(d => { if (!d.contains(e.target)) d.open = false; }));

// Tester-Einladung: WhatsApp-Link folgt dem Text, Klick markiert als eingeladen
const wa = document.getElementById('t-wa');
if (wa) {
  document.getElementById('t-msg').addEventListener('input', e => { wa.href = 'https://wa.me/' + wa.dataset.num + '?text=' + encodeURIComponent(e.target.value); });
  wa.addEventListener('click', () => {
    const fd = new FormData(); fd.set('csrf', csrf); fd.set('p', 'testers'); fd.set('action', 'invited'); fd.set('id', wa.dataset.id); fd.set('ajax', '1');
    fetch('./', { method: 'POST', body: fd, keepalive: true }).then(() => setTimeout(() => location.reload(), 1500)).catch(() => {});
  });
}

// Medien hochladen: in Teilen à 700 KB, weil der Webspace große Anfragen ablehnt
document.querySelectorAll('[data-upload]').forEach(b => b.addEventListener('click', async () => {
  const file = document.getElementById(b.dataset.upload).files[0];
  const st = b.parentElement.querySelector('[data-upload-status]');
  if (!file) { st.textContent = 'Erst eine Datei wählen.'; return; }
  const id = Array.from(crypto.getRandomValues(new Uint8Array(12)), x => x.toString(16).padStart(2, '0')).join('');
  const CH = 700 * 1024;
  b.disabled = true;
  try {
    for (let off = 0; off < file.size || off === 0; off += CH) {
      const last = off + CH >= file.size;
      st.textContent = 'Lädt … ' + Math.round(Math.min(off + CH, file.size) / file.size * 100) + ' %';
      const res = await fetch('api.php?r=upload', { method: 'POST', body: file.slice(off, off + CH), headers: {
        'X-CSRF': csrf, 'X-Upload-Id': id, 'X-Name': encodeURIComponent(file.name), 'X-Offset': String(off), 'X-Final': last ? '1' : '0', 'X-Row': b.dataset.row || '0' } });
      const j = await res.json().catch(() => ({ ok: false, error: 'Server-Fehler (HTTP ' + res.status + ')' }));
      if (!j.ok) throw new Error(j.error || 'Fehler');
      if (last) { st.textContent = 'Fertig, wird angehängt …'; location.reload(); return; }
    }
  } catch (e) { st.textContent = 'Nicht hochgeladen: ' + e.message; b.disabled = false; }
}));

// Mail senden: Knopf und Rückfrage sagen, ob sie sofort rausgeht oder geplant wird
document.querySelectorAll('input[name=wann]').forEach(w => {
  const f = w.form, b = f.querySelector('button[value=send]'), warn = (f.dataset.confirm.match(/ACHTUNG.*/) || [''])[0], an = f.dataset.confirm.split('?')[0].replace(/ absenden$/, '');
  const upd = () => {
    const t = w.value && new Date(w.value).toLocaleString('de-DE', { dateStyle: 'medium', timeStyle: 'short' });
    b.textContent = t ? 'Einplanen' : 'Jetzt senden';
    f.dataset.confirm = an + (t ? ' einplanen? Sie geht am ' + t + ' Uhr von selbst raus.' : ' jetzt senden? Sie geht sofort raus.') + (warn && '\n\n' + warn);
  };
  w.addEventListener('input', upd); upd();
});
