<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\ProjectRepository;
use App\Workflow\ProjectWorkflow;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A Blender project: a Git repository (usually on GitHub), or a folder that was downloaded by hand, with what we know
 * about where it came from. Its .blend files are read without Blender and kept as BlendFile rows.
 *
 * $marking is the place in the "project" workflow (new, fetched, read, failed). Later steps (render stills, transcribe
 * the dialogue) become new places and transitions, with their results in JSONB beside the inventory.
 */
#[ORM\Entity(repositoryClass: ProjectRepository::class)]
#[ORM\UniqueConstraint(fields: ['url'])]
class Project
{
    public const KIND_GIT = 'git';
    public const KIND_FOLDER = 'folder';

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\Column(length: 16)]
    public string $kind = self::KIND_GIT;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $branch = null;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $title = null;

    /** SPDX identifier where one exists, else the source's own wording. */
    #[ORM\Column(length: 64, nullable: true)]
    public ?string $license = null;

    /** Survos\BakuContracts\Inventory\Provenance::toArray()-style fields that apply to the whole project. */
    #[ORM\Column(type: Types::JSON, nullable: true, options: ['jsonb' => true])]
    public ?array $provenance = null;

    /** The commit the .blend files were last read at. */
    #[ORM\Column(length: 64, nullable: true)]
    public ?string $commit = null;

    #[ORM\Column(length: 32)]
    public string $marking = ProjectWorkflow::NEW;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $error = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $scannedAt = null;

    /** @var Collection<int, BlendFile> */
    #[ORM\OneToMany(targetEntity: BlendFile::class, mappedBy: 'project', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['path' => 'ASC'])]
    public Collection $blendFiles;

    public function __construct(
        /** A clone URL, or an absolute folder path for KIND_FOLDER. */
        #[ORM\Column(length: 1024)]
        public string $url,
    ) {
        $this->blendFiles = new ArrayCollection();
        $this->createdAt = new \DateTimeImmutable();
        if (str_starts_with($url, '/')) {
            $this->kind = self::KIND_FOLDER;
        }
    }

    /** For the workflow's method marking store. */
    public function getMarking(): string
    {
        return $this->marking;
    }

    public function setMarking(string $marking, array $context = []): void
    {
        $this->marking = $marking;
    }

    public function label(): string
    {
        return $this->title ?? preg_replace('/\.git$/', '', basename(rtrim($this->url, '/')));
    }

    /** owner/name for a GitHub URL, else null. */
    public function githubSlug(): ?string
    {
        return preg_match('#github\.com[/:]([^/]+/[^/]+?)(?:\.git)?/?$#', $this->url, $m) ? $m[1] : null;
    }

    /** A browsable URL for one file at the commit read, when the host is known. */
    public function fileUrl(string $path): ?string
    {
        if (null === ($slug = $this->githubSlug())) {
            return null;
        }

        return \sprintf('https://github.com/%s/blob/%s/%s', $slug, $this->commit ?? 'HEAD', implode('/', array_map(rawurlencode(...), explode('/', $path))));
    }

    public function blendFile(string $path): ?BlendFile
    {
        foreach ($this->blendFiles as $f) {
            if ($f->path === $path) {
                return $f;
            }
        }

        return null;
    }
}
