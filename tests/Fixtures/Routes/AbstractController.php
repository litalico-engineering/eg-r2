<?php

declare(strict_types=1);

namespace Tests\Fixtures\Routes;

use OpenApi\Attributes as OA;

abstract class AbstractController
{
    #[OA\Get(path: '/inherited')]
    public function inherited(): string
    {
        return static::class;
    }
}
