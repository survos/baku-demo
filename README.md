# Baku demo: Tumble

A small Symfony app that drives [Baku](https://github.com/anomalyco/baku), the warm headless Blender, entirely over
a session's own socket. It uses three PHP packages:

- [`survos/baku`](https://packagist.org/packages/survos/baku): the client. It runs `ba`, holds a .blend in a named
  session, and talks to the session's socket (calls, `session.watch`, `scene.set_frame`).
- [`survos/baku-contracts`](https://packagist.org/packages/survos/baku-contracts): the typed requests and replies the
  client and bundle share.
- [`survos/baku-bundle`](https://packagist.org/packages/survos/baku-bundle): the Symfony bundle. It provides the
  `<twig:baku_camera>` component and its render route, scene checks, and the `baku:*` console commands.

No database and no login: just one physics scene and one page that drives it.

![The demo page: the program monitor and one live monitor per camera, all rendered by the warm session, with the frame slider, baku:check findings and the baku:watch feed](docs/screenshot.jpg)

## What it shows

- **`<twig:baku_camera>`, as an AV room.** Each picture is an `<img>` that the bundle's `/baku/camera/{session}.png`
  route fills by calling `render.frame` in the warm session. The program monitor shows the live camera at 960×540,
  and below it one 320×180 monitor per camera follows the same frame. Click a monitor, or press 1–3, to cut to it:
  its picture goes up at once and the full frame follows. Each monitor starts as a component in the page, and the
  script only changes the frame, camera and preset in its URL. Renders run one at a time, program first. An EEVEE
  frame at 960×540 takes about 120–200 ms with the whole pile in view; workbench is faster.
- **Play, on a clock.** Play follows real time (or ¼× and ½×), so slow renders drop frames instead of slowing the
  film, and frames the bundle has already rendered (it keeps them five minutes) don't speed it up. Space plays and
  pauses.
- **`Baku::hold()`.** The page and `app:tour` open `assets/blend/tumble.blend` in the session `baku-demo-tumble`
  only when the session holds another file or the .blend changed. Otherwise that takes a few milliseconds.
- **`baku:check`.** `scene.validate` plus `scene.lint` over all 1800 frames, flattened into findings by `SceneCheck`.
  The lint takes about 14 s over 150 pieces, so the page keeps the answer per `.blend` (size and modification time):
  the first load after a rebuild waits for it, later ones don't. It reports the 20 deepest overlaps, up to 79 mm,
  mostly where the pile shifts under new arrivals around 30 s. Those are real findings from the physics bake, not
  fixtures.
- **`baku:watch`.** `session.watch` streams to the page as server-sent events, one line per change. The slider also
  seeks the session with `scene.set_frame`, so each move prints a line such as
  `r4 f721  +0 ~46 -0  camera Push  Ball006, Ball011, …` (revision, frame, added, changed, removed): the changed
  count grows as pieces arrive, up to all 150. A seek takes about 3 ms.

The same steps, in the console:

```bash
bin/console app:tour
```

```
1. hold  opened tumble.blend in 201 ms; frames 1-1800 at 30 fps
2. check ok, 20 finding(s) in 14026 ms
   error   lint     clipping: 79.1 mm deep, frames 918–930, hidden from camera (Box035 × Can040)
   …
3. watch session.watch, seeking with scene.set_frame
   snapshot  r1 f1  +155 ~0 -0  camera Push
   seek  721  r4 f721  +0 ~46 -0  camera Push  Ball006, Ball011, Ball013, Ball018, Ball020, Ball025 …  (2.7 ms)
   seek 1800  r7 f1800  +0 ~150 -0  camera Push  Ball006, Ball011, Ball013, Ball018, Ball020, Ball025 …  (2.8 ms)
```

The bundle's own commands work on the same session too:

```bash
bin/console baku:sessions
bin/console baku:check baku-demo-tumble --lint=1:1800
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
- `scene/tumble.js` is Psychoscript (Baku 0.7.x's JavaScript front end to Blender's Python API), run by `script.run`.
  Baku's dev branch replaces Psychoscript with Blood, its new compiled scripting language (`ba run`), and drops EEVEE, so neither the build script nor the default `eevee_fast` preset works there.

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
git clone https://github.com/survos/baku-demo.git && cd baku-demo
```

```bash
composer install
```

Give the app its own secret in `.env.local`, which Git ignores. No committed file carries one:

```bash
echo "APP_SECRET=$(openssl rand -hex 16)" >> .env.local
```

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
and opens the scene with `Baku::hold()`, which takes a fraction of a second (longer the very first time Baku compiles
its shaders), then runs the scene check, about 14 s the first time. After that every frame comes from the warm
session. To use another session name, set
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

`assets/blend/tumble.blend` (about 14 MB) began as a rebuild of a short physics film, "Tumble": 16 pieces dropping
into a wooden tray. The tray, floor, lights, glazes and slow push-in camera follow that film; the rest grew into a
stress test of rigid-body physics in a warm session:

- 150 pieces: boxes from cubes to slabs and bars, balls, cylinders, pyramids and wedges. Each has its own size
  (mostly small, a few big), colour, and finish anywhere from chalky matte through clear-coated gloss to mirror
  metal.
- They drop into a low wooden tray on a concrete floor over a minute (1800 frames at 30 fps), slowly at first and
  faster as it goes, until the pile spills over the walls and pieces bounce out across the floor.
- A piece waits as a kinematic body under the floor, where no camera sees it. Three frames before its drop it jumps
  to its spot above the tray and holds still; then it is released, so it falls from rest.
- The cameras are `Push` (the film's slow push-in, now over the whole minute), `Top` and `Side`.

Blender's Bullet solver bakes the physics, and the sound is left out.

The scene comes from source in `scene/`:

- `scene/tumble.js` builds the scene in Psychoscript, Baku's bpy-in-JavaScript.
- `rigid.solve` (Bullet, `quality` preset, `to_keyframes`) keys every piece on every frame: about 1.6 million keys.
- `scene/finish.js` removes the rigid-body world, so the file carries plain keyframes and no simulation cache.

```bash
scene/build.sh    # rebuilds assets/blend/tumble.blend in a throwaway Baku 0.7.5 session (about 70 s)
```

You only need this to change the scene. The committed `tumble.blend` was made by this script with Baku 0.7.5
(`9664773`).

## The same scene on Baku dev, in Blood

`scene/tumble.blood` is the same minute ported to Blood 0.0.26 for Baku's dev build (`f6b4974`). Baku's own GPU rigid
solver replaces Blender's Bullet, and Cycles replaces EEVEE, which dev doesn't have. The page above still runs on
0.7.5, so this file is only for comparison:

```bash
ba run scene/tumble.blood --session blood-tumble
```

Dev's solver starts every body at frame 0 and refuses keyed dynamic bodies
([anomalyco/baku#742](https://github.com/anomalyco/baku/issues/742)). So each piece waits on its own hidden shelf above
the tray, and the shelf drops away at the piece's drop time. Cans collide as capsules, because a 24-sided hull goes over
the solver's budget ([anomalyco/baku#743](https://github.com/anomalyco/baku/issues/743)).

Measured on the same Mac (2026-12-30):

| | 0.7.5, Psychoscript and Bullet | dev, Blood and Baku's GPU solver |
|---|---|---|
| Build and solve, 150 pieces, 1800 frames | about 72 s | about 126 s (compiling took 0.2 s) |
| Saved `.blend` | 14 MB | 35 MB |
| Workbench frame, 960×540 | (not measured) | 60–67 ms warm |
| Fast frame, 960×540 | EEVEE: 120–200 ms | Cycles at 16 samples: 1.6 s |

The dev scene also has 150 hidden shelves and its waiting grid is wider than the tray, so more pieces land on the
floor. On dev the app's socket client can still watch and snapshot a session, but `scene.set_frame`, which the slider
uses to seek, was removed on purpose; the replacement is asked about in
[anomalyco/baku#745](https://github.com/anomalyco/baku/issues/745).
