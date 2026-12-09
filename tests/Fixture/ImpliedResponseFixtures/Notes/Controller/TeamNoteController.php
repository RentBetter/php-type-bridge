<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\Fixture\ImpliedResponseFixtures\Notes\Controller;

use PTGS\TypeBridge\Attribute\ApiResponses;
use PTGS\TypeBridge\Tests\Fixture\ImpliedResponseFixtures\Notes\Attribute\ActsAsTeam;
use PTGS\TypeBridge\Tests\Fixture\ImpliedResponseFixtures\Notes\Attribute\Documented;
use PTGS\TypeBridge\Tests\Fixture\ImpliedResponseFixtures\Notes\Attribute\Owned;
use PTGS\TypeBridge\Tests\Fixture\ImpliedResponseFixtures\Notes\Attribute\Throttled;
use PTGS\TypeBridge\Tests\Fixture\ImpliedResponseFixtures\Notes\Response\NoteResponse;
use PTGS\TypeBridge\Tests\Fixture\ImpliedResponseFixtures\Notes\Response\RefusedResponse;
use Symfony\Component\Routing\Attribute\Route;

#[ActsAsTeam]
final class TeamNoteController
{
    /** The class's gate alone. */
    #[Route('/team/notes', methods: ['GET'])]
    #[ApiResponses([NoteResponse::class])]
    #[Documented]
    public function listTeamNotesAction(): NoteResponse
    {
        throw new \LogicException('Fixture only.');
    }

    /** The class's gate, a record it loads, and its own rate: what the record implies the gate does too, once. */
    #[Route('/team/notes/{noteId}', methods: ['PUT'])]
    #[ApiResponses([NoteResponse::class])]
    #[Throttled]
    public function updateTeamNoteAction(#[Owned] #[Documented] object $note): NoteResponse
    {
        throw new \LogicException('Fixture only.');
    }

    /** Lists the gate's refusal itself, which it is answered with once. */
    #[Route('/team/notes/{noteId}', methods: ['DELETE'])]
    #[ApiResponses([NoteResponse::class, RefusedResponse::class])]
    public function deleteTeamNoteAction(): NoteResponse
    {
        throw new \LogicException('Fixture only.');
    }
}
