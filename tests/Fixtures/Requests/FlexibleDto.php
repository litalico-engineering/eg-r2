<?php

declare(strict_types=1);

namespace Tests\Fixtures\Requests;

use OpenApi\Attributes\Property;
use OpenApi\Attributes\Schema;

#[Schema]
final class FlexibleDto
{
    #[Property(type: 'string')]
    public ?string $name = null;

    #[Property(type: 'integer')]
    public mixed $id;
}
