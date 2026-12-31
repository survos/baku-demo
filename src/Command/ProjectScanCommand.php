<?php

declare(strict_types=1);

namespace App\Command;

use App\Project\Scanner;
use App\Repository\ProjectRepository;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 *   bin/console app:project:scan        every project
 *   bin/console app:project:scan 3      one project, by id or by the URL it was added with
 */
#[AsCommand('app:project:scan', 'Fetch projects (shallow clone, no LFS) and read every .blend with survos/blend')]
final class ProjectScanCommand
{
    public function __construct(private readonly ProjectRepository $projects, private readonly Scanner $scanner)
    {
    }

    public function __invoke(SymfonyStyle $io, #[Argument('Project id or URL (default: all)')] ?string $project = null): int
    {
        $list = null === $project ? $this->projects->findBy([], ['id' => 'ASC']) : array_filter([$this->projects->findOneByRef($project)]);
        if ([] === $list) {
            $io->error(null === $project ? 'No projects yet. Add one with app:project:add.' : "No project $project.");

            return Command::FAILURE;
        }
        $rows = [];
        foreach ($list as $p) {
            $io->section("{$p->id} {$p->label()}");
            $this->scanner->scan($p, fn (string $line) => $io->writeln("  $line"));
            $by = array_count_values(array_map(fn ($f) => $f->status(), $p->blendFiles->toArray()));
            $rows[] = [$p->id, $p->label(), $p->marking, $p->blendFiles->count(), implode(', ', array_map(fn ($k, $n) => "$n $k", array_keys($by), $by)), $p->error ?? ''];
        }
        $io->table(['id', 'project', 'place', '.blend', 'files', 'error'], $rows);

        return array_any($list, fn ($p) => null !== $p->error) ? Command::FAILURE : Command::SUCCESS;
    }
}
