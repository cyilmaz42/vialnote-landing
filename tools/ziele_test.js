// Selbsttest für web/konto/ziele.js. Aufruf: node tools/ziele_test.js [Pfad zu vialnote-app] – mit App-Pfad wird zusätzlich mit src/logic.ts verglichen.
const assert = require('assert'), fs = require('fs'), path = require('path');
const Z = new Function(fs.readFileSync(path.join(__dirname, '../web/konto/ziele.js'), 'utf8') + ';return VNZ')();
const at = (d) => new Date(2026, 10, d, 9).toISOString(), w = (d, kg) => ({ id: 'w' + d, at: at(d), kind: 'weight', kg });
const g = { id: 'g', kind: 'weight', at: at(5), start: 90, target: 80, stages: 4, seen: 0 };
assert.deepEqual(Z.goalStages(g), [87.5, 85, 82.5, 80]);
const st = Z.goalState(g, [w(20, 84.9), w(1, 95), w(4, 90), w(10, 87)]);
assert.equal(st.hits.length, 2); assert.equal(st.now, 84.9); assert.ok(Math.abs(st.level - 0.51) < 1e-9);
const water = [5, 5, 6, 7].map((d, i) => ({ id: 'i' + i, at: at(d), kind: 'intake', water: 1000 }));
assert.equal(Z.goalState({ id: 'x', kind: 'water', at: at(5), start: 0, target: 2000, days: 10, stages: 2, seen: 0 }, water).now, 1);
assert.match(Z.goalProblem({ ...g, target: 55 }, 'male', 178), /Untergewicht/); assert.match(Z.goalProblem(g, 'male', NaN), /Körpergröße/); assert.equal(Z.goalProblem(g, 'male', 178), '');
(async () => {
  if (process.argv[2]) {
    const L = await import(path.resolve(process.argv[2], 'src/logic.ts')), r = (a, b) => a + Math.random() * (b - a), one = (a) => a[Math.floor(Math.random() * a.length)];
    const types = Z.HEALTH.map((x) => x[0]), spots = ['taille', 'brust'];
    assert.deepEqual(Z.HEALTH.map(([id, name, unit]) => ({ id, name, unit })), L.HEALTH.map(({ id, name, unit }) => ({ id, name, unit })));
    for (let i = 0; i < 3000; i++) {
      const ms = Array.from({ length: 40 }, (_, j) => ({ id: 'm' + j, at: new Date(2026, 10, 1, r(0, 700), 0, j).toISOString(), ...one([{ kind: 'weight', kg: r(60, 100) }, { kind: 'measure', spot: one(spots), cm: r(70, 100) }, { kind: 'measure', waist: r(70, 100), fat: r(8, 30) }, { kind: 'intake', water: 500, protein: 30 }, { kind: 'health', type: one(types), val: Math.round(r(0, 500)), lo: 5, hi: 9, text: 'run', protein: 20 }]) }));
      const k = one(Object.keys(Z.KINDS)), G = { id: 'g', kind: k, spot: k === 'measure' ? one(spots) : undefined, at: at(10), start: Math.round(r(60, 100)), target: Math.round(r(40, 100)), days: one([5, 10, 20]), stages: one([2, 3, 4, 5]), seen: 0 };
      assert.deepEqual(Z.goalState(G, ms), L.goalState(G, ms)); assert.deepEqual(Z.healthSummary(ms, at(8)), L.healthSummary(ms, at(8)));
      assert.equal(!!Z.goalProblem(G, 'female', 170), !!L.goalProblem(G, 'female', 170)); ms.filter((m) => m.kind === 'health').forEach((m) => assert.equal(Z.healthValue(m), L.healthValue(m)));
    }
    console.log('gleich wie die App');
  }
  console.log('ok');
})();
