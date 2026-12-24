<?php

declare(strict_types=1);

namespace Tests\Fixtures\Responses;

use OpenApi\Attributes as OA;

#[OA\Schema(type: 'string', writeOnly: true)]
class Secret
{
}
