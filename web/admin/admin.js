const csrf = document.body.dataset.csrf;
document.querySelectorAll('form[data-confirm]').forEach(f => f.addEventListener('submit', e => { if (!confirm(f.dataset.confirm)) e.preventDefault(); }));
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
