<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\Fixture\ClosedWithReasonMcpFixtures\Things\Controller;

use PTGS\TypeBridge\Attribute\ApiResponses;
use PTGS\TypeBridge\Attribute\McpEffect;
use PTGS\TypeBridge\Attribute\McpTool;
use PTGS\TypeBridge\Tests\Fixture\ClosedWithReasonMcpFixtures\Things\Response\ThingResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A tool that says it stays closed and also why it reaches outside. Collection must fail rather
 * than report a reason for a tool that claims to be closed.
 */
final class ThingController
{
    #[Route('/api/things/notify', methods: ['POST'])]
    #[ApiResponses([ThingResponse::class])]
    #[McpTool(effect: McpEffect::Destructive, openWorld: false, description: 'Notify about the things.', openWorldReason: 'Texts the owner.')]
    public function notifyThingsAction(): ThingResponse
    {
        throw new \LogicException('Fixture only.');
    }
}
