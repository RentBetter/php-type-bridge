<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\Fixture\ImpliedTwiceStatusClashFixtures\Notes\Attribute;

use Attribute;
use PTGS\TypeBridge\Contract\ImpliesResponses;
use PTGS\TypeBridge\Tests\Fixture\ImpliedTwiceStatusClashFixtures\Notes\Response\NotYoursResponse;

/**
 * A gate refusing with a 403 of its own.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final readonly class Gated implements ImpliesResponses
{
    public function impliedResponses(): array
    {
        return [NotYoursResponse::class];
    }
}
