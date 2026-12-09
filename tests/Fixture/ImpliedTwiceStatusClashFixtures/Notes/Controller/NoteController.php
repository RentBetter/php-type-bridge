<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\Fixture\ImpliedTwiceStatusClashFixtures\Notes\Controller;

use PTGS\TypeBridge\Attribute\ApiResponses;
use PTGS\TypeBridge\Tests\Fixture\ImpliedTwiceStatusClashFixtures\Notes\Attribute\Gated;
use PTGS\TypeBridge\Tests\Fixture\ImpliedTwiceStatusClashFixtures\Notes\Attribute\Owned;
use PTGS\TypeBridge\Tests\Fixture\ImpliedTwiceStatusClashFixtures\Notes\Response\NoteResponse;
use Symfony\Component\Routing\Attribute\Route;

final class NoteController
{
    /** Its gate and the record it loads each refuse with a different 403. */
    #[Route('/notes/{noteId}', methods: ['GET'])]
    #[ApiResponses([NoteResponse::class])]
    #[Gated]
    public function showNoteAction(#[Owned] object $note): NoteResponse
    {
        throw new \LogicException('Fixture only.');
    }
}
