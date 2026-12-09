<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\Fixture\ImpliedResponseFixtures\Notes\Attribute;

use Attribute;

/**
 * An attribute that implies nothing: read past.
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::TARGET_PARAMETER)]
final readonly class Documented
{
}
