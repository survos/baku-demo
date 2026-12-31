<?php

declare(strict_types=1);

namespace App;

use Survos\Baku\Baku;
use Survos\Baku\BakuError;
use Survos\Baku\BakuSocket;
use Survos\Baku\BakuUnreachable;
use Survos\Baku\SceneState;
use Survos\BakuBundle\SceneCheck;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * What this Baku install has, and the calls the page makes on one session.
 *
 * Listing never wakes anything: a parked session has no socket, so it is shown by name and state only, and a running
 * one is described by `scene.inspect` over its own socket. Only sessions whose names match `BAKU_DEMO_SESSIONS` can be
 * rendered and seeked from here; the others belong to other apps and stay read-only.
 */
final readonly class Desk
{
    /** Sessions this app opens are named PREFIX + the file's name; the librarian reads file indexes. */
    public const string PREFIX = 'baku-demo-';
    public const string LIBRARIAN = 'baku-demo-library';

    /** @var list<string> */
    private array $patterns;
    /** @var list<string> */
    private array $sceneDirs;

    /** The custom property that groups things into kinds (BAKU_DEMO_GROUP_KEY), or null for name prefixes only. */
    private ?string $groupKey;

    /** @var array<string, string> kind => tab label, in tab order (BAKU_DEMO_KINDS, e.g. "char=Characters,prop=Props") */
    private array $kinds;

    public function __construct(
        private Baku $baku,
        private BakuSocket $socket,
        private SceneCheck $sceneCheck,
        private CacheInterface $cache,
        #[Autowire('%env(BAKU_DEMO_SESSIONS)%')] string $patterns,
        #[Autowire('%env(BAKU_DEMO_SCENES)%')] string $sceneDirs,
        #[Autowire('%kernel.project_dir%')] private string $projectDir,
        #[Autowire('%env(default::BAKU_DEMO_GROUP_KEY)%')] ?string $groupKey = null,
        #[Autowire('%env(default::BAKU_DEMO_KINDS)%')] ?string $kinds = null,
    ) {
        $this->groupKey = '' === trim((string) $groupKey) ? null : trim((string) $groupKey);
        $map = [];
        foreach (array_filter(array_map('trim', explode(',', (string) $kinds))) as $pair) {
            [$k, $label] = array_map('trim', explode('=', $pair, 2) + [1 => '']);
            $map[$k] = '' === $label ? $k : $label;
        }
        $this->kinds = $map;
        $this->patterns = array_values(array_filter(array_map('trim', explode(',', $patterns))));
        $this->sceneDirs = array_values(array_filter(array_map(
            fn (string $d) => str_starts_with($d, '/') ? $d : $this->projectDir.'/'.$d,
            array_map('trim', explode(',', $sceneDirs)))));
    }

    public function drivable(string $session): bool
    {
        foreach ($this->patterns as $p) {
            if (fnmatch($p, $session)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every Baku session, newest first. Running ones carry their scene summary.
     *
     * @return list<array{name: string, state: string, running: bool, drivable: bool, scene: ?array, error: ?string}>
     */
    public function sessions(): array
    {
        $rows = [];
        foreach ($this->baku->sessions() as $e) {
            $scene = $error = null;
            $running = $e->isRunning() && $this->socket->available($e->session);
            if ($running) {
                try {
                    $scene = $this->inspect($e->session);
                } catch (BakuError|BakuUnreachable $x) {
                    $error = $x->getMessage();
                }
            }
            $rows[] = ['name' => $e->session, 'state' => $e->state, 'running' => $running,
                'drivable' => $this->drivable($e->session), 'scene' => $scene, 'error' => $error, 'started' => $e->startedAt];
        }
        usort($rows, static fn ($a, $b) => [$b['running'], $b['started'] ?? 0] <=> [$a['running'], $a['started'] ?? 0]);

        return $rows;
    }

    /**
     * `scene.inspect` over the session's socket, boiled down. Throws BakuUnreachable for a parked session (no wake).
     *
     * @return array{scene: string, start: int, end: int, frame: int, fps: float, engine: string, resolution: list<int>,
     *     cameras: list<string>, camera: ?string, counts: array<string, int>, objects: int, materials: int, blend: ?string,
     *     dirty: bool, stale: bool}
     */
    public function inspect(string $session, ?array &$raw = null): array
    {
        // The compact listing caps its camera list; the detailed one is just as quick (a few ms) and complete.
        $r = $this->socket->call($session, 'scene.inspect', ['detail' => true]);
        $r = $r['result'] ?? $r;
        // session.info knows the file the session holds (opened by anyone), and whether it has unsaved changes.
        $info = $this->socket->call($session, 'session.info', []);
        $info = $info['result'] ?? $info;
        $raw = $r;

        return [
            'scene' => (string) ($r['scene_name'] ?? 'Scene'),
            'start' => (int) ($r['frame_start'] ?? 1),
            'end' => (int) ($r['frame_end'] ?? 1),
            'frame' => (int) ($r['frame_current'] ?? 1),
            'fps' => (float) ($r['fps'] ?? 24),
            'engine' => (string) ($r['engine'] ?? ''),
            'resolution' => array_map('intval', \array_slice((array) ($r['resolution'] ?? []), 0, 2)),
            'cameras' => array_values(array_map(static fn ($c) => (string) $c['name'], (array) ($r['cameras'] ?? []))),
            'camera' => \is_array($r['camera'] ?? null) ? ($r['camera']['name'] ?? null) : ($r['camera'] ?? null),
            'counts' => array_map('intval', (array) ($r['counts'] ?? [])),
            'objects' => (int) ($r['objects_total'] ?? array_sum((array) ($r['counts'] ?? []))),
            'materials' => \count((array) ($r['materials'] ?? [])) + (int) ($r['materials_omitted'] ?? 0),
            'blend' => '' === (string) ($info['filepath'] ?? '') ? null : (string) $info['filepath'],
            'title' => '' === (string) ($info['filepath'] ?? '') ? null : self::planTitle((string) $info['filepath']),
            'dirty' => (bool) ($info['dirty'] ?? false),
            // The file on disk is newer than what the session loaded (it was rebuilt since): reopen to see it.
            'stale' => self::stale($session, $info),
        ];
    }

    /**
     * The .blend files under BAKU_DEMO_SCENES that this app can open. Pass sessions() to mark the ones a running
     * session already holds (as that session reports it).
     *
     * @param list<array{name: string, scene: ?array}> $sessions
     * @return list<array{path: string, name: string, bytes: int, mtime: int, session: ?string}>
     */
    public function blends(array $sessions = []): array
    {
        $held = [];
        foreach ($sessions as $s) {
            if (null !== ($s['scene']['blend'] ?? null)) {
                $held[realpath($s['scene']['blend']) ?: $s['scene']['blend']] = $s['name'];
            }
        }
        $out = [];
        foreach ($this->sceneDirs as $entry) {
            // An entry is a folder (its *.blend files) or a glob such as var/renders/*/scene.blend.
            $paths = str_contains($entry, '*') ? glob($entry) : glob(rtrim($entry, '/').'/*.blend');
            foreach ($paths ?: [] as $path) {
                $name = basename($path, '.blend');
                $out[] = ['path' => $path, 'name' => $name, 'folder' => basename(\dirname($path)), 'bytes' => (int) filesize($path),
                    'mtime' => (int) filemtime($path), 'session' => $held[realpath($path) ?: $path] ?? null];
            }
        }
        // Same name twice (scene.blend in many folders): show and key them by folder too. A plan.json beside the file
        // with a title and heading (RPH's scene bakes write one) gives a readable name such as "BAGGAGE 02".
        $names = array_count_values(array_column($out, 'name'));
        foreach ($out as &$b) {
            $b['label'] = $names[$b['name']] > 1 ? $b['folder'].'/'.$b['name'] : $b['name'];
            $b['title'] = self::planTitle($b['path']);
        }
        unset($b);
        usort($out, static fn ($a, $b) => $b['mtime'] <=> $a['mtime']);

        return $out;
    }

    /** Open a listed .blend in its own warm session (`demo-<name>`), or find it already held. */
    public function open(string $path): string
    {
        $known = array_column($this->blends(), 'path');
        if (!\in_array($path, $known, true)) {
            throw new \InvalidArgumentException('not one of the scenes this app lists');
        }
        $label = array_column($this->blends(), 'label', 'path')[$path];
        $session = self::PREFIX.substr(strtolower(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $label), '-')), 0, 40);
        $this->baku->hold($session, $path);

        return $session;
    }

    /** Wake a parked session (`ba` resumes it). Only for sessions this app may drive. */
    public function wake(string $session): void
    {
        $this->guard($session);
        $this->baku->call($session, 'session.ping');
    }

    public function shutdown(string $session): void
    {
        $this->guard($session);
        $this->baku->call($session, 'session.shutdown');
    }

    /** scene.set_frame: the session evaluates the frame and wakes every watcher. */
    public function seek(string $session, int $frame): int
    {
        $this->guard($session);

        return $this->socket->setFrame($session, $frame);
    }

    /**
     * scene.validate, plus scene.lint over $lint frames when asked. Lint can take a while on a big scene, so its
     * answer is kept per session, file and frame range.
     */
    public function check(string $session, ?string $lint = null): array
    {
        if (null === $lint) {
            return $this->runCheck($session, null) + ['cached' => false];
        }
        $blend = $this->inspect($session)['blend'];
        $key = 'check-'.md5(implode('|', [$session, $blend, null !== $blend && is_file($blend) ? filemtime($blend) : '-', $lint]));
        $fresh = false;
        $r = $this->cache->get($key, function () use ($session, $lint, &$fresh): array {
            $fresh = true;

            return $this->runCheck($session, $lint);
        });

        return $r + ['cached' => !$fresh];
    }

    /** @return \Generator<int, string> one baku:watch line per change, for $seconds or $limit changes */
    public function watch(string $session, float $seconds = 60, int $limit = 0, int $intervalMs = 50): \Generator
    {
        $state = new SceneState();
        $until = microtime(true) + $seconds;
        $n = 0;
        foreach ($this->socket->watch($session, $intervalMs) as [$h, $meshes]) {
            $c = $state->apply($h, $meshes);
            yield self::line($state, $c);
            if (($limit > 0 && ++$n >= $limit) || microtime(true) > $until) {
                return;
            }
        }
    }

    /** @param array{added: list<string>, changed: list<string>, removed: list<string>, camera: bool} $c */
    public static function line(SceneState $s, array $c): string
    {
        return sprintf('r%d f%d  +%d ~%d -%d%s%s', $s->revision, $s->frame, \count($c['added']), \count($c['changed']),
            \count($c['removed']), $c['camera'] ? '  camera '.($s->camera['name'] ?? 'none') : '',
            [] === $c['changed'] ? '' : '  '.implode(', ', \array_slice($c['changed'], 0, 6)).(\count($c['changed']) > 6 ? ' …' : ''));
    }

    /**
     * Everything the scene page shows, from one detailed `scene.inspect` plus `session.info`: the collection tree with
     * its objects nested by parent, cameras, shots, rigs, materials, and every object that carries custom properties.
     */
    public function scene(string $session): array
    {
        $t = microtime(true);
        $summary = $this->inspect($session, $r);
        $ms = 1000 * (microtime(true) - $t);

        $objects = [];
        foreach ((array) ($r['objects'] ?? []) as $o) {
            $objects[$o['name']] = ['name' => $o['name'], 'type' => $o['type'] ?? '?', 'parent' => $o['parent'] ?? null,
                'props' => (array) ($o['custom_props'] ?? []), 'materials' => (array) ($o['materials'] ?? []),
                'modifiers' => \count((array) ($o['modifiers'] ?? [])), 'hidden' => (bool) ($o['hide_render'] ?? false)];
        }
        $children = [];
        foreach ($objects as $o) {
            if (null !== $o['parent'] && isset($objects[$o['parent']])) {
                $children[$o['parent']][] = $o['name'];
            }
        }
        // Collections hold objects by type; within one, show only the top of each parent chain and nest the rest.
        $tree = function (array $colls) use (&$tree, $objects, $children): array {
            $out = [];
            foreach ($colls as $c) {
                $names = array_merge(...array_values(array_map('array_values', (array) ($c['names'] ?? [])))) ?: [];
                $here = array_flip($names);
                $roots = array_values(array_filter($names, static fn ($n) => !isset($objects[$n]['parent'], $here[$objects[$n]['parent']])));
                $sub = $tree((array) ($c['children'] ?? []));
                $out[] = ['name' => $c['name'], 'count' => \count($names) + array_sum(array_column($sub, 'count')), 'roots' => $roots,
                    'children' => $sub];
            }

            return $out;
        };
        $withProps = array_values(array_filter($objects, static fn ($o) => [] !== $o['props']));
        // Per property: how many objects carry it and its commonest values (numbers are shown as a range instead).
        $keys = [];
        foreach ($withProps as $o) {
            foreach ($o['props'] as $k => $v) {
                $keys[$k]['objects'][] = $o['name'];
                if (\is_int($v) || \is_float($v)) {
                    $keys[$k]['min'] = min($keys[$k]['min'] ?? $v, $v);
                    $keys[$k]['max'] = max($keys[$k]['max'] ?? $v, $v);
                } else {
                    $label = \is_string($v) ? $v : json_encode($v);
                    $keys[$k]['values'][$label] = ($keys[$k]['values'][$label] ?? 0) + 1;
                }
            }
        }
        foreach ($keys as &$k) {
            $k['values'] ??= [];
            arsort($k['values']);
        }
        unset($k);
        ksort($keys);

        return $summary + [
            'inspect_ms' => $ms,
            'objects_by_name' => $objects,
            'children' => $children,
            'tree' => $tree((array) ($r['collections'] ?? [])),
            'camera_rows' => array_values((array) ($r['cameras'] ?? [])),
            'shots' => array_values((array) ($r['shots'] ?? [])),
            'markers' => array_values((array) ($r['markers'] ?? [])),
            'rigs' => array_values((array) ($r['armatures'] ?? [])),
            'material_rows' => array_values((array) ($r['materials'] ?? [])),
            'actions' => \count((array) ($r['actions'] ?? [])) + (int) ($r['actions_omitted'] ?? 0),
            'lights' => array_values((array) ($r['lights'] ?? [])),
            'with_props' => $withProps,
            'prop_keys' => $keys,
        ];
    }

    /**
     * The scene's things grouped by kind, for the scene page's tabs. A top-level collection named `kind:name`
     * (char:ANN, prop:backpack) is one entity of that kind. With BAKU_DEMO_GROUP_KEY set (say `role`), any top-level
     * collection or object carrying that custom property is one entity of the kind its value names. For this app's
     * own sessions a read-only script (src/Resources/entities.js) adds each entity's custom properties, its first
     * visible frame and its bounds there, kept per file version; other apps' sessions get names and counts from
     * scene.inspect only. Kinds come back in BAKU_DEMO_KINDS order first, then alphabetically.
     *
     * @return array<string, array{label: string, items: list<array>}>
     */
    public function entities(string $session, array $scene): array
    {
        $found = [];
        if ($this->drivable($session)) {
            foreach ($this->entityDetail($session, $scene) as $e) {
                $found[] = ['objects' => \count($e['objects']), 'object_names' => $e['objects']] + $e;
            }
        } else {
            foreach ($scene['tree'][0]['children'] ?? [] as $c) {
                if (preg_match('/^([A-Za-z][\w-]*):(.+)$/', $c['name'], $m)) {
                    $found[] = ['name' => $c['name'], 'kind' => $m[1], 'label' => $m[2], 'objects' => $c['count'], 'props' => [], 'frame' => null, 'bounds' => null, 'object' => false];
                }
            }
            if (null !== $this->groupKey) {
                foreach ($scene['objects_by_name'] ?? [] as $name => $o) {
                    if (isset($o['props'][$this->groupKey])) {
                        $found[] = ['name' => $name, 'kind' => (string) $o['props'][$this->groupKey], 'label' => $name, 'objects' => 1, 'props' => $o['props'], 'frame' => null, 'bounds' => null, 'object' => true];
                    }
                }
            }
        }
        $byKind = [];
        foreach ($found as $e) {
            $byKind[$e['kind']] ??= ['label' => $this->kinds[$e['kind']] ?? $e['kind'], 'items' => []];
            $byKind[$e['kind']]['items'][] = $e;
        }
        $order = array_flip(array_keys($this->kinds));
        uksort($byKind, fn (string $a, string $b) => [$order[$a] ?? \PHP_INT_MAX, $a] <=> [$order[$b] ?? \PHP_INT_MAX, $b]);

        return $byKind;
    }

    public function groupKey(): ?string
    {
        return $this->groupKey;
    }

    /** The entity script's answer, cached per session, file version and group key. */
    private function entityDetail(string $session, array $scene): array
    {
        $blend = $scene['blend'] ?? '';
        $key = 'entities-'.md5($session.'|'.$blend.'|'.(is_file($blend) ? filemtime($blend).'|'.filesize($blend) : 'unsaved').'|'.$this->groupKey);

        return $this->cache->get($key, function () use ($session): array {
            $r = $this->baku->call($session, 'script.run', ['code' => (string) file_get_contents($this->projectDir.'/src/Resources/entities.js'),
                'params' => ['key' => $this->groupKey]], 120);
            // A large answer comes back in a file rather than inline.
            $out = $r['result'] ?? (isset($r['result_file']) && is_file($r['result_file']) ? json_decode((string) file_get_contents($r['result_file']), true) : null);
            while (\is_string($out)) {
                $out = json_decode($out, true);
            }

            return (array) $out;
        });
    }

    /**
     * A workbench picture framed on one entity, written under var/baku/entities and reused until the file changes.
     * An entity renders alone (`isolate`), from a three-quarter angle far enough back to fit its bounds, at its first
     * visible frame. One that holds collection instances keeps its surroundings instead, since instances don't
     * survive isolate; if it's large (a set), it's seen from eye height with a wide lens, with floors and long walls
     * left out of its bounds.
     */
    public function entityPicture(string $session, string $name, int $w = 320, int $h = 200): ?string
    {
        $this->guard($session);
        $scene = $this->scene($session);
        $e = null;
        foreach ($this->entities($session, $scene) as $group) {
            foreach ($group['items'] as $x) {
                if ($x['name'] === $name) {
                    $e = $x;
                }
            }
        }
        if (null === $e || null === $e['bounds'] || null === $e['frame']) {
            return null;
        }
        $blend = (string) ($scene['blend'] ?? '');
        $path = \sprintf('%s/var/baku/entities/%s.png', $this->projectDir, md5($session.'|'.$blend.'|'.(is_file($blend) ? filemtime($blend) : '').'|'.$name.'|'.$w.'x'.$h));
        if (is_file($path)) {
            return $path;
        }
        @mkdir(\dirname($path), 0o777, true);
        $wide = ($e['instances'] ?? 0) > 0;
        $params = ['preset' => 'workbench', 'width' => $w, 'height' => $h, 'frame' => $e['frame'], 'path' => $path,
            'view' => self::view($wide, $e['bounds'], $w / $h)];
        if (!$wide) {
            $params['isolate'] = $e['object_names'];
        }
        $this->baku->renderFrame($session, $params);

        return is_file($path) ? $path : null;
    }

    /** @param array{min: list<float>, max: list<float>, core_min: list<float>, core_max: list<float>} $b */
    private static function view(bool $surroundings, array $b, float $aspect): array
    {
        [$lo, $hi] = $surroundings ? [$b['core_min'], $b['core_max']] : [$b['min'], $b['max']];
        $c = [($lo[0] + $hi[0]) / 2, ($lo[1] + $hi[1]) / 2, ($lo[2] + $hi[2]) / 2];
        $wide = max($hi[0] - $lo[0], $hi[1] - $lo[1]);
        if ($surroundings && $wide > 8) {
            // From eye height at one end of the long side, looking along it.
            $ax = ($hi[0] - $lo[0]) >= ($hi[1] - $lo[1]) ? 0 : 1;
            $eye = $c;
            $eye[$ax] = $lo[$ax] + 0.08 * ($hi[$ax] - $lo[$ax]);
            $eye[2] = $lo[2] + 1.7;

            return ['location' => $eye, 'target' => [$c[0], $c[1], $lo[2] + 1.3], 'lens' => 16];
        }
        $d = $surroundings ? [0.6, -1.0, 0.9] : [0.55, -1.0, 0.3];
        $n = sqrt($d[0] ** 2 + $d[1] ** 2 + $d[2] ** 2);
        // Fit the box's height to the vertical field and its width to the horizontal one (50 mm, sensor on the long
        // side as Blender's AUTO fit does), then step back half its depth, with a 12% margin.
        $tall = $hi[2] - $lo[2];
        $vHalf = atan(18 / 50 / max(1.0, $aspect));
        $hHalf = atan(18 / 50 * min(1.0, $aspect));
        $dist = max(0.3, 1.12 * max(($tall / 2) / tan($vHalf), ($wide / 2) / tan($hHalf)) + $wide / 2);

        return ['location' => [$c[0] + $d[0] / $n * $dist, $c[1] + $d[1] / $n * $dist, $c[2] + $d[2] / $n * $dist], 'target' => $c, 'lens' => 50];
    }

    /** `scene.object_inspect` for one object: transform, mesh stats, materials, modifiers, keys and custom properties. */
    public function object(string $session, string $name, ?int $frame = null): array
    {
        $r = $this->socket->call($session, 'scene.object_inspect', array_filter(['name' => $name, 'frame' => $frame], static fn ($v) => null !== $v));

        return $r['result'] ?? $r;
    }

    /**
     * What a .blend holds, read from its index by `asset.library` without opening it: data-block names per type,
     * the data-blocks marked as assets (description, tags, catalog) and the library's catalogs. The librarian is a
     * small session of this app's own with an empty scene; the read leaves its scene untouched. Kept per file version.
     */
    public function library(string $path): array
    {
        if (!\in_array($path, array_column($this->blends(), 'path'), true)) {
            throw new \InvalidArgumentException('not one of the files this app lists');
        }

        return $this->cache->get('library-'.md5($path.'|'.filesize($path).'|'.filemtime($path)), function () use ($path): array {
            $r = $this->baku->call(self::LIBRARIAN, 'asset.library', ['path' => $path]);

            return $r['result'] ?? $r;
        });
    }

    /**
     * Whether the file on disk changed after the session opened it. session.info re-reads the file's size and mtime from
     * disk, so it can't say what was loaded; Baku::hold() leaves a stamp beside the file (`<file>.baku`) recording the
     * session and the file as it opened it. Without a stamp (a file another app opened) this can't tell, and says no.
     */
    /** "BAGGAGE 02" from a plan.json beside the file (RPH's scene bakes write one), or null. */
    private static function planTitle(string $blend): ?string
    {
        $plan = \dirname($blend).'/plan.json';
        $p = is_file($plan) ? json_decode((string) file_get_contents($plan), true) : null;

        return \is_array($p) && isset($p['title']) ? trim($p['title'].' '.($p['heading'] ?? '')) : null;
    }

    private static function stale(string $session, array $info): bool
    {
        $path = (string) ($info['filepath'] ?? '');
        if ('' === $path || !is_file($path) || !is_file($path.'.baku')) {
            return false;
        }
        $stamp = json_decode((string) file_get_contents($path.'.baku'), true);
        if (!\is_array($stamp) || ($stamp['session'] ?? null) !== $session) {
            return false;
        }
        clearstatcache(true, $path);

        return filesize($path) !== (int) ($stamp['size'] ?? -1) || filemtime($path) !== (int) ($stamp['mtime'] ?? -1);
    }

    private function guard(string $session): void
    {
        if (!$this->drivable($session)) {
            throw new \RuntimeException(sprintf('session "%s" belongs to another app; BAKU_DEMO_SESSIONS decides which ones this demo may drive', $session));
        }
    }

    private function runCheck(string $session, ?string $lint): array
    {
        $r = $this->sceneCheck->scene($session, $lint);
        // scene.lint findings carry no message: SceneCheck falls back to the finding as JSON. Say it in words.
        foreach ($r['findings'] as &$f) {
            $raw = str_starts_with($f['message'], '{') ? json_decode($f['message'], true) : null;
            if (\is_array($raw) && isset($raw['objects'])) {
                $f['subject'] = implode(' × ', $raw['objects']);
                $f['message'] = sprintf('%.1f mm deep, frame%s %s%s', $raw['depth_mm']['max'] ?? 0,
                    ($raw['frames_affected'] ?? 1) > 1 ? 's' : '', $raw['first_frame'] ?? $raw['frame'] ?? '?',
                    ($raw['last_frame'] ?? null) !== ($raw['first_frame'] ?? null) ? '–'.$raw['last_frame'] : '')
                    .(($raw['visible'] ?? true) ? '' : ', hidden from camera');
            }
        }

        return $r;
    }
}
