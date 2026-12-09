<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\Fixture\ImpliedResponseFixtures\Notes\Response;

use PTGS\TypeBridge\Contract\ThrowableApiResponse;
use PTGS\TypeBridge\Status\HttpConflict;

final class SlowDownResponse extends ThrowableApiResponse implements HttpConflict
{
    /** @var string */
    public $message;
}
