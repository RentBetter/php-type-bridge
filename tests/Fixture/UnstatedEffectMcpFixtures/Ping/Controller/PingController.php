<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\Fixture\UnstatedEffectMcpFixtures\Ping\Controller;

use PTGS\TypeBridge\Attribute\ApiResponses;
use PTGS\TypeBridge\Attribute\McpTool;
use PTGS\TypeBridge\Tests\Fixture\UnstatedEffectMcpFixtures\Ping\Response\PingResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * An #[McpTool] written before every tool had to state its effect and openWorld. PHP can't build
 * it, and collection must say which endpoint it is rather than leave PHP's own error.
 */
final class PingController
{
    #[Route('/api/ping', methods: ['GET'])]
    #[ApiResponses([PingResponse::class])]
    #[McpTool(description: 'Ping.')]
    public function pingAction(): PingResponse
    {
        throw new \LogicException('Fixture only.');
    }
}
