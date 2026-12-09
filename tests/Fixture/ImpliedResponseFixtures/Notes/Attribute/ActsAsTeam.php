<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\Fixture\ImpliedResponseFixtures\Notes\Attribute;

use Attribute;
use PTGS\TypeBridge\Contract\ImpliesResponses;
use PTGS\TypeBridge\Tests\Fixture\ImpliedResponseFixtures\Notes\Response\RefusedResponse;
use PTGS\TypeBridge\Tests\Fixture\ImpliedResponseFixtures\Notes\Response\TeamRequiredResponse;

/**
 * A gate on a whole controller that answers before any action runs: a call naming no team is asked
 * which, and one naming another's is refused. Gated off, it answers nothing.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class ActsAsTeam implements ImpliesResponses
{
    public function __construct(
        public bool $gated = true,
    ) {}

    public function impliedResponses(): array
    {
        return $this->gated ? [TeamRequiredResponse::class, RefusedResponse::class] : [];
    }
}
