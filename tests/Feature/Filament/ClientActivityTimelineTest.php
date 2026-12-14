<?php

use App\Domains\Clients\Actions\CreateClient;
use App\Domains\Clients\Actions\CreateClientAddress;
use App\Domains\Clients\Actions\CreateClientContact;
use App\Domains\Clients\Actions\CreateClientEstablishment;
use App\Domains\Clients\Actions\UpdateClient;
use App\Domains\Clients\Actions\UpdateClientAddress;
use App\Domains\Clients\Actions\UpdateClientContact;
use App\Domains\Clients\Actions\UpdateClientEstablishment;
use App\Filament\Pages\ViewClientPage;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function clientActivityTimelineActor(): User
{
    $user = User::factory()->create();
    $user->assignRole('ADM');
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

it('affiche les libellés compréhensibles des événements de création et de modification', function (): void {
    $actor = clientActivityTimelineActor();

    $client = app(CreateClient::class)->handle($actor, [
        'type' => 'company',
        'legal_name' => 'Société Timeline',
    ]);

    app(UpdateClient::class)->handle($actor, $client->fresh(), [
        'type' => 'company',
        'legal_name' => 'Société Timeline Modifiée',
    ]);

    $establishment = app(CreateClientEstablishment::class)->handle($actor, $client->fresh(), [
        'name' => 'Agence',
        'is_head_office' => false,
    ]);

    app(UpdateClientEstablishment::class)->handle($actor, $client->fresh(), $establishment->getKey(), [
        'name' => 'Agence modifiée',
        'is_head_office' => false,
    ]);

    $contact = app(CreateClientContact::class)->handle($actor, $client->fresh(), [
        'first_name' => 'Camille',
        'last_name' => 'Martin',
    ]);

    app(UpdateClientContact::class)->handle($actor, $client->fresh(), $contact->getKey(), [
        'first_name' => 'Camille',
        'last_name' => 'Durand',
    ]);

    $address = app(CreateClientAddress::class)->handle($actor, $client->fresh(), [
        'line_1' => '1 rue de la Paix',
        'postal_code' => '75001',
        'city' => 'Paris',
    ]);

    app(UpdateClientAddress::class)->handle($actor, $client->fresh(), $address->getKey(), [
        'line_1' => '2 rue de la Paix',
        'postal_code' => '75001',
        'city' => 'Paris',
    ]);

    Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->assertSee('Création du client')
        ->assertSee('Modification du client')
        ->assertSee('Création d’un établissement')
        ->assertSee('Modification d’un établissement')
        ->assertSee('Création d’un contact')
        ->assertSee('Modification d’un contact')
        ->assertSee('Création d’une adresse')
        ->assertSee('Modification d’une adresse');
});
