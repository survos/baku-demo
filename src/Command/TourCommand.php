<?php

declare(strict_types=1);

namespace App\Command;

use App\Tumble;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The demo as console steps: hold tumble.blend in the session, check the scene, then seek through the shot with
 * scene.set_frame while session.watch prints a line per change.
 *
 *   bin/console app:tour
 *   bin/console app:tour --frames=1,450,900,1350,1800 --no-lint
 */
#[AsCommand('app:tour', 'Open Tumble in a warm Baku session, check it, and watch it while seeking')]
final readonly class TourCommand
{
    public function __construct(private Tumble $tumble)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Frames to seek to, comma-separated (default: six across the scene)')] ?string $frames = null,
        #[Option('Skip scene.lint (scene.validate still runs)')] bool $noLint = false,
    ): int {
        $io->title('Tumble in Baku session "'.$this->tumble->session.'"');

        $t = microtime(true);
        $opened = $this->tumble->hold();
        $range = $this->tumble->range();
        $io->writeln(sprintf('<info>1. hold</info>  %s %s in %.0f ms; frames %d-%d at %g fps',
            $opened ? 'opened' : 'already holding', basename($this->tumble->blend), 1000 * (microtime(true) - $t),
            $range['start'], $range['end'], $range['fps']));

        $t = microtime(true);
        $check = $this->tumble->check($noLint ? null : $range['start'].':'.$range['end']);
        $io->writeln(sprintf('<info>2. check</info> %s, %d finding(s) in %.0f ms', $check['ok'] ? 'ok' : 'FAILED',
            \count($check['findings']), 1000 * (microtime(true) - $t)));
        foreach (\array_slice($check['findings'], 0, 12) as $f) {
            $io->writeln('   '.self::finding($f));
        }

        $io->writeln('<info>3. watch</info> session.watch, seeking with scene.set_frame');
        $watch = $this->tumble->watch(30);
        $io->writeln('   snapshot  '.$watch->current());
        $seeks = null !== $frames ? array_map('intval', explode(',', $frames))
            : array_map(static fn (int $k): int => (int) round($range['start'] + $k * ($range['end'] - $range['start']) / 5), range(0, 5));
        foreach ($seeks as $frame) {
            $t = microtime(true);
            $this->tumble->seek($frame);
            $watch->next();
            if (!$watch->valid()) {
                break;
            }
            $io->writeln(sprintf('   seek %4d  %s  (%.1f ms)', $frame, $watch->current(), 1000 * (microtime(true) - $t)));
        }

        return 0;
    }

    /** @param array<string, mixed> $f */
    public static function finding(array $f): string
    {
        return sprintf('%-7s %-8s %s%s', $f['level'], $f['source'], '' === $f['code'] ? '' : $f['code'].': ',
            $f['message'].(null === $f['subject'] ? '' : ' ('.$f['subject'].')'));
    }
}
