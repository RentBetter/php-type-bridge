<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\Fixture\ImpliedUnbuildableFixtures\Notes\Controller;

use PTGS\TypeBridge\Attribute\ApiResponses;
use PTGS\TypeBridge\Tests\Fixture\ImpliedUnbuildableFixtures\Notes\Attribute\Owned;
use PTGS\TypeBridge\Tests\Fixture\ImpliedUnbuildableFixtures\Notes\Response\NoteResponse;
use Symfony\Component\Routing\Attribute\Route;

final class NoteController
{
    /** Carries a parameter's attribute on the method. */
    #[Route('/notes/{noteId}', methods: ['GET'])]
    #[ApiResponses([NoteResponse::class])]
    #[Owned]
    public function showNoteAction(): NoteResponse
    {
        throw new \LogicException('Fixture only.');
    }
}
