<?php

use App\Domains\Clients\Actions\CreateClientCommercialCondition;
use App\Domains\Clients\Actions\UpdateClientCommercialCondition;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientAddress;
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
        ->assertSee('Délai de paiement')
        ->assertSee('30 jours')
        ->assertSee('45 jours')
        ->assertSee('Notes de facturation')
        ->assertSee('Note mise à jour')
        ->assertDontSee('previous_payment_term_days')
        ->assertDontSee('client_commercial_condition.created');
});

it('traduit les valeurs techniques des conditions commerciales sans exposer les clés du journal', function (): void {
    $actor = commercialConditionHistoryUser(
        'clients.clients.view',
        'clients.conditions_commerciales.view',
        'clients.conditions_commerciales.create',
        'clients.conditions_commerciales.update',
    );
    $client = Client::factory()->create();
    $address = ClientAddress::factory()->create([
        'client_id' => $client->id,
        'label' => 'Facturation siège',
        'postal_code' => '75001',
        'city' => 'Paris',
    ]);

    $condition = app(CreateClientCommercialCondition::class)->handle($actor, $client, [
        'payment_term_days' => 30,
        'payment_due_rule' => 'invoice_date',
        'payment_method' => 'Virement',
        'billing_address_id' => $address->id,
        'late_payment_penalty_rate' => '12.75',
        'recovery_fee_amount' => '40',
        'discount_type' => 'percentage',
        'discount_value' => '7.50',
        'pricing_category' => 'Grands comptes',
        'currency' => 'EUR',
        'billing_notes' => 'Note initiale',
        'commercial_notes' => 'Condition initiale',
    ]);

    app(UpdateClientCommercialCondition::class)->handle($actor, $client, $condition->id, [
        'payment_term_days' => 45,
        'payment_due_rule' => 'end_of_month',
        'payment_method' => 'Prélèvement',
        'billing_address_id' => null,
        'late_payment_penalty_rate' => '15',
        'recovery_fee_amount' => '50',
        'discount_type' => 'fixed_amount',
        'discount_value' => '250',
        'pricing_category' => 'PME',
        'currency' => 'EUR',
        'billing_notes' => 'Note mise à jour',
        'commercial_notes' => 'Condition mise à jour',
    ]);

    Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->assertSee('Création des conditions commerciales')
        ->assertSee('Modification des conditions commerciales')
        ->assertSee('Délai de paiement')
        ->assertSee('30 jours')
        ->assertSee('45 jours')
        ->assertSee('À compter de la date de facture')
        ->assertSee('Fin de mois')
        ->assertSee('Virement')
        ->assertSee('Prélèvement')
        ->assertSee('Facturation siège — Paris')
        ->assertSee('Aucune adresse')
        ->assertSee('Pourcentage')
        ->assertSee('Montant fixe')
        ->assertSee('7,50 %')
        ->assertSee('250,00 EUR')
        ->assertSee('12,75 %')
        ->assertSee('40,00 EUR')
        ->assertSee('Note mise à jour')
        ->assertSee('Condition mise à jour')
        ->assertDontSee('discount_type')
        ->assertDontSee('payment_method')
        ->assertDontSee('billing_address_id')
        ->assertDontSee('previous_')
        ->assertDontSee('client_id')
        ->assertDontSee('client_commercial_condition_id');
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
        ->assertSee('Délai de paiement')
        ->assertSee('30 jours')
        ->assertDontSee('payment_term_days');
});
