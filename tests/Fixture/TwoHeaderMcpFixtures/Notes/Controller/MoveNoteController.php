<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\Fixture\TwoHeaderMcpFixtures\Notes\Controller;

use PTGS\TypeBridge\Attribute\ApiRequest;
use PTGS\TypeBridge\Attribute\ApiResponses;
use PTGS\TypeBridge\Attribute\McpEffect;
use PTGS\TypeBridge\Attribute\McpTool;
use PTGS\TypeBridge\Tests\Fixture\HeaderMcpFixtures\Common\Entity\Account;
use PTGS\TypeBridge\Tests\Fixture\TwoHeaderMcpFixtures\Notes\Response\NotesResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Takes two accounts where the application reads one from a header: which one the header names
 * can't be told.
 */
final class MoveNoteController
{
    /**
     * Move the notes to another account.
     */
    #[Route('/notes/move', methods: ['POST'])]
    #[ApiRequest]
    #[ApiResponses([NotesResponse::class])]
    #[McpTool(effect: McpEffect::Destructive, openWorld: false)]
    public function moveNotes(Account $from, Account $to): NotesResponse
    {
        throw new \LogicException('Fixture only.');
    }
}
