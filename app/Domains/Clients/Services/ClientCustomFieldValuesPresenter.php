<?php

namespace App\Domains\Clients\Services;

use App\Domains\Clients\Data\ClientCustomFieldType;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientCustomFieldDefinition;
use App\Domains\Clients\Models\ClientCustomFieldValue;

/**
 * Presents custom field values for the client consultation screen.
 *
 * Active definitions applying to the client type are always listed. Values
 * stored under an inactive definition, an out-of-scope definition or an
 * inactive option stay visible and are flagged as historical.
 */
final class ClientCustomFieldValuesPresenter
{
    public function __construct(
        private readonly ClientCustomFieldValueFormatter $formatter,
    ) {}

    /**
     * @return list<array{
     *     definition: ClientCustomFieldDefinition,
     *     label: string,
     *     description: string|null,
     *     type_label: string,
     *     display_value: string,
     *     url: string|null,
     *     is_historical: bool,
     *     is_required: bool
     * }>
     */
    public function forClient(Client $client): array
    {
        $definitions = ClientCustomFieldDefinition::query()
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

        $clientType = (string) $client->type;
        $entries = [];

        foreach ($definitions as $definition) {
            $value = $values->get($definition->getKey());
            $value = $value instanceof ClientCustomFieldValue ? $value : null;
            $scopeMatches = $definition->scope->matches($clientType);

            if (! $value instanceof ClientCustomFieldValue && (! $definition->is_active || ! $scopeMatches)) {
                continue;
            }

            $rawValue = $value instanceof ClientCustomFieldValue
                ? $value->getAttribute($definition->type->valueColumn())
                : null;

            $entries[] = [
                'definition' => $definition,
                'label' => $definition->label,
                'description' => $definition->description,
                'type_label' => $definition->type->label(),
                'display_value' => $this->formatter->displayRaw($definition, $rawValue) ?? '—',
                'url' => $this->urlValue($definition, $rawValue),
                'is_historical' => ! $definition->is_active
                    || ! $scopeMatches
                    || $this->usesInactiveOption($definition, $rawValue),
                'is_required' => $definition->is_required,
            ];
        }

        return $entries;
    }

    private function urlValue(ClientCustomFieldDefinition $definition, mixed $rawValue): ?string
    {
        if ($definition->type !== ClientCustomFieldType::Url || ! is_string($rawValue)) {
            return null;
        }

        if (filter_var($rawValue, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $scheme = strtolower((string) parse_url($rawValue, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true) ? $rawValue : null;
    }

    private function usesInactiveOption(ClientCustomFieldDefinition $definition, mixed $rawValue): bool
    {
        if ($definition->type !== ClientCustomFieldType::Select || ! is_string($rawValue)) {
            return false;
        }

        foreach ($definition->optionList() as $option) {
            if ($option->value === $rawValue) {
                return ! $option->isActive;
            }
        }

        return false;
    }
}
