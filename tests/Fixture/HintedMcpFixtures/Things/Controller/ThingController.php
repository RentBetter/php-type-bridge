<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\Fixture\HintedMcpFixtures\Things\Controller;

use PTGS\TypeBridge\Attribute\ApiResponses;
use PTGS\TypeBridge\Attribute\McpTool;
use PTGS\TypeBridge\Tests\Fixture\HintedMcpFixtures\Things\Response\ThingResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * One tool per way a tool's title and hints resolve: from the method alone, and with each
 * #[McpTool] override.
 */
final class ThingController
{
    /** A GET, with nothing set: read-only, and open by MCP's default. */
    #[Route('/api/things', methods: ['GET'])]
    #[ApiResponses([ThingResponse::class])]
    #[McpTool(description: 'List the things.')]
    public function listThingsAction(): ThingResponse
    {
        throw new \LogicException('Fixture only.');
    }

    /** A DELETE, with nothing set: destructive. */
    #[Route('/api/things/{id}', methods: ['DELETE'])]
    #[ApiResponses([ThingResponse::class])]
    #[McpTool(description: 'Remove a thing.')]
    public function removeThingAction(string $id): ThingResponse
    {
        throw new \LogicException('Fixture only.');
    }

    /** A POST that only adds: it writes, so it is not read-only. */
    #[Route('/api/things/run', methods: ['POST'])]
    #[ApiResponses([ThingResponse::class])]
    #[McpTool(description: 'Run a thing.', destructive: false)]
    public function runThingAction(): ThingResponse
    {
        throw new \LogicException('Fixture only.');
    }

    /** A POST that only reads, a search sent as a body. */
    #[Route('/api/things/search', methods: ['POST'])]
    #[ApiResponses([ThingResponse::class])]
    #[McpTool(description: 'Search the things.', readOnly: true)]
    public function searchThingsAction(): ThingResponse
    {
        throw new \LogicException('Fixture only.');
    }

    /** Its own title, and a claim that it stays within the application. */
    #[Route('/api/things/{id}', methods: ['PUT'])]
    #[ApiResponses([ThingResponse::class])]
    #[McpTool(description: 'Rename a thing.', title: 'Rename a thing', openWorld: false)]
    public function renameThingAction(string $id): ThingResponse
    {
        throw new \LogicException('Fixture only.');
    }

    /** A route that declares no method answers every one: called with GET, but not read-only. */
    #[Route('/api/things/{id}/archive')]
    #[ApiResponses([ThingResponse::class])]
    #[McpTool(description: 'Archive a thing.')]
    public function archiveThingAction(string $id): ThingResponse
    {
        throw new \LogicException('Fixture only.');
    }

    /** An acronym, a hyphen and a dot in a name. */
    #[Route('/api/things/keys', methods: ['GET'])]
    #[ApiResponses([ThingResponse::class])]
    #[McpTool(name: 'ListAPIKeys.for-owner', description: 'List the API keys for a thing\'s owner.')]
    public function listKeysAction(): ThingResponse
    {
        throw new \LogicException('Fixture only.');
    }

    /** A snake_case name is split at its underscores. */
    #[Route('/api/things/{id}/email', methods: ['POST'])]
    #[ApiResponses([ThingResponse::class])]
    #[McpTool(name: 'email_thing_owner', description: 'Email the thing\'s owner.', openWorldReason: 'Emails the thing\'s owner.')]
    public function emailThingOwnerAction(string $id): ThingResponse
    {
        throw new \LogicException('Fixture only.');
    }
}
