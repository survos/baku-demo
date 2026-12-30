# Baku demo: Tumble

A small Symfony app that drives [Baku](https://github.com/anomalyco/baku), the warm headless Blender, entirely over
a session's own socket, through [`survos/baku-bundle`](https://packagist.org/packages/survos/baku-bundle).
It has no database, no Forgejo and no Lantern, just one scene and one page.

![The demo page: a Tumble frame rendered by the warm session, the frame slider, camera and preset pickers, baku:check findings and the baku:watch feed](docs/screenshot.jpg)

## What it shows

- **`<twig:baku_camera>`.** Each picture is an `<img>` that the bundle's `/baku/camera/{session}.png` route fills by
  calling `render.frame` in the warm session. Moving the slider asks `/view` for a freshly rendered component with
  the new `frame`, `camera` and `preset`, and swaps it in. An EEVEE frame at 960×540 takes about 100–200 ms. A
  workbench frame takes less.
- **`Baku::hold()`.** The page and `app:tour` open `assets/blend/tumble.blend` in the session `baku-demo-tumble`
  only when the session holds another file or the .blend changed. Otherwise that takes a few milliseconds.
- **`baku:check`.** `scene.validate` plus `scene.lint` over frames 1–180, flattened into findings by `SceneCheck`.
  The lint finds a few millimetres of interpenetration, and up to 27 mm in one case. That happens at the moments of
  impact in the physics bake. Those are real findings, not fixtures.
- **`baku:watch`.** `session.watch` streams to the page as server-sent events, one line per change. The slider also
  seeks the session with `scene.set_frame`, so each move prints a line such as
  `r3 f36  +0 ~16 -0  camera Push  Ball03, Ball06, …` (revision, frame, added, changed, removed). A seek takes about
  0.5 ms.

The same steps, in the console:

```bash
bin/console app:tour
```

```
1. hold  opened tumble.blend in 517 ms; frames 1-180 at 30 fps
2. check ok, 20 finding(s) in 336 ms
   error   lint     clipping: 26.8 mm deep, frames 46–47 (Box08 × Box10)
   …
3. watch session.watch, seeking with scene.set_frame
   snapshot  r1 f1  +21 ~0 -0  camera Push
   seek  36  r3 f36  +0 ~16 -0  camera Push  Ball03, Ball06, Ball09, Ball12, Ball15, Box00 …  (0.6 ms)
   …
```

The bundle's own commands work on the same session too:

```bash
bin/console baku:sessions
bin/console baku:check baku-demo-tumble --lint=1:180
bin/console baku:watch baku-demo-tumble --limit=5
```

## Setup from scratch

These steps go from an empty machine to the page. The app was tested on an Apple-silicon Mac (macOS 27) with Baku
0.7.5; the Baku steps use its own release installer. Baku 0.7.5 also ships for Linux x64 and Windows x64.

### 1. Tools

- PHP 8.5 or later, with the `ctype` and `iconv` extensions (`php -v`)
- [Composer](https://getcomposer.org/download/) 2
- The [Symfony CLI](https://symfony.com/download), for `symfony serve`
- Git

### 2. Baku 0.7.5, pinned

Baku is a warm headless Blender 5.3 with its own Blender inside, so you don't need a separate Blender install. The
demo needs **0.7.5 exactly**:

- `tumble.blend` was built with Baku 0.7.5 (`ba 0.7.5 (9664773 2026-12-18)`).
- `scene/tumble.js` is Psychoscript, which Baku's `script.run` runs in 0.7.x. Baku's dev branch replaces Psychoscript
  with Blood (`ba run`) and drops EEVEE, so neither the build script nor the default `eevee_fast` preset works there.

Install it from the signed GitHub release:

```bash
curl -fsSL https://github.com/anomalyco/baku/releases/download/v0.7.5/install.sh -o baku-install.sh
```

Read the script first: it checks an ed25519 signature on the release before unpacking. Then:

```bash
sh baku-install.sh --version 0.7.5
```

This installs into `~/.local/share/baku/versions/0.7.5` and links `ba` into `~/.local/bin`. Make sure that directory
is on your `PATH`, then check the install and start a first session. The first daemon start takes a few seconds:

```bash
ba --version
```

```bash
ba --session setup session.ping && ba --session setup session.shutdown
```

`ba --version` should print `ba 0.7.5 (9664773 2026-12-18)`.

### 3. The app

Get this repository, then install the PHP dependencies:

```bash
git clone <this repository> baku-demo && cd baku-demo
```

```bash
composer install
```

> **Not yet:** `survos/baku-bundle` (2.47.62) is waiting to be listed on Packagist, so `composer.json` doesn't
> require it yet. Once it is listed, `composer require survos/baku-bundle:^2.47.62` adds it, and this note goes away.

With the standard install above, the defaults are enough: `BAKU_HOME` stays empty, and the app runs `ba` from `PATH`
and finds sessions in `~/.baku`. If Baku lives in its own directory instead (a self-contained install with `bin/ba`,
`runtime/`, `cache/` and `xdg/`), put that directory in `.env.local`:

```bash
BAKU_HOME=/path/to/baku
```

### 4. Run it

```bash
symfony serve
```

Open the page it prints, usually <https://127.0.0.1:8000/>. The first request starts the session `baku-demo-tumble`
and opens the scene with `Baku::hold()`, which takes about half a second (longer the very first time Baku compiles
its shaders). After that every frame comes from the warm session. To use another session name, set
`BAKU_DEMO_SESSION` in `.env.local`.

The console version needs no server:

```bash
bin/console app:tour
```

The camera route can render any running session's scene. So outside debug mode it needs `ROLE_ADMIN` (see
`config/packages/survos_baku.yaml`), and this demo, which has no login, is meant to run in the `dev` environment it
ships with.

When you are done, shut the session down:

```bash
ba --session baku-demo-tumble session.shutdown
```

An idle session also parks by itself after about 10 minutes, and the next page load wakes it.

## The scene

`assets/blend/tumble.blend` (about 370 KB) is a **Baku rebuild of Bloodshot's Tumble film, not Bloodshot's own
renderer.** Bloodshot is a Blood-native path tracer with no link to Baku, so its film can't be rendered over the RPC.
The layout comes from `films/tumble/tumble.blood`:

- 16 boxes and balls, placed by the same deterministic `hash01`, in glossy, matte and metallic glazes.
- A low wooden tray on a concrete floor.
- 6 s of real gravity at 30 fps.
- The slow push-in camera.

Blender's Bullet solver bakes the physics instead of Bloodshot's, so the pieces land differently. The pieces start
without Bloodshot's initial spin, and the sound is left out.

The scene comes from source in `scene/`:

- `scene/tumble.js` builds the scene in Psychoscript, Baku's bpy-in-JavaScript.
- `rigid.solve` (Bullet, `quality` preset, `to_keyframes`) keys every piece on every frame.
- `scene/finish.js` removes the rigid-body world, so the file carries plain keyframes and no simulation cache.

```bash
scene/build.sh    # rebuilds assets/blend/tumble.blend in a throwaway Baku 0.7.5 session (about 1 s)
```

You only need this to change the scene. The committed `tumble.blend` was made by this script with Baku 0.7.5
(`9664773`).

The cameras are `Push` (the film's push-in), `Top` and `Side`.
