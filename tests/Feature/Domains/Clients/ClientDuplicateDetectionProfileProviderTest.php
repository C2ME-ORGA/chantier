<?php

use App\Domains\Clients\Data\ClientComparisonMode;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Services\ClientDuplicateDetectionProfileProvider;

function duplicateProviderCompany(string $legalName): Client
{
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => $legalName]);

    return $client;
}

it('fournit uniquement les clients actifs non fusionnés en mode actif', function (): void {
    $active = duplicateProviderCompany('Entreprise Active Détection');
    $merged = duplicateProviderCompany('Entreprise Fusionnée Détection');
    $archived = duplicateProviderCompany('Entreprise Archivée Détection');

    $merged->forceFill([
        'merged_into_client_id' => $active->getKey(),
        'merged_at' => now(),
    ])->save();
    $archived->archive();

    $profiles = iterator_to_array(
        app(ClientDuplicateDetectionProfileProvider::class)->profiles(ClientComparisonMode::Active),
    );

    expect(array_map(static fn ($profile): int => $profile->clientId, $profiles))
        ->toBe([(int) $active->getKey()]);
});

it('ajoute les clients archivés non fusionnés en mode archives', function (): void {
    $active = duplicateProviderCompany('Entreprise Active Archives');
    $merged = duplicateProviderCompany('Entreprise Fusionnée Archives');
    $archived = duplicateProviderCompany('Entreprise Archivée Archives');

    $merged->forceFill([
        'merged_into_client_id' => $active->getKey(),
        'merged_at' => now(),
    ])->save();
    $archived->archive();

    $profiles = iterator_to_array(
        app(ClientDuplicateDetectionProfileProvider::class)->profiles(ClientComparisonMode::Archives),
    );

    expect(array_map(static fn ($profile): int => $profile->clientId, $profiles))
        ->toBe([(int) $active->getKey(), (int) $archived->getKey()]);
});
