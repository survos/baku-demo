<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Project;
use App\Repository\ProjectRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 *   bin/console app:project:add https://github.com/OWNER/REPO --license=CC-BY-4.0 --author="Studio name"
 *   bin/console app:project:add /path/to/downloaded/folder --source=https://example.org/where-it-came-from
 */
#[AsCommand('app:project:add', 'Add a Git repository (or a downloaded folder) of Blender projects to the inventory')]
final class ProjectAddCommand
{
    public function __construct(private readonly ProjectRepository $projects, private readonly EntityManagerInterface $em)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('A clone URL, or an absolute folder path')] string $url,
        #[Option('Branch to read (default: the remote default)')] ?string $branch = null,
        #[Option('Title (default: the repository name)')] ?string $title = null,
        #[Option('License, as an SPDX id where one exists (default: guessed from LICENSE)')] ?string $license = null,
        #[Option('Author or studio')] ?string $author = null,
        #[Option('Where a folder was downloaded from')] ?string $source = null,
    ): int {
        if (!preg_match('#^(https://|git@|file://|/)#', $url)) {
            $io->error('Give a clone URL (https://, git@ or file://) or an absolute folder path.');

            return Command::INVALID;
        }
        $project = $this->projects->findOneBy(['url' => $url]) ?? new Project($url);
        $new = null === $project->id;
        $project->branch = $branch ?? $project->branch;
        $project->title = $title ?? $project->title;
        $project->license = $license ?? $project->license;
        $provenance = array_filter(['author' => $author, 'source_url' => $source] + ($project->provenance ?? []), fn ($v) => null !== $v);
        $project->provenance = $provenance ?: null;
        $this->em->persist($project);
        $this->em->flush();
        $io->success(\sprintf('%s project %d: %s (%s). Read it with: bin/console app:project:scan %d', $new ? 'Added' : 'Updated', $project->id, $project->label(), $project->kind, $project->id));

        return Command::SUCCESS;
    }
}
