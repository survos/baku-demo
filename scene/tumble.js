// Tumble, rebuilt as a Blender scene for Baku (Psychoscript, run with `ba script.run --path scene/tumble.js`).
//
// The layout follows Bloodshot's films/tumble/tumble.blood: 16 boxes and balls with glossy, matte or metallic
// glazes drop into a low wooden tray on a concrete floor, over 6 s of real gravity, with a slow push-in camera.
// Bloodshot is Y-up; Blender is Z-up, so a Bloodshot point (x, y, z) lands at Blender (x, -z, y).
// Run it in a fresh scene (session.reset), then rigid.solve keys every frame.

const COUNT = 16;
const SECONDS = 6.0;
const FPS = 30;
const TRAY_X = 3.0;
const TRAY_Z = 2.4;
const WALL_H = 0.45;
const WALL_T = 0.08;

// Same deterministic generator as tumble.blood, so the layout matches on every run.
function hash01(i, salt) {
  const x = (i * 2654435761 + salt * 40503 + 12345) % 1000003;
  return x / 1000003.0;
}
const B = (x, y, z) => [x, -z, y]; // Bloodshot Y-up -> Blender Z-up

const scene = C.scene;
scene.render.fps = FPS;
scene.frame_start = 1;
scene.frame_end = Math.round(SECONDS * FPS);
scene.render.engine = 'BLENDER_EEVEE';

function material(name, opts) {
  const m = D.materials.new(name);
  m.use_nodes = true;
  const p = m.node_tree.nodes.get('Principled BSDF');
  const c = opts.albedo;
  p.inputs.get('Base Color').default_value = [c[0], c[1], c[2], 1];
  p.inputs.get('Roughness').default_value = opts.roughness ?? 0.5;
  p.inputs.get('Metallic').default_value = opts.metallic ?? 0;
  if (opts.coat) {
    p.inputs.get('Coat Weight').default_value = opts.coat;
    p.inputs.get('Coat Roughness').default_value = opts.coat_roughness ?? 0.05;
  }
  return m;
}

function link(ob, coll) {
  coll.objects.link(ob);
  return ob;
}

const pieces = D.collections.new('Pieces');
const set = D.collections.new('Set');
scene.collection.children.link(pieces);
scene.collection.children.link(set);

// Unit cube mesh with real dimensions baked in (no object scale, so the box collider matches).
function boxMesh(name, dx, dy, dz) {
  const hx = dx / 2, hy = dy / 2, hz = dz / 2;
  const v = [];
  for (const sx of [-1, 1]) for (const sy of [-1, 1]) for (const sz of [-1, 1]) v.push([sx * hx, sy * hy, sz * hz]);
  // vertex index = sx*4 + sy*2 + sz with s in {0,1}
  const f = [[0, 1, 3, 2], [4, 6, 7, 5], [0, 4, 5, 1], [2, 3, 7, 6], [0, 2, 6, 4], [1, 5, 7, 3]];
  const me = D.meshes.new(name);
  me.from_pydata(v, [], f);
  me.update();
  return me;
}

function bevel(ob, width) {
  const mod = ob.modifiers.new('Bevel', 'BEVEL');
  mod.width = width;
  mod.segments = 2;
  mod.limit_method = 'NONE';
}

// Rigid-body world.
bpy.ops.rigidbody.world_add();
const rbw = scene.rigidbody_world;
rbw.point_cache.frame_start = 1;
rbw.point_cache.frame_end = scene.frame_end;
rbw.substeps_per_frame = 20;
rbw.solver_iterations = 20;

function rigid(ob, opts) {
  for (const o of C.view_layer.objects) o.select_set(false);
  ob.select_set(true);
  C.view_layer.objects.active = ob;
  bpy.ops.rigidbody.object_add({ type: opts.passive ? 'PASSIVE' : 'ACTIVE' });
  const rb = ob.rigid_body;
  rb.collision_shape = opts.shape;
  rb.friction = opts.friction ?? 0.5;
  rb.restitution = opts.restitution ?? 0.3;
  if (!opts.passive) rb.mass = opts.mass;
  rb.collision_margin = 0.002;
  rb.use_margin = true;
}

// Floor: concrete, 80 x 80 m.
const floorMat = material('Concrete', { albedo: [0.42, 0.40, 0.37], roughness: 0.82 });
const floor = link(D.objects.new('Floor', boxMesh('Floor', 80, 80, 0.02)), set);
floor.location = [0, 0, -0.01];
floor.data.materials.append(floorMat);
rigid(floor, { passive: true, shape: 'BOX', friction: 0.8, restitution: 0.5 });

// Wooden tray: four static walls.
const woodMat = material('Wood', { albedo: [0.46, 0.30, 0.17], roughness: 0.55, coat: 0.3, coat_roughness: 0.25 });
for (let k = 0; k < 4; k++) {
  const alongX = k < 2;
  const sign = k % 2 === 0 ? -1 : 1;
  const size = alongX ? [TRAY_X + 2 * WALL_T, WALL_H, WALL_T] : [WALL_T, WALL_H, TRAY_Z];
  const at = alongX ? [0, WALL_H / 2, sign * (TRAY_Z + WALL_T) / 2] : [sign * (TRAY_X + WALL_T) / 2, WALL_H / 2, 0];
  const name = 'TrayWall' + k;
  const ob = link(D.objects.new(name, boxMesh(name, size[0], size[2], size[1])), set);
  ob.location = B(at[0], at[1], at[2]);
  ob.data.materials.append(woodMat);
  bevel(ob, 0.01);
  rigid(ob, { passive: true, shape: 'BOX', friction: 0.6, restitution: 0.3 });
}

// The pieces.
const palette = [[0.62, 0.16, 0.10], [0.85, 0.62, 0.18], [0.16, 0.34, 0.52], [0.80, 0.78, 0.72], [0.20, 0.42, 0.30]];
const glazes = ['Glossy', 'Matte', 'Metal'];
for (let i = 0; i < COUNT; i++) {
  const hero = i === 0;
  const size = hero ? [0.5, 0.5, 0.5]
    : [0.22 + 0.3 * hash01(i, 1), 0.18 + 0.25 * hash01(i, 2), 0.22 + 0.3 * hash01(i, 3)];
  const at = hero ? [0, 2.2, 0]
    : [1.2 * (hash01(i, 4) - 0.5), 3.0 + 0.9 * i, 1.0 * (hash01(i, 5) - 0.5)];
  let axis = [hash01(i, 6) - 0.5, hash01(i, 7) - 0.5, hash01(i, 8) - 0.5];
  const len = Math.hypot(axis[0], axis[1], axis[2]);
  axis = B(axis[0] / len, axis[1] / len, axis[2] / len);
  const turn = hero ? 0.75 : 3.1 * hash01(i, 9);
  const ball = !hero && i % 3 === 0;
  const radius = 0.12 + 0.1 * hash01(i, 13);

  const colour = palette[(i * 3) % 5];
  const glaze = i % 3;
  const mat = glaze === 0
    ? material(`Piece${i}-${glazes[glaze]}`, { albedo: colour, roughness: 0.3, coat: 0.8, coat_roughness: 0.05 })
    : glaze === 1
      ? material(`Piece${i}-${glazes[glaze]}`, { albedo: colour, roughness: 0.9 })
      : material(`Piece${i}-${glazes[glaze]}`, {
        albedo: [colour[0] * 0.5 + 0.45, colour[1] * 0.5 + 0.42, colour[2] * 0.5 + 0.38], metallic: 1, roughness: 0.22,
      });

  const name = (ball ? 'Ball' : 'Box') + String(i).padStart(2, '0');
  let ob;
  if (ball) {
    bpy.ops.mesh.primitive_uv_sphere_add({ radius, segments: 32, ring_count: 16, location: [0, 0, 0] });
    ob = C.active_object;
    ob.name = name;
    ob.data.name = name;
    for (const poly of ob.data.polygons) poly.use_smooth = true;
    for (const c of ob.users_collection) c.objects.unlink(ob);
    pieces.objects.link(ob);
  } else {
    ob = link(D.objects.new(name, boxMesh(name, size[0], size[2], size[1])), pieces);
    bevel(ob, 0.012);
  }
  ob.data.materials.append(mat);
  ob.location = B(at[0], at[1], at[2]);
  ob.rotation_mode = 'AXIS_ANGLE';
  ob.rotation_axis_angle = [turn, axis[0], axis[1], axis[2]];
  ob.rotation_mode = 'XYZ';
  const volume = ball ? 4.19 * radius ** 3 : size[0] * size[1] * size[2];
  rigid(ob, {
    shape: ball ? 'SPHERE' : 'BOX', mass: 32 * volume,
    friction: ball ? 0.8 : 0.45, restitution: ball ? 0.6 : 0.25,
  });
}

// Lights: a warm key card and a cool fill, as in the Bloodshot film.
function areaLight(name, pos, target, sx, sy, color, power) {
  const ld = D.lights.new(name, 'AREA');
  ld.shape = 'RECTANGLE';
  ld.size = sx;
  ld.size_y = sy;
  ld.color = color;
  ld.energy = power;
  const ob = link(D.objects.new(name, ld), set);
  ob.location = pos;
  ob.rotation_euler = new Vector(target).sub(new Vector(pos)).to_track_quat('-Z', 'Y').to_euler();
  return ob;
}
const target = B(0, 0.3, 0);
areaLight('Key', B(-3, 5, 3), target, 3.5, 3.5, [1.0, 0.93, 0.8], 700);
areaLight('Fill', B(4, 3, -2), target, 1.5, 3.0, [0.67, 0.78, 1.0], 180);

const world = D.worlds.new('World');
world.use_nodes = true;
world.node_tree.nodes.get('Background').inputs.get('Color').default_value = [0.05, 0.055, 0.065, 1];
world.node_tree.nodes.get('Background').inputs.get('Strength').default_value = 3.0;
scene.eevee.use_raytracing = true;
scene.world = world;

// Cameras. "Push" is the film's slow push-in; "Top" and "Side" are fixed views for the picker.
function camera(name, lens) {
  const cd = D.cameras.new(name);
  cd.lens = lens;
  cd.sensor_width = 36;
  return link(D.objects.new(name, cd), set);
}
const aim = B(0, 0.35, 0);
function aimAt(ob, point) {
  ob.rotation_euler = new Vector(point).sub(new Vector(ob.location)).to_track_quat('-Z', 'Y').to_euler();
}
const push = camera('Push', 45);
push.animation_data_create();
const act = D.actions.new('PushIn');
push.animation_data.action = act;
const curves = [0, 1, 2].map((ix) => act.fcurve_ensure_for_datablock(push, 'location', { index: ix }));
const rotCurves = [0, 1, 2].map((ix) => act.fcurve_ensure_for_datablock(push, 'rotation_euler', { index: ix }));
const keys = [];
for (let f = scene.frame_start; f <= scene.frame_end; f += 15) keys.push(f);
if (keys[keys.length - 1] !== scene.frame_end) keys.push(scene.frame_end);
const loc = [[], [], []];
const rot = [[], [], []];
for (const f of keys) {
  const u = Math.min(1, Math.max(0, (f - 1) / FPS / SECONDS));
  const eye = B(4.4 - 0.8 * u, 2.7 - 0.4 * u, 6.3 - 1.1 * u);
  const e = new Vector(aim).sub(new Vector(eye)).to_track_quat('-Z', 'Y').to_euler();
  for (let a = 0; a < 3; a++) {
    loc[a].push(f, eye[a]);
    rot[a].push(f, e[a]);
  }
}
for (let a = 0; a < 3; a++) {
  for (const [fc, co] of [[curves[a], loc[a]], [rotCurves[a], rot[a]]]) {
    fc.keyframe_points.add(keys.length);
    fc.keyframe_points.foreach_set('co', co);
    for (const kp of fc.keyframe_points) kp.interpolation = 'LINEAR';
    fc.update();
  }
}
scene.camera = push;

const top = camera('Top', 28);
top.location = [0, -0.6, 7.5];
aimAt(top, [0, 0, 0]);

const side = camera('Side', 40);
side.location = B(-6.5, 1.2, 1.5);
aimAt(side, B(0, 0.4, 0));

({ objects: D.objects.length, frames: [scene.frame_start, scene.frame_end], cameras: ['Push', 'Top', 'Side'] });
