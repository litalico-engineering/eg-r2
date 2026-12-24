<?php

declare(strict_types=1);

namespace Tests\Fixtures\Routes;

use OpenApi\Attributes as OA;

class QueryController
{
    #[OA\Query(path: '/q')]
    public function query(): void
    {
    }
}
