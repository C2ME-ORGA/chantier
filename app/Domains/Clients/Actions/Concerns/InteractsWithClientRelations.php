<?php

namespace App\Domains\Clients\Actions\Concerns;

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientAddressType;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * Shared server-side guards for client management actions.
 *
 * The trait never trusts identifiers coming from the interface: every related
 * record is resolved through the owning client and the active archive scope.
 */
trait InteractsWithClientRelations
{
    protected function authorize(User $actor, string $permission, string $message): void
    {
        if (! $actor->can($permission)) {
            throw new AuthorizationException($message);
        }
    }

    protected function activeClient(Client $client): Client
    {
        $activeClient = Client::query()->whereKey($client->getKey())->first();

        if (! $activeClient instanceof Client) {
            throw ValidationException::withMessages([
                'client_id' => 'Le client est introuvable ou archivé.',
            ]);
        }

        return $activeClient;
    }

    protected function lockActiveClient(Client $client): Client
    {
        $activeClient = Client::query()
            ->whereKey($client->getKey())
            ->lockForUpdate()
            ->first();

        if (! $activeClient instanceof Client) {
            throw ValidationException::withMessages([
                'client_id' => 'Le client est introuvable ou archivé.',
            ]);
        }

        return $activeClient;
    }

    protected function resolveEstablishment(Client $client, mixed $establishmentId, bool $lockForUpdate = false): ?ClientEstablishment
    {
        $establishmentId = $this->optionalIdentifier(
            $establishmentId,
            'client_establishment_id',
            'L’identifiant de l’établissement est invalide.',
        );

        if ($establishmentId === null) {
            return null;
        }

        $query = ClientEstablishment::query()
            ->whereKey($establishmentId)
            ->where('client_id', $client->getKey());

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $establishment = $query->first();

        if (! $establishment instanceof ClientEstablishment) {
            throw ValidationException::withMessages([
                'client_establishment_id' => 'L’établissement est introuvable, archivé ou n’appartient pas à ce client.',
            ]);
        }

        return $establishment;
    }

    protected function resolveContact(Client $client, int $contactId, bool $lockForUpdate = false): ClientContact
    {
        $query = ClientContact::query()
            ->whereKey($contactId)
            ->where(function ($query) use ($client): void {
                $query->where('client_id', $client->getKey())
                    ->orWhereHas('establishment', fn ($establishment) => $establishment->where('client_id', $client->getKey()));
            });

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $contact = $query->first();

        if (! $contact instanceof ClientContact) {
            throw ValidationException::withMessages([
                'id' => 'Le contact est introuvable, archivé ou n’appartient pas à ce client.',
            ]);
        }

        return $contact;
    }

    protected function resolveAddress(Client $client, int $addressId, bool $lockForUpdate = false): ClientAddress
    {
        $query = ClientAddress::query()
            ->whereKey($addressId)
            ->where(function ($query) use ($client): void {
                $query->where('client_id', $client->getKey())
                    ->orWhereHas('establishment', fn ($establishment) => $establishment->where('client_id', $client->getKey()));
            });

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $address = $query->first();

        if (! $address instanceof ClientAddress) {
            throw ValidationException::withMessages([
                'id' => 'L’adresse est introuvable, archivée ou n’appartient pas à ce client.',
            ]);
        }

        return $address;
    }

    protected function assertContactParentIsActiveForUpdate(Client $client, ClientContact $contact): void
    {
        if ($contact->client_establishment_id === null) {
            return;
        }

        $establishment = ClientEstablishment::withArchived()
            ->whereKey($contact->client_establishment_id)
            ->where('client_id', $client->getKey())
            ->first();

        if (! $establishment instanceof ClientEstablishment) {
            throw ValidationException::withMessages([
                'client_establishment_id' => 'L’établissement de rattachement du contact est introuvable.',
            ]);
        }

        if ($establishment->archived_at !== null) {
            throw ValidationException::withMessages([
                'client_establishment_id' => 'L’établissement parent est archivé : aucune modification n’est autorisée.',
            ]);
        }
    }

    protected function assertAddressParentIsActiveForUpdate(Client $client, ClientAddress $address): void
    {
        if ($address->client_establishment_id === null) {
            return;
        }

        $establishment = ClientEstablishment::withArchived()
            ->whereKey($address->client_establishment_id)
            ->where('client_id', $client->getKey())
            ->first();

        if (! $establishment instanceof ClientEstablishment) {
            throw ValidationException::withMessages([
                'client_establishment_id' => 'L’établissement de rattachement de l’adresse est introuvable.',
            ]);
        }

        if ($establishment->archived_at !== null) {
            throw ValidationException::withMessages([
                'client_establishment_id' => 'L’établissement parent est archivé : aucune modification n’est autorisée.',
            ]);
        }
    }

    protected function assignContactOwner(ClientContact $contact, Client $client, mixed $establishmentId): void
    {
        $establishment = $this->resolveEstablishment($client, $establishmentId);

        if ($establishment instanceof ClientEstablishment) {
            $contact->client_id = null;
            $contact->client_establishment_id = $establishment->getKey();

            return;
        }

        $contact->client_id = $client->getKey();
        $contact->client_establishment_id = null;
    }

    protected function assignAddressOwner(ClientAddress $address, Client $client, mixed $establishmentId): void
    {
        $establishment = $this->resolveEstablishment($client, $establishmentId);

        if ($establishment instanceof ClientEstablishment) {
            $address->client_id = null;
            $address->client_establishment_id = $establishment->getKey();

            return;
        }

        $address->client_id = $client->getKey();
        $address->client_establishment_id = null;
    }

    /**
     * @param  list<array{id: ?int, channel: string, type: ?string, value: string, is_primary: bool}>  $methods
     */
    protected function saveContactMethods(ClientContact $contact, array $methods, bool $allowExisting = false): void
    {
        foreach ($methods as $method) {
            try {
                if ($method['id'] !== null) {
                    if (! $allowExisting) {
                        throw ValidationException::withMessages([
                            'methods' => 'Un moyen de communication existant ne peut pas être fourni à la création.',
                        ]);
                    }

                    $existingMethod = $contact->methods()->whereKey($method['id'])->first();

                    if ($existingMethod === null) {
                        throw ValidationException::withMessages([
                            'methods' => 'Un moyen de communication est introuvable, archivé ou n’appartient pas à ce contact.',
                        ]);
                    }

                    $existingMethod->fill([
                        'channel' => $method['channel'],
                        'type' => $method['type'],
                        'value' => $method['value'],
                        'is_primary' => $method['is_primary'],
                    ])->save();

                    continue;
                }

                $contact->methods()->create([
                    'channel' => $method['channel'],
                    'type' => $method['type'],
                    'value' => $method['value'],
                    'is_primary' => $method['is_primary'],
                ]);
            } catch (ValidationException $exception) {
                throw ValidationException::withMessages([
                    'methods' => $exception->validator->errors()->first(),
                ]);
            }
        }
    }

    /**
     * @param  list<array{id: ?int, client_address_type_id: int, is_primary: bool}>  $types
     */
    protected function syncAddressTypes(ClientAddress $address, array $types): void
    {
        $typeIds = array_column($types, 'client_address_type_id');

        if (count($typeIds) !== count(array_unique($typeIds))) {
            throw ValidationException::withMessages([
                'types' => 'Un type d’adresse ne peut être associé qu’une seule fois à la même adresse.',
            ]);
        }

        $assignmentIds = array_values(array_filter(
            array_column($types, 'id'),
            static fn (mixed $id): bool => $id !== null,
        ));

        if (count($assignmentIds) !== count(array_unique($assignmentIds))) {
            throw ValidationException::withMessages([
                'types' => 'Une association de type d’adresse ne peut être fournie qu’une seule fois.',
            ]);
        }

        foreach (array_values(array_unique($typeIds)) as $typeId) {
            $addressType = ClientAddressType::withArchived()->find($typeId);

            if ($addressType === null) {
                throw ValidationException::withMessages([
                    'types' => 'Le type d’adresse sélectionné est introuvable.',
                ]);
            }

            if ($addressType->archived_at !== null) {
                throw ValidationException::withMessages([
                    'types' => 'Le type d’adresse sélectionné est archivé.',
                ]);
            }

            if (! $addressType->is_active) {
                throw ValidationException::withMessages([
                    'types' => 'Le type d’adresse sélectionné est désactivé.',
                ]);
            }
        }

        $resolvedAssignments = [];

        foreach ($types as $index => $type) {
            if ($type['id'] === null) {
                continue;
            }

            $assignment = $address->typeAssignments()->whereKey($type['id'])->first();

            if ($assignment === null) {
                throw ValidationException::withMessages([
                    'types' => 'Une association de type d’adresse est introuvable ou n’appartient pas à cette adresse.',
                ]);
            }

            $resolvedAssignments[$index] = $assignment;
        }

        $address->typeAssignments()
            ->whereNotIn('id', $assignmentIds)
            ->get()
            ->each(static function ($assignment): void {
                $addressType = ClientAddressType::withArchived()->find($assignment->client_address_type_id);

                // Types that became inactive or archived are not shown in the
                // selector and must not be deleted implicitly when another
                // address field is updated.
                if ($addressType !== null && $addressType->archived_at === null && $addressType->is_active) {
                    $assignment->delete();
                }
            });

        foreach ($types as $index => $type) {
            try {
                $typeId = $type['client_address_type_id'];

                if ($typeId <= 0) {
                    throw ValidationException::withMessages([
                        'types' => 'Le type d’adresse est invalide.',
                    ]);
                }

                $assignment = $resolvedAssignments[$index] ?? $address->typeAssignments()->make();
                $assignment->client_address_type_id = $typeId;
                $assignment->is_primary = $type['is_primary'];
                $assignment->save();
            } catch (ValidationException $exception) {
                throw ValidationException::withMessages([
                    'types' => $exception->validator->errors()->first(),
                ]);
            }
        }
    }

    protected function requiredString(mixed $value, string $field, string $message): string
    {
        $value = $this->stringOrNull($value);

        if ($value === null) {
            throw ValidationException::withMessages([$field => $message]);
        }

        return $value;
    }

    protected function stringOrNull(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * Parse an optional record identifier while distinguishing an absent value
     * (null or empty string) from a value that is present but malformed.
     */
    protected function optionalIdentifier(mixed $value, string $field, string $message): ?int
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            $value = trim($value);

            if ($value === '') {
                return null;
            }
        }

        if (is_int($value) && $value > 0) {
            return $value;
        }

        if (is_string($value) && ctype_digit($value)) {
            $identifier = (int) $value;

            if ($identifier > 0) {
                return $identifier;
            }
        }

        throw ValidationException::withMessages([$field => $message]);
    }

    protected function boolValue(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? false;
    }

    /**
     * @return list<array{id: ?int, channel: string, type: ?string, value: string, is_primary: bool}>
     */
    protected function normalizeContactMethods(mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        if (! is_array($value)) {
            throw ValidationException::withMessages([
                'methods' => 'La structure des moyens de communication est invalide.',
            ]);
        }

        $methods = [];

        foreach ($value as $row) {
            if (! is_array($row)) {
                throw ValidationException::withMessages([
                    'methods' => 'Un moyen de communication est invalide.',
                ]);
            }

            $channel = $this->stringOrNull($row['channel'] ?? null);
            $methodValue = $this->stringOrNull($row['value'] ?? null);

            if ($channel === null && $methodValue === null) {
                continue;
            }

            if ($channel === null) {
                throw ValidationException::withMessages([
                    'methods' => 'Le canal d’un moyen de communication est obligatoire.',
                ]);
            }

            if ($methodValue === null) {
                throw ValidationException::withMessages([
                    'methods' => 'La valeur d’un moyen de communication est obligatoire.',
                ]);
            }

            $methods[] = [
                'id' => $this->optionalIdentifier(
                    $row['id'] ?? null,
                    'methods',
                    'L’identifiant d’un moyen de communication est invalide.',
                ),
                'channel' => $channel,
                'type' => $this->stringOrNull($row['type'] ?? null),
                'value' => $methodValue,
                'is_primary' => $this->boolValue($row['is_primary'] ?? false),
            ];
        }

        return $methods;
    }

    /**
     * @return list<array{id: ?int, client_address_type_id: int, is_primary: bool}>
     */
    protected function normalizeAddressTypes(mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        if (! is_array($value)) {
            throw ValidationException::withMessages([
                'types' => 'La structure des types d’adresse est invalide.',
            ]);
        }

        $types = [];

        foreach ($value as $row) {
            if (! is_array($row)) {
                throw ValidationException::withMessages([
                    'types' => 'Un type d’adresse est invalide.',
                ]);
            }

            $typeId = $this->optionalIdentifier(
                $row['client_address_type_id'] ?? null,
                'types',
                'L’identifiant du type d’adresse est invalide.',
            );

            if ($typeId === null) {
                throw ValidationException::withMessages([
                    'types' => 'Le type d’adresse est obligatoire.',
                ]);
            }

            $types[] = [
                'id' => $this->optionalIdentifier(
                    $row['id'] ?? null,
                    'types',
                    'L’identifiant d’une association de type d’adresse est invalide.',
                ),
                'client_address_type_id' => $typeId,
                'is_primary' => $this->boolValue($row['is_primary'] ?? false),
            ];
        }

        return $types;
    }
}
