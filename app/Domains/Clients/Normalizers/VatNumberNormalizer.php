<?php

namespace App\Domains\Clients\Normalizers;

use InvalidArgumentException;

final class VatNumberNormalizer
{
    public function normalize(string $value): string
    {
        $normalized = strtoupper(trim($value));
        $normalized = preg_replace('/[\s.\-]/u', '', $normalized);

        if (! is_string($normalized) || preg_match('/^[A-Z]{2}[A-Z0-9]+$/D', $normalized) !== 1) {
            throw new InvalidArgumentException('Le numéro de TVA doit commencer par un code pays à deux lettres et contenir uniquement des caractères alphanumériques.');
        }

        return $normalized;
    }
}
