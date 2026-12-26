// Prüft den Design-Schalter der Startseite: jedes App-Bild und das Video wechseln mit (Klar <-> Warm).
// Aufruf: (cd web && python3 -m http.server 8200 &) ; node tools/test_look.js [Adresse]
const assert = require('assert');
const { chromium } = require('playwright');
(async () => {
  const b = await chromium.launch();
  const p = await b.newPage();
  const fehler = [];
  p.on('response', (r) => r.status() >= 400 && /\/img\//.test(r.url()) && fehler.push(r.url()));
  await p.goto(process.argv[2] || 'http://localhost:8200/');
  const pruefe = async (warm) => {
    const src = await p.evaluate(() => [...document.querySelectorAll('img[src^="/img/f-"]:not([src*="f-watch"]),video')]
      .flatMap((m) => [m.getAttribute('src'), m.getAttribute('poster')]).filter(Boolean));
    assert(src.length > 20);
    assert.deepStrictEqual(src.filter((s) => s.includes('-warm.') !== warm), []);
    for (const s of new Set(src)) assert.strictEqual((await p.request.head(new URL(s, p.url()).href)).status(), 200, s);
  };
  await pruefe(false);
  await p.click('#lookBtn'); await pruefe(true);
  await p.reload(); await pruefe(true);
  await p.click('#lookBtn'); await pruefe(false);
  assert.deepStrictEqual(fehler, []);
  await b.close();
  console.log('ok');
})().catch((e) => { console.error(e); process.exit(1); });
