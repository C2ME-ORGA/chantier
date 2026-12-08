<?php

namespace App\Domains\Clients\Normalizers;

final class WebsiteNormalizer
{
    public function normalize(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);

        if ($value === '') {
            return null;
        }

        $value = mb_strtolower($value, 'UTF-8');
        $value = preg_replace('#^https?://#', '', $value) ?? $value;
        $value = preg_replace('#^www\.#', '', $value) ?? $value;
        $value = rtrim($value, '/');

        if ($value === '' || preg_match('/\s/u', $value) === 1) {
            return null;
        }

        return $value;
    }
}
