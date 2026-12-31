<?php

declare(strict_types=1);

namespace App\Project;

use App\Entity\BlendFile;
use App\Entity\Project;
use App\Workflow\ProjectWorkflow;
use Doctrine\ORM\EntityManagerInterface;
use Survos\BakuContracts\Inventory\Provenance;
use Survos\Blend\BlendReader;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Process\Process;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * Fetches a project and reads every .blend in it with survos/blend, no Blender involved.
 *
 * A Git project is cloned shallow into var/projects/<id> with Git LFS downloads skipped, so a .blend kept in LFS stays a
 * small pointer file and is recorded as "LFS, not fetched". A folder project is read where it is. Linked libraries
 * resolve relative to each file, so they are found when they are inside the clone.
 */
final readonly class Scanner
{
    private const LFS_HEADER = 'version https://git-lfs.github.com/spec/';

    public function __construct(
        private EntityManagerInterface $em,
        #[Target(ProjectWorkflow::NAME)] private WorkflowInterface $workflow,
        #[Autowire('%kernel.project_dir%/var/projects')] private string $cloneDir,
    ) {
    }

    public function root(Project $project): string
    {
        return Project::KIND_FOLDER === $project->kind ? $project->url : $this->cloneDir.'/'.$project->id;
    }

    /** @param ?callable(string): void $log */
    public function scan(Project $project, ?callable $log = null): void
    {
        $log ??= static fn (string $line) => null;
        $project->error = null;
        try {
            $this->fetch($project, $log);
            $this->workflow->apply($project, ProjectWorkflow::FETCH);
            $this->em->flush();
            $this->read($project, $log);
            $this->workflow->apply($project, ProjectWorkflow::READ_FILES);
        } catch (\Throwable $e) {
            $project->error = $e->getMessage();
            if ($this->workflow->can($project, ProjectWorkflow::FAIL)) {
                $this->workflow->apply($project, ProjectWorkflow::FAIL);
            }
            $log('failed: '.$e->getMessage());
        }
        $project->scannedAt = new \DateTimeImmutable();
        $this->em->flush();
    }

    /** @param callable(string): void $log */
    private function fetch(Project $project, callable $log): void
    {
        $root = $this->root($project);
        if (Project::KIND_FOLDER === $project->kind) {
            if (!is_dir($root)) {
                throw new \RuntimeException("No such folder: $root");
            }
            $log("reading the folder $root");

            return;
        }

        if (is_dir("$root/.git")) {
            $log('updating the clone');
            $this->git(['fetch', '--depth', '1', 'origin', $project->branch ?? 'HEAD'], $root);
            $this->git(['reset', '--hard', 'FETCH_HEAD'], $root);
        } else {
            $log("cloning {$project->url}");
            @mkdir($this->cloneDir, 0o775, true);
            $branch = null === $project->branch ? [] : ['--branch', $project->branch];
            $this->git(['clone', '--depth', '1', '--single-branch', ...$branch, '--', $project->url, $root], $this->cloneDir);
        }
        $project->commit = trim($this->git(['rev-parse', 'HEAD'], $root));
        $project->branch ??= trim($this->git(['rev-parse', '--abbrev-ref', 'HEAD'], $root));
        $log("at {$project->branch} ".substr($project->commit, 0, 12));
    }

    /** @param callable(string): void $log */
    private function read(Project $project, callable $log): void
    {
        $root = $this->root($project);
        $project->license ??= $this->guessLicense($root);
        $reader = new BlendReader();
        $seen = [];
        $finder = (new Finder())->files()->in($root)->name('*.blend')->ignoreVCS(true)->ignoreDotFiles(true)->sortByName();
        foreach ($finder as $f) {
            $path = $f->getRelativePathname();
            $seen[$path] = true;
            if (null === ($file = $project->blendFile($path))) {
                $project->blendFiles->add($file = new BlendFile($project, $path));
            }
            $file->bytes = (string) $f->getSize();
            $file->error = null;
            $file->readAt = new \DateTimeImmutable();
            $file->lfs = str_starts_with((string) file_get_contents($f->getPathname(), length: 64), self::LFS_HEADER);
            if ($file->lfs) {
                $file->inventory = $file->sha256 = $file->blenderVersion = null;
                $log("$path: LFS, not fetched");
                continue;
            }
            $t = microtime(true);
            try {
                $inventory = $reader->inventory($f->getPathname())->withProvenance(new Provenance(
                    sourceUrl: $project->fileUrl($path),
                    license: $project->license,
                    author: $project->provenance['author'] ?? null,
                    title: $project->label(),
                    retrievedAt: new \DateTimeImmutable()->format(\DateTimeInterface::ATOM),
                    notes: null === $project->commit ? null : 'commit '.$project->commit,
                ));
                $file->inventory = $inventory->toArray();
                $file->sha256 = $inventory->sha256;
                $file->blenderVersion = $inventory->blenderVersion;
                $log(\sprintf('%s: Blender %s, %d objects, %d ms', $path, $inventory->blenderVersion ?? '?', \count($inventory->objects), 1000 * (microtime(true) - $t)));
            } catch (\Throwable $e) {
                $file->inventory = null;
                $file->error = str_replace($root.'/', '', $e->getMessage());
                $log("$path: failed: {$file->error}");
            }
            $this->em->flush();
        }
        foreach ($project->blendFiles->toArray() as $file) {
            if (!isset($seen[$file->path])) {
                $project->blendFiles->removeElement($file);
            }
        }
        if ([] === $seen) {
            $log('no .blend files found');
        }
    }

    /** A first guess from the LICENSE file, for the common cases only. */
    private function guessLicense(string $root): ?string
    {
        foreach (glob("$root/{LICENSE,LICENCE,COPYING}*", \GLOB_BRACE) ?: [] as $file) {
            $text = (string) file_get_contents($file, length: 4000);
            foreach ([
                'CC0-1.0' => '/CC0|Creative Commons Zero/i',
                'CC-BY-SA-4.0' => '/Attribution-ShareAlike 4\.0/i',
                'CC-BY-4.0' => '/Attribution 4\.0/i',
                'Apache-2.0' => '/Apache License,?\s+Version 2\.0/i',
                'GPL-3.0' => '/GNU GENERAL PUBLIC LICENSE\s+Version 3/i',
                'GPL-2.0' => '/GNU GENERAL PUBLIC LICENSE\s+Version 2/i',
                'MIT' => '/\bMIT License\b|Permission is hereby granted, free of charge/i',
            ] as $spdx => $pattern) {
                if (preg_match($pattern, $text)) {
                    return $spdx;
                }
            }

            return 'see '.basename($file);
        }

        return null;
    }

    /** @param list<string> $args */
    private function git(array $args, string $cwd): string
    {
        $p = new Process(['git', ...$args], $cwd, ['GIT_LFS_SKIP_SMUDGE' => '1', 'GIT_TERMINAL_PROMPT' => '0'], timeout: 900);
        $p->mustRun();

        return $p->getOutput();
    }
}
