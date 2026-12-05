<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\Fixture\ContradictoryMcpFixtures\Things\Controller;

use PTGS\TypeBridge\Attribute\ApiResponses;
use PTGS\TypeBridge\Attribute\McpEffect;
use PTGS\TypeBridge\Attribute\McpTool;
use PTGS\TypeBridge\Tests\Fixture\ContradictoryMcpFixtures\Things\Response\ThingResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A GET tool that says it is destructive. A GET only reads, so collection must fail rather than
 * publish an effect the route can't have.
 */
final class ThingController
{
    #[Route('/api/things/purge', methods: ['GET'])]
    #[ApiResponses([ThingResponse::class])]
    #[McpTool(effect: McpEffect::Destructive, openWorld: true, description: 'Purge the things.')]
    public function purgeThingsAction(): ThingResponse
    {
        throw new \LogicException('Fixture only.');
    }
}
