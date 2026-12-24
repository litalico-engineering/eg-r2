<?php

declare(strict_types=1);

namespace Litalico\EgR2\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Fluent;
use Illuminate\Validation\ConditionalRules;
use Illuminate\Validation\Rule;
use function in_array;

final class TextBoolean implements ValidationRule
{
    public static function forField(string $field): ConditionalRules
    {
        // Laravel converts dependent rule parameters only when it sees the literal boolean rule.
        return Rule::when(
            static fn (Fluent $data): bool => in_array($data->get($field), ['0', '1', 0, 1], true),
            'boolean',
            [new self()],
        );
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (!in_array($value, [true, false, 1, 0, '1', '0', 'true', 'false'], true)) {
            $fail('validation.boolean')->translate();
        }
    }
}
