<?php

declare(strict_types=1);

namespace Tests\Fixtures\Responses;

use OpenApi\Attributes as OA;

#[OA\Schema(properties: [
    new OA\Property(property: 'parent', nullable: true, allOf: [new OA\Schema(ref: self::class)]),
    new OA\Property(property: 'next', oneOf: [new OA\Schema(ref: self::class), new OA\Schema(type: 'null')]),
    new OA\Property(property: 'children', type: 'array', items: new OA\Items(allOf: [new OA\Schema(ref: self::class)])),
])]
class RecursiveResponse
{
}
