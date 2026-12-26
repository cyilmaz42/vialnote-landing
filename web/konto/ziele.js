// Ziele und Health-Werte: reine Rechenlogik, gleiche Regeln wie src/logic.ts der App (dueOn, plannedFor, planFor, goalSeries, goalStages, goalState, goalProblem, healthValue, healthSummary).
// Ändert sich dort etwas, hier nachziehen. Selbsttest: node tools/ziele_test.js
'use strict';
var VNZ = (() => { // var: konto.js liest es als window.VNZ
  const pad = (n) => String(n).padStart(2, '0');
  const dayKey = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
  const de = (n, d = 0) => (Math.round(n * 10 ** d) / 10 ** d).toLocaleString('de-DE');
  const byAt = (a, b) => a.at.localeCompare(b.at);

  // [Name, Farbe, Einheit]
  const KINDS = { weight: ['Gewicht', 190, 'kg'], fat: ['Körperfett', 28, '%'], measure: ['Maße', 158, 'cm'], sleep: ['Schlaf', 262, 'h'], steps: ['Schritte', 100, ''], protein: ['Eiweiß', 340, 'g'], water: ['Wasser', 212, 'ml'] };
  const isDaily = (k) => k === 'sleep' || k === 'steps' || k === 'protein' || k === 'water';

  /** Alle Werte einer Zielart, älteste zuerst: einzelne Messungen, bei Tageszielen eine Summe je Tag. */
  function goalSeries(metrics, g) {
    const pick = (m) => {
      const t = m.kind === 'health' ? m.type : undefined;
      switch (g.kind) {
        case 'weight': return m.kind === 'weight' ? m.kg : undefined;
        case 'fat': return m.kind === 'measure' ? m.fat : t === 'fat' ? m.val : undefined;
        case 'sleep': case 'steps': return t === g.kind ? m.val : undefined;
        case 'protein': case 'water': return m.kind === 'intake' ? m[g.kind] : undefined;
        default: return m.kind === 'measure' ? (m.spot === g.spot ? m.cm : g.spot === 'taille' && !m.spot ? m.waist : undefined) : t === 'waist' && g.spot === 'taille' ? m.val : undefined;
      }
    };
    const all = metrics.map((m) => ({ at: m.at, v: pick(m) })).filter((x) => x.v).sort(byAt);
    if (!isDaily(g.kind)) return all;
    const days = new Map();
    for (const x of all) { const k = dayKey(new Date(x.at)), d = days.get(k); days.set(k, { at: x.at, v: (d ? d.v : 0) + x.v }); }
    return [...days.values()];
  }
  const goalStages = (g) => Array.from({ length: g.stages }, (_, i) => {
    const part = (i + 1) / g.stages;
    return isDaily(g.kind) ? Math.ceil((g.days || 1) * part - 1e-9) : i + 1 === g.stages ? g.target : Math.round((g.start + (g.target - g.start) * part) * 10) / 10;
  });
  /** Stand eines Ziels: level 0..1, letzter Wert (oder geschaffte Tage) und je Etappe, wann sie zuerst erreicht war. */
  function goalState(g, metrics) {
    const all = goalSeries(metrics, g), stages = goalStages(g), day = dayKey(new Date(g.at));
    if (isDaily(g.kind)) {
      const met = all.filter((x) => dayKey(new Date(x.at)) >= day && x.v >= g.target), n = g.days || 1;
      return { stages, hits: stages.map((s) => met[s - 1]).filter(Boolean), now: Math.min(met.length, n), level: Math.min(1, met.length / n) };
    }
    // der letzte Wert vor dem Ziel zählt mit: bei einem früheren Start können schon Etappen geschafft sein
    const first = all.findIndex((x) => x.at >= g.at), from = first < 0 ? Math.max(0, all.length - 1) : Math.max(0, first - 1);
    const way = all.slice(from), dir = Math.sign(g.target - g.start), now = all.length ? all.at(-1).v : g.start;
    const hits = stages.map((v) => way.find((x) => (x.v - v) * dir >= -1e-9)).filter(Boolean);
    return { stages, hits, now, level: Math.max(0, Math.min(1, (now - g.start) / (g.target - g.start || 1))) };
  }
  /** Warum ein Ziel nicht gespeichert werden darf, sonst ''. Nie ins Untergewicht. */
  function goalProblem(g, body, height) {
    const [lo, hi] = { weight: [20, 400], fat: [2, 70], measure: [5, 250], sleep: [60, 960], steps: [100, 100000], protein: [1, 1000], water: [100, 10000] }[g.kind];
    const k = g.kind === 'sleep' ? 60 : 1;
    if (!(g.target >= lo && g.target <= hi)) return `Bitte ein Ziel zwischen ${de(lo / k)} und ${de(hi / k)} eingeben.`;
    if (isDaily(g.kind)) return '';
    if (!(g.start >= lo && g.start <= hi)) return `Bitte einen Startwert zwischen ${lo} und ${hi} eingeben.`;
    if (Math.abs(g.target - g.start) < 0.5) return 'Das Ziel muss sich vom Start unterscheiden.';
    if (g.kind === 'weight' && g.target < g.start) {
      if (!(height >= 100 && height <= 250)) return 'Bitte deine Körpergröße in cm eingeben.';
      if (g.target / (height / 100) ** 2 < 18.5) return 'Dieses Ziel liegt für deine Größe im Untergewicht (BMI unter 18,5). Bitte wähle ein höheres.';
    }
    if (g.kind === 'fat' && g.target < g.start && g.target < (body === 'female' ? 14 : 6)) return 'Dieses Ziel ist sehr niedrig und kann deiner Gesundheit schaden. Bitte wähle ein höheres.';
    return '';
  }

  // [id, Name, Einheit]
  const HEALTH = [['weight', 'Gewicht', 'kg'], ['fat', 'Körperfett', '%'], ['lean', 'Fettfreie Masse', 'kg'], ['bmi', 'BMI', ''], ['waist', 'Taillenumfang', 'cm'], ['bp', 'Blutdruck', 'mmHg'], ['rhr', 'Ruhepuls', 'bpm'], ['hrv', 'Herzfrequenzvariabilität (HRV)', 'ms'], ['hr', 'Puls', 'bpm'], ['sleep', 'Schlaf', 'h'], ['steps', 'Schritte', ''], ['active', 'Aktive Kalorien', 'kcal'], ['training', 'Training', 'min'], ['glucose', 'Blutzucker', 'mg/dl'], ['spo2', 'Sauerstoffsättigung', '%'], ['food', 'Kalorien und Eiweiß', 'kcal'], ['cycle', 'Periode', '']];
  const SPORTS = { run: 'Laufen', walk: 'Gehen', bike: 'Radfahren', strength: 'Krafttraining', swim: 'Schwimmen', yoga: 'Yoga', hiit: 'HIIT', hike: 'Wandern', other: 'Training' };
  const flow = ['Blutung', 'leicht', 'mittel', 'stark'];
  function healthValue(m) {
    const v = m.val || 0, unit = (HEALTH.find((x) => x[0] === m.type) || [])[2] || '';
    switch (m.type) {
      case 'sleep': return `${Math.floor(Math.round(v) / 60)} h ${Math.round(v) % 60} min`;
      case 'steps': return de(v);
      case 'training': return [SPORTS[m.text] || SPORTS.other, `${de(v)} min`, m.kcal ? `${de(m.kcal)} kcal` : ''].filter(Boolean).join(' · ');
      case 'food': return [`${de(v)} kcal`, m.protein ? `${de(m.protein)} g Eiweiß` : ''].filter(Boolean).join(' · ');
      case 'cycle': return flow[v] || flow[0];
      case 'hr': case 'glucose': case 'spo2': return `${de(v)} ${unit}${m.lo != null && m.hi != null && m.lo !== m.hi ? ` (${de(m.lo)}–${de(m.hi)})` : ''}`;
      default: return `${de(v, 1)}${unit ? ` ${unit}` : ''}`;
    }
  }
  /** Eine Zeile je Wert seit `since` (Schnitt, zuletzt), für Coach und Bericht. */
  function healthSummary(metrics, since) {
    const out = [];
    for (const [id, name] of HEALTH) {
      const ms = metrics.filter((m) => m.kind === 'health' && m.type === id && m.at >= since).sort(byAt), last = ms.at(-1);
      if (!last) continue;
      const sum = (k) => ms.reduce((t, m) => t + (m[k] || 0), 0);
      if (id === 'training') out.push(`${name}: ${ms.length} Einheiten, zusammen ${Math.round(sum('val'))} min`);
      else if (id === 'cycle') out.push(`${name}: ${ms.length} Tage, zuletzt ${last.at.slice(0, 10)}`);
      else out.push(`${name}: Ø ${healthValue({ ...last, val: sum('val') / ms.length, lo: undefined, hi: undefined, protein: sum('protein') / ms.length })}, zuletzt ${healthValue(last)} (${ms.length} Tage)`);
    }
    return out;
  }
  // --- Plan: nächster Termin zählt ab der echten Spritze, verschoben/ausgelassen, Pause, Enddatum (dueOn, pausedOn, planFor in logic.ts) ---
  const dayNo = (key) => { const [y, m, d] = key.split('-').map(Number); return Date.UTC(y, m - 1, d) / 864e5; };
  const noKey = (n) => new Date(n * 864e5).toISOString().slice(0, 10);
  const mins = (t) => +t.slice(0, 2) * 60 + +t.slice(3, 5);
  function plannedOn(s, day) {
    const key = dayKey(day);
    if (s.from && key < s.from) return false; // Plan hat noch nicht begonnen
    if (!s.every) return s.days.includes(day.getDay());
    return (dayNo(key) - dayNo(s.from || key)) % s.every === 0;
  }
  const floating = (s) => (s.every || 0) > 1 && !s.fixed && !!s.from;
  const chains = new WeakMap();
  function chain(s, logs, to) {
    const hit = chains.get(s);
    if (hit && hit.logs === logs && hit.end >= to) return hit.days;
    const end = to + 400, days = new Set(), moves = s.moves || {};
    const taken = logs.filter((l) => l.scheduleId === s.id).map((l) => dayNo(dayKey(new Date(l.at)))).sort((a, b) => a - b);
    let due = dayNo(s.from), last = due - 1, i = 0;
    while (due <= end) {
      let next; // kann mehrmals verschoben sein, immer nach hinten
      while ((next = moves[noKey(due)]) && dayNo(next) > due) due = dayNo(next);
      while (i < taken.length && taken[i] <= last) i++;
      if (taken[i] < due + s.every) due = taken[i];
      else if (next === '') { last = due; due += s.every; continue; }
      days.add(due); last = due; due += s.every;
    }
    chains.set(s, { logs, end, days });
    return days;
  }
  function dueOn(s, day, logs) {
    const key = dayKey(day);
    if (s.until && key > s.until) return false;
    if (floating(s)) return chain(s, logs, dayNo(key)).has(dayNo(key));
    return (s.moves || {})[key] === undefined && (plannedOn(s, day) || Object.values(s.moves || {}).includes(key));
  }
  const pausedOn = (p, key) => (p.pauses || []).find((x) => key >= x.from && (!x.to || key <= x.to));
  /** Verbraucht dieser Plan heute Vorrat? Nicht, wenn er vorbei ist oder das Peptid pausiert. */
  const running = (p, s, now) => s.peptideId === p.id && !(s.until && s.until < dayKey(now)) && !pausedOn(p, dayKey(now));
  /** Alle laufenden Pläne enden, bevor der Vorrat (days Tage) leer ist: nichts nachzubestellen. */
  const lastsToEnd = (p, sch, days, now) => { const end = noKey(dayNo(dayKey(now)) + days); return sch.filter((s) => running(p, s, now)).every((s) => !!s.until && s.until < end); };
  const takenOn = (s, key, d) => d.logs.find((l) => l.scheduleId === s.id && dayKey(new Date(l.at)) === key);
  /** Geplante Einträge eines Tages: { sc, p, log }. */
  function plannedFor(day, d) {
    const key = dayKey(day);
    return d.schedules.filter((s) => dueOn(s, day, d.logs)).map((sc) => ({ sc, p: d.peptides.find((p) => p.id === sc.peptideId), log: takenOn(sc, key, d) }))
      .filter((x) => x.p && (x.log || !pausedOn(x.p, key))).sort((a, b) => a.sc.time.localeCompare(b.sc.time));
  }
  /** Zu welchem Plan eine Injektion gehört: der offene Termin des Tages, sonst ein mitwandernder Plan. */
  function planFor(d, pid, when) {
    const t = when.getHours() * 60 + when.getMinutes(), key = dayKey(when), p = d.peptides.find((x) => x.id === pid);
    const near = (a, b) => Math.abs(mins(a.time) - t) - Math.abs(mins(b.time) - t);
    const hit = plannedFor(when, d).filter((x) => x.p.id === pid && !x.log).map((x) => x.sc).sort(near)[0]
      || d.schedules.filter((s) => s.peptideId === pid && floating(s) && key >= s.from && !(s.until && key > s.until) && p && !pausedOn(p, key) && !takenOn(s, key, d)).sort(near)[0];
    return hit && hit.id;
  }

  return { dueOn, pausedOn, running, lastsToEnd, plannedFor, planFor, KINDS, isDaily, goalSeries, goalStages, goalState, goalProblem, HEALTH, healthValue, healthSummary };
})();
