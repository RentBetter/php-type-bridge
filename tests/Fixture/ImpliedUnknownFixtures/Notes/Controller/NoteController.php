<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\Fixture\ImpliedUnknownFixtures\Notes\Controller;

use PTGS\TypeBridge\Attribute\ApiResponses;
use PTGS\TypeBridge\Tests\Fixture\ImpliedResponseFixtures\Notes\Attribute\Owned;
use PTGS\TypeBridge\Tests\Fixture\ImpliedUnknownFixtures\Notes\Response\NoteResponse;
use Symfony\Component\Routing\Attribute\Route;

final class NoteController
{
    /** The record's refusal is a response class outside the source directory, so none is collected for it. */
    #[Route('/notes/{noteId}', methods: ['GET'])]
    #[ApiResponses([NoteResponse::class])]
    public function showNoteAction(#[Owned] object $note): NoteResponse
    {
        throw new \LogicException('Fixture only.');
    }
}
