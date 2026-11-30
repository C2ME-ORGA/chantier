<?php

namespace App\Domains\Clients\Rules;

use App\Domains\Clients\Normalizers\SirenNormalizer;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use InvalidArgumentException;

final class SirenRule implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            $fail('Le SIREN doit être une chaîne de 9 chiffres.');

            return;
        }

        try {
            $siren = (new SirenNormalizer())->normalize($value);
        } catch (InvalidArgumentException) {
            $fail('Le SIREN contient un format invalide.');

            return;
        }

        if (strlen($siren) !== 9) {
            $fail('Le SIREN doit contenir exactement 9 chiffres.');

            return;
        }

        if (! self::hasValidLuhnChecksum($siren)) {
            $fail('La clé de contrôle du SIREN est invalide.');
        }
    }

    private static function hasValidLuhnChecksum(string $value): bool
    {
        $sum = 0;

        for ($index = strlen($value) - 2; $index >= 0; $index -= 2) {
            $digit = (int) $value[$index] * 2;
            $sum += $digit > 9 ? $digit - 9 : $digit;
        }

        for ($index = strlen($value) - 1; $index >= 0; $index -= 2) {
            $sum += (int) $value[$index];
        }

        return $sum % 10 === 0;
    }
}
