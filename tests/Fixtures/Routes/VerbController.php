<?php

declare(strict_types=1);

namespace Tests\Fixtures\Routes;

use OpenApi\Attributes as OA;

class VerbController
{
    #[OA\Get(path: '/implicit')]
    public function implicit(): void
    {
    }

    #[OA\Head(path: '/a')]
    public function headA(): void
    {
    }

    #[OA\Get(path: '/a')]
    public function getA(): void
    {
    }

    #[OA\Get(path: '/b')]
    public function getB(): void
    {
    }

    #[OA\Head(path: '/b')]
    public function headB(): void
    {
    }

    #[OA\Trace(path: '/a')]
    public function trace(): void
    {
    }
}
