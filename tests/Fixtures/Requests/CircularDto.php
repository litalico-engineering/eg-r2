<?php

declare(strict_types=1);

namespace Tests\Fixtures\Requests;

use OpenApi\Attributes\Schema;

#[Schema]
final class CircularDto
{
    public self $next;
}
