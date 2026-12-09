<?php

use App\Domains\Clients\Models\Client;
use App\Filament\Pages\CreateClientPage;
use App\Filament\Pages\EditClientPage;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function clientFormValidationUser(): User
{
    $user = User::factory()->create();
    $user->assignRole('ADM');
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function clientFormValidationCompany(string $legalName, array $overrides = []): Client
{
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(array_merge([
        'legal_name' => $legalName,
    ], $overrides));

    return $client;
}

it('exige une raison sociale pour créer une entreprise', function (): void {
    Livewire::actingAs(clientFormValidationUser())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'legal_name' => '',
        ])
        ->call('create')
        ->assertHasFormErrors(['legal_name']);

    expect(Client::query()->count())->toBe(0);
});

it('exige le prénom et le nom pour créer un particulier', function (): void {
    Livewire::actingAs(clientFormValidationUser())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'individual',
            'first_name' => '',
            'last_name' => '',
        ])
        ->call('create')
        ->assertHasFormErrors(['first_name', 'last_name']);

    expect(Client::query()->count())->toBe(0);
});

it('refuse un type de client inconnu à la création', function (): void {
    Livewire::actingAs(clientFormValidationUser())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'association',
            'legal_name' => 'Type de client invalide',
        ])
        ->call('create')
        ->assertHasFormErrors(['type']);

    expect(Client::query()->count())->toBe(0);
});

it('refuse un SIREN invalide à la création', function (): void {
    Livewire::actingAs(clientFormValidationUser())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'legal_name' => 'Entreprise SIREN Invalide',
            'siren' => '732829321',
        ])
        ->call('create')
        ->assertHasFormErrors(['siren']);

    expect(Client::query()->count())->toBe(0);
});

it('refuse un numéro de TVA invalide à la création', function (): void {
    Livewire::actingAs(clientFormValidationUser())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'legal_name' => 'Entreprise TVA Invalide',
            'vat_number' => 'FR40732829320',
        ])
        ->call('create')
        ->assertHasFormErrors(['vat_number']);

    expect(Client::query()->count())->toBe(0);
});

it('refuse une URL de site non HTTP(S) à la création', function (string $website): void {
    Livewire::actingAs(clientFormValidationUser())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'legal_name' => 'Entreprise Site Invalide',
            'website' => $website,
        ])
        ->call('create')
        ->assertHasFormErrors(['website']);

    expect(Client::query()->count())->toBe(0);
})->with([
    'javascript' => 'javascript:alert(1)',
    'ftp' => 'ftp://example.test',
]);

it('exige une raison sociale lors de la modification d’une entreprise', function (): void {
    $client = clientFormValidationCompany('Raison sociale conservée');

    Livewire::actingAs(clientFormValidationUser())
        ->test(EditClientPage::class, ['client' => $client->id])
        ->fillForm(['legal_name' => ''])
        ->call('save')
        ->assertHasFormErrors(['legal_name']);

    expect($client->fresh()->companyDetails->legal_name)->toBe('Raison sociale conservée');
});

it('refuse un SIREN invalide lors de la modification et conserve la fiche', function (): void {
    $client = clientFormValidationCompany('Entreprise Modification SIREN', [
        'siren' => '732829320',
    ]);

    Livewire::actingAs(clientFormValidationUser())
        ->test(EditClientPage::class, ['client' => $client->id])
        ->fillForm(['siren' => '732829321'])
        ->call('save')
        ->assertHasFormErrors(['siren']);

    expect($client->fresh()->companyDetails->siren)->toBe('732829320');
});

it('refuse un numéro de TVA invalide lors de la modification et conserve la fiche', function (): void {
    $client = clientFormValidationCompany('Entreprise Modification TVA', [
        'vat_number' => 'FR44732829320',
    ]);

    Livewire::actingAs(clientFormValidationUser())
        ->test(EditClientPage::class, ['client' => $client->id])
        ->fillForm(['vat_number' => 'FR40732829320'])
        ->call('save')
        ->assertHasFormErrors(['vat_number']);

    expect($client->fresh()->companyDetails->vat_number)->toBe('FR44732829320');
});

it('refuse une URL de site non HTTP(S) lors de la modification et conserve la fiche', function (): void {
    $client = clientFormValidationCompany('Entreprise Modification Site', [
        'website' => 'https://example.test',
    ]);

    Livewire::actingAs(clientFormValidationUser())
        ->test(EditClientPage::class, ['client' => $client->id])
        ->fillForm(['website' => 'javascript:alert(1)'])
        ->call('save')
        ->assertHasFormErrors(['website']);

    expect($client->fresh()->companyDetails->website)->toBe('https://example.test');
});
