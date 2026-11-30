<?php

namespace App\Domains\Clients\Rules;

use App\Domains\Clients\Normalizers\SirenNormalizer;
use App\Domains\Clients\Normalizers\SiretNormalizer;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use InvalidArgumentException;

final class SiretRule implements ValidationRule
{
    public function __construct(private readonly ?string $siren = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            $fail('Le SIRET doit être une chaîne de 14 chiffres.');

            return;
        }

        try {
            $siret = (new SiretNormalizer())->normalize($value);
        } catch (InvalidArgumentException) {
            $fail('Le SIRET contient un format invalide.');

            return;
        }

        if (strlen($siret) !== 14) {
            $fail('Le SIRET doit contenir exactement 14 chiffres.');

            return;
        }

        if (! self::hasValidLuhnChecksum($siret)) {
            $fail('La clé de contrôle du SIRET est invalide.');

            return;
        }

        if ($this->siren !== null) {
            try {
                $siren = (new SirenNormalizer())->normalize($this->siren);
            } catch (InvalidArgumentException) {
                $fail('Le SIREN associé au SIRET est invalide.');

                return;
            }

            if (strlen($siren) !== 9 || substr($siret, 0, 9) !== $siren) {
                $fail('Le SIRET ne correspond pas au SIREN de l’entreprise.');
            }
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
