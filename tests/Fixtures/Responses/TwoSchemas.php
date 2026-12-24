<?php

declare(strict_types=1);

namespace Tests\Fixtures\Responses;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'TwoA', type: 'string', example: 'a')]
#[OA\Schema(schema: 'TwoB', type: 'string', example: 'b')]
class TwoSchemas
{
}
