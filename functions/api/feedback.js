import { json, ipHash, tooMany, readJson } from '../_lib.js';

const ID_RE = /^[a-z_]{2,30}$/;
const TOOLS = ['notizen', 'tabelle', 'andere_app', 'papier', 'nichts', 'sonstiges'];

export async function onRequestPost({ request, env }) {
  const body = await readJson(request);
  if (!body) return json({ ok: false, error: 'bad_request' }, 400);
  if (body.website) return json({ ok: true }); // honeypot

  const votes = Array.isArray(body.votes) ? [...new Set(body.votes.filter((v) => typeof v === 'string' && ID_RE.test(v)))] : [];
  if (votes.length > 3) return json({ ok: false, error: 'max3' }, 400);
  const wish = typeof body.wish === 'string' ? body.wish.trim().slice(0, 1000) : '';
  const tool = TOOLS.includes(body.current_tool) ? body.current_tool : null;
  if (!votes.length && !wish) return json({ ok: false, error: 'empty' }, 400);

  const hash = await ipHash(request, env);
  if (await tooMany(env, 'feedback', hash, 5)) return json({ ok: false, error: 'rate' }, 429);

  await env.DB.prepare('INSERT INTO feedback (votes, wish, current_tool, ip_hash) VALUES (?,?,?,?)')
    .bind(JSON.stringify(votes), wish || null, tool, hash).run();
  return json({ ok: true });
}
