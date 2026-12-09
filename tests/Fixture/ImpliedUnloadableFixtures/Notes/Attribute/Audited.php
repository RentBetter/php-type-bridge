<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\Fixture\ImpliedUnloadableFixtures\Notes\Attribute;

use Attribute;

/**
 * An attribute whose declaration needs a require-dev class: loading it throws.
 */
#[Attribute(Attribute::TARGET_ALL)]
final class Audited extends NotInstalledBase
{
}
