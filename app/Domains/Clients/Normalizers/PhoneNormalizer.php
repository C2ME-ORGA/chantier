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
