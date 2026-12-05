<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\Fixture\HeaderMcpFixtures\Notes\Controller;

use PTGS\TypeBridge\Attribute\ApiResponses;
use PTGS\TypeBridge\Attribute\McpEffect;
use PTGS\TypeBridge\Attribute\McpTool;
use PTGS\TypeBridge\Tests\Fixture\HeaderMcpFixtures\Common\Entity\Account;
use PTGS\TypeBridge\Tests\Fixture\HeaderMcpFixtures\Common\Entity\TeamAccount;
use PTGS\TypeBridge\Tests\Fixture\HeaderMcpFixtures\Notes\Response\NotesResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * One tool per way a method takes the record the application reads from a header — needing it,
 * doing without it, taking a narrower class of it, not taking it — on a customer path and a staff
 * one, so the same controller proves both the header arguments and the audiences.
 */
final class NoteController
{
    /**
     * Show one of an account's notes.
     */
    #[Route('/notes/{noteId}', methods: ['GET'])]
    #[ApiResponses([NotesResponse::class])]
    #[McpTool(effect: McpEffect::ReadOnly, openWorld: false)]
    public function showNote(Account $account, string $noteId): NotesResponse
    {
        throw new \LogicException('Fixture only.');
    }

    /**
     * List the notes, an account's when one is named.
     */
    #[Route('/notes', methods: ['GET'])]
    #[ApiResponses([NotesResponse::class])]
    #[McpTool(effect: McpEffect::ReadOnly, openWorld: false)]
    public function listNotes(?Account $account = null): NotesResponse
    {
        throw new \LogicException('Fixture only.');
    }

    /**
     * List a team's notes.
     */
    #[Route('/teams/notes', methods: ['GET'])]
    #[ApiResponses([NotesResponse::class])]
    #[McpTool(effect: McpEffect::ReadOnly, openWorld: false)]
    public function listTeamNotes(TeamAccount $team): NotesResponse
    {
        throw new \LogicException('Fixture only.');
    }

    /**
     * List every account's notes, for staff.
     */
    #[Route('/admin/notes', methods: ['GET'])]
    #[ApiResponses([NotesResponse::class])]
    #[McpTool(effect: McpEffect::ReadOnly, openWorld: false)]
    public function listAdminNotes(): NotesResponse
    {
        throw new \LogicException('Fixture only.');
    }
}
