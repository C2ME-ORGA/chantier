<?php

namespace App\Domains\Clients\Actions\Concerns;

use App\Domains\Clients\Data\ClientCustomFieldScope;
use App\Domains\Clients\Data\ClientCustomFieldType;
use Illuminate\Validation\ValidationException;

/**
 * Server-side input guards shared by custom field definition actions.
 *
 * These helpers validate business input; transport-level format validation
 * remains the responsibility of the calling interface.
 */
trait ValidatesClientCustomFieldInput
{
    protected function customFieldLabel(mixed $value): string
    {
        if (! is_string($value) || trim($value) === '') {
            throw ValidationException::withMessages([
                'label' => 'Le libellé du champ personnalisé est obligatoire.',
            ]);
        }

        $label = trim($value);

        if (mb_strlen($label) > 150) {
            throw ValidationException::withMessages([
                'label' => 'Le libellé du champ personnalisé ne peut pas dépasser 150 caractères.',
            ]);
        }

        return $label;
    }

    protected function customFieldType(mixed $value): ClientCustomFieldType
    {
        if ($value instanceof ClientCustomFieldType) {
            return $value;
        }

        if (is_string($value)) {
            $type = ClientCustomFieldType::tryFrom($value);

            if ($type instanceof ClientCustomFieldType) {
                return $type;
            }
        }

        throw ValidationException::withMessages([
            'type' => 'Le type du champ personnalisé est invalide.',
        ]);
    }

    protected function customFieldScope(mixed $value): ClientCustomFieldScope
    {
        if ($value === null) {
            return ClientCustomFieldScope::All;
        }

        if ($value instanceof ClientCustomFieldScope) {
            return $value;
        }

        if (is_string($value)) {
            $scope = ClientCustomFieldScope::tryFrom($value);

            if ($scope instanceof ClientCustomFieldScope) {
                return $scope;
            }
        }

        throw ValidationException::withMessages([
            'scope' => 'Le périmètre du champ personnalisé est invalide.',
        ]);
    }

    protected function customFieldStringOrNull(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    protected function customFieldBoolean(mixed $value, string $field, bool $default): bool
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

    protected function customFieldInteger(mixed $value, string $field, int $default): int
    {
        if ($value === null) {
            return $default;
        }

        if (is_int($value)) {
            return $value;
        }

        if (is_float($value) && is_finite($value)) {
            $parsed = filter_var((string) $value, FILTER_VALIDATE_INT);

            if ($parsed !== false) {
                return $parsed;
            }
        }

        if (is_string($value)) {
            $parsed = filter_var(trim($value), FILTER_VALIDATE_INT);

            if ($parsed !== false) {
                return $parsed;
            }
        }

        throw ValidationException::withMessages([
            $field => 'La valeur doit être un nombre entier.',
        ]);
    }
}
