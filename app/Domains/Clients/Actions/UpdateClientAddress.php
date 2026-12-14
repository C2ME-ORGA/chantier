<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Actions\Concerns\InteractsWithClientRelations;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Services\ClientActivityRecorder;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class UpdateClientAddress
{
    use InteractsWithClientRelations;

    public function __construct(
        private readonly ClientActivityRecorder $activityRecorder,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(User $actor, Client $client, int $addressId, array $data): ClientAddress
    {
        $this->authorize($actor, 'clients.clients.update', 'Vous n’êtes pas autorisé à modifier les adresses de ce client.');

        $line1 = $this->requiredString(
            $data['line_1'] ?? null,
            'line_1',
            'La première ligne d’adresse est obligatoire.',
        );

        $countryCode = $this->stringOrNull($data['country_code'] ?? null) ?? 'FR';

        if (strlen($countryCode) !== 2) {
            throw ValidationException::withMessages([
                'country_code' => 'Le code pays doit contenir exactement deux caractères.',
            ]);
        }

        $types = $this->normalizeAddressTypes($data['types'] ?? []);

        return DB::transaction(function () use ($actor, $client, $addressId, $data, $line1, $countryCode, $types): ClientAddress {
            $lockedClient = $this->lockActiveClient($client);
            $address = $this->resolveAddress($lockedClient, $addressId, lockForUpdate: true);
            $this->assertAddressParentIsActiveForUpdate($lockedClient, $address);

            $before = $this->activityRecorder->snapshotAddress($address);
            $previousAttachment = $this->activityRecorder->snapshotAddressAttachment($address);

            $this->assignAddressOwner($address, $lockedClient, $data['client_establishment_id'] ?? null);
            $address->label = $this->stringOrNull($data['label'] ?? null);
            $address->line_1 = $line1;
            $address->line_2 = $this->stringOrNull($data['line_2'] ?? null);
            $address->line_3 = $this->stringOrNull($data['line_3'] ?? null);
            $address->postal_code = $this->stringOrNull($data['postal_code'] ?? null);
            $address->city = $this->stringOrNull($data['city'] ?? null);
            $address->region = $this->stringOrNull($data['region'] ?? null);
            $address->country_code = strtoupper($countryCode);
            $address->country = $this->stringOrNull($data['country'] ?? null) ?? 'France';
            $address->save();

            $this->syncAddressTypes($address, $types);

            $address = $address->refresh();

            $this->activityRecorder->recordUpdated(
                $actor,
                $address,
                ClientActivityRecorder::ACTION_ADDRESS_UPDATED,
                $before,
                $this->activityRecorder->snapshotAddress($address),
                [
                    'client_id' => (int) $lockedClient->getKey(),
                    'client_address_id' => (int) $address->getKey(),
                    ...$this->activityRecorder->snapshotAddressAttachment($address),
                ],
                $previousAttachment,
            );

            return $address;
        }, attempts: 3);
    }
}
