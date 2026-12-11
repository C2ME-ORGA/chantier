<?php

namespace App\Domains\Clients\Services;

use App\Domains\Clients\Data\ClientCustomFieldType;
use App\Domains\Clients\Models\ClientCustomFieldDefinition;
use App\Domains\Clients\Models\ClientCustomFieldValue;
use DateTimeInterface;

/**
 * Canonical comparison and human-readable presentation of custom field values.
 *
 * Comparison never casts decimals or booleans through a lossy common format:
 * decimal values stay strings (their database scale is preserved), null stays
 * distinct from `false` and `0`, and select values are compared by technical
 * value while being displayed with their stored option label.
 */
final class ClientCustomFieldValueFormatter
{
    public function canonical(
        ClientCustomFieldDefinition $definition,
        ?ClientCustomFieldValue $value,
    ): ?string {
        if (! $value instanceof ClientCustomFieldValue) {
            return null;
        }

        return $this->canonicalRaw(
            $definition,
            $value->getAttribute($definition->type->valueColumn()),
        );
    }

    public function canonicalRaw(ClientCustomFieldDefinition $definition, mixed $rawValue): ?string
    {
        if ($rawValue === null) {
            return null;
        }

        if (is_string($rawValue) && trim($rawValue) === '') {
            return null;
        }

        return match ($definition->type) {
            ClientCustomFieldType::Text,
            ClientCustomFieldType::LongText,
            ClientCustomFieldType::Select,
            ClientCustomFieldType::Url => (string) $rawValue,
            ClientCustomFieldType::Integer => (string) (int) $rawValue,
            ClientCustomFieldType::Decimal => $this->canonicalDecimal((string) $rawValue),
            ClientCustomFieldType::Date => $rawValue instanceof DateTimeInterface
                ? $rawValue->format('Y-m-d')
                : (string) $rawValue,
            ClientCustomFieldType::Boolean => (bool) $rawValue ? '1' : '0',
        };
    }

    public function display(
        ClientCustomFieldDefinition $definition,
        ?ClientCustomFieldValue $value,
    ): ?string {
        if (! $value instanceof ClientCustomFieldValue) {
            return null;
        }

        return $this->displayRaw(
            $definition,
            $value->getAttribute($definition->type->valueColumn()),
        );
    }

    public function displayRaw(ClientCustomFieldDefinition $definition, mixed $rawValue): ?string
    {
        if ($rawValue === null || (is_string($rawValue) && trim($rawValue) === '')) {
            return null;
        }

        return match ($definition->type) {
            ClientCustomFieldType::Text,
            ClientCustomFieldType::LongText,
            ClientCustomFieldType::Url => (string) $rawValue,
            ClientCustomFieldType::Integer => number_format((int) $rawValue, 0, ',', ' '),
            ClientCustomFieldType::Decimal => $this->formatDecimal((string) $rawValue),
            ClientCustomFieldType::Date => $rawValue instanceof DateTimeInterface
                ? $rawValue->format('d/m/Y')
                : (string) $rawValue,
            ClientCustomFieldType::Boolean => (bool) $rawValue ? 'Oui' : 'Non',
            ClientCustomFieldType::Select => $definition->optionLabel((string) $rawValue) ?? (string) $rawValue,
        };
    }

    private function canonicalDecimal(string $value): string
    {
        $value = trim($value);
        $negative = str_starts_with($value, '-');
        $unsigned = ltrim($value, '-');
        $parts = explode('.', $unsigned, 2);
        $integerDigits = ltrim($parts[0], '0');
        $integerDigits = $integerDigits === '' ? '0' : $integerDigits;
        $decimalPart = substr(str_pad($parts[1] ?? '', 4, '0'), 0, 4);
        $isZero = $integerDigits === '0' && trim($decimalPart, '0') === '';

        return ($negative && ! $isZero ? '-' : '').$integerDigits.'.'.$decimalPart;
    }

    public function formatDecimal(string $value): string
    {
        $value = trim($value);
        $negative = str_starts_with($value, '-');
        $unsigned = ltrim($value, '-');
        $parts = explode('.', $unsigned, 2);
        $integerDigits = ltrim($parts[0], '0');
        $integerDigits = $integerDigits === '' ? '0' : $integerDigits;
        $decimalPart = rtrim(str_pad($parts[1] ?? '', 4, '0'), '0');
        $isZero = $integerDigits === '0' && $decimalPart === '';
        $formattedInteger = strrev(implode(' ', str_split(strrev($integerDigits), 3)));
        $formatted = $formattedInteger.($decimalPart === '' ? '' : ','.$decimalPart);

        if ($negative && ! $isZero) {
            return '-'.$formatted;
        }

        return $formatted;
    }
}
