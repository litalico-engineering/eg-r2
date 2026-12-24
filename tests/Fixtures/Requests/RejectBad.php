<?php

declare(strict_types=1);

namespace Tests\Fixtures\Requests;

use Closure;
use Illuminate\Contracts\Validation\InvokableRule;

final class RejectBad implements InvokableRule
{
    public function __invoke($attribute, $value, Closure $fail): void
    {
        if ($value === 'bad') {
            $fail('Rejected.');
        }
    }
}
