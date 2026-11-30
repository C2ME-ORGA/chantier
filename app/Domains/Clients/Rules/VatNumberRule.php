<?php

namespace App\Domains\Clients\Rules;

use App\Domains\Clients\Normalizers\VatNumberNormalizer;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use InvalidArgumentException;

final class VatNumberRule implements ValidationRule
{
    private const array COUNTRY_CODES = [
        'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'EL', 'ES',
        'FI', 'FR', 'GB', 'GR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU',
        'LV', 'MC', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK', 'XI',
    ];

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            $fail('Le numéro de TVA doit être une chaîne de caractères.');

            return;
        }

        try {
            $vatNumber = (new VatNumberNormalizer())->normalize($value);
        } catch (InvalidArgumentException) {
            $fail('Le numéro de TVA contient un format invalide.');

            return;
        }

        $countryCode = substr($vatNumber, 0, 2);

        if (! in_array($countryCode, self::COUNTRY_CODES, true)) {
            $fail('Le préfixe du numéro de TVA ne correspond pas à un pays pris en charge.');

            return;
        }

        if ($countryCode === 'FR' && ! self::hasValidFrenchKey($vatNumber)) {
            $fail('La clé du numéro de TVA français est invalide.');
        }
    }

    private static function hasValidFrenchKey(string $vatNumber): bool
    {
        if (preg_match('/^FR\d{11}$/D', $vatNumber) !== 1) {
            return false;
        }

        $siren = (int) substr($vatNumber, 4, 9);
        $expectedKey = (12 + 3 * ($siren % 97)) % 97;

        return (int) substr($vatNumber, 2, 2) === $expectedKey;
    }
}
