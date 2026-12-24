<?php

declare(strict_types=1);

namespace Tests\Fixtures\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Litalico\EgR2\Http\Requests\RequestRuleGeneratorTrait;
use OpenApi\Attributes\Property;
use OpenApi\Attributes\Schema;

#[Schema(required: ['base'])]
abstract class RequiredBaseRequest extends FormRequest
{
    use RequestRuleGeneratorTrait;
    use RequiredFields;

    #[Property(type: 'string')]
    public string $base;
}
