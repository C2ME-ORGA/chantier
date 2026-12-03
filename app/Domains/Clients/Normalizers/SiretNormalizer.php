<?php

namespace App\Domains\Clients\Normalizers;

use InvalidArgumentException;

final class SiretNormalizer
{
    public function normalize(string $value): string
    {
        $normalized = preg_replace('/[\s.\-]/u', '', trim($value));

        if (! is_string($normalized) || preg_match('/^\d+$/D', $normalized) !== 1) {
            throw new InvalidArgumentException('Le SIRET doit contenir uniquement des chiffres et des séparateurs autorisés.');
        }

        return $normalized;
    }
}
