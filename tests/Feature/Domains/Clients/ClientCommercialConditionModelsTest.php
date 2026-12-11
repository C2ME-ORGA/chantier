<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientCommercialCondition;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('crée une fiche de conditions commerciales avec ses valeurs typées', function (): void {
    $client = Client::factory()->create();
    $address = ClientAddress::factory()->for($client)->create();

    $condition = ClientCommercialCondition::factory()
        ->forClient($client)
        ->create([
            'payment_term_days' => 45,
            'payment_due_rule' => 'end_of_month',
            'payment_method' => 'bank_transfer',
            'billing_address_id' => $address->id,
            'late_payment_penalty_rate' => '12.75',
            'recovery_fee_amount' => '40.00',
            'discount_type' => 'percentage',
            'discount_value' => '7.50',
            'pricing_category' => 'Grands comptes',
            'currency' => 'EUR',
            'billing_notes' => 'Facturation centralisée.',
            'commercial_notes' => 'Remise négociée annuellement.',
        ]);

    $condition->refresh();

    expect($condition->client_id)->toBe($client->id)
        ->and($condition->payment_term_days)->toBe(45)
        ->and($condition->payment_due_rule)->toBe('end_of_month')
        ->and($condition->payment_method)->toBe('bank_transfer')
        ->and($condition->billing_address_id)->toBe($address->id)
        ->and($condition->late_payment_penalty_rate)->toBe('12.75')
        ->and($condition->recovery_fee_amount)->toBe('40.00')
        ->and($condition->discount_type)->toBe('percentage')
        ->and($condition->discount_value)->toBe('7.50')
        ->and($condition->pricing_category)->toBe('Grands comptes')
        ->and($condition->currency)->toBe('EUR')
        ->and($condition->billing_notes)->toBe('Facturation centralisée.')
        ->and($condition->commercial_notes)->toBe('Remise négociée annuellement.');
});

it('expose la fiche de conditions commerciales depuis le client', function (): void {
    $client = Client::factory()->create();
    $condition = ClientCommercialCondition::factory()->forClient($client)->create();

    expect($client->fresh()->commercialConditions->is($condition))->toBeTrue();
});

it('expose le client depuis la fiche de conditions commerciales', function (): void {
    $client = Client::factory()->create();
    $condition = ClientCommercialCondition::factory()->forClient($client)->create();

    expect($condition->client->is($client))->toBeTrue();
});

it('refuse une seconde fiche de conditions commerciales pour le même client', function (): void {
    $client = Client::factory()->create();
    ClientCommercialCondition::factory()->forClient($client)->create();

    expect(fn () => ClientCommercialCondition::factory()->forClient($client)->create())
        ->toThrow(QueryException::class);
});

it('refuse une fiche rattachée à un client inexistant', function (): void {
    expect(fn () => ClientCommercialCondition::factory()->create(['client_id' => 999999]))
        ->toThrow(QueryException::class);
});

it('empêche la suppression physique d’un client référencé', function (): void {
    $condition = ClientCommercialCondition::factory()->create();

    expect(fn () => DB::table('clients')->where('id', $condition->client_id)->delete())
        ->toThrow(QueryException::class);
});

it('refuse une adresse de facturation inexistante', function (): void {
    expect(fn () => ClientCommercialCondition::factory()->create(['billing_address_id' => 999999]))
        ->toThrow(QueryException::class);
});

it('conserve les conditions commerciales lorsque l’adresse de facturation est supprimée', function (): void {
    $client = Client::factory()->create();
    $address = ClientAddress::factory()->for($client)->create();
    $condition = ClientCommercialCondition::factory()
        ->forClient($client)
        ->create(['billing_address_id' => $address->id]);

    DB::table('client_addresses')->where('id', $address->id)->delete();

    $condition->refresh();

    expect($condition->exists)->toBeTrue()
        ->and($condition->billing_address_id)->toBeNull();
});

it('applique la devise EUR par défaut au niveau de la base de données', function (): void {
    $client = Client::factory()->create();

    $id = DB::table('client_commercial_conditions')->insertGetId([
        'client_id' => $client->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(DB::table('client_commercial_conditions')->where('id', $id)->value('currency'))->toBe('EUR');
});

it('persiste les deux types de remise', function (): void {
    $percentage = ClientCommercialCondition::factory()->percentageDiscount(7.5)->create();
    $fixedAmount = ClientCommercialCondition::factory()->fixedAmountDiscount(250)->create();

    $percentage->refresh();
    $fixedAmount->refresh();

    expect($percentage->discount_type)->toBe('percentage')
        ->and($percentage->discount_value)->toBe('7.50')
        ->and($fixedAmount->discount_type)->toBe('fixed_amount')
        ->and($fixedAmount->discount_value)->toBe('250.00');
});

it('persiste les deux modes d’échéance', function (): void {
    $invoiceDate = ClientCommercialCondition::factory()->invoiceDate()->create();
    $endOfMonth = ClientCommercialCondition::factory()->endOfMonth()->create();

    $invoiceDate->refresh();
    $endOfMonth->refresh();

    expect($invoiceDate->payment_due_rule)->toBe('invoice_date')
        ->and($endOfMonth->payment_due_rule)->toBe('end_of_month');
});

it('accepte une fiche sans aucun champ facultatif', function (): void {
    $condition = ClientCommercialCondition::factory()->withoutOptionalFields()->create();
    $condition->refresh();

    expect($condition->payment_term_days)->toBeNull()
        ->and($condition->payment_due_rule)->toBeNull()
        ->and($condition->payment_method)->toBeNull()
        ->and($condition->billing_address_id)->toBeNull()
        ->and($condition->late_payment_penalty_rate)->toBeNull()
        ->and($condition->recovery_fee_amount)->toBeNull()
        ->and($condition->discount_type)->toBeNull()
        ->and($condition->discount_value)->toBeNull()
        ->and($condition->pricing_category)->toBeNull()
        ->and($condition->billing_notes)->toBeNull()
        ->and($condition->commercial_notes)->toBeNull()
        ->and($condition->currency)->toBe('EUR');
});
