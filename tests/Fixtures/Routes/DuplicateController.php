<?php

declare(strict_types=1);

namespace Tests\Fixtures\Routes;

use OpenApi\Attributes as OA;

class DuplicateController
{
    #[OA\Get(path: '/other')]
    public function show(): void
    {
    }

    #[OA\Get(path: '/explicit', operationId: 'showResource')]
    public function custom(): void
    {
    }
}
