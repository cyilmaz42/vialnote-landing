// Testet die Rückfrage im Dashboard (Regler, Tastatur, Abbrechen). Vorher: python3 tools/test_konto_loeschen.py --serve
// Aufruf: NO_PROXY=localhost node tools/test_rueckfrage.js [Ordner für Bilder]
const { chromium } = require('playwright'), assert = require('assert'), out = process.argv[2];
(async () => {
  const b = await chromium.launch(), url = 'http://localhost:8797/admin/';
  for (const [name, w, touch, theme] of [['desktop', 1280, false, 'dark'], ['handy', 375, true, 'light']]) {
    const c = await b.newContext({ viewport: { width: w, height: 800 }, hasTouch: touch, isMobile: touch, deviceScaleFactor: 2 }), p = await c.newPage();
    p.on('dialog', () => assert.fail('Browser-Popup')); p.on('pageerror', e => assert.fail(e)); p.on('console', m => m.type() === 'error' && assert.fail(m.text()));
    await p.addInitScript(t => localStorage.setItem('vn-theme', t), theme);
    await p.goto(url); await p.fill('[name=password]', 'lokales-testpasswort-123'); await p.click('button.btn'); await p.goto(url + '?p=appusers');
    const mail = touch ? 'abo@example.com' : 'tippfehler@example.com', other = touch ? 'kauf@example.com' : 'food@example.com';
    const row = m => p.locator(`[aria-label="Konto ${m} löschen"]`), dlg = p.locator('dialog.ask'), r = dlg.locator('input'), yes = dlg.locator('.askdel');
    const n = await p.locator('tbody tr').count();
    await row(mail).click(); await p.waitForTimeout(400);
    const box = await dlg.boundingBox();
    assert(Math.abs(box.x + box.width / 2 - w / 2) < 2 && Math.abs(box.y + box.height / 2 - 400) < 2, 'nicht mittig');
    assert((await dlg.locator('h2').textContent()).includes(mail) && await yes.isDisabled());
    if (out) await p.screenshot({ path: `${out}/${name}-1.png` });
    const s = await r.boundingBox(), y = s.y + s.height / 2;
    const cdp = await c.newCDPSession(p);
    const drag = async (from, to) => {
      if (!touch) { await p.mouse.move(from, y); await p.mouse.down(); await p.mouse.move((from + to) / 2, y, { steps: 5 }); await p.mouse.move(to, y, { steps: 5 }); await p.mouse.up(); }
      else { const t = (type, x) => cdp.send('Input.dispatchTouchEvent', { type, touchPoints: type === 'touchEnd' ? [] : [{ x, y }] }); await t('touchStart', from); for (let i = 1; i <= 10; i++) await t('touchMove', from + (to - from) * i / 10); await t('touchEnd'); }
      await p.waitForTimeout(100);
    };
    await drag(s.x + s.width - 10, s.x + s.width - 10); assert.equal(await r.inputValue(), '0', 'Klick auf das Ende springt');
    await drag(s.x + 26, s.x + s.width * .7); assert.equal(await r.inputValue(), '0', 'springt nicht zurück'); assert(await yes.isDisabled());
    await drag(s.x + 26, s.x + s.width + 5); assert.equal(await r.inputValue(), '100'); assert(await yes.isEnabled());
    if (out) await p.screenshot({ path: `${out}/${name}-2.png` });
    await dlg.getByText('Abbrechen').click(); await dlg.waitFor({ state: 'detached' });
    // Escape und Tastatur
    await row(mail).click(); await p.keyboard.press('Escape'); await dlg.waitFor({ state: 'detached' });
    await p.reload(); assert.equal(await p.locator('tbody tr').count(), n, 'ohne Freigabe gelöscht');
    await row(mail).click(); assert(await yes.isDisabled(), 'Freigabe blieb hängen');
    await r.focus(); for (let i = 0; i < 10; i++) await p.keyboard.press('ArrowRight');
    await yes.click(); await p.waitForURL('**p=appusers'); await p.waitForSelector(`text=Konto ${mail} gelöscht.`);
    assert.equal(await p.locator('tbody tr').count(), n - 1); assert.equal(await row(other).count(), 1);
    // Rückfrage ohne Löschen: kein Regler, sendet nach „Ja“
    await p.goto(url + '?p=instagram'); const neu = p.getByRole('button', { name: 'Neue Adresse' });
    await neu.evaluate(e => { for (let x = e; x; x = x.parentElement) if (x.tagName === 'DETAILS') x.open = true; });
    await neu.click(); assert.equal(await r.count(), 0); await dlg.getByText('Neue Adresse', { exact: true }).click(); await p.waitForSelector('text=Neue Cron-Adresse erstellt');
    await c.close(); console.log('ok', name);
  }
  await b.close();
})().catch(e => { console.error(e); process.exit(1); });
