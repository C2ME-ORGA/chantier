<?php

namespace App\Domains\Clients\Services;

use App\Domains\Clients\Data\ClientCustomFieldScope;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientCustomFieldDefinition;
use App\Domains\Clients\Models\ClientCustomFieldValue;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Validates required custom fields against the final persisted state.
 *
 * The check never relies on the submitted payload: values already stored for
 * the client are taken into account, including when they are absent from the
 * request. Disabled definitions and definitions whose scope no longer matches
 * the client type are not required.
 */
final class ClientCustomFieldRequirementValidator
{
    public function assertSatisfied(Client $client, ?string $restrictedMessage = null): void
    {
        $clientType = (string) $client->type;

        $definitions = ClientCustomFieldDefinition::query()
            ->where('is_active', true)
            ->where('is_required', true)
            ->whereIn('scope', [ClientCustomFieldScope::All->value, $clientType])
            ->get();

        if ($definitions->isEmpty()) {
            return;
        }

        $values = ClientCustomFieldValue::query()
            ->where('client_id', $client->getKey())
            ->whereIn('definition_id', $definitions->pluck('id'))
            ->get()
            ->keyBy('definition_id');

        $missing = $definitions->filter(
            fn (ClientCustomFieldDefinition $definition): bool => ! $this->isSatisfied(
                $definition,
                $values->get($definition->getKey()),
            ),
        );

        if ($missing->isEmpty()) {
            return;
        }

        if ($restrictedMessage !== null) {
            throw ValidationException::withMessages([
                'custom_fields' => $restrictedMessage,
            ]);
        }

        $errors = [];

        foreach ($missing as $definition) {
            $errors['custom_fields.'.$definition->code] = sprintf(
                'Le champ « %s » est obligatoire.',
                $definition->label,
            );
        }

        throw ValidationException::withMessages($errors);
    }

    /**
     * Counts active clients in the definition scope without a usable value.
     *
     * Used by the administration form to warn before a definition becomes
     * required: those clients will no longer be editable or mergeable until
     * a user with the value-update permission regularizes them.
     *
     * The scope may be overridden to reflect an unsaved scope change in the
     * administration form.
     */
    public function missingClientCount(
        ClientCustomFieldDefinition $definition,
        ?ClientCustomFieldScope $scope = null,
    ): int {
        return $this->missingClientCountForScope($definition, $scope ?? $definition->scope);
    }

    /**
     * Counts active clients that would lack a value for a definition that does
     * not exist yet, and therefore has no stored value at all.
     */
    public function missingClientCountForNewDefinition(ClientCustomFieldScope $scope): int
    {
        return $this->missingClientCountForScope(null, $scope);
    }

    private function missingClientCountForScope(
        ?ClientCustomFieldDefinition $definition,
        ClientCustomFieldScope $scope,
    ): int {
        $query = Client::query()
            ->whereIn('type', $this->clientTypesForScope($scope));

        if (! $definition instanceof ClientCustomFieldDefinition) {
            return $query->count();
        }

        $column = $definition->type->valueColumn();

        return $query
            ->whereNotExists(function (Builder $query) use ($definition, $column): void {
                $query->select(DB::raw(1))
                    ->from('client_custom_field_values')
                    ->whereColumn('client_custom_field_values.client_id', 'clients.id')
                    ->where('client_custom_field_values.definition_id', $definition->getKey())
                    ->whereNotNull('client_custom_field_values.'.$column);

                if ($column === 'value_text') {
                    // Match the business rule in isSatisfied(), which treats
                    // whitespace-only strings as missing. TRIM() is supported
                    // identically by SQLite and MariaDB 10.11.
                    $query->whereRaw('TRIM(client_custom_field_values.value_text) != ?', ['']);
                }
            })
            ->count();
    }

    /**
     * @return list<string>
     */
    private function clientTypesForScope(ClientCustomFieldScope $scope): array
    {
        return match ($scope) {
            ClientCustomFieldScope::All => ['company', 'individual'],
            ClientCustomFieldScope::Company => ['company'],
            ClientCustomFieldScope::Individual => ['individual'],
        };
    }

    private function isSatisfied(ClientCustomFieldDefinition $definition, mixed $value): bool
    {
        if (! $value instanceof ClientCustomFieldValue) {
            return false;
        }

        $rawValue = $value->getAttribute($definition->type->valueColumn());

        if ($rawValue === null) {
            return false;
        }

        if (is_string($rawValue)) {
            return trim($rawValue) !== '';
        }

        return true;
    }
}
