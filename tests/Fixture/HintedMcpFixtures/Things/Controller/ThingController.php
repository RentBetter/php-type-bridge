<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\Fixture\HintedMcpFixtures\Things\Controller;

use PTGS\TypeBridge\Attribute\ApiResponses;
use PTGS\TypeBridge\Attribute\McpEffect;
use PTGS\TypeBridge\Attribute\McpTool;
use PTGS\TypeBridge\Tests\Fixture\HintedMcpFixtures\Things\Response\ThingResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * One tool per effect, per open-world claim and per way a title resolves.
 */
final class ThingController
{
    /** A GET, which only reads. */
    #[Route('/api/things', methods: ['GET'])]
    #[ApiResponses([ThingResponse::class])]
    #[McpTool(effect: McpEffect::ReadOnly, openWorld: true, description: 'List the things.')]
    public function listThingsAction(): ThingResponse
    {
        throw new \LogicException('Fixture only.');
    }

    /** A DELETE. */
    #[Route('/api/things/{id}', methods: ['DELETE'])]
    #[ApiResponses([ThingResponse::class])]
    #[McpTool(effect: McpEffect::Destructive, openWorld: true, description: 'Remove a thing.')]
    public function removeThingAction(string $id): ThingResponse
    {
        throw new \LogicException('Fixture only.');
    }

    /** A POST that only adds. */
    #[Route('/api/things/run', methods: ['POST'])]
    #[ApiResponses([ThingResponse::class])]
    #[McpTool(effect: McpEffect::Additive, openWorld: true, description: 'Run a thing.')]
    public function runThingAction(): ThingResponse
    {
        throw new \LogicException('Fixture only.');
    }

    /** A POST that only reads, a search sent as a body. */
    #[Route('/api/things/search', methods: ['POST'])]
    #[ApiResponses([ThingResponse::class])]
    #[McpTool(effect: McpEffect::ReadOnly, openWorld: true, description: 'Search the things.')]
    public function searchThingsAction(): ThingResponse
    {
        throw new \LogicException('Fixture only.');
    }

    /** Its own title, and closed. */
    #[Route('/api/things/{id}', methods: ['PUT'])]
    #[ApiResponses([ThingResponse::class])]
    #[McpTool(effect: McpEffect::Destructive, openWorld: false, description: 'Rename a thing.', title: 'Rename a thing')]
    public function renameThingAction(string $id): ThingResponse
    {
        throw new \LogicException('Fixture only.');
    }

    /** A route that declares no method: called with GET, but it answers every method, so it may write. */
    #[Route('/api/things/{id}/archive')]
    #[ApiResponses([ThingResponse::class])]
    #[McpTool(effect: McpEffect::Destructive, openWorld: true, description: 'Archive a thing.')]
    public function archiveThingAction(string $id): ThingResponse
    {
        throw new \LogicException('Fixture only.');
    }

    /** An acronym, a hyphen and a dot in a name. */
    #[Route('/api/things/keys', methods: ['GET'])]
    #[ApiResponses([ThingResponse::class])]
    #[McpTool(effect: McpEffect::ReadOnly, openWorld: true, name: 'ListAPIKeys.for-owner', description: 'List the API keys for a thing\'s owner.')]
    public function listKeysAction(): ThingResponse
    {
        throw new \LogicException('Fixture only.');
    }

    /** A snake_case name is split at its underscores. */
    #[Route('/api/things/{id}/email', methods: ['POST'])]
    #[ApiResponses([ThingResponse::class])]
    #[McpTool(effect: McpEffect::Destructive, openWorld: true, name: 'email_thing_owner', description: 'Email the thing\'s owner.', openWorldReason: 'Emails the thing\'s owner.')]
    public function emailThingOwnerAction(string $id): ThingResponse
    {
        throw new \LogicException('Fixture only.');
    }
}
