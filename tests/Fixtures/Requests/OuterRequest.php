<?php

declare(strict_types=1);

namespace Tests\Fixtures\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Litalico\EgR2\Http\Requests\FormRequestPropertyHandlerTrait;
use Litalico\EgR2\Http\Requests\RequestAttributesGeneratorTrait;
use Litalico\EgR2\Http\Requests\RequestRuleGeneratorTrait;
use OpenApi\Attributes\Property;
use OpenApi\Attributes\Schema;

#[Schema(required: ['details'])]
class OuterRequest extends FormRequest
{
    use FormRequestPropertyHandlerTrait;
    use RequestAttributesGeneratorTrait;
    use RequestRuleGeneratorTrait;

    #[Property(property: 'details', description: 'Details')]
    public MiddleDto $middle;

    public ?MiddleDto $optional = null;
}
