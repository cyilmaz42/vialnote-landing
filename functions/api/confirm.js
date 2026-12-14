import { json, readJson, sendMail } from '../_lib.js';

export async function onRequestPost({ request, env }) {
  const body = await readJson(request);
  const t = String(body?.t || '');
  if (!t || t.length > 64) return json({ ok: false }, 400);
  const row = await env.DB.prepare('SELECT email, status, unsub_token FROM subscribers WHERE confirm_token = ?').bind(t).first();
  if (!row) return json({ ok: false }, 404);
  if (row.status !== 'confirmed') {
    await env.DB.prepare(`UPDATE subscribers SET status='confirmed', confirmed_at=datetime('now') WHERE confirm_token=?`).bind(t).run();
    const unsub = `${env.SITE_URL}/abmelden.html?t=${row.unsub_token}`;
    await sendMail(
      env,
      row.email,
      'Du bist auf der Vialnote-Liste',
      `<div style="font-family:Arial,sans-serif;font-size:16px;line-height:1.5;color:#111"><p>Danke, du bist dabei. Wir melden uns, sobald der Früh-Zugang startet.</p><p>Was soll Vialnote unbedingt können? Stimm ab: <a href="${env.SITE_URL}/#mitbestimmen">${env.SITE_URL}/#mitbestimmen</a></p><p style="font-size:13px;color:#555">Keine Mails mehr? <a href="${unsub}">Hier abmelden</a>.</p></div>`,
      `Danke, du bist dabei. Wir melden uns, sobald der Früh-Zugang startet.\n\nStimm ab, was Vialnote können soll: ${env.SITE_URL}/#mitbestimmen\n\nAbmelden: ${unsub}`
    );
  }
  return json({ ok: true });
}
