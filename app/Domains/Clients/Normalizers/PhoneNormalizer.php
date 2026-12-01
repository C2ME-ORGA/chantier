<?php

namespace App\\Domains\\Clients\\Normalizers;

final class PhoneNormalizer
{
    public function normalize(string $value): string
    {
        $normalized = preg_replace('/[\\s().-]/u', '', trim($value));

        if (! is_string($normalized)) {
            return '';
        }

        if (str_starts_with($normalized, '00')) {
            return '+'.substr($normalized, 2);
        }

        if (preg_match('/^0[1-9]\\d{8}$/D', $normalized) === 1) {
            return '+33'.substr($normalized, 1);
        }

        return $normalized;
    }
}
