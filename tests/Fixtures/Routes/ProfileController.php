<?php

declare(strict_types=1);

namespace Tests\Fixtures\Routes;

use OpenApi\Attributes as OA;

class ProfileController
{
    #[OA\Get(path: '/resources/me')]
    public function profile(): string
    {
        return 'me';
    }

    #[OA\Get(path: '/users/{id}')]
    public function user(string $id): string
    {
        return $id;
    }

    #[OA\Get(path: '/users/current')]
    public function current(): string
    {
        return 'current user';
    }
}
