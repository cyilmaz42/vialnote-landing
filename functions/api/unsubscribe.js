import { json, readJson } from '../_lib.js';

// Unsubscribing deletes the address completely.
export async function onRequestPost({ request, env }) {
  const body = await readJson(request);
  const t = String(body?.t || '');
  if (!t || t.length > 64) return json({ ok: false }, 400);
  const r = await env.DB.prepare('DELETE FROM subscribers WHERE unsub_token = ?').bind(t).run();
  return json({ ok: true, deleted: r.meta.changes > 0 });
}
