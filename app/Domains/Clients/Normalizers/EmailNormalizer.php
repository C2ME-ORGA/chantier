<?php

namespace App\Domains\Clients\Normalizers;

use InvalidArgumentException;

final class EmailNormalizer
{
    public function normalize(string $value): string
    {
        $normalized = mb_strtolower(trim($value));

        if (filter_var($normalized, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('L’adresse e-mail est invalide.');
        }

        return $normalized;
    }
}
