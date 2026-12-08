<?php

use App\Domains\Clients\Actions\MergeClients;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Domains\Clients\Models\ClientNote;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function mariaDbMergeDirector(): User
{
    $user = User::factory()->create();
    $user->assignRole('DIR');

    return $user;
}

function mariaDbMergeCompany(string $legalName): Client
{
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => $legalName]);

    return $client;
}

test('fusionne deux fiches et transfère les enfants sur le moteur configuré', function (): void {
    $actor = mariaDbMergeDirector();
    $target = mariaDbMergeCompany('Cible');
    $source = mariaDbMergeCompany('Cible');
    $source->companyDetails->update([
        'trade_name' => 'Nom source',
        'siren' => '732829320',
    ]);

    $activeEstablishment = ClientEstablishment::factory()->for($source)->create(['name' => 'Siège']);
    $archivedEstablishment = ClientEstablishment::factory()->for($source)->create(['name' => 'Agence']);
    $archivedEstablishment->archive();

    $establishmentContact = ClientContact::factory()->forEstablishment($activeEstablishment->id)->create();
    $contact = ClientContact::factory()->for($source)->create();
    $address = ClientAddress::factory()->create(['client_id' => $source->id]);
    $note = ClientNote::factory()->for($source)->create(['noted_at' => now()->subDay()]);

    $result = app(MergeClients::class)->handle($actor, $target, $source, [
        [
            'key' => 'trade_name',
            'value' => 'source',
            'expected_target_value' => null,
            'expected_source_value' => 'Nom source',
        ],
    ]);

    $sourceFresh = Client::withArchived()->find($source->id);

    expect($result->transferred)->toBe([
        'establishments' => 2,
        'contacts' => 1,
        'addresses' => 1,
        'notes' => 1,
    ])
        ->and(ClientEstablishment::withArchived()->find($activeEstablishment->id)->client_id)->toBe($target->id)
        ->and(ClientEstablishment::withArchived()->find($archivedEstablishment->id)->client_id)->toBe($target->id)
        ->and(ClientEstablishment::withArchived()->find($archivedEstablishment->id)->archived_at)->not->toBeNull()
        ->and(ClientContact::withArchived()->find($establishmentContact->id)->client_id)->toBeNull()
        ->and(ClientContact::withArchived()->find($establishmentContact->id)->client_establishment_id)->toBe($activeEstablishment->id)
        ->and(ClientContact::withArchived()->find($contact->id)->client_id)->toBe($target->id)
        ->and(ClientAddress::withArchived()->find($address->id)->client_id)->toBe($target->id)
        ->and(ClientNote::query()->find($note->id)->client_id)->toBe($target->id)
        ->and($sourceFresh->merged_into_client_id)->toBe($target->id)
        ->and($sourceFresh->merged_at)->not->toBeNull()
        ->and($sourceFresh->archived_at)->not->toBeNull()
        ->and($sourceFresh->companyDetails->siren)->toBe('732829320')
        ->and(Client::withArchived()->find($target->id)->companyDetails->siren)->toBeNull()
        ->and(Client::withArchived()->find($target->id)->companyDetails->trade_name)->toBe('Nom source');
});

test('refuse une seconde fusion de la même source sur le moteur configuré', function (): void {
    $actor = mariaDbMergeDirector();
    $target = mariaDbMergeCompany('Cible');
    $source = mariaDbMergeCompany('Cible');

    app(MergeClients::class)->handle($actor, $target, $source);

    $messages = [];

    try {
        app(MergeClients::class)->handle($actor, $target, $source);
    } catch (ValidationException $exception) {
        $messages = $exception->errors()['merge'] ?? [];
    }

    expect($messages)->toContain('La fiche source est déjà fusionnée : elle ne peut pas être fusionnée à nouveau.')
        ->and(ClientActivityLog::query()->count())->toBe(2)
        ->and(Client::withArchived()->find($source->id)->merged_into_client_id)->toBe($target->id);
});
