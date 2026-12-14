import { json, safeEqual } from '../../_lib.js';

// GET /api/admin/export  (Header: Authorization: Bearer <ADMIN_TOKEN>)
// Optional ?emails=1 adds the confirmed addresses (only needed for the launch mail).
export async function onRequestGet({ request, env }) {
  const auth = request.headers.get('authorization') || '';
  if (!env.ADMIN_TOKEN || !safeEqual(auth, `Bearer ${env.ADMIN_TOKEN}`)) return json({ error: 'unauthorized' }, 401);

  const db = env.DB;
  const subs = await db.prepare(`SELECT status, COUNT(*) AS n FROM subscribers GROUP BY status`).all();
  const fb = await db.prepare(`SELECT votes, wish, current_tool, created_at FROM feedback ORDER BY id`).all();

  const votes = {};
  const tools = {};
  for (const r of fb.results) {
    for (const v of JSON.parse(r.votes)) votes[v] = (votes[v] || 0) + 1;
    if (r.current_tool) tools[r.current_tool] = (tools[r.current_tool] || 0) + 1;
  }
  const out = {
    generated_at: new Date().toISOString(),
    subscribers: Object.fromEntries(subs.results.map((r) => [r.status, r.n])),
    feedback_count: fb.results.length,
    votes_ranking: Object.entries(votes).sort((a, b) => b[1] - a[1]).map(([feature, count]) => ({ feature, count })),
    current_tools: tools,
    wishes: fb.results.filter((r) => r.wish).map((r) => ({ text: r.wish, votes: JSON.parse(r.votes), created_at: r.created_at })),
  };
  if (new URL(request.url).searchParams.get('emails') === '1') {
    const e = await db.prepare(`SELECT email, confirmed_at FROM subscribers WHERE status='confirmed' ORDER BY confirmed_at`).all();
    out.confirmed_emails = e.results;
  }
  return json(out);
}
