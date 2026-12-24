// Browser-Test: Tabletten, Nahrungsergänzung, Hormone im Web-Konto. Aufruf: node tools/formen_test.js [Bilderordner] (braucht playwright und php)
const { chromium } = require('playwright'), { spawn, execFileSync } = require('child_process'), fs = require('fs'), os = require('os'), path = require('path'), assert = require('assert');
const root = path.join(__dirname, '..'), dir = fs.mkdtempSync(path.join(os.tmpdir(), 'vn')), O = 'http://127.0.0.1:8923', out = process.argv[2];
const php = (code) => execFileSync('php', ['-r', `putenv('VIALNOTE_CONFIG=${dir}/c.php'); require '${root}/private/app_lib.php'; ${code}`]).toString();
fs.writeFileSync(dir + '/c.php', `<?php return ['db_path'=>'${dir}/db.sqlite','ip_salt'=>'x','site_url'=>'${O}','mail_log'=>true,'beta_plan'=>'pro'];`);
const token = php(`app_db()->exec("INSERT INTO app_users (id,email,pw_hash,verified,health_consent_at) VALUES (1,'a@b.de','x',1,CURRENT_TIMESTAMP)"); echo new_session(1);`);
const srv = spawn('php', ['-S', '127.0.0.1:8923', '-t', root + '/web'], { env: { ...process.env, VIALNOTE_CONFIG: dir + '/c.php', PHP_CLI_SERVER_WORKERS: '4' }, stdio: 'ignore' });
process.on('exit', () => { srv.kill(); fs.rmSync(dir, { recursive: true, force: true }); });
const api = (b) => fetch(O + '/api/app/sync.php', { method: b ? 'POST' : 'GET', headers: { 'Content-Type': 'application/json', Authorization: 'Bearer ' + token }, body: b && JSON.stringify(b) }).then((r) => r.json());
const C = (id, name, form, n, left, hue, extra) => ({ id, name, form, pen: true, mgPerVial: n, waterMl: n / 100, currentLeft: left, syringe: 100, stock: [{ mg: n, count: 1 }], reorderDays: 7, hue, kind: 'supplement', ...extra });
const list = [C('ta', 'Magnesium', 'tablet', 60, 2, 200, { stock: [{ mg: 100, count: 1 }], strength: { n: 400, unit: 'mg' } }), C('ka', 'Omega-3', 'capsule', 90, 60, 30), C('sp', 'Oxytocin', 'spray', 100, 70, 250), C('tr', 'Vitamin D3', 'drops', 400, 250, 45), C('fl', 'Elektrolyte', 'liquid', 500, 300, 160), C('pu', 'Kreatin', 'powder', 500, 320, 190), C('ge', 'Testosteron-Gel', 'gel', 80, 50, 280), C('pf', 'Estradiol', 'patch', 8, 5, 330, { kind: 'hormone' }),
  { ...C('so', 'Testosteron', 'solution', 2500, 2500, 220, { kind: 'hormone' }), waterMl: 10 }, { id: 'v', name: 'BPC-157', mgPerVial: 10, waterMl: 2, currentLeft: 5, syringe: 100, stock: [], reorderDays: 7, hue: 210 }];
(async () => {
  await new Promise((r) => setTimeout(r, 800));
  const b = await chromium.launch(), errs = [];
  for (const [w, h] of [[1280, 900], [375, 812]]) {
    const cur = await api(); await api({ data: { peptides: list, schedules: [{ id: 's', peptideId: 'ta', time: '08:00', units: 1.5, days: [0, 1, 2, 3, 4, 5, 6] }], logs: [], settings: {}, metrics: [], water: { ml: 20 } }, baseVersion: cur.version || 0 });
    const p = await b.newPage({ viewport: { width: w, height: h } }); p.setDefaultTimeout(6000); p.on('pageerror', (e) => errs.push(e.message));
    const shot = async (n) => out && (await p.waitForTimeout(900), p.screenshot({ path: `${out}/portal-${w}-${n}.png` }));
    await p.goto(O + '/robots.txt'); await p.evaluate((t) => { sessionStorage.vn_token = t; sessionStorage.vn_email = 'a@b.de'; sessionStorage.vn_page = 'vials'; }, token); await p.goto(O + '/konto/'); await p.waitForSelector('.shelf'); await shot('1-regal');
    const sheet = p.locator('#sheet'), data = async () => (await api()).data, btn = (t) => sheet.getByRole('button', { name: t, exact: true }), text = await p.innerText('#app');
    assert.match(text, /1,5 Tabletten · 600 mg/); assert.match(text, /2 \/ 60 Tabletten/); assert.match(text, /Nahrungsergänzung · Kapseln/);
    const tiles = await p.$$eval('.vr', (l) => l.map((e) => Math.round(e.getBoundingClientRect().height))); assert.equal(new Set(tiles).size, 1, 'Vorratkacheln gleich groß: ' + tiles);
    if (out) { await p.waitForTimeout(900); await p.locator('.vorrat').screenshot({ path: `${out}/portal-${w}-5-vorrat.png` }); }
    // eintragen: 3 Tabletten, eine davon aus der neuen Packung mit 100
    await p.getByRole('button', { name: '+ Einnahme' }).first().click(); await sheet.getByLabel('Menge (Tabletten)').or(sheet.locator('.fields input').first()).first().fill('3');
    assert.match(await sheet.innerText(), /1\.200 mg/); assert.equal(await sheet.getByText('Oder klick die Stelle').isVisible(), false); await shot('2-eintragen');
    await btn('Eintragen').click(); await p.waitForTimeout(700); let d = await data(), t = d.peptides[0];
    assert.deepEqual([t.currentLeft, t.mgPerVial, t.waterMl, t.stock, t.form], [99, 100, 1, [], 'tablet']); assert.deepEqual([d.logs[0].units, d.logs[0].mg, d.logs[0].strength], [3, 3, { n: 400, unit: 'mg' }]); assert.equal(d.water.ml, 20);
    // bearbeiten lässt alles stehen, die Zählweise bleibt
    await p.getByRole('button', { name: 'Bearbeiten', exact: true }).first().click(); assert.equal(await btn('Fertigpen').count(), 0); await shot('3-bearbeiten'); await btn('Speichern').click(); await p.waitForTimeout(700);
    d = await data(); assert.deepEqual(d.peptides[0], t); assert.equal(d.schedules[0].units, 1.5);
    // Nährwerte: laut Packung je 2 Tabletten, die Übersicht zählt die 3 eingetragenen
    await p.getByRole('button', { name: 'Bearbeiten', exact: true }).first().click(); await btn('+ Nährstoff').click(); await sheet.getByLabel('Nährstoff 1', { exact: true }).fill('magnesium'); await sheet.getByLabel('Menge Nährstoff 1').fill('1.000'); assert.equal(await sheet.getByText('Bitte selbst eintragen.').isVisible(), true);
    await btn('+ Nährstoff').click(); await sheet.getByLabel('Nährstoff 2', { exact: true }).fill('Vitamin D3'); await sheet.getByLabel('Menge Nährstoff 2').fill('7,5'); await sheet.getByLabel('Einheit Nährstoff 2').selectOption('mcg');
    await btn('Speichern').click(); await p.waitForTimeout(300); assert.match(await sheet.innerText(), /für welche Menge die Nährwerte gelten \(Tabletten\)/); // nie geraten
    await sheet.getByLabel('Nährstoff 1', { exact: true }).scrollIntoViewIfNeeded(); await shot('6-naehrwerte'); await sheet.getByLabel('Die Werte gelten für').fill('2'); assert.equal(await sheet.getByText('Bitte selbst eintragen.').isVisible(), false); await btn('Speichern').click(); await p.waitForTimeout(700); d = await data();
    assert.deepEqual(d.peptides[0].nutrients, { per: 2, list: [{ n: 'Magnesium', v: 1000, u: 'mg' }, { n: 'Vitamin D', v: 7.5, u: 'mcg' }] });
    await p.evaluate(() => (sessionStorage.vn_page = 'home')); await p.reload(); await p.waitForSelector('.nutri'); assert.match((await p.innerText('.nutri')).replace(/\s+/g, ' '), /Vitamin D 11,25 µg aus \S.* 225 % NRV Magnesium 1.500 mg aus \S.* 400 % NRV/);
    const sum = await p.evaluate(() => VNF.nutrientsOf([{ peptideId: 'a', units: 1 }, { peptideId: 'b', units: 2 }], [{ id: 'a', name: 'A', form: 'tablet', nutrients: { per: 1, list: [{ n: 'Vitamin D', v: 20, u: 'mcg' }, { n: 'Calcium (aus Carbonat)', v: 1, u: 'g' }] } }, { id: 'b', name: 'B', form: 'capsule', nutrients: { per: 2, list: [{ n: 'Vitamin D', v: 800, u: 'IE' }, { n: 'Kalzium', v: 200, u: 'mg' }] } }]).map((x) => [x.n, +x.v.toFixed(6), x.u]));
    const open = await p.evaluate(() => VNF.nutrientsOf([], [{ id: 'a', name: 'A', form: 'tablet', nutrients: { per: 2, list: [{ n: 'Zink', v: 10, u: 'mg' }] } }], [{ peptideId: 'a', units: 1 }]).map((x) => [x.n, x.v, x.open])); assert.deepEqual(open, [['Zink', 0, 5]]);
    assert.deepEqual(sum, [['Vitamin D', 40, 'mcg'], ['Kalzium', 1.2, 'g']]); if (out) { await p.locator('.nutri').scrollIntoViewIfNeeded(); await shot('7-tag'); }
    assert.ok(await p.evaluate(() => document.documentElement.scrollWidth <= innerWidth), 'nichts ragt seitlich raus');
    await p.evaluate(() => (sessionStorage.vn_page = 'vials')); await p.reload(); await p.waitForSelector('.shelf');
    // neu anlegen: Pulver
    await p.getByRole('button', { name: '+ Neu anlegen' }).first().click(); await sheet.getByLabel('Art', { exact: true }).selectOption('supplement'); await btn('Pulver').click(); await sheet.getByLabel('Name', { exact: true }).fill('Kreatin 2');
    const vis = await sheet.locator('.lbl:visible').allInnerTexts(); assert.ok(vis.includes('Inhalt einer Packung (g)') && !vis.includes('Wasser (ml)') && !vis.includes('Deine Spritze') && !vis.includes('Kappenfarbe'), vis.join('|'));
    await sheet.locator('.fields input').first().fill('500'); await btn('+ Zeit hinzufügen').click(); await sheet.getByLabel('Menge (g)').fill('5'); await shot('4-neu');
    assert.ok(await p.evaluate(() => document.documentElement.scrollWidth <= innerWidth), 'nichts ragt seitlich raus');
    await btn('Anlegen').click(); await p.waitForTimeout(700); d = await data(); t = d.peptides.at(-1);
    assert.deepEqual([t.name, t.form, t.kind, t.pen, t.mgPerVial, t.waterMl, t.currentLeft], ['Kreatin 2', 'powder', 'supplement', true, 500, 5, 500]); assert.equal(d.schedules.at(-1).units, 5); assert.equal(d.water.ml, 20);
    // fertige Lösung: 125 mg aus 250 mg/ml = 50 Units
    await p.getByRole('button', { name: '+ Injektion', exact: true }).first().click(); await sheet.locator('.fields input').first().fill('125'); assert.match(await sheet.innerText(), /= 0,5 ml/); await btn('Eintragen').click(); await p.waitForTimeout(700);
    d = await data(); assert.deepEqual([d.logs.at(-1).units, d.logs.at(-1).mg, d.peptides[8].currentLeft], [50, 125, 2375]); const before = d.peptides[8];
    await p.locator('tr', { hasText: 'Fertige Lösung' }).getByRole('button', { name: 'Bearbeiten' }).click(); assert.equal(await sheet.locator('.fields input').first().inputValue(), '250'); await btn('Speichern').click(); await p.waitForTimeout(700); assert.deepEqual((await data()).peptides[8], before);
    // fertige Lösung neu: 200 mg je ml × 10 ml; ein Wechsel der Form leert den Inhalt
    await p.getByRole('button', { name: '+ Neu anlegen' }).first().click(); await btn('Tabletten').click(); await sheet.locator('.fields input').first().fill('30'); await btn('Fertige Lösung zum Spritzen').click(); assert.equal(await sheet.locator('.fields input').first().inputValue(), '');
    await sheet.getByLabel('Name', { exact: true }).fill('Lösung 2'); await sheet.locator('.fields input').nth(0).fill('200'); await sheet.locator('.fields input').nth(1).fill('10'); await btn('Anlegen').click(); await p.waitForTimeout(700); t = (await data()).peptides.at(-1);
    assert.deepEqual([t.form, t.mgPerVial, t.waterMl, t.currentLeft], ['solution', 2000, 10, 2000]);
    await p.close();
  }
  assert.deepEqual(errs, []); await b.close(); console.log('ok'); process.exit(0);
})().catch((e) => { console.error('FEHLER:', e.message); process.exit(1); });
