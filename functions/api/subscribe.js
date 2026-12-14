import { json, token, ipHash, tooMany, readJson, sendMail } from '../_lib.js';

export const CONSENT_TEXT =
  'Ich möchte per E-Mail über den Start von Vialnote und den Früh-Zugang informiert werden. ' +
  'Die Einwilligung kann ich jederzeit über den Abmeldelink widerrufen.';

const EMAIL_RE = /^[^\s@]{1,64}@[^\s@]{1,190}\.[^\s@]{2,}$/;

export async function onRequestPost({ request, env }) {
  const body = await readJson(request);
  if (!body) return json({ ok: false, error: 'bad_request' }, 400);
  if (body.website) return json({ ok: true }); // honeypot: bots get a fake success

  const email = String(body.email || '').trim().toLowerCase();
  if (!EMAIL_RE.test(email) || email.length > 254) return json({ ok: false, error: 'email' }, 400);
  if (body.consent !== true) return json({ ok: false, error: 'consent' }, 400);
  const source = ['hero', 'footer'].includes(body.source) ? body.source : null;

  const hash = await ipHash(request, env);
  if (await tooMany(env, 'subscribers', hash, 5)) return json({ ok: false, error: 'rate' }, 429);

  // Unconfirmed sign-ups are kept at most 7 days.
  await env.DB.prepare(`DELETE FROM subscribers WHERE status='pending' AND created_at < datetime('now','-7 days')`).run();

  const existing = await env.DB.prepare('SELECT status FROM subscribers WHERE email = ?').bind(email).first();
  if (existing?.status === 'confirmed') return json({ ok: true }); // don't reveal who is on the list

  const confirm = token();
  const unsub = token();
  if (existing) {
    await env.DB.prepare(
      `UPDATE subscribers SET confirm_token=?, unsub_token=?, consent_text=?, source=?, ip_hash=?, created_at=datetime('now') WHERE email=?`
    ).bind(confirm, unsub, CONSENT_TEXT, source, hash, email).run();
  } else {
    await env.DB.prepare(
      `INSERT INTO subscribers (email, confirm_token, unsub_token, consent_text, source, ip_hash) VALUES (?,?,?,?,?,?)`
    ).bind(email, confirm, unsub, CONSENT_TEXT, source, hash).run();
  }

  const link = `${env.SITE_URL}/bestaetigen.html?t=${confirm}`;
  const text =
    `Hallo,\n\nbitte bestätige deine Anmeldung für den Früh-Zugang zu Vialnote:\n${link}\n\n` +
    `Wenn du dich nicht eingetragen hast, ignoriere diese Mail einfach. Ohne Bestätigung löschen wir deine Adresse nach 7 Tagen.\n\nVialnote`;
  const html =
    `<div style="font-family:Arial,sans-serif;font-size:16px;line-height:1.5;color:#111">` +
    `<p>Hallo,</p><p>bitte bestätige deine Anmeldung für den Früh-Zugang zu Vialnote:</p>` +
    `<p><a href="${link}" style="display:inline-block;padding:12px 22px;border-radius:999px;background:#4C82FF;color:#fff;text-decoration:none;font-weight:bold">Anmeldung bestätigen</a></p>` +
    `<p style="font-size:13px;color:#555">Wenn du dich nicht eingetragen hast, ignoriere diese Mail einfach. Ohne Bestätigung löschen wir deine Adresse nach 7 Tagen.</p>` +
    `<p>Vialnote</p></div>`;
  const sent = await sendMail(env, email, 'Bitte bestätige deine Anmeldung bei Vialnote', html, text);
  if (!sent) return json({ ok: false, error: 'mail' }, 502);
  return json({ ok: true });
}
