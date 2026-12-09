<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\Fixture\ImpliedUnbuildableFixtures\Notes\Attribute;

use Attribute;
use PTGS\TypeBridge\Contract\ImpliesResponses;
use PTGS\TypeBridge\Tests\Fixture\ImpliedUnbuildableFixtures\Notes\Response\RefusedResponse;

/**
 * A record the caller is refused when it isn't theirs: an attribute for a parameter only.
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
final readonly class Owned implements ImpliesResponses
{
    public function impliedResponses(): array
    {
        return [RefusedResponse::class];
    }
}
