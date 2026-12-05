<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\Fixture\BlankReasonMcpFixtures\Things\Controller;

use PTGS\TypeBridge\Attribute\ApiResponses;
use PTGS\TypeBridge\Attribute\McpEffect;
use PTGS\TypeBridge\Attribute\McpTool;
use PTGS\TypeBridge\Tests\Fixture\BlankReasonMcpFixtures\Things\Response\ThingResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * An open tool whose reason was left blank. Collection must fail rather than publish an open tool
 * the report would show as unexplained, though its author wrote the field.
 */
final class ThingController
{
    #[Route('/api/things/notify', methods: ['POST'])]
    #[ApiResponses([ThingResponse::class])]
    #[McpTool(effect: McpEffect::Destructive, openWorld: true, description: 'Notify about the things.', openWorldReason: '  ')]
    public function notifyThingsAction(): ThingResponse
    {
        throw new \LogicException('Fixture only.');
    }
}
