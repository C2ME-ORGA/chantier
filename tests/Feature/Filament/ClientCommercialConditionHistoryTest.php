<?php

use App\Domains\Clients\Actions\CreateClientCommercialCondition;
use App\Domains\Clients\Actions\UpdateClientCommercialCondition;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Filament\Pages\ViewClientPage;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function commercialConditionHistoryUser(string ...$permissions): User
{
    $user = User::factory()->create();
    $user->givePermissionTo(array_merge(['identity.admin_panel.access'], array_values($permissions)));
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

it('affiche les événements de conditions commerciales dans l’historique avec leurs modifications', function (): void {
    $actor = commercialConditionHistoryUser(
        'clients.clients.view',
        'clients.conditions_commerciales.view',
        'clients.conditions_commerciales.create',
        'clients.conditions_commerciales.update',
    );
    $client = Client::factory()->create();

    $condition = app(CreateClientCommercialCondition::class)->handle($actor, $client, [
        'payment_term_days' => 30,
    ]);

    app(UpdateClientCommercialCondition::class)->handle($actor, $client, $condition->id, [
        'payment_term_days' => 45,
        'billing_notes' => 'Note mise à jour',
    ]);

    Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->assertSee('Création des conditions commerciales')
        ->assertSee('Modification des conditions commerciales')
        ->assertSee('previous_payment_term_days')
        ->assertDontSee('client_commercial_condition.created');
});

it('masque les événements de conditions commerciales sans la permission de consultation dédiée', function (): void {
    $actor = commercialConditionHistoryUser(
        'clients.clients.view',
        'clients.conditions_commerciales.create',
    );
    $client = Client::factory()->create();

    app(CreateClientCommercialCondition::class)->handle($actor, $client, [
        'payment_term_days' => 30,
    ]);

    ClientActivityLog::create([
        'subject_type' => $client->getMorphClass(),
        'subject_id' => $client->id,
        'action' => 'archived',
        'actor_user_id' => $actor->id,
        'occurred_at' => now(),
        'context' => ['client_id' => $client->id],
    ]);

    $viewer = commercialConditionHistoryUser('clients.clients.view');

    Livewire::actingAs($viewer)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->assertSee('Archivage')
        ->assertDontSee('Création des conditions commerciales')
        ->assertDontSee('client_commercial_condition.created')
        ->assertDontSee('payment_term_days');
});

it('conserve la visibilité des événements de conditions commerciales avec la permission dédiée', function (): void {
    $author = commercialConditionHistoryUser(
        'clients.clients.view',
        'clients.conditions_commerciales.create',
    );
    $client = Client::factory()->create();

    app(CreateClientCommercialCondition::class)->handle($author, $client, [
        'payment_term_days' => 30,
    ]);

    $viewer = commercialConditionHistoryUser(
        'clients.clients.view',
        'clients.conditions_commerciales.view',
    );

    Livewire::actingAs($viewer)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->assertSee('Création des conditions commerciales')
        ->assertSee('payment_term_days');
});
