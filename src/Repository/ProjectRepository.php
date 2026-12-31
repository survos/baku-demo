<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Project;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Project> */
class ProjectRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Project::class);
    }

    /** By id, or by URL or folder path as it was added. */
    public function findOneByRef(string $ref): ?Project
    {
        return ctype_digit($ref) ? $this->find((int) $ref) : $this->findOneBy(['url' => $ref]);
    }
}
