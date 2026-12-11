<?php

use App\Domains\Clients\Contracts\ClientCommercialConditions;
use App\Domains\Clients\Contracts\ClientCommercialConditionsBillingAddress;
use App\Domains\Clients\Contracts\ClientCommercialConditionsQuery;
use App\Domains\Clients\Contracts\ClientCommercialConditionsResult;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientCommercialCondition;
use App\Domains\Clients\Models\ClientEstablishment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

function readClientCommercialConditions(int $clientId): ?ClientCommercialConditionsResult
{
    return app(ClientCommercialConditions::class)->read(
        new ClientCommercialConditionsQuery($clientId),
    );
}

it('retourne les conditions commerciales complètes d’un client', function (): void {
    $client = Client::factory()->create();
    $address = ClientAddress::factory()->for($client)->create([
        'label' => 'Facturation siège',
        'line_1' => '12 rue de la Paix',
        'line_2' => 'Bâtiment B',
        'line_3' => '3e étage',
        'postal_code' => '44000',
        'city' => 'Nantes',
        'region' => 'Pays de la Loire',
        'country_code' => 'FR',
        'country' => 'France',
    ]);

    $condition = ClientCommercialCondition::factory()->forClient($client)->create([
        'payment_term_days' => 45,
        'payment_due_rule' => 'end_of_month',
        'payment_method' => 'virement',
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

    $result = readClientCommercialConditions($client->id);

    expect($result)->toBeInstanceOf(ClientCommercialConditionsResult::class)
        ->and($result->conditionId)->toBeInt()->toBe($condition->id)
        ->and($result->clientId)->toBeInt()->toBe($client->id)
        ->and($result->paymentTermDays)->toBeInt()->toBe(45)
        ->and($result->paymentDueRule)->toBe('end_of_month')
        ->and($result->paymentMethod)->toBe('virement')
        ->and($result->billingAddressId)->toBeInt()->toBe($address->id)
        ->and($result->billingAddress)->toBeInstanceOf(ClientCommercialConditionsBillingAddress::class)
        ->and($result->billingAddress->id)->toBeInt()->toBe($address->id)
        ->and($result->billingAddress->label)->toBe('Facturation siège')
        ->and($result->billingAddress->line1)->toBe('12 rue de la Paix')
        ->and($result->billingAddress->line2)->toBe('Bâtiment B')
        ->and($result->billingAddress->line3)->toBe('3e étage')
        ->and($result->billingAddress->postalCode)->toBe('44000')
        ->and($result->billingAddress->city)->toBe('Nantes')
        ->and($result->billingAddress->region)->toBe('Pays de la Loire')
        ->and($result->billingAddress->countryCode)->toBe('FR')
        ->and($result->billingAddress->country)->toBe('France')
        ->and($result->billingAddress->establishmentId)->toBeNull()
        ->and($result->billingAddressUnavailable)->toBeFalse()
        ->and($result->latePaymentPenaltyRate)->toBeString()->toBe('12.75')
        ->and($result->recoveryFeeAmount)->toBeString()->toBe('40.00')
        ->and($result->discountType)->toBe('percentage')
        ->and($result->discountValue)->toBeString()->toBe('7.50')
        ->and($result->pricingCategory)->toBe('Grands comptes')
        ->and($result->currency)->toBeString()->toBe('EUR')
        ->and($result->billingNotes)->toBe('Facturation centralisée.')
        ->and($result->commercialNotes)->toBe('Remise négociée annuellement.')
        ->and($result->createdAt)->toBeInstanceOf(CarbonImmutable::class)
        ->and($result->updatedAt)->toBeInstanceOf(CarbonImmutable::class)
        ->and(ClientActivityLog::query()->count())->toBe(0);
});

it('retourne null sans créer de fiche pour un client sans conditions', function (): void {
    $client = Client::factory()->create();
    $conditionCount = ClientCommercialCondition::query()->count();

    expect(readClientCommercialConditions($client->id))->toBeNull()
        ->and(readClientCommercialConditions(999999))->toBeNull()
        ->and(ClientCommercialCondition::query()->count())->toBe($conditionCount)
        ->and(ClientActivityLog::query()->count())->toBe(0);
});

it('conserve les champs facultatifs non renseignés', function (): void {
    $client = Client::factory()->create();
    ClientCommercialCondition::factory()
        ->forClient($client)
        ->withoutOptionalFields()
        ->create();

    $result = readClientCommercialConditions($client->id);

    expect($result)->toBeInstanceOf(ClientCommercialConditionsResult::class)
        ->and($result->paymentTermDays)->toBeNull()
        ->and($result->paymentDueRule)->toBeNull()
        ->and($result->paymentMethod)->toBeNull()
        ->and($result->billingAddressId)->toBeNull()
        ->and($result->billingAddress)->toBeNull()
        ->and($result->billingAddressUnavailable)->toBeFalse()
        ->and($result->latePaymentPenaltyRate)->toBeNull()
        ->and($result->recoveryFeeAmount)->toBeNull()
        ->and($result->discountType)->toBeNull()
        ->and($result->discountValue)->toBeNull()
        ->and($result->pricingCategory)->toBeNull()
        ->and($result->currency)->toBe('EUR')
        ->and($result->billingNotes)->toBeNull()
        ->and($result->commercialNotes)->toBeNull();
});

it('conserve les valeurs égales à zéro', function (): void {
    $client = Client::factory()->create();
    ClientCommercialCondition::factory()->forClient($client)->create([
        'payment_term_days' => 0,
        'discount_type' => 'fixed_amount',
        'discount_value' => '0.00',
        'late_payment_penalty_rate' => '0.00',
        'recovery_fee_amount' => '0.00',
    ]);

    $result = readClientCommercialConditions($client->id);

    expect($result->paymentTermDays)->toBe(0)
        ->and($result->discountValue)->toBeString()->toBe('0.00')
        ->and($result->latePaymentPenaltyRate)->toBeString()->toBe('0.00')
        ->and($result->recoveryFeeAmount)->toBeString()->toBe('0.00');
});

it('restitue correctement la remise', function (string $type, string $value): void {
    $client = Client::factory()->create();
    ClientCommercialCondition::factory()->forClient($client)->create([
        'discount_type' => $type,
        'discount_value' => $value,
    ]);

    $result = readClientCommercialConditions($client->id);

    expect($result->discountType)->toBe($type)
        ->and($result->discountValue)->toBeString()->toBe($value);
})->with([
    'pourcentage' => ['percentage', '7.50'],
    'montant fixe' => ['fixed_amount', '125.50'],
]);

it('restitue les conditions de paiement', function (int $days, string $rule, string $method): void {
    $client = Client::factory()->create();
    ClientCommercialCondition::factory()->forClient($client)->create([
        'payment_term_days' => $days,
        'payment_due_rule' => $rule,
        'payment_method' => $method,
    ]);

    $result = readClientCommercialConditions($client->id);

    expect($result->paymentTermDays)->toBe($days)
        ->and($result->paymentDueRule)->toBe($rule)
        ->and($result->paymentMethod)->toBe($method);
})->with([
    'à compter de la facture' => [30, 'invoice_date', 'virement'],
    'fin de mois' => [45, 'end_of_month', 'prélèvement'],
]);

it('restitue une adresse de facturation rattachée à un établissement actif', function (): void {
    $client = Client::factory()->create();
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $address = ClientAddress::factory()->forEstablishment($establishment->id)->create([
        'label' => 'Facturation établissement',
        'city' => 'Rennes',
    ]);
    ClientCommercialCondition::factory()->forClient($client)->create([
        'billing_address_id' => $address->id,
    ]);

    $result = readClientCommercialConditions($client->id);

    expect($result->billingAddress)->toBeInstanceOf(ClientCommercialConditionsBillingAddress::class)
        ->and($result->billingAddress->id)->toBe($address->id)
        ->and($result->billingAddress->label)->toBe('Facturation établissement')
        ->and($result->billingAddress->city)->toBe('Rennes')
        ->and($result->billingAddress->establishmentId)->toBe($establishment->id)
        ->and($result->billingAddressUnavailable)->toBeFalse();
});

it('signale une adresse de facturation archivée sans la restituer', function (): void {
    $client = Client::factory()->create();
    $address = ClientAddress::factory()->for($client)->create();
    $address->archive();
    ClientCommercialCondition::factory()->forClient($client)->create([
        'billing_address_id' => $address->id,
    ]);

    $result = readClientCommercialConditions($client->id);

    expect($result->billingAddressId)->toBe($address->id)
        ->and($result->billingAddress)->toBeNull()
        ->and($result->billingAddressUnavailable)->toBeTrue();
});

it('signale une adresse rattachée à un établissement archivé sans la restituer', function (): void {
    $client = Client::factory()->create();
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $address = ClientAddress::factory()->forEstablishment($establishment->id)->create();
    $establishment->archive();
    ClientCommercialCondition::factory()->forClient($client)->create([
        'billing_address_id' => $address->id,
    ]);

    $result = readClientCommercialConditions($client->id);

    expect($result->billingAddressId)->toBe($address->id)
        ->and($result->billingAddress)->toBeNull()
        ->and($result->billingAddressUnavailable)->toBeTrue();
});

it('ne restitue pas une adresse de facturation appartenant à un autre client', function (): void {
    $client = Client::factory()->create();
    $otherAddress = ClientAddress::factory()->create([
        'client_id' => Client::factory()->create()->id,
    ]);
    ClientCommercialCondition::factory()->forClient($client)->create([
        'billing_address_id' => $otherAddress->id,
    ]);

    $result = readClientCommercialConditions($client->id);

    expect($result->billingAddressId)->toBe($otherAddress->id)
        ->and($result->billingAddress)->toBeNull()
        ->and($result->billingAddressUnavailable)->toBeTrue();
});

it('ne restitue pas une adresse rattachée à l’établissement d’un autre client', function (): void {
    $client = Client::factory()->create();
    $otherClient = Client::factory()->create();
    $foreignEstablishment = ClientEstablishment::factory()->for($otherClient)->create();
    $foreignAddress = ClientAddress::factory()
        ->forEstablishment($foreignEstablishment->id)
        ->create();
    ClientCommercialCondition::factory()->forClient($client)->create([
        'billing_address_id' => $foreignAddress->id,
    ]);

    $result = readClientCommercialConditions($client->id);

    expect($result->billingAddressId)->toBe($foreignAddress->id)
        ->and($result->billingAddress)->toBeNull()
        ->and($result->billingAddressUnavailable)->toBeTrue();
});

it('restitue les conditions d’un client archivé', function (): void {
    $client = Client::factory()->create();
    $condition = ClientCommercialCondition::factory()->forClient($client)->create();
    $client->archive();

    $result = readClientCommercialConditions($client->id);

    expect($result)->toBeInstanceOf(ClientCommercialConditionsResult::class)
        ->and($result->conditionId)->toBe($condition->id)
        ->and($result->clientId)->toBe($client->id);
});

it('restitue les conditions d’un client fusionné', function (): void {
    $source = Client::factory()->create();
    $target = Client::factory()->create();
    $condition = ClientCommercialCondition::factory()->forClient($source)->create();
    $source->markMergedInto($target, now());

    $result = readClientCommercialConditions($source->id);

    expect($result)->toBeInstanceOf(ClientCommercialConditionsResult::class)
        ->and($result->conditionId)->toBe($condition->id)
        ->and($result->clientId)->toBe($source->id);
});

it('ne publie aucun événement domaine pendant la lecture', function (): void {
    $client = Client::factory()->create();
    ClientCommercialCondition::factory()->forClient($client)->create();

    $events = [];
    Event::listen('*', function (string $eventName) use (&$events): void {
        $events[] = $eventName;
    });

    readClientCommercialConditions($client->id);

    $domainEvents = collect($events)->reject(
        fn (string $eventName): bool => str_starts_with($eventName, 'eloquent.')
            || str_starts_with($eventName, 'Illuminate\\Database\\Events\\'),
    );

    expect($domainEvents->values()->all())->toBe([]);
});

it('charge l’adresse et l’établissement sans requête N+1', function (): void {
    $client = Client::factory()->create();
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $address = ClientAddress::factory()->forEstablishment($establishment->id)->create();
    ClientCommercialCondition::factory()->forClient($client)->create([
        'billing_address_id' => $address->id,
    ]);

    DB::flushQueryLog();
    DB::enableQueryLog();

    $result = readClientCommercialConditions($client->id);

    $queries = collect(DB::getQueryLog());
    DB::disableQueryLog();

    expect($result)->toBeInstanceOf(ClientCommercialConditionsResult::class)
        ->and($queries->filter(
            fn (array $query): bool => str_contains($query['query'], 'client_commercial_conditions'),
        ))->toHaveCount(1)
        ->and($queries->filter(
            fn (array $query): bool => str_contains($query['query'], 'client_addresses'),
        ))->toHaveCount(1)
        ->and($queries->filter(
            fn (array $query): bool => str_contains($query['query'], 'client_establishments'),
        ))->toHaveCount(1);
});

it('exécute une seule requête sans adresse de facturation', function (): void {
    $client = Client::factory()->create();
    ClientCommercialCondition::factory()->forClient($client)->create();

    DB::flushQueryLog();
    DB::enableQueryLog();

    readClientCommercialConditions($client->id);

    $queries = collect(DB::getQueryLog());
    DB::disableQueryLog();

    expect($queries)->toHaveCount(1);
});

it('exécute deux requêtes avec une adresse de facturation directe', function (): void {
    $client = Client::factory()->create();
    $address = ClientAddress::factory()->for($client)->create();
    ClientCommercialCondition::factory()->forClient($client)->create([
        'billing_address_id' => $address->id,
    ]);

    DB::flushQueryLog();
    DB::enableQueryLog();

    readClientCommercialConditions($client->id);

    $queries = collect(DB::getQueryLog());
    DB::disableQueryLog();

    expect($queries)->toHaveCount(2);
});

it('refuse un identifiant client invalide', function (int $clientId): void {
    expect(fn () => new ClientCommercialConditionsQuery($clientId))
        ->toThrow(InvalidArgumentException::class);
})->with([0, -1]);
