# Baku remote: a web front end for a headless Blender

A small Symfony app that drives [Baku](https://github.com/anomalyco/baku), the warm headless Blender, entirely over
a session's own socket. It uses four PHP packages:

- [`survos/baku`](https://packagist.org/packages/survos/baku): the client. It runs `ba`, holds a .blend in a named
  session, and talks to the session's socket (calls, `session.watch`, `scene.set_frame`).
- [`survos/baku-contracts`](https://packagist.org/packages/survos/baku-contracts): the typed requests and replies the
  client and bundle share.
- [`survos/baku-bundle`](https://packagist.org/packages/survos/baku-bundle): the Symfony bundle. It provides the
  `<twig:baku_camera>` component and its render route, scene checks, and the `baku:*` console commands.
- [`survos/blend`](https://packagist.org/packages/survos/blend): reads a .blend file without Blender, into the same
  inventory shape a live session reports. The [project inventory](#project-inventory) uses it.

Baku has no window of its own. This app gives it a remote one: a catalog of what the Baku install holds, a page per
scene with its cameras, shots, rigs, outliner and object metadata, and a monitor wall that renders and plays a scene
from its warm session. No login. It ships one scene to drive, Tumble: 150 pieces dropping into a tray over a minute
of rigid-body physics. A small Postgres database keeps an inventory of Blender projects from Git repositories.

![The catalog: Baku sessions with their scenes read over each session's socket, and .blend files to look into or open](docs/catalog.jpg)

![A scene page: workbench previews from each camera, the custom properties on the scene's objects summarised per key, and the outliner](docs/scene.jpg)

![The monitors: the program monitor and one live monitor per camera, all rendered by the warm session, with the frame slider, baku:check findings and the baku:watch feed](docs/screenshot.jpg)

## What it shows

- **The catalog** (`/`). Every Baku session from `session.list`: for a running one, its file, frame range, engine and
  contents from `scene.inspect` and `session.info` over the session's own socket, and a flag when the file on disk
  was rebuilt after the session opened it. A parked session is listed by name only; listing never wakes one. Below
  that, the `.blend` files under `BAKU_DEMO_SCENES`, with the session holding each one and buttons to open or reload
  it in a warm session of its own (`baku-demo-<name>`).
- **What's in a file without opening it** (`/file?path=…`). `asset.library` reads a `.blend`'s index, not its
  scene: data-block names by type, plus every asset with its description, tags and catalog. A small session of the
  app's own, `baku-demo-library`, does the reading and keeps an empty scene, so a 45 MB scene costs nothing to look
  into. It takes a few milliseconds per file.
- **A scene page** (`/s/{session}`). One detailed `scene.inspect` (under 20 ms even for a 470-object scene) gives:
  - the cameras, with a workbench preview from each;
  - the shots, meaning timeline markers bound to cameras, each linking to the monitors at its first frame;
  - the rigs;
  - the collection tree with objects nested under their parents, filterable by name, type or property value;
  - the custom properties found on objects, summarised per key (how many objects carry it, the commonest values).
  Click an object for `scene.object_inspect`: transform, mesh, materials, modifiers, animated channels and its own
  properties. Sessions that belong to other apps are shown read-only, with no renders, seeks or shutdowns.
- **Metadata in the file.** The Tumble build stamps each piece with custom properties (`role`, `shape`, `finish`,
  `size_m`, `mass_kg`, `drop_frame`), so the scene page can answer "show me the metal pieces" from the scene
  itself. A film production would stamp its catalog keys the same way, so that anything reading a scene over RPC
  can tell which character, prop or set an object is.
- **Things grouped by kind.** The scene page adds a tab per kind beside the outliner. A top-level collection named
  `kind:name` is one thing of that kind, and so is any collection or object carrying the custom property named in
  `BAKU_DEMO_GROUP_KEY`, with its value as the kind. Tumble's pieces carry `role=piece` and its tray `role=set`, so
  it gets Pieces and Set tabs. Each card shows the thing's custom properties (a `name`, `id` or `description`
  property, or one ending in `_name`, `_id` or `_description`, goes on top), its object count, the first frame and
  shot it appears in, and a workbench picture framed on it alone. A read-only script, `src/Resources/entities.js`,
  gathers all of this in one `script.run` (about 0.2 s for Tumble's 155 things, 0.6 s for a 1,679-frame film scene),
  and the page keeps the answer per file version. A thing renders isolated (`render.frame` with `isolate` and a
  computed `view`), 20–50 ms a picture. One made of collection instances keeps its surroundings, because instances
  don't survive isolation; a large one is seen from eye height with a wide lens, after leaving floors and long walls
  out of its bounds. Scenes with neither kind of grouping show the plain outliner. Sessions that belong to other apps
  get the tabs from `scene.inspect` alone, without pictures.

  Tab labels default to the raw kind. `BAKU_DEMO_KINDS` renames and orders them. A film production that names its
  collections `char:ANN`, `prop:backpack` and `location:car-park` might use:

  ```dotenv
  BAKU_DEMO_KINDS=char=Characters,prop=Props,location=Sets
  ```

  An answer over about 64 KB comes back from `script.run` in `result_file` rather than inline, which
  `Baku::script()` in survos/baku doesn't read yet, so `Desk` reads the file itself.
- **`<twig:baku_camera>`, as an AV room** (`/s/{session}/room`). Each picture is an `<img>` that the bundle's `/baku/camera/{session}.png`
  route fills by calling `render.frame` in the warm session. The program monitor shows the live camera at 960×540,
  and below it one 320×180 monitor per camera (whatever cameras the scene has) follows the same frame. Click a
  monitor, or press 1–9, to cut to it:
  its picture goes up at once and the full frame follows. Each monitor starts as a component in the page, and the
  script only changes the frame, camera and preset in its URL. Renders run one at a time, program first. An EEVEE
  frame at 960×540 takes about 120–200 ms with the whole pile in view; workbench is faster.
- **Play, on a clock.** Play follows real time (or ¼× and ½×), so slow renders drop frames instead of slowing the
  film, and frames the bundle has already rendered (it keeps them five minutes) don't speed it up. Space plays and
  pauses.
- **`Baku::hold()`.** Open, Reload and `app:tour` open a file in its session only when the session holds another
  file or the .blend changed. Otherwise that takes a few milliseconds.
- **`baku:check`.** `scene.validate` on every load of the monitors, and on request `scene.lint` over every frame,
  flattened into findings by `SceneCheck`. The lint takes about 14 s over Tumble's 150 pieces, so the page keeps its
  answer per file version. It reports the 20 deepest overlaps, up to 79 mm,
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
- Git, and Git LFS if you want it installed (the inventory skips LFS downloads either way)
- PostgreSQL (tested with 19) and PHP's `pdo_pgsql` extension, for the project inventory
- The `zstd` command, for .blend files saved with compression (`brew install zstd`)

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

Point the app at Postgres in `.env.local` too (the committed `.env` has only a placeholder), then create the database
and its two tables:

```bash
echo 'DATABASE_URL="postgresql://USER:PASSWORD@127.0.0.1:5432/baku_demo?serverVersion=19&charset=utf8"' >> .env.local
```

```bash
bin/console doctrine:database:create --if-not-exists && bin/console doctrine:migrations:migrate --no-interaction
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

Open the page it prints, usually <https://127.0.0.1:8000/>, and press **Open** beside `tumble.blend`. That starts
the session `baku-demo-tumble` and opens the scene with `Baku::hold()`, which takes a fraction of a second (longer the
very first time Baku compiles its shaders). Then **Monitors** plays it; every frame comes from the warm session.

Two settings in `.env.local` widen what the catalog shows:

```bash
# more .blend files to list and open: folders, or globs (comma-separated)
BAKU_DEMO_SCENES=assets/blend,/path/to/library,/path/to/renders/*/scene.blend
# which sessions this app may render, seek and shut down; others are shown read-only
BAKU_DEMO_SESSIONS=baku-demo-*
```

If a `plan.json` with a `title` and `heading` sits beside a listed file, the catalog uses them as its name, so a
folder of hashed scene bakes reads as "BAGGAGE 02" and so on.

The console version needs no server:

```bash
bin/console app:tour
```

The camera route can render any running session's scene. So outside debug mode it needs `ROLE_ADMIN` (see
`config/packages/survos_baku.yaml`), and this demo, which has no login, is meant to run in the `dev` environment it
ships with.

When you are done, press **Shut down** on a scene page, or:

```bash
ba --session baku-demo-tumble session.shutdown
ba --session baku-demo-library session.shutdown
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
- Every piece carries custom properties saying what it is: `role` (`piece`; the floor and tray walls are `set`),
  `shape`, `finish` (`matte`, `gloss` or `metal`), `size_m`, `mass_kg` and `drop_frame`.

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

## Project inventory

A list of Blender projects, each a Git repository (usually on GitHub) or a folder downloaded by hand, with every
`.blend` in it read by survos/blend. Nothing here needs Blender or Baku. Open **Projects** in the top bar, or
`/projects`.

```bash
bin/console app:project:add https://github.com/OWNER/REPO
```

```bash
bin/console app:project:scan
```

- **add** takes a clone URL or an absolute folder path, with `--branch`, `--title`, `--license` (an SPDX id such as
  `CC-BY-4.0`), `--author`, and `--source` for where a folder was downloaded from.
- **scan** (all projects, or one by id or URL) makes a shallow clone into `var/projects/<id>`, or updates it, with Git
  LFS downloads skipped. It then reads every `.blend`. A file kept in LFS is a small pointer in the clone and is
  recorded as "LFS, not fetched", not as an error. Linked libraries resolve relative to each file, so they are found
  when they are inside the repository. The license is guessed from a `LICENSE` file when none was given.
- **The project page** shows each file's counts, scenes, collection tree with its objects, linked libraries (found or
  missing), images (packed, generated, found or missing) and every data-block by type.

Two tables. `project` has the URL, branch, title, license, provenance, the commit last read and a `marking`, its place
in the `project` state machine (`new`, `fetched`, `read`, `failed`; see `config/packages/workflow.yaml`).
`blend_file` has the path, size, sha256, Blender version and the whole inventory as JSONB (`Inventory::toArray()`,
with provenance: source URL at the commit, license, retrieval time). Later steps, such as rendering stills or
transcribing the dialogue for timed text, would be new places and transitions after `read`, with their results in
JSONB beside the inventory. They aren't built.

The JSONB can be queried directly, for example files with missing linked libraries:

```sql
select path from blend_file, jsonb_array_elements(inventory->'libraries') l where (l->>'found')::bool is false;
```

## Status and next steps

Paused on 2026-12-30 at tag `v0.1-catalog`. Everything above works on Baku 0.7.5 with survos/baku-bundle 2.47.62.
The project inventory was added on 2026-12-31 with survos/blend 2.47.64; it has no seed projects yet.

This is a web GUI for Baku: a window onto a session for people checking what agents did. It inspects, previews,
plays and compares. It is not an editor, and that is deliberate: agents change scenes over RPC and MCP, and this
page doesn't. Rendering, seeking and opening files are as far as it goes.

It is a small Symfony app (controllers, Twig, console commands, survos/baku-bundle from Packagist). Its JavaScript is
still inline in the templates.

Planned, not started:

1. **The scene as the home page.** The Tumble monitor room becomes the page you land on and gets the design effort:
   the program monitor, a live monitor per camera, the shots as a filmstrip, Play on a clock, and perhaps the kind
   cards beside it. The catalog, file view, outliner and inspector stay, behind one "Inspect this scene" link.
2. **The GUI moves into survos/baku-bundle**, as optional routes under a configurable prefix: the session
   catalog, the file view, the scene page, the monitor room and the kind tabs. `BAKU_DEMO_SESSIONS`,
   `BAKU_DEMO_SCENES`, `BAKU_DEMO_GROUP_KEY` and `BAKU_DEMO_KINDS` become bundle configuration. The inline scripts
   become Stimulus controllers served by AssetMapper. Host apps get extension points to add card fields or links per
   kind and to choose which folders are listed. Released as a minor version, keeping `<twig:baku_camera>` and the
   `baku:*` commands as they are. This demo then shrinks to Tumble, `.env` and the bundle.
3. **Large script answers in survos/baku.** `Baku::script()` should read `result_file` when an answer is too large
   to come back inline; `Desk` works around it for now. The entities script could become a `Baku` call of its own,
   so agents get the same grouping without the page.
4. **Film catalogs in a host app.** A film app (RPH) mounts the bundle and adds its own catalog layer: kind labels,
   links to its entity records, catalog pictures and scene membership. None of that belongs here.
5. **Compare on Baku dev.** The Blood port of the scene (above) still needs a side-by-side run against 0.7.5,
   along with EEVEE on dev, which currently renders as Cycles (anomalyco/baku#734).
