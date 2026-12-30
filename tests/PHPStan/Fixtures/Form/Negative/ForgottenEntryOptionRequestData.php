<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\PHPStan\Fixtures\Form\Negative;

use PTGS\TypeBridge\Tests\PHPStan\Fixtures\Form\Positive\LimitedTitleRequestData;

/**
 * @phpstan-import-type _self from LimitedTitleRequestData as LimitedTitle
 *
 * @phpstan-type _self = array{
 *     titles: list<LimitedTitle>,
 * }
 */
final class ForgottenEntryOptionRequestData
{
    /** @var list<LimitedTitleRequestData> */
    public array $titles = [];
}
