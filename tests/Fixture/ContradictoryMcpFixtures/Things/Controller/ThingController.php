<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\Fixture\ContradictoryMcpFixtures\Things\Controller;

use PTGS\TypeBridge\Attribute\ApiResponses;
use PTGS\TypeBridge\Attribute\McpTool;
use PTGS\TypeBridge\Tests\Fixture\ContradictoryMcpFixtures\Things\Response\ThingResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A GET tool marked destructive: read-only by its method, destructive by its attribute. Collection
 * must fail rather than publish hints a client can't act on, and say where read-only came from.
 */
final class ThingController
{
    #[Route('/api/things/purge', methods: ['GET'])]
    #[ApiResponses([ThingResponse::class])]
    #[McpTool(description: 'Purge the things.', destructive: true)]
    public function purgeThingsAction(): ThingResponse
    {
        throw new \LogicException('Fixture only.');
    }
}
