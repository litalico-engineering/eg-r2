<?php

declare(strict_types=1);

namespace Tests\Fixtures\Discovery\Admin\Deep;

use OpenApi\Attributes as OA;

class UsersController
{
    #[OA\Get(path: '/admin/users')]
    public function users(): string
    {
        return 'admin users';
    }

    #[OA\Get(path: '/private')]
    protected function hidden(): void
    {
    }
}
