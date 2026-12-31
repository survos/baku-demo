// Groups a scene's things by kind, read only. Two ways, both optional:
//   - a top-level collection named `kind:name` (char:ANN, prop:backpack) is one entity of that kind;
//   - with params.key set (say "role"), any top-level collection or object carrying that custom property is one
//     entity, of the kind given by the property's value.
// For each: its custom properties, its objects, the first frame any of its meshes renders, whether it holds
// collection instances, and its world-space bounds at that frame. The scene's frame is put back afterwards.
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

function propsOf(id) {
  const props = {};
  for (const k of id.keys()) { const v = id[k]; props[k] = (typeof v === 'object' && v !== null) ? String(v) : v; }
  return props;
}
const key = (typeof params !== 'undefined' && params && params.key) ? String(params.key) : null;
const groups = [], taken = new Set();
for (const c of scene.collection.children) {
  const m = /^([A-Za-z][\w-]*):(.+)$/.exec(c.name);
  const props = propsOf(c);
  const kind = m ? m[1] : (key !== null && props[key] !== undefined ? String(props[key]) : null);
  if (kind === null) continue;
  const objs = [...c.all_objects];
  objs.forEach((o) => taken.add(o.name));
  groups.push({ name: c.name, kind, label: m ? m[2] : c.name, props, objs, frame: null });
}
if (key !== null) {
  for (const o of scene.objects) {
    if (taken.has(o.name)) continue;
    const props = propsOf(o);
    if (props[key] === undefined) continue;
    groups.push({ name: o.name, kind: String(props[key]), label: o.name, props, objs: [o, ...o.children_recursive], frame: null, object: true });
  }
}
const step = Math.max(1, Math.round(scene.render.fps / scene.render.fps_base));
for (let f = scene.frame_start; f <= scene.frame_end && groups.some((g) => g.frame === null); f += step) {
  scene.frame_set(f);
  for (const g of groups) if (g.frame === null && visible(g.objs)) g.frame = f;
}
const out = [];
for (const g of groups) {
  if (g.frame !== null && g.frame !== scene.frame_current) scene.frame_set(g.frame);
  const b = g.frame === null ? null : bounds(g.objs);
  out.push({ name: g.name, kind: g.kind, label: g.label, object: !!g.object, props: g.props, objects: g.objs.map((o) => o.name),
    instances: g.objs.filter((o) => o.instance_type === 'COLLECTION' && o.instance_collection).length, frame: g.frame, bounds: b });
}
scene.frame_set(start);
JSON.stringify(out)
