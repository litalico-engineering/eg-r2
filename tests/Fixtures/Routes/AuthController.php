<?php

declare(strict_types=1);

namespace Tests\Fixtures\Routes;

use OpenApi\Attributes as OA;

class AuthController
{
    #[OA\Get(path: '/first', security: [[], ['bearerAuth' => []]])]
    public function first(): void
    {
    }

    #[OA\Get(path: '/last', security: [['bearerAuth' => []], []])]
    public function last(): void
    {
    }

    #[OA\Get(path: '/required', security: [['bearerAuth' => []]])]
    public function required(): void
    {
    }
}
