<?php

declare(strict_types=1);

namespace Tests\Fixtures\Routes;

use OpenApi\Attributes as OA;

class ParentController extends AbstractController
{
    #[OA\Get(path: '/parent')]
    public function fromParent(): string
    {
        return static::class;
    }
}
