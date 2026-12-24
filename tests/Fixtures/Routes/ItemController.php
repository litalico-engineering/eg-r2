<?php

declare(strict_types=1);

namespace Tests\Fixtures\Routes;

use OpenApi\Attributes as OA;

class ItemController
{
    #[OA\Get(path: '/items/{shop}/{item}/{color}', x: ['OptionalPathParameter' => true])]
    public function show(string $shop, ?string $item = null, ?string $color = null): string
    {
        return implode(':', [$shop, $item, $color]);
    }

    #[OA\Get(path: '/archive/{year}/summary', x: ['OptionalPathParameter' => true])]
    public function summary(?string $year = null): void
    {
    }
}
