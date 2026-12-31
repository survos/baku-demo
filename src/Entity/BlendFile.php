<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Survos\BakuContracts\Inventory\Inventory;

/**
 * One .blend in a project, with its inventory as survos/blend reads it (Inventory::toArray(), kept whole as JSONB).
 * A Git LFS pointer is recorded with $lfs set and no inventory: the clone skips LFS downloads.
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(fields: ['project', 'path'])]
class BlendFile
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    public ?string $bytes = null;

    #[ORM\Column(length: 64, nullable: true)]
    public ?string $sha256 = null;

    #[ORM\Column(length: 16, nullable: true)]
    public ?string $blenderVersion = null;

    #[ORM\Column(options: ['default' => false])]
    public bool $lfs = false;

    #[ORM\Column(type: Types::JSON, nullable: true, options: ['jsonb' => true])]
    public ?array $inventory = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $readAt = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $error = null;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'blendFiles'), ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Project $project,
        /** Relative to the project root. */
        #[ORM\Column(length: 1024)]
        public string $path,
    ) {
    }

    public function inventory(): ?Inventory
    {
        return null === $this->inventory ? null : Inventory::fromArray($this->inventory);
    }

    public function status(): string
    {
        return match (true) {
            null !== $this->error => 'failed',
            $this->lfs => 'LFS, not fetched',
            null !== $this->inventory => 'read',
            default => 'not read',
        };
    }
}
