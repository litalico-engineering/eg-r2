<?php

declare(strict_types=1);

namespace Tests\Fixtures\DiscoveryExtra;

use OpenApi\Attributes as OA;

class OtherController
{
    #[OA\Get(path: '/other')]
    public function other(): void
    {
    }
}
