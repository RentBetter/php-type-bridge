<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\Fixture\ListedStatusClashFixtures\Notes\Controller;

use PTGS\TypeBridge\Attribute\ApiResponses;
use PTGS\TypeBridge\Tests\Fixture\ListedStatusClashFixtures\Notes\Response\NoteResponse;
use PTGS\TypeBridge\Tests\Fixture\ListedStatusClashFixtures\Notes\Response\NotYoursResponse;
use PTGS\TypeBridge\Tests\Fixture\ListedStatusClashFixtures\Notes\Response\RefusedResponse;
use Symfony\Component\Routing\Attribute\Route;

final class NoteController
{
    /** Lists two 403s. */
    #[Route('/notes/{noteId}', methods: ['GET'])]
    #[ApiResponses([NoteResponse::class, RefusedResponse::class, NotYoursResponse::class])]
    public function showNoteAction(): NoteResponse
    {
        throw new \LogicException('Fixture only.');
    }
}
