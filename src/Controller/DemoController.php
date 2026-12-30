<?php

declare(strict_types=1);

namespace App\Controller;

use App\Tumble;
use Survos\Baku\BakuError;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;

final class DemoController extends AbstractController
{
    public function __construct(private readonly Tumble $tumble)
    {
    }

    /** The page: a frame slider and camera picker driving <twig:baku_camera>, scene checks, and the watch feed. */
    #[Route('/', name: 'app_demo', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $t = microtime(true);
        $opened = $this->tumble->hold();
        $range = $this->tumble->range();
        $holdMs = 1000 * (microtime(true) - $t);

        $t = microtime(true);
        $check = $this->tumble->check($request->query->getBoolean('lint', true) ? $range['start'].':'.$range['end'] : null);

        return $this->render('demo/index.html.twig', [
            'session' => $this->tumble->session,
            'blend' => basename($this->tumble->blend),
            'opened' => $opened,
            'hold_ms' => $holdMs,
            'range' => $range,
            'cameras' => Tumble::CAMERAS,
            'camera' => $this->camera($request),
            'frame' => $this->frame($request, $range),
            'preset' => $this->preset($request),
            'check' => $check,
            'check_ms' => 1000 * (microtime(true) - $t),
        ]);
    }

    /** Just the <twig:baku_camera> for one frame and camera; the slider swaps it in. */
    #[Route('/view', name: 'app_view', methods: ['GET'])]
    public function view(Request $request): Response
    {
        $range = ['start' => 1, 'end' => 100000];

        return $this->render('demo/_camera.html.twig', [
            'session' => $this->tumble->session,
            'camera' => $this->camera($request),
            'frame' => $this->frame($request, $range),
            'preset' => $this->preset($request),
        ]);
    }

    /** scene.set_frame in the warm session: the watch feed reports the change. */
    #[Route('/seek/{frame<\d+>}', name: 'app_seek', methods: ['POST'])]
    public function seek(int $frame): JsonResponse
    {
        $t = microtime(true);
        try {
            $at = $this->tumble->seek($frame);
        } catch (BakuError $e) {
            return new JsonResponse(['error' => $e->getMessage()], 503);
        }

        return new JsonResponse(['frame' => $at, 'ms' => round(1000 * (microtime(true) - $t), 2)]);
    }

    /** session.watch as server-sent events, one baku:watch line each. The browser reconnects after a minute. */
    #[Route('/watch', name: 'app_watch', methods: ['GET'])]
    public function watch(): StreamedResponse
    {
        return new StreamedResponse(function (): void {
            @ini_set('zlib.output_compression', '0');
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            try {
                foreach ($this->tumble->watch(60) as $line) {
                    echo 'data: '.$line."\n\n";
                    flush();
                    if (connection_aborted()) {
                        return;
                    }
                }
            } catch (BakuError $e) {
                echo 'data: watch stopped: '.$e->getMessage()."\n\n";
                flush();
            }
        }, 200, ['Content-Type' => 'text/event-stream', 'Cache-Control' => 'no-cache', 'X-Accel-Buffering' => 'no']);
    }

    private function camera(Request $request): string
    {
        $camera = (string) $request->query->get('camera', 'Push');

        return \array_key_exists($camera, Tumble::CAMERAS) ? $camera : 'Push';
    }

    private function preset(Request $request): string
    {
        $preset = (string) $request->query->get('preset', 'eevee_fast');

        return \in_array($preset, ['eevee_fast', 'workbench', 'wireframe'], true) ? $preset : 'eevee_fast';
    }

    /** @param array{start: int, end: int} $range */
    private function frame(Request $request, array $range): int
    {
        return max($range['start'], min($range['end'], $request->query->getInt('frame', 100)));
    }
}
