// Browser-Test: Ein Shake wird einmal eingetragen, geht vom Vorrat ab und zählt bei Eiweiß und Kalorien. Aufruf: node tools/shake_test.js [Bilderordner] (braucht playwright und php)
const { chromium } = require('playwright'), { spawn, execFileSync } = require('child_process'), fs = require('fs'), os = require('os'), path = require('path'), assert = require('assert');
const root = path.join(__dirname, '..'), dir = fs.mkdtempSync(path.join(os.tmpdir(), 'vn')), O = 'http://127.0.0.1:8927', out = process.argv[2];
const php = (code) => execFileSync('php', ['-r', `putenv('VIALNOTE_CONFIG=${dir}/c.php'); require '${root}/private/app_lib.php'; ${code}`]).toString();
fs.writeFileSync(dir + '/c.php', `<?php return ['db_path'=>'${dir}/db.sqlite','ip_salt'=>'x','site_url'=>'${O}','mail_log'=>true,'beta_plan'=>'pro'];`);
const token = php(`app_db()->exec("INSERT INTO app_users (id,email,pw_hash,verified,health_consent_at) VALUES (1,'a@b.de','x',1,CURRENT_TIMESTAMP)"); echo new_session(1);`);
const srv = spawn('php', ['-S', '127.0.0.1:8927', '-t', root + '/web'], { env: { ...process.env, VIALNOTE_CONFIG: dir + '/c.php', PHP_CLI_SERVER_WORKERS: '4' }, stdio: 'ignore' });
process.on('exit', () => { srv.kill(); fs.rmSync(dir, { recursive: true, force: true }); });
const api = (b) => fetch(O + '/api/app/sync.php', { method: b ? 'POST' : 'GET', headers: { 'Content-Type': 'application/json', Authorization: 'Bearer ' + token }, body: b && JSON.stringify(b) }).then((r) => r.json());
const C = (id, name, form, n, extra) => ({ id, name, form, pen: true, mgPerVial: n, waterMl: n / 100, currentLeft: n, syringe: 100, stock: [], reorderDays: 7, hue: 30, kind: 'supplement', ...extra });
const whey = C('w', 'Whey Vanille', 'powder', 1000, { macros: { per: 30, kcal: 113, protein: 24, carbs: 1.8, fat: 0 } });
(async () => {
  await new Promise((r) => setTimeout(r, 800));
  const b = await chromium.launch(), errs = [];
  for (const [w, h] of [[1280, 900], [375, 812]]) {
    const cur = await api(), goal = { id: 'g', kind: 'protein', at: new Date(Date.now() - 864e5).toISOString(), start: 0, target: 60, days: 2, stages: 2, seen: 0 };
    await api({ data: { peptides: [whey, C('k', 'Kreatin', 'powder', 500)], schedules: [], logs: [], settings: { targets: [goal] }, metrics: [{ id: 'm', at: new Date().toISOString(), kind: 'intake', protein: 20, kcal: 300 }] }, baseVersion: cur.version || 0 });
    const p = await b.newPage({ viewport: { width: w, height: h } }); p.setDefaultTimeout(6000); p.on('pageerror', (e) => errs.push(e.message));
    const shot = async (n) => out && (await p.waitForTimeout(900), p.screenshot({ path: `${out}/shake-portal-${w}-${n}.png`, fullPage: true }));
    const open = async (page, sel) => { await p.evaluate((x) => (sessionStorage.vn_page = x), page); await p.reload(); await p.waitForSelector(sel); };
    await p.goto(O + '/robots.txt'); await p.evaluate((t) => { sessionStorage.vn_token = t; sessionStorage.vn_email = 'a@b.de'; }, token); await p.goto(O + '/konto/'); await open('vials', '.shelf');
    const sheet = p.locator('#sheet'), data = async () => (await api()).data, btn = (t) => sheet.getByRole('button', { name: t, exact: true }), body = async () => (await p.innerText('#app')).replace(/\s+/g, ' ');
    // einmal eintragen: 60 g
    await p.locator('tr', { hasText: 'Whey' }).getByRole('button', { name: '+ Einnahme' }).click(); await sheet.locator('.fields input').first().fill('60'); await btn('Eintragen').click(); await p.waitForTimeout(700);
    let d = await data(); assert.deepEqual([d.peptides[0].currentLeft, d.logs.length, d.logs[0].units, d.metrics.length], [940, 1, 60, 1]); // vom Vorrat ab, nichts doppelt gespeichert
    await open('body', '.irow'); let t = await body();
    assert.match(t, /Eiweiß 68 g/); assert.match(t, /Kalorien 526 kcal/); assert.match(t, /Aus deinen Einnahmen mitgezählt: Whey Vanille \(226 kcal · 48 g Eiweiß\)/); await shot('1-zufuhr');
    assert.deepEqual(await p.evaluate(() => VNZ.goalState(JSON.parse(JSON.stringify({ kind: 'protein', at: new Date(Date.now() - 864e5).toISOString(), start: 0, target: 60, days: 2, stages: 2 })), VNF.eaten({ peptides: [{ id: 'w', form: 'powder', macros: { per: 30, protein: 24 } }], logs: [{ id: 'l', peptideId: 'w', at: new Date().toISOString(), units: 60 }], metrics: [{ id: 'm', at: new Date().toISOString(), kind: 'intake', protein: 20 }] })).now), 1); // das Ziel zählt den Shake mit
    assert.ok(await p.evaluate(() => document.documentElement.scrollWidth <= innerWidth), 'nichts ragt seitlich raus');
    // Verlauf nennt die Werte; Löschen dort korrigiert Vorrat und Tageswerte
    await open('log', 'table, .hist, #app'); t = await body(); assert.match(t, /60 g · 226 kcal · 48 g Eiweiß · 3,6 g KH · 0 g Fett/); await shot('2-verlauf');
    const del = p.locator('tr', { hasText: '226 kcal' }).first().locator('button.del'); await del.click(); await del.click(); await p.waitForTimeout(900); // zweiter Klick = „Wirklich?“
    d = await data(); assert.deepEqual([d.peptides[0].currentLeft, d.logs.length, d.metrics.length], [1000, 0, 1]);
    await open('body', '.irow'); t = await body(); assert.match(t, /Eiweiß 20 g/); assert.match(t, /Kalorien 300 kcal/); assert.doesNotMatch(t, /mitgezählt/);
    // bearbeiten: Werte stehen da, Unsinn wird abgelehnt, nichts wird geraten
    await open('vials', '.shelf'); await p.locator('tr', { hasText: 'Whey' }).getByRole('button', { name: 'Bearbeiten' }).click();
    const f = (l) => sheet.getByLabel(l, { exact: true });
    assert.deepEqual(await Promise.all(['Kalorien und Eiweiß gelten für', 'Kalorien (kcal)', 'Eiweiß (g)', 'Kohlenhydrate (g)', 'Fett (g)'].map((l) => f(l).inputValue())), ['30', '113', '24', '1,8', '0']);
    await f('Kalorien (kcal)').scrollIntoViewIfNeeded(); await shot('3-bearbeiten');
    await f('Eiweiß (g)').fill('80'); await btn('Speichern').click(); await p.waitForTimeout(300); assert.match(await sheet.innerText(), /zusammen mehr als die Menge/);
    await f('Eiweiß (g)').fill('abc'); await btn('Speichern').click(); await p.waitForTimeout(300); assert.match(await sheet.innerText(), /nur Zahlen eintragen/);
    await f('Eiweiß (g)').fill('25'); await f('Kalorien und Eiweiß gelten für').fill(''); await btn('Speichern').click(); await p.waitForTimeout(300); assert.match(await sheet.innerText(), /für welche Menge die Nährwerte gelten \(g\)/);
    await f('Kalorien und Eiweiß gelten für').fill('30'); await f('Kohlenhydrate (g)').fill(''); await btn('Speichern').click(); await p.waitForTimeout(700);
    assert.deepEqual((await data()).peptides[0].macros, { per: 30, kcal: 113, protein: 25, fat: 0 }); // leer = steht nicht drauf, 0 bleibt 0
    // ein Produkt ohne Werte bleibt, wie es war
    const before = (await data()).peptides[1]; await p.locator('tr', { hasText: 'Kreatin' }).getByRole('button', { name: 'Bearbeiten' }).click(); await btn('Speichern').click(); await p.waitForTimeout(700);
    assert.deepEqual((await data()).peptides[1], before);
    await p.close();
  }
  assert.deepEqual(errs, []); await b.close(); console.log('ok'); process.exit(0);
})().catch((e) => { console.error('FEHLER:', e.message); process.exit(1); });
