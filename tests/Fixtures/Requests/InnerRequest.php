<?php

declare(strict_types=1);

namespace Tests\Fixtures\Requests;

use Illuminate\Foundation\Http\FormRequest;
use OpenApi\Attributes\Parameter;
use OpenApi\Attributes\Property;
use OpenApi\Attributes\Schema;

#[Schema]
final class InnerRequest extends FormRequest
{
    #[Parameter(name: 'item_code', required: true), Schema(description: 'Item code', type: 'string', maxLength: 3)]
    public string $code;

    public bool $admin = false;

    #[Property(type: 'object', properties: [new Property(property: 'city', type: 'string')])]
    public array $address;
}
