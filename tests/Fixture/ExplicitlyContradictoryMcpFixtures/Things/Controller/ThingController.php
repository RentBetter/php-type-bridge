<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\Fixture\ExplicitlyContradictoryMcpFixtures\Things\Controller;

use PTGS\TypeBridge\Attribute\ApiResponses;
use PTGS\TypeBridge\Attribute\McpTool;
use PTGS\TypeBridge\Tests\Fixture\ExplicitlyContradictoryMcpFixtures\Things\Response\ThingResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A tool whose #[McpTool] says it both changes nothing and destroys something. Collection must
 * fail rather than publish hints a client can't act on.
 */
final class ThingController
{
    #[Route('/api/things/search', methods: ['POST'])]
    #[ApiResponses([ThingResponse::class])]
    #[McpTool(description: 'Search the things.', destructive: true, readOnly: true)]
    public function searchThingsAction(): ThingResponse
    {
        throw new \LogicException('Fixture only.');
    }
}
