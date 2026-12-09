<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\Fixture\ImpliedTwiceStatusClashFixtures\Notes\Response;

use PTGS\TypeBridge\Contract\ThrowableApiResponse;
use PTGS\TypeBridge\Status\HttpForbidden;

final class NotYoursResponse extends ThrowableApiResponse implements HttpForbidden
{
    /** @var string */
    public $message;
}
