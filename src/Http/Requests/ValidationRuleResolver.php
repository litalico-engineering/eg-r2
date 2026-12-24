<?php

declare(strict_types=1);

namespace Litalico\EgR2\Http\Requests;

use Illuminate\Contracts\Validation\InvokableRule;
use Illuminate\Contracts\Validation\Rule;
use Illuminate\Contracts\Validation\ValidationRule;
use Litalico\EgR2\Exceptions\InvalidOpenApiDefinitionException;
use Throwable;

final class ValidationRuleResolver
{
    public static function resolve(string $name): ValidationRule|Rule|InvokableRule|string
    {
        if (str_contains($name, ':') || (!class_exists($name) && !interface_exists($name) && !str_contains($name, '\\'))) {
            return $name;
        }

        if (!is_a($name, ValidationRule::class, true) && !is_a($name, Rule::class, true) && !is_a($name, InvokableRule::class, true)) {
            throw new InvalidOpenApiDefinitionException(["{$name}: Expected a Laravel validation rule class."]);
        }

        try {
            return new $name();
        } catch (Throwable) {
            throw new InvalidOpenApiDefinitionException(["{$name}: Cannot instantiate validation rule without arguments."]);
        }
    }
}
