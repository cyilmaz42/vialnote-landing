// Browser-Test: Web-Konto ohne Pro nur ansehen, exportieren, löschen; App-Abgleich bleibt offen. Aufruf: node tools/konto_sperre_test.js (braucht playwright und php)
const { chromium } = require('playwright'), { spawn, execFileSync } = require('child_process'), fs = require('fs'), os = require('os'), path = require('path'), assert = require('assert');
const root = path.join(__dirname, '..'), dir = fs.mkdtempSync(path.join(os.tmpdir(), 'vn')), O = 'http://127.0.0.1:8921';
const php = (code) => execFileSync('php', ['-r', `putenv('VIALNOTE_CONFIG=${dir}/c.php'); require '${root}/private/app_lib.php'; ${code}`]).toString();
fs.writeFileSync(dir + '/c.php', `<?php return ['db_path'=>'${dir}/db.sqlite','ip_salt'=>'x','site_url'=>'${O}','mail_log'=>true,'beta_plan'=>'free'];`);
const token = php(`app_db()->exec('ALTER TABLE app_users ADD COLUMN comp_until TEXT'); app_db()->exec("INSERT INTO app_users (id,email,pw_hash,verified,health_consent_at) VALUES (1,'a@b.de','x',1,CURRENT_TIMESTAMP)"); echo new_session(1);`);
const srv = spawn('php', ['-S', '127.0.0.1:8921', '-t', root + '/web'], { env: { ...process.env, VIALNOTE_CONFIG: dir + '/c.php', PHP_CLI_SERVER_WORKERS: '4' }, stdio: 'ignore' });
process.on('exit', () => { srv.kill(); fs.rmSync(dir, { recursive: true, force: true }); });
const api = (p, b) => fetch(O + '/api/app/' + p, { method: b ? 'POST' : 'GET', headers: { 'Content-Type': 'application/json', Authorization: 'Bearer ' + token }, body: b && JSON.stringify(b) }).then((r) => r.json());
const at = new Date().toISOString(), today = [0, 1, 2, 3, 4, 5, 6];
const data = { peptides: [{ id: 'p', name: 'BPC-157', mgPerVial: 10, waterMl: 2, syringe: 100, stock: [{ mg: 10, count: 2 }], currentLeft: 8, reorderDays: 7, hue: 200 }, { id: 'q', name: 'Altpeptid', mgPerVial: 5, waterMl: 2, syringe: 100, stock: [], currentLeft: 1, reorderDays: 7, hue: 90, archived: '2026-01-02', pauses: [{ from: '2026-01-02' }] }],
  schedules: [{ id: 's', peptideId: 'p', time: '08:00', units: 5, days: today, until: '2099-01-01', moves: { '2099-01-01': '' } }, { id: 'f', peptideId: 'p', time: '20:00', units: 5, days: [], every: 90, from: '2026-01-01', fixed: true }, { id: 'o', peptideId: 'q', time: '09:00', units: 5, days: today }],
  logs: [{ id: 'l', peptideId: 'p', units: 5, mg: 0.25, at }], metrics: [{ id: 'm', at, kind: 'weight', kg: 80 }], water: { ml: 20, reorderDays: 7 }, settings: { height: 180, targets: [{ id: 'g', kind: 'weight', at, start: 90, target: 80, stages: 4, seen: 0 }] } };
(async () => {
  await new Promise((r) => setTimeout(r, 800));
  assert.equal((await api('sync.php', { data, baseVersion: 0 })).version, 1, 'App gleicht ohne Pro weiter ab');
  const b = await chromium.launch(), p = await b.newPage({ acceptDownloads: true }), errs = [];
  p.on('pageerror', (e) => errs.push(e.message));
  await p.goto(O + '/robots.txt'); await p.evaluate((t) => { sessionStorage.vn_token = t; sessionStorage.vn_email = 'a@b.de'; }, token);
  const go = async (k) => { await p.evaluate((k) => sessionStorage.setItem('vn_page', k), k); await p.goto(O + '/konto/'); await p.waitForSelector('.nav'); };
  const walled = async (name, loc) => { await loc.click(); await p.waitForSelector('#sheet [aria-label="Eintragen mit Pro"]', { timeout: 3000 }).catch(() => { throw new Error(name + ' ist nicht gesperrt'); }); await p.click('#sheet >> text=Schließen'); };
  const btn = (t, n = 0) => p.locator('#app button', { hasText: t }).nth(n);
  await go('start');
  assert.match(await p.innerText('#app'), /Ohne Pro kannst du hier alles ansehen/); assert.match(await p.innerText('#app'), /Paket: Ohne Pro/);
  await walled('Injektion', p.locator('.addbtn')); await walled('Körperwert', p.locator('.addbtn2')); await walled('Abhaken', p.locator('#app button.ok').first());
  await go('body');
  await walled('Ziel', btn('+ Neues Ziel')); await walled('Messung', p.locator('#app button', { hasText: '+ Messung' })); await walled('Zufuhr', p.locator('.irow button').first()); await walled('Foto', btn('+ Foto hochladen'));
  await p.click('.goal'); assert.equal(await p.locator('#sheet >> text=Ziel speichern').count(), 0); assert.ok(await p.locator('#sheet input').first().isDisabled()); assert.equal(await p.locator('#sheet >> text=Ziel löschen').isEnabled(), true);
  await go('vials');
  await walled('Neu anlegen', btn('+ Neu anlegen')); await walled('Vorrat', btn('+ Vorrat eintragen')); await walled('+ Vials', btn('+ Vials')); await walled('Backwasser', p.locator('#app .card', { hasText: 'Backwasser' }).last().locator('button'));
  await p.click('.shelf .vial'); assert.equal(await p.locator('#sheet button.grad').count(), 0, 'kein Speichern'); assert.ok(await p.locator('#sheet input').first().isDisabled()); assert.ok(await p.locator('#sheet >> text=Vial löschen').isEnabled());
  await go('coach'); await p.waitForSelector('text=Der Coach ist Teil von Pro und Lifetime'); assert.equal(await p.locator('#app textarea').count(), 0);
  await go('log'); const dl = p.waitForEvent('download'); await btn('Als CSV laden').click(); await dl;
  assert.equal((await api('sync.php')).version, 1, 'nichts gespeichert');
  await p.locator('.hist .del').first().click(); await p.locator('.hist .del').first().click(); await p.waitForTimeout(600);
  assert.equal((await api('sync.php')).version, 2, 'Löschen geht');
  const again = p.locator('#app button', { hasText: 'Neu prüfen' }); await again.click(); await p.waitForSelector('text=weder Pro noch Lifetime');
  php(`app_db(); db()->exec("UPDATE app_users SET comp_plan='lifetime'");`);
  await again.click(); await p.waitForSelector('text=Eintragen ist freigeschaltet');
  assert.doesNotMatch(await p.innerText('#app'), /Ohne Pro/); await p.click('.addbtn'); await p.waitForSelector('#sheet button.grad');
  // Felder aus der App (Enddatum, verschoben, fester Kalender, Archiv) überleben das Speichern im Web
  await go('start'); assert.doesNotMatch(await p.innerText('#app .plan >> nth=0'), /Altpeptid/); await go('vials');
  assert.match(await p.innerText('#app'), /Archiviert: Altpeptid/); assert.match(await p.innerText('#app'), /täglich bis 01\.01\.2099/); assert.equal(await p.locator('.shelf .vial').count(), 1);
  await p.click('.shelf .vial'); await p.locator('#sheet input').first().fill('BPC neu'); await p.click('#sheet button.grad'); await p.waitForTimeout(700);
  const saved = (await api('sync.php')).data; assert.equal(saved.peptides[0].name, 'BPC neu'); assert.deepEqual(saved.peptides[1], data.peptides[1]);
  for (const x of data.schedules) assert.deepEqual(saved.schedules.find((y) => y.id === x.id), x);
  const paket = async (sql, want) => { php(`app_db(); db()->exec("UPDATE app_users SET ${sql}");`); await go('acct'); assert.match((await p.innerText('#app')).replace(/\s+/g, ' '), want); };
  await paket("comp_plan='lifetime'", /Lifetime Ohne Kauf freigeschaltet, ohne Ablaufdatum\./);
  await paket("comp_plan='pro', comp_until='2099-01-06'", /Pro Ohne Kauf freigeschaltet, gültig bis 06\.01\.2099\./);
  await paket('comp_until=NULL', /Pro Ohne Kauf freigeschaltet, ohne Ablaufdatum\./);
  await p.route('**/me.php*', (r) => r.abort()); await go('start'); assert.doesNotMatch(await p.innerText('#app'), /Ohne Pro/); // Tarif nicht lesbar: nicht sperren
  assert.deepEqual(errs, []); await b.close(); console.log('ok'); process.exit(0);
})().catch((e) => { console.error('FEHLER:', e.message); process.exit(1); });
