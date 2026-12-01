<?php

namespace App\Domains\Clients\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

final class EmailRule implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            $fail('L’adresse e-mail est invalide.');
        }
    }
}
