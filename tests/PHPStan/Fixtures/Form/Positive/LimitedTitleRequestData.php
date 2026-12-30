<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\PHPStan\Fixtures\Form\Positive;

/**
 * @phpstan-type _self = array{
 *     title: string,
 * }
 */
final class LimitedTitleRequestData
{
    public ?string $title = null;
}
