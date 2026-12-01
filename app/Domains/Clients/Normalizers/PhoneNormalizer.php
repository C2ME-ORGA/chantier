<?php

namespace App\Domains\Clients\Normalizers;

final class PhoneNormalizer
{
    public function normalize(string $value): string
    {
        $value = trim($value);

        if (str_starts_with($value, '+') || str_starts_with($value, '00')) {
            $value = preg_replace('/\s*\(0\)/', '', $value, 1) ?? $value;
        }

        $normalized = preg_replace('/[\s().-]/u', '', $value);

        if (! is_string($normalized)) {
            return '';
        }

        if (str_starts_with($normalized, '00')) {
            return '+'.substr($normalized, 2);
        }

        if (preg_match('/^0[1-9]\d{8}$/D', $normalized) === 1) {
            return '+33'.substr($normalized, 1);
        }

        return $normalized;
    }
}
