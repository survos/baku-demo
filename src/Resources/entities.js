// Top-level collections named in the catalog scheme (char:, prop:, location:): their custom properties, every object
// inside them, the first frame any of their meshes renders, and their world-space bounds at that frame. The scene's
// frame is put back afterwards.
const scene = C.scene, start = scene.frame_current;
function visible(objs) {
  for (const o of objs) if (o.type === 'MESH' && !o.hide_render) return true;
  return false;
}
// World bounds of the rendering meshes. A set's floor, walls or sky can dwarf what's on it, so `core` leaves out any
// single mesh that spans more than 60% of the whole in either horizontal direction (floors, long walls, decks); it
// falls back to the whole when nothing is left.
function box(o) {
  const m = o.matrix_world, lo = [Infinity, Infinity, Infinity], hi = [-Infinity, -Infinity, -Infinity];
  for (const p of o.bound_box) for (let i = 0; i < 3; i++) {
    const w = m[i][0] * p[0] + m[i][1] * p[1] + m[i][2] * p[2] + m[i][3];
    if (w < lo[i]) lo[i] = w;
    if (w > hi[i]) hi[i] = w;
  }
  return [lo, hi];
}
function merge(boxes) {
  if (!boxes.length) return null;
  const lo = [Infinity, Infinity, Infinity], hi = [-Infinity, -Infinity, -Infinity];
  for (const [l, h] of boxes) for (let i = 0; i < 3; i++) { lo[i] = Math.min(lo[i], l[i]); hi[i] = Math.max(hi[i], h[i]); }
  return [lo, hi];
}
function bounds(objs) {
  const boxes = objs.filter((o) => o.type === 'MESH' && !o.hide_render).map(box);
  const all = merge(boxes);
  if (!all) return null;
  const span = (b, i) => b[1][i] - b[0][i];
  const core = merge(boxes.filter((b) => span(b, 0) <= 0.6 * span(all, 0) && span(b, 1) <= 0.6 * span(all, 1))) || all;
  return { min: all[0], max: all[1], core_min: core[0], core_max: core[1] };
}

// Each entity's first visible frame: one pass through the scene, a frame a second.
const groups = [];
for (const c of scene.collection.children) {
  if (!/^(char|prop|location):/.test(c.name)) continue;
  const props = {};
  for (const k of c.keys()) { const v = c[k]; props[k] = (typeof v === 'object' && v !== null) ? String(v) : v; }
  groups.push({ c, props, objs: [...c.all_objects], frame: null });
}
const step = Math.max(1, Math.round(scene.render.fps / scene.render.fps_base));
for (let f = scene.frame_start; f <= scene.frame_end && groups.some((g) => g.frame === null); f += step) {
  scene.frame_set(f);
  for (const g of groups) if (g.frame === null && visible(g.objs)) g.frame = f;
}
const out = [];
for (const g of groups) {
  if (g.frame !== null) scene.frame_set(g.frame);
  const b = g.frame === null ? null : bounds(g.objs);
  out.push({ name: g.c.name, props: g.props, objects: g.objs.map((o) => o.name), meshes: g.objs.filter((o) => o.type === 'MESH').length,
    frame: g.frame, bounds: b });
}
scene.frame_set(start);
JSON.stringify(out)
