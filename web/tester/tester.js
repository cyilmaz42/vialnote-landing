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
  telefon: 'Die Handynummer sieht nicht richtig aus. Bitte prüf sie oder lass das Feld leer.',
  kontakt: 'Bitte wähl aus, ob du Neuigkeiten per Telegram oder E-Mail möchtest.',
  adult: 'Der Test ist erst ab 18 Jahren.',
  consent: 'Bitte bestätige die Einwilligung, damit wir dir den Link schicken dürfen.',
  voll: 'Leider sind gerade alle Plätze vergeben. Schau in ein paar Tagen wieder vorbei.',
  rate: 'Zu viele Versuche. Bitte probier es in einer Stunde noch einmal.',
};
const say = (t, ok) => { msg.textContent = t; msg.className = 'msg ' + (ok ? 'ok' : 'err'); };

form.addEventListener('change', () => {
  const android = form.geraet.value === 'android';
  gm.hidden = !android;
  form.gmail.required = android;
  form.konto_email.required = !android;
  mh.textContent = android ? 'Die Adresse, mit der du dein Konto in der App anlegst. Leer lassen, wenn das deine Google-Adresse ist.' : mhText;
});

form.addEventListener('submit', async (ev) => {
  ev.preventDefault();
  const d = {
    name: form.name.value.trim(), kontakt: form.kontakt.value, geraet: form.geraet.value,
    gmail: form.geraet.value === 'android' ? form.gmail.value.trim() : '', konto_email: form.konto_email.value.trim(), telefon: form.telefon.value.trim(), adult: form.adult.checked, consent: form.consent.checked, website: form.website.value,
  };
  const android = d.geraet === 'android';
  const bad = [
    ['name', !d.name], ['geraet', !d.geraet],
    ['gmail', android && (!d.gmail || !form.gmail.checkValidity())],
    ['konto_email', !form.konto_email.checkValidity()], ['telefon', !form.telefon.checkValidity()], ['kontakt', !d.kontakt],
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
    loadPlaces(true);
    say((d.geraet === 'iphone'
      ? 'Danke, du bist eingetragen! Wir schicken dir den Link per E-Mail (schau auch im Spam-Ordner nach). Lade dir schon mal die App TestFlight aus dem App Store.'
      : 'Danke, du bist eingetragen! Wir schalten deine Google-Adresse frei und schicken dir den Link per E-Mail (schau auch im Spam-Ordner nach).') + (r.kanal ? ' Tritt jetzt noch unserem Telegram-Kanal bei:' : ''), true);
  } else {
    if (r.error === 'voll') loadPlaces(false);
    say(ERR[r.error] || 'Da ist etwas schiefgelaufen. Bitte versuch es später noch einmal.');
  }
});

// Freie Plätze anzeigen; bei 0 ersetzt ein Hinweis das Formular.
const showPlaces = (frei, max, keepForm) => {
  document.querySelectorAll('.places').forEach((el) => {
    el.textContent = frei > 0 ? `Noch ${frei} von ${max} Plätzen frei` : 'Alle Plätze vergeben';
    el.classList.toggle('low', frei > 0 && frei <= 5);
    el.classList.toggle('zero', frei < 1);
    el.hidden = false;
  });
  if (keepForm) return; // nach der eigenen Anmeldung bleibt die Bestätigung im Formular sichtbar
  form.hidden = frei < 1;
  document.querySelector('.cta').hidden = frei < 1;
  document.getElementById('full').hidden = frei > 0;
};
const loadPlaces = (keepForm) => fetch('/api/tester.php', { cache: 'no-store' }).then((r) => r.json())
  .then((r) => { if (r.ok) showPlaces(r.frei, r.max, keepForm); }).catch(() => {});
loadPlaces(false);
