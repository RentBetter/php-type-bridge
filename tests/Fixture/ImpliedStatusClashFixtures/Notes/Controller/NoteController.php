<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\Fixture\ImpliedStatusClashFixtures\Notes\Controller;

use PTGS\TypeBridge\Attribute\ApiResponses;
use PTGS\TypeBridge\Tests\Fixture\ImpliedStatusClashFixtures\Notes\Attribute\Owned;
use PTGS\TypeBridge\Tests\Fixture\ImpliedStatusClashFixtures\Notes\Response\NoteResponse;
use PTGS\TypeBridge\Tests\Fixture\ImpliedStatusClashFixtures\Notes\Response\NotYoursResponse;
use Symfony\Component\Routing\Attribute\Route;

final class NoteController
{
    /** Lists a 403 of its own, though the record it loads is refused with another. */
    #[Route('/notes/{noteId}', methods: ['GET'])]
    #[ApiResponses([NoteResponse::class, NotYoursResponse::class])]
    public function showNoteAction(#[Owned] object $note): NoteResponse
    {
        throw new \LogicException('Fixture only.');
    }
}
