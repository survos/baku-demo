<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Project;
use App\Repository\ProjectRepository;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** The project inventory: Blender projects from Git repositories, each .blend read by survos/blend. Read-only. */
final class ProjectController extends AbstractController
{
    #[Route('/projects', name: 'app_projects', methods: ['GET'])]
    public function index(ProjectRepository $projects): Response
    {
        return $this->render('project/index.html.twig', ['projects' => $projects->findBy([], ['id' => 'ASC'])]);
    }

    #[Route('/projects/{id<\d+>}', name: 'app_project', methods: ['GET'])]
    public function show(#[MapEntity] Project $project): Response
    {
        return $this->render('project/show.html.twig', ['project' => $project]);
    }
}
