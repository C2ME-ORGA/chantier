<?php

namespace App\Domains\Clients\Services;

use App\Domains\Clients\Data\ClientCustomFieldType;
use App\Domains\Clients\Models\ClientCustomFieldDefinition;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Validation\ValidationException;

/**
 * Normalizes and validates a raw custom field value against its definition.
 *
 * Absence is represented by null: null, an empty string and a whitespace-only
 * string are absent. Zero and false stay valid values. The returned column is
 * the single typed column matching the definition type.
 */
final class ClientCustomFieldValueNormalizer
{
    /**
     * @return array{column: string, value: int|string|bool}|null
     */
    public function normalize(
        ClientCustomFieldDefinition $definition,
        mixed $value,
        ?string $currentSelectValue = null,
    ): ?array {
        if ($this->isAbsent($value)) {
            return null;
        }

        $column = $definition->type->valueColumn();

        return match ($definition->type) {
            ClientCustomFieldType::Text,
            ClientCustomFieldType::LongText => [
                'column' => $column,
                'value' => $this->normalizeText($definition, $value),
            ],
            ClientCustomFieldType::Integer => [
                'column' => $column,
                'value' => $this->normalizeInteger($definition, $value),
            ],
            ClientCustomFieldType::Decimal => [
                'column' => $column,
                'value' => $this->normalizeDecimal($definition, $value),
            ],
            ClientCustomFieldType::Date => [
                'column' => $column,
                'value' => $this->normalizeDate($definition, $value),
            ],
            ClientCustomFieldType::Boolean => [
                'column' => $column,
                'value' => $this->normalizeBoolean($definition, $value),
            ],
            ClientCustomFieldType::Select => [
                'column' => $column,
                'value' => $this->normalizeSelect($definition, $value, $currentSelectValue),
            ],
            ClientCustomFieldType::Url => [
                'column' => $column,
                'value' => $this->normalizeUrl($definition, $value),
            ],
        };
    }

    private function isAbsent(mixed $value): bool
    {
        if ($value === null) {
            return true;
        }

        return is_string($value) && trim($value) === '';
    }

    private function normalizeText(ClientCustomFieldDefinition $definition, mixed $value): string
    {
        if (! is_string($value)) {
            $this->reject($definition, 'La valeur doit être une chaîne de caractères.');
        }

        return trim($value);
    }

    private function normalizeInteger(ClientCustomFieldDefinition $definition, mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) || is_float($value)) {
            $normalized = filter_var(trim((string) $value), FILTER_VALIDATE_INT);

            if ($normalized !== false) {
                return $normalized;
            }
        }

        $this->reject($definition, 'La valeur doit être un nombre entier.');
    }

    private function normalizeDecimal(ClientCustomFieldDefinition $definition, mixed $value): string
    {
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }

        if (! is_string($value)) {
            $this->reject($definition, 'La valeur doit être un nombre décimal.');
        }

        $value = trim($value);

        if (preg_match('/^-?\d{1,14}(?:\.\d{1,4})?$/', $value) !== 1) {
            $this->reject($definition, 'La valeur doit être un nombre décimal de 18 chiffres maximum, dont 4 décimales.');
        }

        $negative = str_starts_with($value, '-');
        $unsigned = ltrim($value, '-');
        $parts = explode('.', $unsigned, 2);
        $integerPart = ltrim($parts[0], '0');
        $integerPart = $integerPart === '' ? '0' : $integerPart;
        $decimalPart = str_pad($parts[1] ?? '', 4, '0');
        $decimalPart = substr($decimalPart, 0, 4);
        $result = $integerPart.'.'.$decimalPart;

        if ($negative && $integerPart === '0' && trim($decimalPart, '0') === '') {
            return $result;
        }

        return $negative ? '-'.$result : $result;
    }

    private function normalizeDate(ClientCustomFieldDefinition $definition, mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        if (! is_string($value)) {
            $this->reject($definition, 'La valeur doit être une date au format AAAA-MM-JJ.');
        }

        $value = trim($value);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        if (! $date instanceof DateTimeImmutable || $date->format('Y-m-d') !== $value) {
            $this->reject($definition, 'La valeur doit être une date valide au format AAAA-MM-JJ.');
        }

        return $value;
    }

    private function normalizeBoolean(ClientCustomFieldDefinition $definition, mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) && ($value === 0 || $value === 1)) {
            return $value === 1;
        }

        if (is_string($value)) {
            $normalized = filter_var(trim($value), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

            if ($normalized !== null) {
                return $normalized;
            }
        }

        $this->reject($definition, 'La valeur doit être un booléen.');
    }

    private function normalizeSelect(
        ClientCustomFieldDefinition $definition,
        mixed $value,
        ?string $currentSelectValue,
    ): string {
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }

        if (! is_string($value)) {
            $this->reject($definition, 'La valeur doit être l’une des options proposées.');
        }

        $value = trim($value);

        foreach ($definition->optionList() as $option) {
            if ($option->value !== $value) {
                continue;
            }

            if (! $option->isActive && $currentSelectValue !== $value) {
                $this->reject($definition, 'L’option sélectionnée est désactivée.');
            }

            return $value;
        }

        $this->reject($definition, 'L’option sélectionnée n’existe pas pour ce champ.');
    }

    private function normalizeUrl(ClientCustomFieldDefinition $definition, mixed $value): string
    {
        if (! is_string($value)) {
            $this->reject($definition, 'La valeur doit être une URL valide.');
        }

        $value = trim($value);

        if (filter_var($value, FILTER_VALIDATE_URL) === false) {
            $this->reject($definition, 'La valeur doit être une URL valide.');
        }

        $scheme = parse_url($value, PHP_URL_SCHEME);
        $host = parse_url($value, PHP_URL_HOST);

        if (! is_string($scheme) || ! in_array(mb_strtolower($scheme), ['http', 'https'], true) || ! is_string($host) || $host === '') {
            $this->reject($definition, 'La valeur doit être une URL HTTP ou HTTPS valide.');
        }

        return $value;
    }

    private function reject(ClientCustomFieldDefinition $definition, string $message): never
    {
        throw ValidationException::withMessages([
            'custom_fields.'.$definition->code => $message,
        ]);
    }
}
