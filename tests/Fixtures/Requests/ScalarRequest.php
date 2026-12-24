<?php

declare(strict_types=1);

namespace Tests\Fixtures\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Litalico\EgR2\Http\Requests\FormRequestPropertyHandlerTrait;
use Litalico\EgR2\Http\Requests\RequestRuleGeneratorTrait;
use OpenApi\Attributes\Parameter;
use OpenApi\Attributes\Schema;

final class ScalarRequest extends FormRequest
{
    use RequestRuleGeneratorTrait;
    use FormRequestPropertyHandlerTrait;

    #[Parameter(name: 'page', in: 'query', required: true), Schema(type: 'integer')]
    public int $page;

    #[Parameter(name: 'flag', in: 'query', required: true), Schema(type: 'boolean')]
    public bool $flag;
}
