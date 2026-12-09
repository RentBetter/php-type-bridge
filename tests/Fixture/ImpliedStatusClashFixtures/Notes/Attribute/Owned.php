<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\Fixture\ImpliedStatusClashFixtures\Notes\Attribute;

use Attribute;
use PTGS\TypeBridge\Contract\ImpliesResponses;
use PTGS\TypeBridge\Tests\Fixture\ImpliedStatusClashFixtures\Notes\Response\RefusedResponse;

#[Attribute(Attribute::TARGET_PARAMETER)]
final readonly class Owned implements ImpliesResponses
{
    public function impliedResponses(): array
    {
        return [RefusedResponse::class];
    }
}
