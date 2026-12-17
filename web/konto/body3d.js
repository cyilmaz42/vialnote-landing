// 3D body for the web account, same mesh and look as the app (src/screens/Body3D.tsx). Loaded on demand by konto.js.
import * as T from './three.min.js?v=1';
import { male, female } from './bodymesh.js?v=1';

const models = { male, female };
const bytes = (b64) => Uint8Array.from(atob(b64), (ch) => ch.charCodeAt(0)).buffer;
const cache = {};
function geometry(sex) {
  if (cache[sex]) return cache[sex];
  const m = models[sex], g = new T.BufferGeometry();
  g.setAttribute('position', new T.Float32BufferAttribute(Float32Array.from(new Int16Array(bytes(m.pos)), (v) => v * m.scale), 3));
  g.setIndex(new T.BufferAttribute(new Uint16Array(bytes(m.idx)), 1));
  g.computeVertexNormals();
  return (cache[sex] = g);
}

/** Named body region for a point, same rules as the app's regionName (body's left = +x). */
export function regionName([x, y, z]) {
  const ax = Math.abs(x), back = z < 0, side = x < -0.012 ? ' rechts' : x > 0.012 ? ' links' : '';
  const part = y > 0.3 ? 'Hals' : ax > 0.13 && y > 0.12 ? 'Oberarm' : ax > 0.12 && y > -0.08 ? (y > 0.03 ? 'Unterarm' : 'Hand') : y > 0.2 && ax > 0.09 ? 'Schulter'
    : y > 0.12 ? (back ? 'Oberer Rücken' : 'Brust') : y > 0.025 ? (back ? 'Unterer Rücken' : 'Bauch') : y > -0.05 ? (back ? 'Gesäß' : 'Hüfte')
    : y > -0.22 ? (back ? 'Oberschenkel hinten' : 'Oberschenkel') : y > -0.44 ? 'Unterschenkel' : 'Fuß';
  return part + side;
}
/** Point for a named site (old entries without an exact spot). */
export const anchor = (sex, name) => (models[sex].sites.find((s) => s.name === name) || {}).p || null;

/**
 * Mounts the figure into host. opts: { sex, back, dots: [{p, color}], pick: bool, onPick(p, name), height }.
 * Returns { set(opts), destroy() }. Throws if WebGL is missing.
 */
export function mountBody(host, opts) {
  let o = { sex: 'male', back: false, dots: [], ...opts };
  if (!host.isConnected) return { set() {}, destroy() {} }; // view closed before three.js finished loading
  const canvas = document.createElement('canvas');
  canvas.className = 'body3d';
  canvas.setAttribute('role', 'img');
  host.replaceChildren(canvas);
  const renderer = new T.WebGLRenderer({ canvas, antialias: true, alpha: true });
  renderer.setPixelRatio(Math.min(2, window.devicePixelRatio || 1));
  renderer.setClearColor(0x000000, 0);
  const scene = new T.Scene(), camera = new T.PerspectiveCamera(30, 1, 0.05, 10);
  scene.add(new T.HemisphereLight(0xa8c4ff, 0x0b1030, 1.3));
  const key = new T.DirectionalLight(0xffffff, 1.8); key.position.set(1.2, 1.5, 2); scene.add(key);
  const rim = new T.DirectionalLight(0x22d3ee, 2.4); rim.position.set(-2, 1, -2); scene.add(rim);
  const rim2 = new T.DirectionalLight(0x4c82ff, 1.6); rim2.position.set(2, 0.5, -1.5); scene.add(rim2);
  const halo = new T.Mesh(new T.RingGeometry(0.05, 0.2, 48), new T.MeshBasicMaterial({ color: 0x4c82ff, transparent: true, opacity: 0.18, side: T.DoubleSide, depthWrite: false }));
  halo.rotation.x = -Math.PI / 2; halo.position.y = -0.5;
  const group = new T.Group(), marks = new T.Group();
  const body = new T.Mesh(geometry(o.sex), new T.MeshStandardMaterial({ color: 0x4a62b8, roughness: 0.38, metalness: 0.3 }));
  group.add(body, marks); scene.add(halo, group);

  const st = { rotY: o.back ? Math.PI : 0, target: o.back ? Math.PI : 0, rotX: 0.05, drag: null, picked: null, raf: 0, t0: performance.now() };
  const clearMarks = () => { for (const m of [...marks.children]) { m.geometry.dispose(); m.material.dispose(); marks.remove(m); } };
  const dot = (p, color, r = 0.011, opacity = 1) => { const m = new T.Mesh(new T.SphereGeometry(r, 16, 12), new T.MeshBasicMaterial({ color, transparent: opacity < 1, opacity })); m.position.set(...p); marks.add(m); return m; };
  function build() {
    body.geometry = geometry(o.sex);
    clearMarks();
    for (const d of o.dots || []) dot(d.p, d.color || 0x22d3ee, 0.009);
    st.glow = st.picked ? dot(st.picked, 0xffffff, 0.012) : null;
    if (st.glow) st.halo2 = dot(st.picked, 0x22d3ee, 0.024, 0.35);
    canvas.setAttribute('aria-label', o.pick ? 'Körper: klicke auf die Stelle der Injektion' : 'Körper mit deinen Injektionsstellen');
  }
  build();

  function size() {
    const w = host.clientWidth || 300, hgt = o.height || 360;
    renderer.setSize(w, hgt, false); canvas.style.width = '100%'; canvas.style.height = hgt + 'px';
    camera.aspect = w / hgt; camera.updateProjectionMatrix();
  }
  size();
  const ro = new ResizeObserver(size); ro.observe(host);

  const ray = new T.Raycaster(), v2 = new T.Vector2();
  canvas.addEventListener('pointerdown', (e) => { st.drag = { x: e.clientX, y: e.clientY, r: st.rotY, rx: st.rotX, moved: false }; canvas.setPointerCapture(e.pointerId); });
  canvas.addEventListener('pointermove', (e) => {
    if (!st.drag) return;
    const dx = e.clientX - st.drag.x, dy = e.clientY - st.drag.y;
    if (Math.abs(dx) + Math.abs(dy) > 4) st.drag.moved = true;
    st.rotY = st.target = st.drag.r + dx * 0.01;
    st.rotX = Math.max(-0.5, Math.min(0.6, st.drag.rx + dy * 0.005));
  });
  canvas.addEventListener('pointerup', (e) => {
    const d = st.drag; st.drag = null;
    if (!d || d.moved || !o.pick) return;
    const r = canvas.getBoundingClientRect();
    v2.set(((e.clientX - r.left) / r.width) * 2 - 1, -((e.clientY - r.top) / r.height) * 2 + 1);
    ray.setFromCamera(v2, camera);
    const hit = ray.intersectObject(body)[0];
    if (!hit) return;
    const p = group.worldToLocal(hit.point.clone()).toArray().map((n) => Math.round(n * 10000) / 10000);
    st.picked = p; build();
    o.onPick && o.onPick(p, regionName(p));
  });

  const ease = (x) => 1 - Math.pow(1 - Math.min(1, Math.max(0, x)), 3);
  let seen = false;
  function loop(t) {
    if (canvas.isConnected) seen = true;
    else if (seen) return api.destroy(); // view or dialog was closed
    const intro = ease((t - st.t0) / 900);
    if (!st.drag) st.rotY += (st.target - st.rotY) * 0.12;
    group.rotation.set(st.rotX, st.rotY - (1 - intro) * 2.6, 0);
    group.scale.setScalar(0.85 + 0.15 * intro);
    halo.scale.setScalar(0.6 + 0.4 * intro + 0.04 * Math.sin(t / 700));
    if (st.halo2) st.halo2.scale.setScalar(1 + 0.3 * Math.sin(t / 300));
    camera.position.set(0, 0.02, 1.95); camera.lookAt(0, 0, 0);
    renderer.render(scene, camera);
    st.raf = requestAnimationFrame(loop);
  }
  st.raf = requestAnimationFrame(loop);

  const api = {
    set(next) {
      const turn = next.back !== undefined && next.back !== o.back;
      o = { ...o, ...next };
      if (turn) st.target = st.rotY + (o.back ? Math.PI : -Math.PI);
      if (next.picked !== undefined) st.picked = next.picked;
      build();
    },
    destroy() { cancelAnimationFrame(st.raf); ro.disconnect(); clearMarks(); body.material.dispose(); halo.geometry.dispose(); halo.material.dispose(); renderer.dispose(); renderer.forceContextLoss(); },
  };
  return api;
}
