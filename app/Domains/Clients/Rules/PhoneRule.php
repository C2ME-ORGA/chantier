<?php

namespace App\Domains\Clients\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

final class PhoneRule implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || preg_match('/^\+[1-9]\d{1,14}$/D', $value) !== 1) {
            $fail('Le numéro de téléphone doit respecter le format international E.164.');
        }
    }
}
