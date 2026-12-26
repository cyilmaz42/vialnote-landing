// Browser-Test: eigene Nebenwirkungen im Web-Konto eintragen. Aufruf: node tools/nebenwirkungen_test.js [Bilderordner] (braucht playwright und php)
const { chromium } = require('playwright'), { spawn, execFileSync } = require('child_process'), fs = require('fs'), os = require('os'), path = require('path'), assert = require('assert');
const root = path.join(__dirname, '..'), dir = fs.mkdtempSync(path.join(os.tmpdir(), 'vn')), O = 'http://127.0.0.1:8922', out = process.argv[2];
const php = (code) => execFileSync('php', ['-r', `putenv('VIALNOTE_CONFIG=${dir}/c.php'); require '${root}/private/app_lib.php'; ${code}`]).toString();
fs.writeFileSync(dir + '/c.php', `<?php return ['db_path'=>'${dir}/db.sqlite','ip_salt'=>'x','site_url'=>'${O}','mail_log'=>true,'beta_plan'=>'pro'];`);
const token = php(`app_db()->exec("INSERT INTO app_users (id,email,pw_hash,verified,health_consent_at) VALUES (1,'a@b.de','x',1,CURRENT_TIMESTAMP)"); echo new_session(1);`);
const srv = spawn('php', ['-S', '127.0.0.1:8922', '-t', root + '/web'], { env: { ...process.env, VIALNOTE_CONFIG: dir + '/c.php', PHP_CLI_SERVER_WORKERS: '4' }, stdio: 'ignore' });
process.on('exit', () => { srv.kill(); fs.rmSync(dir, { recursive: true, force: true }); });
const api = (b) => fetch(O + '/api/app/sync.php', { method: b ? 'POST' : 'GET', headers: { 'Content-Type': 'application/json', Authorization: 'Bearer ' + token }, body: b && JSON.stringify(b) }).then((r) => r.json());
(async () => {
  await new Promise((r) => setTimeout(r, 800));
  await api({ data: { peptides: [], schedules: [], logs: [], settings: {}, metrics: [{ id: 'm', at: new Date().toISOString(), kind: 'symptom', tags: ['Kribbeln in den Händen'], level: 1 }] }, baseVersion: 0 });
  const b = await chromium.launch(), errs = [];
  for (const [w, h] of [[1280, 900], [375, 812]]) {
    const p = await b.newPage({ viewport: { width: w, height: h } }); p.on('pageerror', (e) => errs.push(e.message));
    await p.goto(O + '/robots.txt'); await p.evaluate((t) => { sessionStorage.vn_token = t; sessionStorage.vn_email = 'a@b.de'; sessionStorage.vn_page = 'body'; }, token); await p.goto(O + '/konto/'); await p.waitForSelector('.nav');
    const before = (await api()).data.metrics.length, sheet = p.locator('#sheet');
    await p.locator('#app .card', { hasText: 'Nebenwirkungen' }).last().locator('button', { hasText: '+ Eintragen' }).click();
    const chip = (t) => sheet.getByRole('button', { name: t, exact: true });
    assert.equal(await chip('Kribbeln in den Händen').count(), 1, 'eigene aus der App wird angeboten');
    await sheet.locator('textarea').fill('Notiz bleibt');
    await sheet.getByLabel('Eigene Nebenwirkung').fill('Kalte Füße'); await chip('+ Eigene').click();
    await sheet.getByRole('group', { name: 'Stärke: Kalte Füße' }).getByRole('button', { name: 'stark' }).click(); await chip('Übelkeit').click();
    await sheet.getByLabel('Eigene Nebenwirkung').fill(' müdigkeit '); if (out) await p.screenshot({ path: `${out}/web-${w}.png` });
    assert.ok(await p.evaluate(() => document.documentElement.scrollWidth <= innerWidth), 'nichts ragt seitlich raus');
    await chip('Speichern').click(); await p.waitForTimeout(700);
    const m = (await api()).data.metrics; assert.equal(m.length, before + 2);
    assert.deepEqual(m.slice(0, 2).map(({ tags, level, text }) => ({ tags, level, text })), [{ tags: ['Übelkeit', 'Müdigkeit'], level: undefined, text: 'Notiz bleibt' }, { tags: ['Kalte Füße'], level: 3, text: undefined }]);
    assert.match(await p.innerText('#app'), /Kalte Füße/); await p.close();
  }
  assert.deepEqual(errs, []); await b.close(); console.log('ok'); process.exit(0);
})().catch((e) => { console.error('FEHLER:', e.message); process.exit(1); });
