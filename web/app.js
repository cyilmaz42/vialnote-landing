const post = (url, data) =>
  fetch(url, { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify(data) })
    .then(async (r) => ({ status: r.status, body: await r.json().catch(() => ({})) }))
    .catch(() => ({ status: 0, body: {} }));

const say = (el, text, ok) => { el.textContent = text; el.className = 'msg ' + (ok ? 'ok' : 'err'); };

const ERR = {
  email: 'Bitte gib eine gültige E-Mail-Adresse ein.',
  consent: 'Bitte bestätige die Einwilligung, damit wir dir schreiben dürfen.',
  rate: 'Zu viele Versuche. Bitte probier es in einer Stunde noch einmal.',
  mail: 'Die Bestätigungsmail konnte nicht gesendet werden. Bitte versuch es später noch einmal.',
  empty: 'Wähl mindestens eine Funktion oder schreib uns einen Wunsch.',
  max3: 'Bitte höchstens drei Funktionen wählen.',
};
const fail = (e) => ERR[e] || 'Da ist etwas schiefgelaufen. Bitte versuch es später noch einmal.';

// Early-access sign-up (double opt-in)
document.querySelectorAll('form.signup').forEach((form) => {
  form.addEventListener('submit', async (ev) => {
    ev.preventDefault();
    const msg = form.querySelector('.msg');
    const email = form.email.value.trim();
    if (!form.email.checkValidity() || !email) return say(msg, ERR.email);
    if (!form.consent.checked) return say(msg, ERR.consent);
    const btn = form.querySelector('button');
    btn.disabled = true;
    const r = await post('/api/subscribe.php', { email, consent: true, source: form.dataset.source, website: form.website.value });
    btn.disabled = false;
    if (r.body.ok) {
      form.reset();
      msg.innerHTML = '';
      say(msg, 'Fast geschafft: Wir haben dir eine Mail geschickt. Bitte klick dort auf „Anmeldung bestätigen“. ', true);
      const a = document.createElement('a');
      a.href = '#mitbestimmen'; a.textContent = 'Stimm in der Zwischenzeit ab, was Vialnote können soll.';
      msg.append(a);
    } else say(msg, fail(r.body.error));
  });
});

// Feature votes + wishes (anonymous)
const fb = document.getElementById('feedback');
if (fb) {
  const boxes = [...fb.querySelectorAll('input[name=votes]')];
  const count = document.getElementById('vote-count');
  const sync = () => {
    const n = boxes.filter((b) => b.checked).length;
    count.textContent = `(${n}/3)`;
    boxes.forEach((b) => { b.disabled = !b.checked && n >= 3; });
  };
  boxes.forEach((b) => b.addEventListener('change', sync));
  fb.addEventListener('submit', async (ev) => {
    ev.preventDefault();
    const msg = fb.querySelector('.msg');
    const votes = boxes.filter((b) => b.checked).map((b) => b.value);
    const wish = fb.wish.value.trim();
    if (!votes.length && !wish) return say(msg, ERR.empty);
    const btn = fb.querySelector('button');
    btn.disabled = true;
    const r = await post('/api/feedback.php', { votes, wish, current_tool: fb.current_tool.value || null, website: fb.website.value });
    btn.disabled = false;
    if (r.body.ok) { fb.reset(); sync(); say(msg, 'Danke! Dein Wunsch ist angekommen.', true); }
    else say(msg, fail(r.body.error));
  });
}

// Confirm / unsubscribe pages: <form id="token-action" data-endpoint="/api/...">
const ta = document.getElementById('token-action');
if (ta) {
  const t = new URLSearchParams(location.search).get('t');
  const msg = ta.querySelector('.msg');
  if (!t) { ta.querySelector('button').hidden = true; say(msg, 'Der Link ist unvollständig. Bitte öffne ihn direkt aus der Mail.'); }
  ta.addEventListener('submit', async (ev) => {
    ev.preventDefault();
    const btn = ta.querySelector('button');
    btn.disabled = true;
    const r = await post(ta.dataset.endpoint, { t });
    if (r.body.ok) { btn.hidden = true; say(msg, ta.dataset.ok, true); }
    else { btn.disabled = false; say(msg, r.status === 404 ? 'Dieser Link ist abgelaufen oder wurde schon benutzt. Trag dich einfach noch einmal ein.' : fail()); }
  });
}
