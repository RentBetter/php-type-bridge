<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\Fixture\BrokenAttributeFixtures\Notes;

use PTGS\TypeBridge\Attribute\ApiResponses;
use PTGS\TypeBridge\Tests\Fixture\ImpliedUnloadableFixtures\Notes\Response\NoteResponse;

#[AuditedAttribute]
final class AuditedNoteController
{
    /** Its class, the method and a parameter carry an attribute this install can't load. */
    #[ApiResponses([NoteResponse::class])]
    #[AuditedAttribute]
    public function showNoteAction(#[AuditedAttribute] object $note): void
    {
    }
}
