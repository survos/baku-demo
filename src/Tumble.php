<?php

declare(strict_types=1);

namespace App;

use Survos\Baku\Baku;
use Survos\Baku\BakuSocket;
use Survos\Baku\SceneState;
use Survos\BakuBundle\SceneCheck;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * The one scene this demo shows: assets/blend/tumble.blend, held by a warm Baku session.
 * Every call goes over the session's own socket (survos/baku); `ba` only wakes a parked session.
 */
final readonly class Tumble
{
    public const array CAMERAS = ['Push' => 'Push-in (the film)', 'Top' => 'Top', 'Side' => 'Side'];

    public function __construct(
        private Baku $baku,
        private BakuSocket $socket,
        private SceneCheck $sceneCheck,
        private CacheInterface $cache,
        #[Autowire('%env(BAKU_DEMO_SESSION)%')] public string $session,
        #[Autowire('%kernel.project_dir%/assets/blend/tumble.blend')] public string $blend,
    ) {
    }

    /** Open tumble.blend in the session, or leave it as it is when the session already holds this file. */
    public function hold(): bool
    {
        return $this->baku->hold($this->session, $this->blend);
    }

    /** @return array{start: int, end: int, fps: float, frame: int} */
    public function range(): array
    {
        $r = $this->baku->script($this->session,
            'const s = C.scene; ({start: s.frame_start, end: s.frame_end, fps: s.render.fps / s.render.fps_base, frame: s.frame_current})');

        return ['start' => (int) $r['start'], 'end' => (int) $r['end'], 'fps' => (float) $r['fps'], 'frame' => (int) $r['frame']];
    }

    /** scene.set_frame: the session evaluates the frame and wakes every watcher. */
    public function seek(int $frame): int
    {
        return $this->socket->setFrame($this->session, $frame);
    }

    /** scene.validate plus scene.lint over the given frames, flattened into findings (SceneCheck). */
    public function check(?string $lint = null): array
    {
        // scene.lint over a minute of 150 pieces takes about 14 s, and its answer only changes with the file, so keep
        // it per .blend (size and mtime) and lint range. `cached` says whether this answer came from the cache.
        $key = 'tumble-check-'.md5(implode('|', [filesize($this->blend), filemtime($this->blend), $lint ?? '-']));
        $fresh = false;
        $r = $this->cache->get($key, function () use ($lint, &$fresh): array {
            $fresh = true;

            return $this->runCheck($lint);
        });

        return $r + ['cached' => !$fresh];
    }

    private function runCheck(?string $lint): array
    {
        $r = $this->sceneCheck->scene($this->session, $lint);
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

    /**
     * session.watch as baku:watch prints it: one short line per change. Stops after $seconds or $limit changes.
     *
     * @return \Generator<int, string>
     */
    public function watch(float $seconds = 60, int $limit = 0, int $intervalMs = 50): \Generator
    {
        $state = new SceneState();
        $until = microtime(true) + $seconds;
        $n = 0;
        foreach ($this->socket->watch($this->session, $intervalMs) as [$h, $meshes]) {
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
}
