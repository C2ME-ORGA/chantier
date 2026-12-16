<?php

namespace App\Domains\Documents\Actions\Concerns;

use Illuminate\Validation\ValidationException;

/**
 * Server-side input guards shared by document category actions.
 */
trait ValidatesDocumentCategoryInput
{
    protected function categoryName(mixed $value): string
    {
        if (! is_string($value) || trim($value) === '') {
            throw ValidationException::withMessages([
                'name' => 'Le libellé de la catégorie documentaire est obligatoire.',
            ]);
        }

        $name = trim($value);

        if (mb_strlen($name) > 100) {
            throw ValidationException::withMessages([
                'name' => 'Le libellé de la catégorie documentaire ne peut pas dépasser 100 caractères.',
            ]);
        }

        return $name;
    }

    protected function categoryDescription(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw ValidationException::withMessages([
                'description' => 'La description de la catégorie documentaire doit être une chaîne de caractères.',
            ]);
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    protected function categoryBoolean(mixed $value, string $field, bool $default): bool
    {
        if ($value === null) {
            return $default;
        }

        if (is_bool($value)) {
            return $value;
        }

        if ($value === 0 || $value === '0') {
            return false;
        }

        if ($value === 1 || $value === '1') {
            return true;
        }

        if (is_string($value)) {
            $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

            if ($parsed !== null) {
                return $parsed;
            }
        }

        throw ValidationException::withMessages([
            $field => 'La valeur booléenne est invalide.',
        ]);
    }

    protected function categorySortOrder(mixed $value, int $default = 0): int
    {
        if ($value === null) {
            return $default;
        }

        if (is_int($value)) {
            $parsed = $value;
        } elseif (is_float($value) && is_finite($value)) {
            $candidate = filter_var((string) $value, FILTER_VALIDATE_INT);
            $parsed = $candidate === false ? null : (int) $candidate;
        } elseif (is_string($value)) {
            $candidate = filter_var(trim($value), FILTER_VALIDATE_INT);
            $parsed = $candidate === false ? null : (int) $candidate;
        } else {
            $parsed = null;
        }

        if ($parsed === null) {
            throw ValidationException::withMessages([
                'sort_order' => 'L’ordre d’affichage doit être un nombre entier.',
            ]);
        }

        if ($parsed < 0 || $parsed > 4294967295) {
            throw ValidationException::withMessages([
                'sort_order' => 'L’ordre d’affichage doit être un entier positif ou nul.',
            ]);
        }

        return $parsed;
    }
}
