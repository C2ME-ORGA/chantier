<?php

namespace App\Domains\Clients\Normalizers\Concerns;

/**
 * Shared, deterministic text normalization for duplicate comparison profiles.
 *
 * It never mutates stored values: callers apply it to copies used for matching.
 */
trait NormalizesComparisonText
{
    protected function normalizeComparisonText(string $value): string
    {
        $value = trim($value);

        if ($value === '') {
            return '';
        }

        $value = strtr($value, [
            '&' => ' et ',
            'œ' => 'oe',
            'Œ' => 'OE',
            'æ' => 'ae',
            'Æ' => 'AE',
        ]);

        if (class_exists(\Normalizer::class)) {
            $decomposed = \Normalizer::normalize($value, \Normalizer::FORM_D);

            if (is_string($decomposed)) {
                $value = $decomposed;
            }
        }

        $value = preg_replace('/\p{Mn}+/u', '', $value) ?? $value;
        $value = mb_strtolower($value, 'UTF-8');
        $value = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $value) ?? $value;
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return trim($value);
    }

    protected function trimmedOrNull(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
