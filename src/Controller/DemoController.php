<?php

declare(strict_types=1);

namespace App\Controller;

use App\Desk;
use Survos\Baku\BakuError;
use Survos\Baku\BakuUnreachable;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A remote control for a headless Baku: a catalog of its sessions and the scenes it can open, and for each session
 * a monitor wall (one live monitor per camera, cut by click), a frame slider, scene checks and the watch feed.
 */
#[Route(requirements: ['session' => '[A-Za-z0-9._-]+'])]
final class DemoController extends AbstractController
{
    public function __construct(private readonly Desk $desk)
    {
    }

    /** Every session (running ones described by scene.inspect over their socket) and every .blend to open. */
    #[Route('/', name: 'app_catalog', methods: ['GET'])]
    public function catalog(Request $request): Response
    {
        $t = microtime(true);
        $sessions = $this->desk->sessions();

        return $this->render('demo/catalog.html.twig', [
            'sessions' => $sessions,
            'blends' => $this->desk->blends($sessions),
            'list_ms' => 1000 * (microtime(true) - $t),
            'only_mine' => 'mine' === $request->query->get('only'),
        ]);
    }

    /** What a .blend holds, from its index (asset.library), without opening it. */
    #[Route('/file', name: 'app_file', methods: ['GET'])]
    public function fileContents(Request $request): Response
    {
        $path = (string) $request->query->get('path');
        $blend = array_values(array_filter($this->desk->blends($this->desk->sessions()), static fn ($b) => $b['path'] === $path))[0] ?? null;
        if (null === $blend) {
            throw $this->createNotFoundException('Not one of the files this app lists.');
        }
        $t = microtime(true);
        $lib = $this->desk->library($path);

        return $this->render('demo/file.html.twig', ['blend' => $blend, 'lib' => $lib, 'read_ms' => 1000 * (microtime(true) - $t)]);
    }

    /** Open a listed .blend in its own warm session, then go to its scene page. */
    #[Route('/open', name: 'app_open', methods: ['POST'])]
    public function open(Request $request): Response
    {
        try {
            $session = $this->desk->open((string) $request->request->get('path'));
        } catch (\InvalidArgumentException $e) {
            throw new BadRequestHttpException($e->getMessage(), $e);
        }

        return $this->redirectToRoute('app_scene', ['session' => $session]);
    }

    #[Route('/s/{session}/wake', name: 'app_wake', methods: ['POST'])]
    public function wake(string $session): Response
    {
        $this->guard($session);
        $this->desk->wake($session);

        return $this->redirectToRoute('app_scene', ['session' => $session]);
    }

    #[Route('/s/{session}/shutdown', name: 'app_shutdown', methods: ['POST'])]
    public function shutdown(string $session): Response
    {
        $this->guard($session);
        $this->desk->shutdown($session);

        return $this->redirectToRoute('app_catalog');
    }

    /**
     * One session's scene: its collections and objects, cameras, shots, rigs, materials and custom properties. Read
     * only, so it works for any running session, other apps' included; a parked one is never woken from here.
     */
    #[Route('/s/{session}', name: 'app_scene', methods: ['GET'])]
    public function scene(string $session): Response
    {
        try {
            $scene = $this->desk->scene($session);
        } catch (BakuUnreachable) {
            return $this->render('demo/parked.html.twig', ['session' => $session, 'drivable' => $this->desk->drivable($session)]);
        }

        return $this->render('demo/scene.html.twig', ['session' => $session, 'scene' => $scene, 'drivable' => $this->desk->drivable($session),
            'entities' => $this->desk->entities($session, $scene), 'group_key' => $this->desk->groupKey()]);
    }

    /** One object in detail (scene.object_inspect), as HTML for the scene page's side panel. */
    #[Route('/s/{session}/object', name: 'app_object', methods: ['GET'])]
    public function object(string $session, Request $request): Response
    {
        $name = (string) $request->query->get('name');
        try {
            $o = $this->desk->object($session, $name);
        } catch (BakuError|BakuUnreachable $e) {
            return new Response('<p class="note">'.htmlspecialchars($e->getMessage()).'</p>', 404);
        }

        return $this->render('demo/_object.html.twig', ['session' => $session, 'o' => $o, 'name' => $name, 'drivable' => $this->desk->drivable($session)]);
    }

    /** A workbench picture framed on one catalog entity (a char:, prop: or location: collection). */
    #[Route('/s/{session}/entity.png', name: 'app_entity_picture', methods: ['GET'])]
    public function entityPicture(string $session, Request $request): Response
    {
        $this->guard($session);
        $path = $this->desk->entityPicture($session, (string) $request->query->get('name'));
        if (null === $path) {
            throw $this->createNotFoundException('No picture for that entity: it never renders, or the name is not in this scene.');
        }
        $r = new \Symfony\Component\HttpFoundation\BinaryFileResponse($path);
        $r->setMaxAge(300);

        return $r;
    }

    /** The monitor wall for one of this app's sessions. */
    #[Route('/s/{session}/room', name: 'app_room', methods: ['GET'])]
    public function room(string $session, Request $request): Response
    {
        $this->guard($session);
        try {
            $scene = $this->desk->inspect($session);
        } catch (BakuUnreachable) {
            return $this->render('demo/parked.html.twig', ['session' => $session]);
        }

        $t = microtime(true);
        $lint = $request->query->getBoolean('lint') ? $scene['start'].':'.$scene['end'] : null;
        $check = $this->desk->check($session, $lint);
        $camera = $request->query->get('camera');
        $camera = \in_array($camera, $scene['cameras'], true) ? $camera : ($scene['camera'] ?? $scene['cameras'][0] ?? null);

        return $this->render('demo/room.html.twig', [
            'session' => $session,
            'scene' => $scene,
            'camera' => $camera,
            'frame' => max($scene['start'], min($scene['end'], $request->query->getInt('frame', $scene['frame']))),
            'preset' => 'eevee_fast',
            'check' => $check,
            'linted' => null !== $lint,
            'check_ms' => 1000 * (microtime(true) - $t),
        ]);
    }

    /** scene.set_frame in the warm session: the watch feed reports the change. */
    #[Route('/s/{session}/seek/{frame<\d+>}', name: 'app_seek', methods: ['POST'])]
    public function seek(string $session, int $frame): JsonResponse
    {
        $this->guard($session);
        $t = microtime(true);
        try {
            $at = $this->desk->seek($session, $frame);
        } catch (BakuError $e) {
            return new JsonResponse(['error' => $e->getMessage()], 503);
        }

        return new JsonResponse(['frame' => $at, 'ms' => round(1000 * (microtime(true) - $t), 2)]);
    }

    /** session.watch as server-sent events, one baku:watch line each. The browser reconnects after a minute. */
    #[Route('/s/{session}/watch', name: 'app_watch', methods: ['GET'])]
    public function watch(string $session): StreamedResponse
    {
        $this->guard($session);

        return new StreamedResponse(function () use ($session): void {
            @ini_set('zlib.output_compression', '0');
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            try {
                foreach ($this->desk->watch($session, 60) as $line) {
                    echo 'data: '.$line."\n\n";
                    flush();
                    if (connection_aborted()) {
                        return;
                    }
                }
            } catch (BakuError|BakuUnreachable $e) {
                echo 'data: watch stopped: '.$e->getMessage()."\n\n";
                flush();
            }
        }, 200, ['Content-Type' => 'text/event-stream', 'Cache-Control' => 'no-cache', 'X-Accel-Buffering' => 'no']);
    }

    private function guard(string $session): void
    {
        if (!$this->desk->drivable($session)) {
            throw new AccessDeniedHttpException(sprintf('Session "%s" belongs to another app. BAKU_DEMO_SESSIONS lists the sessions this demo may drive.', $session));
        }
    }
}
