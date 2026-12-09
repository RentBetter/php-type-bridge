<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\Fixture\ImpliedResponseFixtures\Notes\Attribute;

use Attribute;
use PTGS\TypeBridge\Contract\ImpliesResponses;
use PTGS\TypeBridge\Tests\Fixture\ImpliedResponseFixtures\Notes\Response\SlowDownResponse;

/**
 * An action held to a rate, which answers a caller over it before it runs.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final readonly class Throttled implements ImpliesResponses
{
    public function impliedResponses(): array
    {
        return [SlowDownResponse::class];
    }
}
