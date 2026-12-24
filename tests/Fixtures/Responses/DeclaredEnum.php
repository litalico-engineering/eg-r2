<?php

declare(strict_types=1);

namespace Tests\Fixtures\Responses;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'StrEnumSchema', type: 'string')]
enum DeclaredEnum: string
{
    case Active = 'active';
}
