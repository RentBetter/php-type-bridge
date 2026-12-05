<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\Fixture\Fixtures\Projects\Controller;

use PTGS\TypeBridge\Attribute\ApiRequest;
use PTGS\TypeBridge\Attribute\ApiResponses;
use PTGS\TypeBridge\Attribute\McpEffect;
use PTGS\TypeBridge\Attribute\McpTool;
use PTGS\TypeBridge\Tests\Fixture\Fixtures\Common\Input\ProjectPathParams;
use PTGS\TypeBridge\Tests\Fixture\Fixtures\Common\Security\FixtureScope;
use PTGS\TypeBridge\Tests\Fixture\Fixtures\Common\Security\RequiresScope;
use PTGS\TypeBridge\Tests\Fixture\Fixtures\Common\Response\ValidationErrorResponse;
use PTGS\TypeBridge\Tests\Fixture\Fixtures\Projects\Form\CreateProjectRequestType;
use PTGS\TypeBridge\Tests\Fixture\Fixtures\Projects\Form\ProjectFiltersType;
use PTGS\TypeBridge\Tests\Fixture\Fixtures\Projects\Form\UpdateProjectRequestType;
use PTGS\TypeBridge\Tests\Fixture\Fixtures\Projects\Response\CreateProjectResponse;
use PTGS\TypeBridge\Tests\Fixture\Fixtures\Projects\Response\DeleteProjectResponse;
use PTGS\TypeBridge\Tests\Fixture\Fixtures\Projects\Response\ShowProjectResponse;
use PTGS\TypeBridge\Tests\Fixture\Fixtures\Projects\Response\UpdateProjectResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

#[RequiresScope(FixtureScope::PROJECTS_READ)]
final class ProjectController
{
    #[Route('/api/projects', methods: ['GET'])]
    #[ApiRequest(query: ProjectFiltersType::class)]
    #[ApiResponses([ShowProjectResponse::class, ValidationErrorResponse::class])]
    public function listProjectsAction(): ShowProjectResponse
    {
        throw new \LogicException('Fixture only.');
    }

    #[Route('/api/projects/{id}', methods: ['GET'])]
    #[ApiRequest(path: ProjectPathParams::class)]
    #[ApiResponses([ShowProjectResponse::class, ValidationErrorResponse::class])]
    public function showProject(): ShowProjectResponse
    {
        throw new \LogicException('Fixture only.');
    }

    #[Route('/api/projects', methods: ['POST'])]
    #[ApiRequest(body: CreateProjectRequestType::class)]
    #[ApiResponses([CreateProjectResponse::class, ValidationErrorResponse::class])]
    #[McpTool(effect: McpEffect::Destructive, openWorld: true, description: 'Create a project.')]
    #[RequiresScope([FixtureScope::PROJECTS_WRITE, 'projects:publish'])]
    public function createProject(): CreateProjectResponse
    {
        throw new \LogicException('Fixture only.');
    }

    #[Route('/api/projects/{id}', methods: ['PUT'])]
    #[ApiRequest(
        body: UpdateProjectRequestType::class,
        path: ProjectPathParams::class,
    )]
    #[ApiResponses([UpdateProjectResponse::class, ValidationErrorResponse::class])]
    public function updateProject(): UpdateProjectResponse
    {
        throw new \LogicException('Fixture only.');
    }

    #[Route('/api/projects/{id}', methods: ['DELETE'], requirements: ['id' => Requirement::POSITIVE_INT])]
    #[ApiResponses([DeleteProjectResponse::class])]
    #[McpTool(effect: McpEffect::Destructive, openWorld: true, description: 'Delete a project.')]
    public function deleteProject(): DeleteProjectResponse
    {
        throw new \LogicException('Fixture only.');
    }
}
