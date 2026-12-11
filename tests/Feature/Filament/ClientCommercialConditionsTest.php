<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientCommercialCondition;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Domains\Clients\Services\ClientCommercialConditionActivityRecorder;
use App\Filament\Pages\ViewClientPage;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function commercialConditionsUiUser(string ...$permissions): User
{
    $user = User::factory()->create();
    $user->givePermissionTo(array_merge(['identity.admin_panel.access'], array_values($permissions)));
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function commercialConditionsUiViewer(): User
{
    return commercialConditionsUiUser('clients.clients.view', 'clients.conditions_commerciales.view');
}

function commercialConditionsUiCreator(): User
{
    return commercialConditionsUiUser(
        'clients.clients.view',
        'clients.conditions_commerciales.view',
        'clients.conditions_commerciales.create',
    );
}

function commercialConditionsUiEditor(): User
{
    return commercialConditionsUiUser(
        'clients.clients.view',
        'clients.conditions_commerciales.view',
        'clients.conditions_commerciales.update',
    );
}

it('affiche l’onglet et les conditions commerciales formatées', function (): void {
    $client = Client::factory()->create();
    $address = ClientAddress::factory()->create([
        'client_id' => $client->id,
        'label' => 'Facturation siège',
        'line_1' => '1 rue de la Paix',
        'postal_code' => '75001',
        'city' => 'Paris',
    ]);

    ClientCommercialCondition::factory()->forClient($client)->create([
        'payment_term_days' => 45,
        'payment_due_rule' => 'invoice_date',
        'payment_method' => 'Virement',
        'billing_address_id' => $address->id,
        'late_payment_penalty_rate' => '12.75',
        'recovery_fee_amount' => '40.00',
        'discount_type' => 'percentage',
        'discount_value' => '7.50',
        'pricing_category' => 'Grands comptes',
        'currency' => 'EUR',
        'billing_notes' => 'Note de facturation',
        'commercial_notes' => 'Note commerciale',
    ]);

    Livewire::actingAs(commercialConditionsUiViewer())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'commercial_conditions')
        ->assertSee('Conditions commerciales')
        ->assertSee('45 jours')
        ->assertSee('À compter de la date de facture')
        ->assertSee('Virement')
        ->assertSee('12,75 %')
        ->assertSee('40,00 EUR')
        ->assertSee('Pourcentage')
        ->assertSee('7,50 %')
        ->assertSee('Grands comptes')
        ->assertSee('Facturation siège')
        ->assertSee('1 rue de la Paix')
        ->assertSee('75001 Paris')
        ->assertSee('Note de facturation')
        ->assertSee('Note commerciale')
        ->assertDontSee('invoice_date')
        ->assertDontSee('percentage');
});

it('traduit le mode d’échéance fin de mois et la remise en montant fixe', function (): void {
    $client = Client::factory()->create();

    ClientCommercialCondition::factory()->forClient($client)->create([
        'payment_due_rule' => 'end_of_month',
        'discount_type' => 'fixed_amount',
        'discount_value' => '250.00',
        'currency' => 'CHF',
    ]);

    Livewire::actingAs(commercialConditionsUiViewer())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'commercial_conditions')
        ->assertSee('Fin de mois')
        ->assertSee('Montant fixe')
        ->assertSee('250,00 CHF')
        ->assertDontSee('end_of_month')
        ->assertDontSee('fixed_amount');
});

it('présente proprement les valeurs nulles', function (): void {
    $client = Client::factory()->create();

    ClientCommercialCondition::factory()->forClient($client)->withoutOptionalFields()->create();

    Livewire::actingAs(commercialConditionsUiViewer())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'commercial_conditions')
        ->assertSee('Non renseigné')
        ->assertSee('Non renseignée')
        ->assertSee('Non renseignées')
        ->assertSee('EUR');
});

it('affiche un état vide et le bouton de création uniquement avec la permission', function (): void {
    $client = Client::factory()->create();

    Livewire::actingAs(commercialConditionsUiCreator())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'commercial_conditions')
        ->assertSee('Aucune condition commerciale n’a encore été définie pour ce client.')
        ->assertSee('Définir les conditions commerciales')
        ->assertActionVisible('createCommercialCondition');

    expect(ClientCommercialCondition::query()->count())->toBe(0);

    Livewire::actingAs(commercialConditionsUiViewer())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'commercial_conditions')
        ->assertSee('Aucune condition commerciale n’a encore été définie pour ce client.')
        ->assertDontSee('Définir les conditions commerciales')
        ->assertActionHidden('createCommercialCondition');
});

it('masque l’onglet et les données commerciales sans permission de consultation', function (): void {
    $client = Client::factory()->create();
    ClientCommercialCondition::factory()->forClient($client)->create([
        'pricing_category' => 'Donnée confidentielle',
        'billing_notes' => 'Note confidentielle',
    ]);

    $component = Livewire::actingAs(commercialConditionsUiUser('clients.clients.view'))
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->assertDontSee('Conditions commerciales')
        ->assertDontSee('Donnée confidentielle')
        ->assertDontSee('Note confidentielle');

    $component->set('activeTab', 'commercial_conditions')
        ->assertSet('activeTab', 'general');

    expect($component->instance()->getViewData()['commercialConditions'])->toBeNull()
        ->and($component->instance()->record->relationLoaded('commercialConditions'))->toBeFalse();
});

it('affiche une adresse de facturation archivée sans erreur', function (): void {
    $client = Client::factory()->create();
    $address = ClientAddress::factory()->create([
        'client_id' => $client->id,
        'label' => 'Facturation archivée',
        'city' => 'Nantes',
    ]);
    $address->archive();

    ClientCommercialCondition::factory()->forClient($client)->create([
        'billing_address_id' => $address->id,
    ]);

    Livewire::actingAs(commercialConditionsUiViewer())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'commercial_conditions')
        ->assertSee('Facturation archivée')
        ->assertSee('Archivée')
        ->assertSee('Nantes');
});

it('affiche et conserve une adresse rattachée à un établissement archivé', function (): void {
    $client = Client::factory()->create();
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $address = ClientAddress::factory()->forEstablishment($establishment->id)->create([
        'label' => 'Facturation établissement archivé',
        'city' => 'Rennes',
    ]);
    $establishment->archive();
    $condition = ClientCommercialCondition::factory()->forClient($client)->create([
        'billing_address_id' => $address->id,
        'billing_notes' => 'Ancienne note',
    ]);

    Livewire::actingAs(commercialConditionsUiViewer())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'commercial_conditions')
        ->assertSee('Facturation établissement archivé')
        ->assertSee('Établissement archivé')
        ->assertSee('Rennes');

    Livewire::actingAs(commercialConditionsUiEditor())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->mountAction('updateCommercialCondition')
        ->assertMountedActionModalSee('L’adresse actuelle n’est plus active')
        ->fillForm(['billing_notes' => 'Nouvelle note'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($condition->fresh()->billing_address_id)->toBe($address->id);
});

it('crée les conditions commerciales via l’action métier', function (): void {
    $client = Client::factory()->create();
    $address = ClientAddress::factory()->create(['client_id' => $client->id]);

    $component = Livewire::actingAs(commercialConditionsUiCreator())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->callAction('createCommercialCondition', data: [
            'payment_term_days' => 30,
            'payment_due_rule' => 'invoice_date',
            'payment_method' => 'Virement',
            'billing_address_id' => $address->id,
            'late_payment_penalty_rate' => '10.50',
            'recovery_fee_amount' => '40.00',
            'discount_type' => 'percentage',
            'discount_value' => '5.00',
            'pricing_category' => 'PME',
            'currency' => 'EUR',
            'billing_notes' => 'Note de facturation',
            'commercial_notes' => 'Note commerciale',
        ])
        ->assertHasNoActionErrors()
        ->assertNotified('Conditions commerciales créées');

    $condition = ClientCommercialCondition::query()->sole();

    expect($condition->client_id)->toBe($client->id)
        ->and($condition->payment_term_days)->toBe(30)
        ->and($condition->discount_value)->toBe('5.00')
        ->and(ClientActivityLog::query()
            ->where('action', ClientCommercialConditionActivityRecorder::ACTION_CREATED)
            ->count())->toBe(1);

    $component
        ->set('activeTab', 'commercial_conditions')
        ->assertSee('30 jours')
        ->assertSee('5,00 %')
        ->assertActionHidden('createCommercialCondition')
        ->assertActionHidden('updateCommercialCondition');
});

it('révérifie la permission de création après le montage de l’action', function (): void {
    $client = Client::factory()->create();
    $user = commercialConditionsUiCreator();

    $component = Livewire::actingAs($user)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->mountAction('createCommercialCondition');

    $user->revokePermissionTo('clients.conditions_commerciales.create');

    $component
        ->call('createCommercialCondition', ['payment_term_days' => 30])
        ->assertForbidden();

    expect(ClientCommercialCondition::query()->count())->toBe(0);
});

it('refuse la création sans permission côté serveur', function (): void {
    $client = Client::factory()->create();

    $component = Livewire::actingAs(commercialConditionsUiViewer())
        ->test(ViewClientPage::class, ['client' => $client->id]);

    $component
        ->assertActionHidden('createCommercialCondition')
        ->call('createCommercialCondition', ['payment_term_days' => 30])
        ->assertForbidden();

    expect(ClientCommercialCondition::query()->count())->toBe(0);
});

it('ne propose pas la création lorsqu’une fiche existe déjà et la refuse côté serveur', function (): void {
    $client = Client::factory()->create();
    ClientCommercialCondition::factory()->forClient($client)->create();

    $component = Livewire::actingAs(commercialConditionsUiCreator())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'commercial_conditions');

    $component
        ->assertActionHidden('createCommercialCondition')
        ->call('createCommercialCondition', ['payment_term_days' => 30])
        ->assertForbidden();

    expect(ClientCommercialCondition::query()->count())->toBe(1);
});

it('affiche les erreurs métier de création dans le formulaire', function (): void {
    $client = Client::factory()->create();
    $otherClient = Client::factory()->create();
    $otherAddress = ClientAddress::factory()->create(['client_id' => $otherClient->id]);

    Livewire::actingAs(commercialConditionsUiCreator())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->callAction('createCommercialCondition', data: [
            'payment_term_days' => 30,
            'billing_address_id' => $otherAddress->id,
        ])
        ->assertHasActionErrors(['billing_address_id']);

    expect(ClientCommercialCondition::query()->count())->toBe(0);
});

it('refuse la création sur un client archivé ou fusionné', function (string $state): void {
    $client = Client::factory()->create();

    if ($state === 'archived') {
        $client->archive();
    } else {
        $client->markMergedInto(Client::factory()->create(), now());
    }

    $actor = commercialConditionsUiUser(
        'clients.clients.view',
        'clients.archives.view',
        'clients.conditions_commerciales.view',
        'clients.conditions_commerciales.create',
    );

    $component = Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'commercial_conditions')
        ->assertActionHidden('createCommercialCondition');

    $component
        ->call('createCommercialCondition', ['payment_term_days' => 30])
        ->assertForbidden();

    expect(ClientCommercialCondition::query()->count())->toBe(0);
})->with(['archived', 'merged']);

it('propose uniquement les adresses actives du client et de ses établissements actifs', function (): void {
    $client = Client::factory()->create();
    $activeAddress = ClientAddress::factory()->create([
        'client_id' => $client->id,
        'label' => 'Adresse active',
    ]);
    $archivedAddress = ClientAddress::factory()->create([
        'client_id' => $client->id,
        'label' => 'Adresse archivée',
    ]);
    $archivedAddress->archive();

    $activeEstablishment = ClientEstablishment::factory()->for($client)->create();
    $activeEstablishmentAddress = ClientAddress::factory()->forEstablishment($activeEstablishment->id)->create([
        'label' => 'Adresse établissement actif',
    ]);

    $archivedEstablishment = ClientEstablishment::factory()->for($client)->create();
    $archivedEstablishmentAddress = ClientAddress::factory()->forEstablishment($archivedEstablishment->id)->create([
        'label' => 'Adresse établissement archivé',
    ]);
    $archivedEstablishment->archive();

    Livewire::actingAs(commercialConditionsUiCreator())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->mountAction('createCommercialCondition')
        ->assertMountedActionModalSee('Adresse active')
        ->assertMountedActionModalSee('Adresse établissement actif')
        ->assertMountedActionModalDontSee('Adresse archivée')
        ->assertMountedActionModalDontSee('Adresse établissement archivé');
});

it('présente les valeurs existantes et modifie les conditions via l’action métier', function (): void {
    $client = Client::factory()->create();
    $condition = ClientCommercialCondition::factory()->forClient($client)->create([
        'payment_term_days' => 30,
        'payment_due_rule' => 'invoice_date',
        'discount_type' => 'percentage',
        'discount_value' => '5.00',
        'currency' => 'EUR',
        'billing_notes' => 'Ancienne note',
    ]);

    $component = Livewire::actingAs(commercialConditionsUiEditor())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->mountAction('updateCommercialCondition')
        ->assertSchemaStateSet([
            'payment_term_days' => 30,
            'payment_due_rule' => 'invoice_date',
            'discount_type' => 'percentage',
            'discount_value' => '5.00',
            'currency' => 'EUR',
            'billing_notes' => 'Ancienne note',
        ])
        ->fillForm(['billing_notes' => 'Nouvelle note'])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified('Conditions commerciales modifiées');

    $condition->refresh();

    expect($condition->billing_notes)->toBe('Nouvelle note')
        ->and($condition->payment_term_days)->toBe(30)
        ->and($condition->discount_type)->toBe('percentage')
        ->and($condition->discount_value)->toBe('5.00')
        ->and(ClientActivityLog::query()
            ->where('action', ClientCommercialConditionActivityRecorder::ACTION_UPDATED)
            ->count())->toBe(1);

    $component
        ->set('activeTab', 'history')
        ->assertSee('Modification des conditions commerciales');
});

it('refuse la modification sans permission côté serveur', function (): void {
    $client = Client::factory()->create();
    $condition = ClientCommercialCondition::factory()->forClient($client)->create([
        'billing_notes' => 'Ancienne note',
    ]);

    $component = Livewire::actingAs(commercialConditionsUiViewer())
        ->test(ViewClientPage::class, ['client' => $client->id]);

    $component
        ->assertActionHidden('updateCommercialCondition')
        ->call('updateCommercialCondition', ['billing_notes' => 'Note forgée'])
        ->assertForbidden();

    expect($condition->fresh()->billing_notes)->toBe('Ancienne note');
});

it('révérifie la permission de modification après le montage de l’action', function (): void {
    $client = Client::factory()->create();
    $condition = ClientCommercialCondition::factory()->forClient($client)->create([
        'billing_notes' => 'Ancienne note',
    ]);
    $user = commercialConditionsUiEditor();

    $component = Livewire::actingAs($user)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->mountAction('updateCommercialCondition')
        ->fillForm(['billing_notes' => 'Nouvelle note']);

    $user->revokePermissionTo('clients.conditions_commerciales.update');

    $component
        ->call('updateCommercialCondition', ['billing_notes' => 'Nouvelle note'])
        ->assertForbidden();

    expect($condition->fresh()->billing_notes)->toBe('Ancienne note');
});

it('transmet toujours le couple type et valeur de remise', function (): void {
    $client = Client::factory()->create();
    $condition = ClientCommercialCondition::factory()->forClient($client)->create([
        'discount_type' => null,
        'discount_value' => null,
    ]);

    Livewire::actingAs(commercialConditionsUiEditor())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->mountAction('updateCommercialCondition')
        ->fillForm([
            'discount_type' => 'fixed_amount',
            'discount_value' => '125.50',
        ])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $condition->refresh();

    expect($condition->discount_type)->toBe('fixed_amount')
        ->and($condition->discount_value)->toBe('125.50')
        ->and(ClientActivityLog::query()
            ->where('action', ClientCommercialConditionActivityRecorder::ACTION_UPDATED)
            ->sole()
            ->context['changed_fields'])->toBe(['discount_type', 'discount_value']);
});

it('permet de retirer une adresse de facturation archivée', function (): void {
    $client = Client::factory()->create();
    $address = ClientAddress::factory()->create(['client_id' => $client->id]);
    $address->archive();
    $condition = ClientCommercialCondition::factory()->forClient($client)->create([
        'billing_address_id' => $address->id,
    ]);

    Livewire::actingAs(commercialConditionsUiEditor())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->mountAction('updateCommercialCondition')
        ->fillForm(['clear_archived_billing_address' => true])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($condition->fresh()->billing_address_id)->toBeNull();
});

it('refuse la modification sur un client archivé ou fusionné', function (string $state): void {
    $client = Client::factory()->create();
    $condition = ClientCommercialCondition::factory()->forClient($client)->create([
        'billing_notes' => 'Ancienne note',
    ]);

    if ($state === 'archived') {
        $client->archive();
    } else {
        $client->markMergedInto(Client::factory()->create(), now());
    }

    $actor = commercialConditionsUiUser(
        'clients.clients.view',
        'clients.archives.view',
        'clients.conditions_commerciales.view',
        'clients.conditions_commerciales.update',
    );

    $component = Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'commercial_conditions')
        ->assertActionHidden('updateCommercialCondition');

    $component
        ->call('updateCommercialCondition', ['billing_notes' => 'Note forgée'])
        ->assertForbidden();

    expect($condition->fresh()->billing_notes)->toBe('Ancienne note');
})->with(['archived', 'merged']);

it('résout toujours la fiche depuis le client courant lors d’une modification', function (): void {
    $client = Client::factory()->create();
    $otherClient = Client::factory()->create();
    $condition = ClientCommercialCondition::factory()->forClient($client)->create([
        'billing_notes' => 'Note du client courant',
    ]);
    $otherCondition = ClientCommercialCondition::factory()->forClient($otherClient)->create([
        'billing_notes' => 'Note de l’autre client',
    ]);

    Livewire::actingAs(commercialConditionsUiEditor())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->call('updateCommercialCondition', [
            'client_commercial_condition_id' => $otherCondition->id,
            'billing_notes' => 'Note mise à jour',
        ]);

    expect($condition->fresh()->billing_notes)->toBe('Note mise à jour')
        ->and($otherCondition->fresh()->billing_notes)->toBe('Note de l’autre client');
});

it('affiche les erreurs métier de validation dans le formulaire', function (): void {
    $client = Client::factory()->create();
    $condition = ClientCommercialCondition::factory()->forClient($client)->create([
        'discount_type' => 'percentage',
        'discount_value' => '5.00',
    ]);

    Livewire::actingAs(commercialConditionsUiEditor())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->mountAction('updateCommercialCondition')
        ->fillForm([
            'discount_type' => 'percentage',
            'discount_value' => '150.00',
        ])
        ->callMountedAction()
        ->assertHasActionErrors(['discount_value']);

    expect($condition->fresh()->discount_value)->toBe('5.00')
        ->and(ClientActivityLog::query()
            ->where('action', ClientCommercialConditionActivityRecorder::ACTION_UPDATED)
            ->count())->toBe(0);
});

it('conserve une adresse de facturation archivée lors d’une modification partielle', function (): void {
    $client = Client::factory()->create();
    $address = ClientAddress::factory()->create([
        'client_id' => $client->id,
        'label' => 'Adresse archivée',
    ]);
    $address->archive();
    $condition = ClientCommercialCondition::factory()->forClient($client)->create([
        'billing_address_id' => $address->id,
        'billing_notes' => 'Ancienne note',
    ]);

    Livewire::actingAs(commercialConditionsUiEditor())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->mountAction('updateCommercialCondition')
        ->assertMountedActionModalSee('L’adresse actuelle n’est plus active')
        ->fillForm(['billing_notes' => 'Nouvelle note'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $condition->refresh();

    expect($condition->billing_notes)->toBe('Nouvelle note')
        ->and($condition->billing_address_id)->toBe($address->id);
});
