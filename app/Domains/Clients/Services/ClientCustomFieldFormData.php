<?php

namespace App\Domains\Clients\Services;

use App\Domains\Clients\Data\ClientCustomFieldType;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientCustomFieldDefinition;
use App\Domains\Clients\Models\ClientCustomFieldValue;

/**
 * Builds the raw form state of a client custom field values section.
 *
 * Only active definitions are filled: inactive definitions are not offered
 * for input anymore, so their stored values must stay untouched when the form
 * is submitted.
 */
final class ClientCustomFieldFormData
{
    /**
     * Returns the form state key of one definition.
     *
     * A numeric code must not be used as-is: PHP arrays cast numeric string
     * keys to integers, which would collide with definition identifiers. The
     * explicit `code:` prefix keeps the resolution unambiguous while legacy
     * numeric codes remain usable.
     */
    public static function keyFor(ClientCustomFieldDefinition $definition): string
    {
        return ctype_digit($definition->code)
            ? 'code:'.$definition->code
            : $definition->code;
    }

    /**
     * @return array<string, mixed>
     */
    public function forClient(Client $client): array
    {
        $definitions = ClientCustomFieldDefinition::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        if ($definitions->isEmpty()) {
            return [];
        }

        $values = ClientCustomFieldValue::query()
            ->where('client_id', $client->getKey())
            ->whereIn('definition_id', $definitions->pluck('id'))
            ->get()
            ->keyBy('definition_id');

        $data = [];

        foreach ($definitions as $definition) {
            $value = $values->get($definition->getKey());
            $data[self::keyFor($definition)] = $this->formValue(
                $definition,
                $value instanceof ClientCustomFieldValue ? $value : null,
            );
        }

        return $data;
    }

    private function formValue(
        ClientCustomFieldDefinition $definition,
        ?ClientCustomFieldValue $value,
    ): int|string|null {
        if (! $value instanceof ClientCustomFieldValue) {
            return null;
        }

        return match ($definition->type) {
            ClientCustomFieldType::Text,
            ClientCustomFieldType::LongText,
            ClientCustomFieldType::Select,
            ClientCustomFieldType::Url => $value->value_text,
            ClientCustomFieldType::Integer => $value->value_integer,
            ClientCustomFieldType::Decimal => $value->value_decimal,
            ClientCustomFieldType::Date => $value->value_date?->format('Y-m-d'),
            ClientCustomFieldType::Boolean => $value->value_boolean === null
                ? null
                : ($value->value_boolean ? '1' : '0'),
        };
    }
}
