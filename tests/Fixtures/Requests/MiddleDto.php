<?php

declare(strict_types=1);

namespace Tests\Fixtures\Requests;

use OpenApi\Attributes\Parameter;
use OpenApi\Attributes\Schema;

#[Schema(required: ['inner'])]
final class MiddleDto
{
    #[Parameter(name: 'inner')]
    public ?InnerRequest $child = null;

    public bool $admin = false;
}
