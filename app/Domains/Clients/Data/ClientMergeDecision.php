<?php

namespace App\Domains\Clients\Data;

/**
 * Explicit arbitration decision supplied by the caller.
 *
 * A field decision carries the values observed when the plan was prepared so
 * the executor can reject stale or forged decisions. A primary-flag decision
 * carries the identifier of the record that must lose its `is_primary` flag.
 */
final readonly class ClientMergeDecision
{
    public const CHOICE_TARGET = 'target';

    public const CHOICE_SOURCE = 'source';

    public function __construct(
        public string $key,
        public string $value,
        public ?string $expectedTargetValue = null,
        public ?string $expectedSourceValue = null,
    ) {}

    public static function fromArray(mixed $decision): ?self
    {
        if (! is_array($decision)) {
            return null;
        }

        $key = self::nonEmptyString($decision['key'] ?? null);
        $value = $decision['value'] ?? null;

        if ($key === null) {
            return null;
        }

        if (is_int($value)) {
            $value = (string) $value;
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return new self(
            key: $key,
            value: trim($value),
            expectedTargetValue: self::nullableString($decision['expected_target_value'] ?? null),
            expectedSourceValue: self::nullableString($decision['expected_source_value'] ?? null),
        );
    }

    public function isFieldChoice(): bool
    {
        return $this->value === self::CHOICE_TARGET || $this->value === self::CHOICE_SOURCE;
    }

    public function selectedValue(ClientMergeField $field): ?string
    {
        return match ($this->value) {
            self::CHOICE_TARGET => $field->targetValue,
            self::CHOICE_SOURCE => $field->sourceValue,
            default => null,
        };
    }

    private static function nonEmptyString(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }

    private static function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return self::nonEmptyString($value);
    }
}
