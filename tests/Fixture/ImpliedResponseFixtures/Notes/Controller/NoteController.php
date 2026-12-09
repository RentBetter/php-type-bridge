<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\Fixture\ImpliedResponseFixtures\Notes\Controller;

use PTGS\TypeBridge\Attribute\ApiResponses;
use PTGS\TypeBridge\Tests\Fixture\ImpliedResponseFixtures\Notes\Attribute\ActsAsTeam;
use PTGS\TypeBridge\Tests\Fixture\ImpliedResponseFixtures\Notes\Attribute\Owned;
use PTGS\TypeBridge\Tests\Fixture\ImpliedResponseFixtures\Notes\Response\NoteResponse;
use Symfony\Component\Routing\Attribute\Route;

#[ActsAsTeam(gated: false)]
final class NoteController
{
    /** Nothing implied: a gate that answers nothing, and no other. */
    #[Route('/notes', methods: ['GET'])]
    #[ApiResponses([NoteResponse::class])]
    public function listNotesAction(): NoteResponse
    {
        throw new \LogicException('Fixture only.');
    }

    /** A record alone. */
    #[Route('/notes/{noteId}', methods: ['GET'])]
    #[ApiResponses([NoteResponse::class])]
    public function showNoteAction(#[Owned] object $note): NoteResponse
    {
        throw new \LogicException('Fixture only.');
    }
}
