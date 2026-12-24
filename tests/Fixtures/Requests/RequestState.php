<?php

declare(strict_types=1);

namespace Tests\Fixtures\Requests;

use OpenApi\Attributes\Schema;

#[Schema]
enum RequestState: string
{
    case Ready = 'ready';
}
