<?php

namespace App\Domains\Clients\Data;

use InvalidArgumentException;

/**
 * One selectable option of a custom field definition.
 *
 * The technical value is the stable identity stored in client values. The
 * label can change without rewriting existing values, and is_active controls
 * whether the option is still offered for new selections.
 */
final readonly class ClientCustomFieldOption
{
    public function __construct(
        public string $value,
        public string $label,
        public bool $isActive = true,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $value = $data['value'] ?? null;
        $label = $data['label'] ?? null;
        $isActive = $data['is_active'] ?? true;

        if (! is_string($value) || ! is_string($label) || ! is_bool($isActive)) {
            throw new InvalidArgumentException('Option de champ personnalisé invalide.');
        }

        return new self($value, $label, $isActive);
    }

    /**
     * @return array{value: string, label: string, is_active: bool}
     */
    public function toArray(): array
    {
        return [
            'value' => $this->value,
            'label' => $this->label,
            'is_active' => $this->isActive,
        ];
    }
}
