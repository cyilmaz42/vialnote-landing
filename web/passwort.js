// Setzt ein neues Passwort mit dem Token aus dem Mail-Link.
const form = document.getElementById('pw-form');
const msg = form.querySelector('.msg');
const token = new URLSearchParams(location.search).get('t') || '';
if (!token) msg.textContent = 'Der Link ist unvollständig. Bitte fordere in der App einen neuen an.';
form.addEventListener('submit', async (e) => {
  e.preventDefault();
  const password = document.getElementById('pw').value;
  msg.textContent = '…';
  try {
    const r = await fetch('/api/app/reset.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ token, password }) });
    const j = await r.json();
    msg.textContent = j.ok ? 'Gespeichert. Du kannst dich jetzt in der App mit dem neuen Passwort anmelden. Einen Passkey richtest du danach neu ein.' : (j.error || 'Das hat nicht geklappt.');
    if (j.ok) form.querySelector('button').disabled = true;
  } catch { msg.textContent = 'Keine Verbindung. Bitte später erneut versuchen.'; }
});
