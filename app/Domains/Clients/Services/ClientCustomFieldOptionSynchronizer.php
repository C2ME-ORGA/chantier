<?php

namespace App\Domains\Clients\Services;

use App\Domains\Clients\Data\ClientCustomFieldOption;
use App\Domains\Clients\Data\ClientCustomFieldType;
use App\Domains\Clients\Models\ClientCustomFieldDefinition;
use Illuminate\Validation\ValidationException;

/**
 * Validates and normalizes the option list of a select custom field.
 *
 * The technical option value is the stable identity stored in client values.
 * Options keep the submitted order, disabled options stay available for
 * existing values, and an option is never physically deleted: an option
 * missing from the submitted configuration is kept with `is_active = false`.
 */
final class ClientCustomFieldOptionSynchronizer
{
    /**
     * @return list<array{value: string, label: string, is_active: bool}>|null
     */
    public function prepare(
        ClientCustomFieldType $type,
        mixed $options,
        ?ClientCustomFieldDefinition $definition = null,
    ): ?array {
        if ($type !== ClientCustomFieldType::Select) {
            if ($options !== null && $options !== []) {
                throw ValidationException::withMessages([
                    'options' => 'Seuls les champs de type liste de choix peuvent posséder des options.',
                ]);
            }

            return null;
        }

        if (! is_array($options) || $options === []) {
            throw ValidationException::withMessages([
                'options' => 'Un champ de type liste de choix doit posséder au moins une option.',
            ]);
        }

        $normalized = [];
        $seenValues = [];

        foreach (array_values($options) as $index => $row) {
            if (! is_array($row)) {
                throw ValidationException::withMessages([
                    'options' => sprintf('L’option %d est invalide.', $index + 1),
                ]);
            }

            $value = $row['value'] ?? null;
            $label = $row['label'] ?? null;

            if (! is_string($value) || trim($value) === '') {
                throw ValidationException::withMessages([
                    'options' => sprintf('La valeur technique de l’option %d est obligatoire.', $index + 1),
                ]);
            }

            if (! is_string($label) || trim($label) === '') {
                throw ValidationException::withMessages([
                    'options' => sprintf('Le libellé de l’option %d est obligatoire.', $index + 1),
                ]);
            }

            $value = trim($value);
            $label = trim($label);
            $originalValue = $row['original_value'] ?? null;

            if ($originalValue !== null && $originalValue !== '') {
                if (! is_string($originalValue) || trim($originalValue) === '') {
                    throw ValidationException::withMessages([
                        'options' => sprintf('L’option d’origine %d est invalide.', $index + 1),
                    ]);
                }

                $originalValue = trim($originalValue);

                if (! $this->definitionHasOption($definition, $originalValue)) {
                    throw ValidationException::withMessages([
                        'options' => sprintf('L’option d’origine « %s » est introuvable.', $originalValue),
                    ]);
                }

                if ($value !== $originalValue) {
                    throw ValidationException::withMessages([
                        'options' => sprintf(
                            'La valeur technique de l’option « %s » ne peut pas être modifiée.',
                            $originalValue,
                        ),
                    ]);
                }

                $value = $originalValue;
            }

            if (in_array($value, $seenValues, true)) {
                throw ValidationException::withMessages([
                    'options' => sprintf('La valeur technique « %s » est utilisée plusieurs fois.', $value),
                ]);
            }

            $seenValues[] = $value;

            $normalized[] = (new ClientCustomFieldOption(
                $value,
                $label,
                $this->resolveActiveState($row, $index),
            ))->toArray();
        }

        return $this->preserveExistingOptions($definition, $normalized, $seenValues);
    }

    /**
     * @param  array<array-key, mixed>  $row
     */
    private function resolveActiveState(array $row, int $index): bool
    {
        $isActive = $row['is_active'] ?? true;

        if (is_bool($isActive)) {
            return $isActive;
        }

        if ($isActive === 0 || $isActive === '0') {
            return false;
        }

        if ($isActive === 1 || $isActive === '1') {
            return true;
        }

        if (is_string($isActive)) {
            $parsed = filter_var($isActive, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

            if ($parsed !== null) {
                return $parsed;
            }
        }

        throw ValidationException::withMessages([
            'options' => sprintf('L’état actif de l’option %d est invalide.', $index + 1),
        ]);
    }

    private function definitionHasOption(?ClientCustomFieldDefinition $definition, string $value): bool
    {
        if (! $definition instanceof ClientCustomFieldDefinition) {
            return false;
        }

        foreach ($definition->optionList() as $option) {
            if ($option->value === $value) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array{value: string, label: string, is_active: bool}>  $normalized
     * @param  list<string>  $submittedValues
     * @return list<array{value: string, label: string, is_active: bool}>
     */
    private function preserveExistingOptions(
        ?ClientCustomFieldDefinition $definition,
        array $normalized,
        array $submittedValues,
    ): array {
        if (! $definition instanceof ClientCustomFieldDefinition) {
            return $normalized;
        }

        foreach ($definition->optionList() as $existingOption) {
            if (in_array($existingOption->value, $submittedValues, true)) {
                continue;
            }

            $normalized[] = [
                'value' => $existingOption->value,
                'label' => $existingOption->label,
                'is_active' => false,
            ];
        }

        return $normalized;
    }
}
