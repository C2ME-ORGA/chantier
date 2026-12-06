<?php

namespace App\Domains\Clients\Normalizers;

use App\Domains\Clients\Normalizers\Concerns\NormalizesComparisonText;

final class AddressNormalizer
{
    use NormalizesComparisonText;

    public function normalizeLine(string $value): string
    {
        return $this->normalizeComparisonText($value);
    }

    public function normalizePostalCode(?string $value): ?string
    {
        $value = $this->trimmedOrNull($value);

        if ($value === null) {
            return null;
        }

        $normalized = mb_strtoupper($value, 'UTF-8');
        $normalized = preg_replace('/[^\p{L}\p{N}]+/u', '', $normalized) ?? '';

        return $normalized === '' ? null : $normalized;
    }

    public function normalizeCity(?string $value): ?string
    {
        $value = $this->trimmedOrNull($value);

        return $value === null ? null : $this->normalizeComparisonText($value);
    }

    public function normalizeCountry(?string $value): ?string
    {
        $value = $this->trimmedOrNull($value);

        return $value === null ? null : $this->normalizeComparisonText($value);
    }

    public function normalizeCountryCode(?string $value): ?string
    {
        $value = $this->trimmedOrNull($value);

        if ($value === null) {
            return null;
        }

        $normalized = mb_strtoupper($value, 'UTF-8');
        $normalized = preg_replace('/[^\p{L}\p{N}]+/u', '', $normalized) ?? '';

        return $normalized === '' ? null : $normalized;
    }
}
