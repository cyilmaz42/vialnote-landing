const form = document.getElementById('tf');
const msg = form.querySelector('.msg');
const gm = document.getElementById('gm');
const mh = document.getElementById('mh');
const mhText = mh.textContent;
const tg = document.getElementById('tg');
const ERR = {
  name: 'Bitte gib deinen Vornamen ein.',
  geraet: 'Bitte wähl aus, ob du ein iPhone oder Android hast.',
  gmail: 'Bitte gib die Google-Adresse deines Play Store ein (meistens …@gmail.com).',
  konto_email: 'Bitte gib eine gültige E-Mail-Adresse ein.',
  kontakt: 'Bitte wähl aus, ob du Neuigkeiten per Telegram oder E-Mail möchtest.',
  adult: 'Der Test ist erst ab 18 Jahren.',
  consent: 'Bitte bestätige die Einwilligung, damit wir dir den Link schicken dürfen.',
  rate: 'Zu viele Versuche. Bitte probier es in einer Stunde noch einmal.',
};
const say = (t, ok) => { msg.textContent = t; msg.className = 'msg ' + (ok ? 'ok' : 'err'); };

form.addEventListener('change', () => {
  const android = form.geraet.value === 'android';
  gm.hidden = !android;
  form.gmail.required = android;
  form.konto_email.required = !android;
  mh.textContent = android ? 'Optional. Leer lassen, wenn wir dir an deine Google-Adresse schreiben sollen und du dich in der App auch damit registrierst.' : mhText;
});

form.addEventListener('submit', async (ev) => {
  ev.preventDefault();
  const d = {
    name: form.name.value.trim(), kontakt: form.kontakt.value, geraet: form.geraet.value,
    gmail: form.geraet.value === 'android' ? form.gmail.value.trim() : '', konto_email: form.konto_email.value.trim(), adult: form.adult.checked, consent: form.consent.checked, website: form.website.value,
  };
  const android = d.geraet === 'android';
  const bad = [
    ['name', !d.name], ['geraet', !d.geraet],
    ['gmail', android && (!d.gmail || !form.gmail.checkValidity())],
    ['konto_email', !form.konto_email.checkValidity()], ['kontakt', !d.kontakt],
    ['adult', !d.adult], ['consent', !d.consent],
  ].find(([, x]) => x)?.[0];
  if (bad) return say(ERR[bad]);
  const btn = form.querySelector('button');
  btn.disabled = true;
  const r = await fetch('/api/tester.php', { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify(d) })
    .then(async (x) => x.json().catch(() => ({}))).catch(() => ({}));
  btn.disabled = false;
  if (r.ok) {
    form.reset(); gm.hidden = true; mh.textContent = mhText;
    tg.hidden = !r.kanal;
    if (r.kanal) tg.href = r.kanal;
    say((d.geraet === 'iphone'
      ? 'Danke, du bist eingetragen! Wir schicken dir den Link per E-Mail (schau auch im Spam-Ordner nach). Lade dir schon mal die App TestFlight aus dem App Store.'
      : 'Danke, du bist eingetragen! Wir schalten deine Google-Adresse frei und schicken dir den Link per E-Mail (schau auch im Spam-Ordner nach).') + (r.kanal ? ' Tritt jetzt noch unserem Telegram-Kanal bei:' : ''), true);
  } else say(ERR[r.error] || 'Da ist etwas schiefgelaufen. Bitte versuch es später noch einmal.');
});
