<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\Fixture\ImpliedResponseFixtures\Notes\Response;

use PTGS\TypeBridge\Contract\ThrowableApiResponse;
use PTGS\TypeBridge\Status\HttpBadRequest;

final class TeamRequiredResponse extends ThrowableApiResponse implements HttpBadRequest
{
    /**
     * @param list<string> $teams
     */
    public function __construct(
        public readonly array $teams,
    ) {
        parent::__construct('Say which team.');
    }
}
