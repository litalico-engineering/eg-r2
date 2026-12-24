<?php

declare(strict_types=1);

namespace Tests\Fixtures\Discovery;

use OpenApi\Attributes as OA;

class PublicController
{
    #[OA\Get(path: '/public')]
    public function listing(): string
    {
        return 'public';
    }
}
