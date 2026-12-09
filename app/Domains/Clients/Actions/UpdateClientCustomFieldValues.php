<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Actions\Concerns\InteractsWithClientRelations;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientCustomFieldDefinition;
use App\Domains\Clients\Models\ClientCustomFieldValue;
use App\Domains\Clients\Services\ClientCustomFieldRequirementValidator;
use App\Domains\Clients\Services\ClientCustomFieldValueNormalizer;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Applies custom field values to one client.
 *
 * Values are keyed by definition identifier or by technical code. The action
 * validates each value against its definition, keeps existing values that are
 * not part of the payload, deletes rows that become empty, and finally checks
 * required fields against the persisted state.
 */
final class UpdateClientCustomFieldValues
{
    use InteractsWithClientRelations;

    private const PERMISSION = 'clients.champs_personnalises.update';

    public function __construct(
        private readonly ClientCustomFieldValueNormalizer $normalizer,
        private readonly ClientCustomFieldRequirementValidator $requirements,
        private readonly DeleteClientCustomFieldValue $deleteValue,
    ) {}

    /**
     * @param  array<int|string, mixed>  $values
     */
    public function handle(User $actor, Client $client, array $values): Client
    {
        $this->authorize($actor, self::PERMISSION, 'Vous n’êtes pas autorisé à modifier les champs personnalisés de ce client.');

        return DB::transaction(function () use ($actor, $client, $values): Client {
            $lockedClient = $this->lockActiveClient($client);

            if ($lockedClient->merged_into_client_id !== null || $lockedClient->merged_at !== null) {
                throw ValidationException::withMessages([
                    'client_id' => 'Le client est fusionné : aucune modification n’est autorisée.',
                ]);
            }

            $clientType = (string) $lockedClient->type;
            $processedDefinitions = [];
            $pendingDeletions = [];

            foreach ($values as $key => $rawValue) {
                $definition = $this->resolveDefinition($key);

                if (isset($processedDefinitions[(int) $definition->getKey()])) {
                    throw ValidationException::withMessages([
                        'custom_fields' => 'Un champ personnalisé ne peut être fourni qu’une seule fois.',
                    ]);
                }

                $processedDefinitions[(int) $definition->getKey()] = true;

                $existing = ClientCustomFieldValue::query()
                    ->where('client_id', $lockedClient->getKey())
                    ->where('definition_id', $definition->getKey())
                    ->lockForUpdate()
                    ->first();

                $normalized = $this->normalizer->normalize(
                    $definition,
                    $rawValue,
                    $existing instanceof ClientCustomFieldValue ? $existing->value_text : null,
                );

                if ($normalized === null) {
                    if (! $existing instanceof ClientCustomFieldValue) {
                        continue;
                    }

                    $this->assertDefinitionAcceptsChanges($definition, $clientType);
                    $pendingDeletions[] = $definition;

                    continue;
                }

                if ($existing instanceof ClientCustomFieldValue && $this->isUnchanged($existing, $normalized)) {
                    continue;
                }

                $this->assertDefinitionAcceptsChanges($definition, $clientType);
                $attributes = array_merge($this->emptyTypedValues(), [
                    $normalized['column'] => $normalized['value'],
                ]);

                if ($existing instanceof ClientCustomFieldValue) {
                    $existing->fill($attributes)->save();

                    continue;
                }

                ClientCustomFieldValue::create(array_merge([
                    'client_id' => $lockedClient->getKey(),
                    'definition_id' => $definition->getKey(),
                ], $attributes));
            }

            foreach ($pendingDeletions as $definition) {
                $this->deleteValue->handle($actor, $lockedClient, $definition);
            }

            $this->requirements->assertSatisfied($lockedClient);

            return $lockedClient->refresh();
        }, attempts: 3);
    }

    private function resolveDefinition(int|string $key): ClientCustomFieldDefinition
    {
        $query = ClientCustomFieldDefinition::query();

        if (is_int($key)) {
            $definition = $query->whereKey($key)->first();
        } elseif (str_starts_with($key, 'code:')) {
            $definition = $query->where('code', trim(substr($key, 5)))->first();
        } elseif (ctype_digit($key)) {
            // Historical convention: a numeric string still targets an identifier.
            $definition = $query->whereKey((int) $key)->first();
        } else {
            $definition = $query->where('code', trim($key))->first();
        }

        if (! $definition instanceof ClientCustomFieldDefinition) {
            throw ValidationException::withMessages([
                'custom_fields' => sprintf('Le champ personnalisé « %s » est introuvable.', (string) $key),
            ]);
        }

        return $definition;
    }

    private function assertDefinitionAcceptsChanges(
        ClientCustomFieldDefinition $definition,
        string $clientType,
    ): void {
        if (! $definition->is_active) {
            throw ValidationException::withMessages([
                'custom_fields.'.$definition->code => 'Ce champ personnalisé est désactivé : sa valeur ne peut plus être modifiée.',
            ]);
        }

        if (! $definition->scope->matches($clientType)) {
            throw ValidationException::withMessages([
                'custom_fields.'.$definition->code => 'Ce champ personnalisé ne s’applique pas à ce type de client.',
            ]);
        }
    }

    /**
     * @param  array{column: string, value: int|string|bool}  $normalized
     */
    private function isUnchanged(ClientCustomFieldValue $existing, array $normalized): bool
    {
        $current = $existing->getAttribute($normalized['column']);

        if ($current === null) {
            return false;
        }

        return match ($normalized['column']) {
            'value_integer' => (int) $current === (int) $normalized['value'],
            'value_decimal' => (string) $current === (string) $normalized['value'],
            'value_date' => $current instanceof DateTimeInterface
                ? $current->format('Y-m-d') === (string) $normalized['value']
                : (string) $current === (string) $normalized['value'],
            'value_boolean' => (bool) $current === (bool) $normalized['value'],
            default => (string) $current === (string) $normalized['value'],
        };
    }

    /**
     * @return array<string, null>
     */
    private function emptyTypedValues(): array
    {
        return [
            'value_text' => null,
            'value_integer' => null,
            'value_decimal' => null,
            'value_date' => null,
            'value_boolean' => null,
        ];
    }
}
