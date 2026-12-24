<?php

declare(strict_types=1);

namespace Tests\Fixtures\Requests;

use OpenApi\Attributes\Property;
use OpenApi\Attributes\Schema;

#[Schema(required: ['shared'])]
trait RequiredFields
{
    #[Property(type: 'string')]
    public string $shared;
}
