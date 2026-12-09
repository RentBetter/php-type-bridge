<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\Fixture\ImpliedUnloadableFixtures\Notes\Controller;

use PTGS\TypeBridge\Attribute\ApiResponses;
use PTGS\TypeBridge\Tests\Fixture\ImpliedUnloadableFixtures\Notes\Attribute\Audited;
use PTGS\TypeBridge\Tests\Fixture\ImpliedUnloadableFixtures\Notes\Response\NoteResponse;
use Symfony\Component\Routing\Attribute\Route;

final class NoteController
{
    /** A parameter carries an attribute this install can't load. */
    #[Route('/notes/{noteId}', methods: ['GET'])]
    #[ApiResponses([NoteResponse::class])]
    public function showNoteAction(#[Audited] object $note): NoteResponse
    {
        throw new \LogicException('Fixture only.');
    }
}
