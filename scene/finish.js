// After `rigid.solve` has keyed every piece: drop the passive bodies and the rigid-body world, so the saved
// .blend carries plain keyframes and no simulation state (renders anywhere, no point cache to copy).
for (const ob of D.objects) {
  if (!ob.rigid_body) continue;
  for (const o of C.view_layer.objects) o.select_set(false);
  ob.select_set(true);
  C.view_layer.objects.active = ob;
  bpy.ops.rigidbody.object_remove();
}
if (C.scene.rigidbody_world) bpy.ops.rigidbody.world_remove();
const rbc = D.collections.get('RigidBodyWorld');
if (rbc) D.collections.remove(rbc);
C.scene.frame_set(1);
({ keyed: [...D.objects].filter((o) => o.animation_data && o.animation_data.action).map((o) => o.name).length });
