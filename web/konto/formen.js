// Tabletten, Sprays, Pulver … : alles, was gezählt statt gespritzt wird (gleiche Regeln und Bilder wie src/forms.ts und src/FormArt.tsx in der App).
// mgPerVial, currentLeft, stock[].mg, units und log.mg halten hier Stück (g bei Pulver und Gel, ml bei Flüssigkeit).
window.VNF = (() => {
  'use strict';
  const de = (n) => (Math.round(n * 1000) / 1000).toLocaleString('de-DE', { maximumFractionDigits: 3 });
  const F = (name, unit, per, one, step = 1) => ({ name, unit, per, step, say: (n) => `${de(n)} ${n === 1 ? one || unit : unit}` });
  const FORMS = { tablet: F('Tabletten', 'Tabletten', 'Tablette', 'Tablette', 0.5), capsule: F('Kapseln', 'Kapseln', 'Kapsel', 'Kapsel'), spray: F('Nasenspray / Spray', 'Sprühstöße', 'Sprühstoß', 'Sprühstoß'), drops: F('Tropfen', 'Tropfen', 'Tropfen'), liquid: F('Flüssigkeit', 'ml', 'ml'), powder: F('Pulver', 'g', 'g'), gel: F('Gel oder Creme', 'g', 'g', '', 0.5), patch: F('Pflaster', 'Pflaster', 'Pflaster') };
  const KINDS = { hormone: 'Hormon', supplement: 'Nahrungsergänzung', medicine: 'Medikament' }, SOLUTION = 'Fertige Lösung zum Spritzen', UNITS = ['mg', 'mcg', 'g', 'IE'];
  const counted = (p) => (p && Object.hasOwn(FORMS, p.form || '') ? FORMS[p.form] : undefined);
  const kindText = (p) => [Object.hasOwn(KINDS, p.kind || '') && KINDS[p.kind], p.form === 'solution' ? SOLUTION : counted(p) && counted(p).name].filter(Boolean).join(' · ');
  const strengthText = (st, n = 1) => (st && st.n > 0 ? `${de(st.n * n)} ${st.unit}` : '');
  const count = (p, n, st) => [counted(p).say(n), strengthText(st, n)].filter(Boolean).join(' · ');
  const wraps = (p) => (counted(p) ? { one: 'Packung', open: 'Offene Packung', stock: 'Packungen im Lager', add: '+ Packungen', many: 'Packungen' } : p.pen && p.form !== 'solution' ? { one: 'Pen', open: 'Offener Pen', stock: 'Pens im Lager', add: '+ Pens', many: 'Pens' } : { one: 'Vial', open: 'Offenes Vial', stock: 'Vials im Lager', add: '+ Vials', many: 'Vials' });

  // --- Nährwerte laut Packung: p.nutrients = { per, list: [{ n, v, u }] }, list steht für `per` Stück; gleiche Namen und Regeln wie src/nutrients.ts in der App ---
  const NUTRIENTS = ['Vitamin A', 'Vitamin B1', 'Vitamin B2', 'Niacin (B3)', 'Pantothensäure (B5)', 'Vitamin B6', 'Biotin (B7)', 'Folsäure (B9)', 'Vitamin B12', 'Vitamin C', 'Vitamin D', 'Vitamin E', 'Vitamin K', 'Kalzium', 'Kalium', 'Magnesium', 'Natrium', 'Phosphor', 'Chlorid', 'Eisen', 'Zink', 'Kupfer', 'Mangan', 'Selen', 'Jod', 'Chrom', 'Molybdän', 'Cholin', 'Omega-3', 'EPA', 'DHA', 'Coenzym Q10'];
  const ALSO = { niacin: 3, 'vitamin b3': 3, pantothensäure: 4, 'vitamin b5': 4, biotin: 6, 'vitamin b7': 6, folsäure: 7, folat: 7, 'vitamin b9': 7, 'vitamin d3': 10, 'vitamin k2': 12, calcium: 13, iod: 24, 'omega 3': 28, q10: 31 };
  const nutrientKey = (t) => { const s = String(t).replace(/\s+/g, ' ').trim(), low = s.toLowerCase().replace(/\s*(\((?!i+\))|\b(als|aus)\b).*$/, ''); /* „Magnesium (aus Citrat)“ ist Magnesium, „Magnesiumcitrat“ nicht */ return NUTRIENTS.find((n) => n.toLowerCase() === low) || (Object.hasOwn(ALSO, low) ? NUTRIENTS[ALSO[low]] : s); };
  const MASS = { mcg: 1, mg: 1000, g: 1e6 }, factor = (n, u) => MASS[u] || (n === 'Vitamin D' ? 0.025 : undefined); // 1 IE Vitamin D = 0,025 µg; bei A und E hängt es vom Stoff ab, darum eigene Zeile
  const nutrientAmount = (v, u) => `${(v >= 100 ? Math.round(v * 10) / 10 : v >= 1 ? Math.round(v * 100) / 100 : +v.toPrecision(3)).toLocaleString('de-DE', { maximumFractionDigits: 6 })}\u00a0${u === 'mcg' ? 'µg' : u}`;
  // EU-Referenzmengen für Erwachsene am Tag in µg (VO 1169/2011, Anhang XIII), wie bei „% NRV“ auf Packungen; nur Vergleich, keine Bewertung
  const NRV = { 'Vitamin A': 800, 'Vitamin B1': 1100, 'Vitamin B2': 1400, 'Niacin (B3)': 16000, 'Pantothensäure (B5)': 6000, 'Vitamin B6': 1400, 'Biotin (B7)': 50, 'Folsäure (B9)': 200, 'Vitamin B12': 2.5, 'Vitamin C': 80000, 'Vitamin D': 5, 'Vitamin E': 12000, 'Vitamin K': 75, Kalzium: 800000, Kalium: 2000000, Magnesium: 375000, Phosphor: 700000, Chlorid: 800000, Eisen: 14000, Zink: 10000, Kupfer: 1000, Mangan: 2000, Selen: 55, Jod: 150, Chrom: 40, 'Molybdän': 50 };
  const nrvText = ({ n, v, u }) => { const f = factor(n, u), p = f && Object.hasOwn(NRV, n) && v > 0 ? (v * f * 100) / NRV[n] : 0; return p ? `${p.toLocaleString('de-DE', { maximumFractionDigits: p >= 10 ? 0 : 2 })}\u00a0% NRV` : ''; };
  const nutrientsText = (p) => (counted(p) && p.nutrients ? `je ${counted(p).say(p.nutrients.per)}: ${p.nutrients.list.map((x) => `${x.n}\u00a0${nutrientAmount(x.v, x.u)}`).join(', ')}` : '');
  // --- Kalorien, Eiweiß, Kohlenhydrate, Fett laut Packung (Shake, Riegel, Drink): p.macros = { per, kcal, protein, carbs, fat } für `per` Stück (g, ml); gleiche Regeln wie logMacros/eaten in src/logic.ts der App ---
  const MACROS = [['kcal', 'Kalorien (kcal)'], ['protein', 'Eiweiß (g)'], ['carbs', 'Kohlenhydrate (g)'], ['fat', 'Fett (g)']];
  /** Was `units` Stück (g, ml) enthalten; fehlt ein Wert auf der Packung, bleibt er leer und wird nie geschätzt. */
  const logMacros = (p, units) => { const x = counted(p) && p.macros; if (!x || !(x.per > 0) || !(units > 0)) return undefined; const of = (v, d) => (v == null ? undefined : Math.round((v / x.per) * units * 10 ** d) / 10 ** d); return { kcal: of(x.kcal, 0), protein: of(x.protein, 1), carbs: of(x.carbs, 1), fatG: of(x.fat, 1) }; };
  /** Alles, was als gegessen zählt: die Zufuhr-Einträge und je Einnahme eines Produkts mit Nährwerten eine berechnete Zeile. Die wird nie gespeichert, darum stimmen Vorrat und Tageswerte auch nach Löschen oder Ändern. */
  const eaten = (d) => ((d.peptides || []).some((p) => p.macros) ? [...(d.metrics || []), ...(d.logs || []).flatMap((l) => { const p = d.peptides.find((x) => x.id === l.peptideId), m = logMacros(p, l.units); return m ? [{ id: `log:${l.id}`, logId: l.id, at: l.at, kind: 'intake', text: p.name, ...m }] : []; })] : d.metrics || []);
  const macroLine = (m) => [m.kcal != null && `${de(m.kcal)}\u00a0kcal`, m.protein != null && `${de(m.protein)}\u00a0g Eiweiß`, m.carbs != null && `${de(m.carbs)}\u00a0g KH`, m.fatG != null && `${de(m.fatG)}\u00a0g Fett`].filter(Boolean).join(' · ');
  const macrosText = (p) => { const x = counted(p) && p.macros; return x ? `je ${counted(p).say(x.per)}: ${[x.kcal != null && `${de(x.kcal)} kcal`, x.protein != null && `${de(x.protein)} g Eiweiß`, x.carbs != null && `${de(x.carbs)} g Kohlenhydrate`, x.fat != null && `${de(x.fat)} g Fett`].filter(Boolean).join(', ')}` : ''; };

  /** Summe je Stoff aus den übergebenen Einträgen. Nur addiert, nie bewertet. */
  function nutrientsOf(logs, peptides, planned = []) { // geplant = noch offen heute, steht getrennt in `open`
    const out = [];
    for (const l of [...logs, ...planned]) { const p = peptides.find((x) => x.id === l.peptideId), x = counted(p) && p.nutrients; if (!x || !(x.per > 0)) continue;
      for (const y of x.list) { const n = nutrientKey(y.n), f = factor(n, y.u);
        let row = out.find((r) => r.n.toLowerCase() === n.toLowerCase() && (f ? factor(r.n, r.u) : r.u === y.u));
        if (!row) out.push(row = { n, v: 0, u: y.u, open: 0, from: [] });
        const add = (y.v / x.per) * l.units * (!f || row.u === y.u ? 1 : f / factor(row.n, row.u)), src = row.from.find((z) => z.name === p.name);
        if (planned.includes(l)) { row.open += add; continue; }
        row.v += add; if (src) src.v += add; else row.from.push({ name: p.name, v: add }); } }
    const at = (n) => (NUTRIENTS.indexOf(n) + 1 || 999);
    return out.sort((a, b) => at(a.n) - at(b.n));
  }

  // --- Bilder ---
  let nr = 0;
  const hs = (h, s, l) => `hsl(${h},${s}%,${l}%)`, num = (x, d) => (Number.isFinite(+x) ? +x : d);
  const round = (id, down) => `<linearGradient id="${id}" x1="0" y1="0" x2="${down ? 0 : 1}" y2="${down ? 1 : 0}"><stop offset="0" stop-color="#000" stop-opacity=".22"/><stop offset=".22" stop-color="#fff" stop-opacity=".42"/><stop offset=".5" stop-color="#fff" stop-opacity=".02"/><stop offset="1" stop-color="#000" stop-opacity=".42"/></linearGradient>`;
  const tablet = (x, y, r, h, id, half) => { const ry = r * 0.62, t = r * 0.5, rim = `M${x - r} ${y - t / 2}V${y + t / 2}A${r} ${ry} 0 0 0 ${x + r} ${y + t / 2}V${y - t / 2}Z`;
    return `<g${half ? ` clip-path="url(#${id}h)"` : ''}>${half ? `<clipPath id="${id}h"><rect x="${x - r - 2}" y="${y - r - 4}" width="${r + 2}" height="${r * 3}"/></clipPath>` : ''}<path d="${rim}" fill="${hs(h, 42, 74)}"/><path d="${rim}" fill="url(#${id}r)"/><ellipse cx="${x}" cy="${y - t / 2}" rx="${r}" ry="${ry}" fill="${hs(h, 45, 90)}"/>${half ? '' : `<path d="M${x} ${y - t / 2 - ry * 0.82}V${y - t / 2 + ry * 0.82}" stroke="${hs(h, 40, 58)}" stroke-width="${r * 0.09}" stroke-linecap="round"/>`}</g>`; };
  const capsule = (x, y, r, h, id, turn) => { const l = r * 2.4; return `<g transform="rotate(${turn} ${x} ${y})"><rect x="${x - l}" y="${y - r}" width="${l * 2}" height="${r * 2}" rx="${r}" fill="#EEF1FA"/><path d="M${x + r * 0.25} ${y - r}H${x - l + r}A${r} ${r} 0 0 0 ${x - l + r} ${y + r}H${x + r * 0.25}Z" fill="${hs(h, 85, 56)}"/><rect x="${x - l}" y="${y - r}" width="${l * 2}" height="${r * 2}" rx="${r}" fill="url(#${id}d)"/></g>`; };
  const patch = (x, y, a, h) => `<rect x="${x - a}" y="${y - a * 0.9}" width="${a * 2}" height="${a * 2}" rx="${a * 0.42}" fill="#A5825A"/><rect x="${x - a}" y="${y - a}" width="${a * 2}" height="${a * 2}" rx="${a * 0.42}" fill="#E6C9A8"/><rect x="${x - a * 0.56}" y="${y - a * 0.56}" width="${a * 1.12}" height="${a * 1.12}" rx="${a * 0.24}" fill="${hs(h, 60, 74)}"/>`;
  const drop = (x, h) => `<path d="M${x} 10C${x + 5} 26 ${x + 15} 34 ${x + 15} 48A15 15 0 0 1 ${x - 15} 48C${x - 15} 34 ${x - 5} 26 ${x} 10Z" fill="${hs(h, 95, 60)}"/><ellipse cx="${x - 6}" cy="42" rx="3" ry="6" fill="#fff" opacity=".85"/>`;
  const puff = (x, h, id) => `<path d="M${x - 6} 74L${x - 4} 52Q${x} 45 ${x + 4} 52L${x + 6} 74Z" fill="#EEF1FA"/><path d="M${x - 6} 74L${x - 4} 52Q${x} 45 ${x + 4} 52L${x + 6} 74Z" fill="url(#${id}r)"/>` + [[0, 38, 3], [-6, 32, 2.6], [6, 32, 2.6], [0, 26, 2.4], [-11, 22, 2.2], [11, 22, 2.2], [-5, 16, 2], [5, 16, 2], [-15, 12, 1.7], [15, 12, 1.7], [0, 8, 1.7]].map(([a, b, r]) => `<circle cx="${x + a}" cy="${b}" r="${r}" fill="${hs(h, 90, 70)}"/>`).join('');
  const JAR = 'M28 54H72Q88 54 88 70V180Q88 196 72 196H28Q12 196 12 180V70Q12 54 28 54Z';
  const BODY = { tablet: JAR, capsule: JAR, powder: 'M20 58H80Q92 58 92 70V184Q92 196 80 196H20Q8 196 8 184V70Q8 58 20 58Z', spray: 'M36 84H64Q80 88 80 104V182Q80 196 66 196H34Q20 196 20 182V104Q20 88 36 84Z', drops: 'M34 86H66Q82 92 82 108V182Q82 196 68 196H32Q18 196 18 182V108Q18 92 34 86Z', liquid: 'M40 46H60V66Q84 78 84 102V182Q84 196 70 196H30Q16 196 16 182V102Q16 78 40 66Z', gel: 'M14 30H86L72 158H28Z', patch: 'M16 40H84Q90 40 90 46V190Q90 196 84 196H16Q10 196 10 190V46Q10 40 16 40Z' };
  const BOX = { tablet: [54, 196], capsule: [54, 196], powder: [70, 196], spray: [88, 196], drops: [92, 196], liquid: [74, 196], gel: [34, 158], patch: [40, 196] };
  const LID = { tablet: [14, 86, 28, 56], capsule: [14, 86, 28, 56], powder: [6, 94, 28, 58], liquid: [33, 67, 18, 48], drops: [30, 70, 62, 86], gel: [27, 73, 160, 196] };
  /** Packung mit Füllstand; `.liq` wächst beim Zeigen (konto.css), Stückgut fällt Reihe für Reihe ein. */
  function pack(p, size) {
    const form = p.form, id = `f${++nr}`, h = num(p.hue, 200), part = p.mgPerVial > 0 ? Math.max(0, Math.min(1, num(p.currentLeft / p.mgPerVial, 0))) : 0, lid = /^#[0-9a-f]{3,8}$/i.test(p.cap || '') ? p.cap : hs(h, 55, 48), [top, bot] = BOX[form], L = LID[form], body = BODY[form], shut = (d, fill) => `<path d="${d}" fill="${fill}"/><path d="${d}" fill="url(#${id}r)"/>`;
    let inside = '';
    if (form === 'tablet' || form === 'capsule') for (let i = 0; i < Math.ceil(part * 28); i++) { const row = Math.floor(i / 4), x = 23 + (i % 4) * 18 + (row % 2 ? 3 : -2), y = 183 - row * 18 - ((i * 7) % 3); inside += `<g class="fall" style="animation-delay:${row * 90}ms">${form === 'tablet' ? tablet(x, y, 9, h, id) : capsule(x, y, 4.9, h, id, [-28, 14, 48, -8, 30][i % 5])}</g>`; }
    else if (form === 'patch') for (let i = 0; i < Math.ceil(part * 4); i++) inside += patch(50 + (i % 2 ? 3 : -3), 162 - i * 24, 24, h);
    else inside = `<g clip-path="url(#${id}c)"><rect class="liq" x="0" width="100" y="${bot - (bot - top) * part}" height="${(bot - top) * part}" fill="url(#${id}l)"/></g>`;
    const cap = L ? shut(`M${L[0]} ${L[2]}V${L[3] - 3}Q50 ${L[3] + 5} ${L[1]} ${L[3] - 3}V${L[2]}Z`, form === 'drops' ? '#C9CEDF' : lid) + (form === 'drops' || form === 'gel' ? '' : `<ellipse cx="50" cy="${L[2]}" rx="${(L[1] - L[0]) / 2}" ry="6" fill="${lid}"/><ellipse cx="50" cy="${L[2]}" rx="${(L[1] - L[0]) / 2}" ry="6" fill="#fff" opacity=".28"/>`) : '';
    const extra = form === 'spray' ? shut('M43 60L45 20Q50 10 55 20L57 60Z', '#EEF1FA') + shut('M36 70H64V86H36Z', '#C9CEDF') + shut('M22 64V71Q50 79 78 71V64Z', lid) + `<ellipse cx="50" cy="64" rx="28" ry="6" fill="${lid}"/><ellipse cx="50" cy="64" rx="28" ry="6" fill="#fff" opacity=".25"/><path d="M43 60Q50 66 57 60L56.6 52H43.4Z" fill="#EEF1FA"/>`
      : form === 'drops' ? shut('M38 66V34Q38 16 50 16Q62 16 62 34V66Z', lid) : form === 'gel' ? shut('M11 16H89V31H11Z', '#C9CEDF') : form === 'patch' ? shut('M10 40H90V54H10Z', lid) : '';
    const pow = form === 'powder';
    return `<svg width="${size}" height="${size * 2}" viewBox="0 0 100 200" aria-hidden="true"><defs><clipPath id="${id}c"><path d="${body}"/></clipPath>${round(id + 'r')}${round(id + 'd', 1)}<linearGradient id="${id}l" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="${pow ? hs(h, 30, 94) : hs(h, 95, 70)}"/><stop offset="1" stop-color="${pow ? hs(h, 30, 76) : hs(h + 30, 90, 45)}"/></linearGradient></defs>`
      + `<path d="${body}" fill="${form === 'gel' ? '#EEF1FA' : form === 'patch' ? hs(h, 22, 32) : 'rgba(255,255,255,.05)'}"/>${form === 'patch' ? '' : inside}<path d="${body}" fill="url(#${id}r)" fill-opacity=".6" stroke="rgba(255,255,255,.38)" stroke-width="1.8"/>${form === 'patch' ? inside : ''}${form === 'gel' || form === 'patch' ? '' : `<rect x="${form === 'spray' || form === 'drops' ? 27 : 19}" y="104" width="5" height="62" rx="2.5" fill="#fff" opacity=".35"/>`}${extra}${cap}</svg>`;
  }
  /** Menge eines Eintrags als Bild: Stückgut nebeneinander, sonst Löffel, Messbecher oder Gelstrang. */
  function amount(form, n, hue) {
    const id = `f${++nr}`, h = num(hue, 200), one = { tablet: [5, 50], capsule: [5, 54], patch: [4, 66], drops: [8, 36], spray: [5, 44] }[form], v = Math.max(0, num(n, 0));
    let s = '';
    if (one) {
      const [max, gap] = one, all = Math.ceil(v - 1e-9), many = all > max, c = many ? 1 : all, x0 = 150 - ((c - 1) * gap) / 2 - (many ? 30 : 0);
      for (let i = 0; i < c; i++) { const x = x0 + i * gap, half = form === 'tablet' && !many && i === c - 1 && v % 1 > 0; s += `<g class="fall" style="animation-delay:${i * 60}ms">${form === 'tablet' ? tablet(x + (half ? 10 : 0), 42, 22, h, id + i, half).replaceAll(`url(#${id + i}r)`, `url(#${id}r)`) : form === 'capsule' ? capsule(x, 40, 11, h, id, -30) : form === 'patch' ? patch(x, 40, 27, h) : form === 'drops' ? drop(x, h) : puff(x, h, id)}</g>`; }
      if (many) s += `<text x="${x0 + 34}" y="49" fill="#fff" font-size="22" font-family="JetBrains Mono,monospace">× ${de(v)}</text>`;
    } else {
      const sc = [5, 10, 20, 50, 100, 250, 500, 1000].find((x) => x >= v) || v, k = sc ? v / sc : 0;
      if (form === 'liquid') s = `<clipPath id="${id}c"><path d="M116 8L122 70Q150 78 178 70L184 8Z"/></clipPath><rect clip-path="url(#${id}c)" x="110" width="80" y="${74 - 62 * k}" height="${62 * k + 6}" fill="${hs(h, 95, 60)}" opacity="${v ? 0.9 : 0}"/><path d="M116 8L122 70Q150 78 178 70L184 8" fill="url(#${id}r)" fill-opacity=".5" stroke="rgba(255,255,255,.6)" stroke-width="1.8"/><ellipse cx="150" cy="8" rx="34" ry="5" fill="none" stroke="rgba(255,255,255,.75)" stroke-width="1.8"/>`;
      if (form === 'powder') s = `<path d="M186 42H268Q275 42 275 48Q275 54 268 54H184Z" fill="${hs(h, 45, 42)}"/><ellipse cx="146" cy="40" rx="43" ry="7" fill="${hs(h, 45, 26)}"/>${v ? `<path d="M${146 - 40 * Math.min(1, 0.55 + k / 2)} 40Q146 ${40 - 62 * k} ${146 + 40 * Math.min(1, 0.55 + k / 2)} 40Q146 50 ${146 - 40 * Math.min(1, 0.55 + k / 2)} 40Z" fill="${hs(h, 28, 90)}"/>` : ''}<path d="M103 40Q146 56 189 40V52Q189 76 165 76H127Q103 76 103 52Z" fill="${hs(h, 55, 50)}"/><path d="M103 40Q146 56 189 40V52Q189 76 165 76H127Q103 76 103 52Z" fill="url(#${id}r)"/>`;
      if (form === 'gel') s = `<path d="M20 14V68L86 56V26Z" fill="#EEF1FA"/><path d="M20 28V54L86 50V32Z" fill="${hs(h, 60, 52)}"/><path d="M20 14V68L86 56V26Z" fill="url(#${id}d)"/><rect x="12" y="11" width="9" height="60" rx="3" fill="#C9CEDF"/><rect x="86" y="32" width="14" height="18" rx="3" fill="#EEF1FA"/>${v ? `<rect x="100" y="33" width="${185 * k}" height="16" rx="8" fill="${hs(h, 80, 76)}"/><rect x="100" y="33" width="${185 * k}" height="16" rx="8" fill="url(#${id}d)"/>` : ''}`;
    }
    return `<svg viewBox="0 0 300 82" style="display:block;width:100%;max-width:340px;margin:6px auto" aria-hidden="true"><defs>${round(id + 'r')}${round(id + 'd', 1)}</defs>${s}</svg>`;
  }
  const svg = (html) => { const d = document.createElement('div'); d.innerHTML = html; return d.firstElementChild; }; // nur Zahlen und geprüfte Farben im Text, nichts vom Nutzer Getipptes
  return { MACROS, logMacros, eaten, macroLine, macrosText, NUTRIENTS, nrvText, nutrientKey, nutrientAmount, nutrientsText, nutrientsOf, FORMS, KINDS, SOLUTION, UNITS, counted, kindText, strengthText, count, wraps, pack: (p, size) => svg(pack(p, size)), amount: (form, n, hue) => svg(amount(form, n, hue)) };
})();
