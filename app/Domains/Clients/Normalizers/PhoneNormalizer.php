<?php

namespace App\Domains\Clients\Normalizers;

use InvalidArgumentException;

final class PhoneNormalizer
{
    public function normalize(string $value): string
    {
        $value = trim($value);

        if ($value === '') {
            throw new InvalidArgumentException('Le numéro de téléphone est vide.');
        }

        if (preg_match('/^[+\d\s().\-]+$/uD', $value) !== 1) {
            throw new InvalidArgumentException('Le numéro de téléphone contient des caractères non autorisés.');
        }

        // A parenthesized trunk prefix is omitted in international E.164 notation.
        if (str_starts_with($value, '+') || str_starts_with($value, '00')) {
            $value = preg_replace('/\\s*\\(0\\)/', '', $value, 1) ?? $value;
        }

        $normalized = preg_replace('/[\s().\-]/u', '', $value);

        if (! is_string($normalized)) {
            throw new InvalidArgumentException('Le numéro de téléphone est invalide.');
        }

        if (str_starts_with($normalized, '00')) {
            $normalized = '+'.substr($normalized, 2);
        } elseif (preg_match('/^0[1-9]\d{8}$/D', $normalized) === 1) {
            $normalized = '+33'.substr($normalized, 1);
        } elseif (! str_starts_with($normalized, '+')) {
            throw new InvalidArgumentException('Le numéro doit être français au format national ou international avec indicatif.');
        }

        if (preg_match('/^\+[1-9]\d{1,14}$/D', $normalized) !== 1) {
            throw new InvalidArgumentException('Le numéro de téléphone doit respecter le format international E.164.');
        }

        return $normalized;
    }
}
