<?php

use App\Domains\Clients\Actions\CreateClientCommercialCondition;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientCommercialCondition;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function commercialConditionValidationUser(): User
{
    $user = User::factory()->create();
    $user->assignRole('ADM');

    return $user;
}

function commercialConditionValidationInput(array $overrides = []): array
{
    return array_merge([
        'payment_term_days' => 30,
        'payment_due_rule' => 'invoice_date',
        'payment_method' => 'bank_transfer',
        'late_payment_penalty_rate' => '10.50',
        'recovery_fee_amount' => '40.00',
        'currency' => 'EUR',
    ], $overrides);
}

function createCommercialConditionWithInvalidInput(array $overrides): void
{
    app(CreateClientCommercialCondition::class)->handle(
        commercialConditionValidationUser(),
        Client::factory()->create(),
        commercialConditionValidationInput($overrides),
    );
}

it('refuse un type de remise inconnu', function (): void {
    expect(fn () => createCommercialConditionWithInvalidInput([
        'discount_type' => 'unknown',
        'discount_value' => '5.00',
    ]))->toThrow(ValidationException::class, 'Le type de remise est invalide.');

    expect(ClientCommercialCondition::query()->count())->toBe(0);
});

it('refuse une remise dont le type et la valeur ne sont pas fournis ensemble', function (array $overrides): void {
    expect(fn () => createCommercialConditionWithInvalidInput($overrides))
        ->toThrow(ValidationException::class);

    expect(ClientCommercialCondition::query()->count())->toBe(0);
})->with([
    'type seul' => [['discount_type' => 'percentage']],
    'valeur seule' => [['discount_value' => '5.00']],
]);

it('refuse une remise en pourcentage supérieure à 100', function (): void {
    expect(fn () => createCommercialConditionWithInvalidInput([
        'discount_type' => 'percentage',
        'discount_value' => '100.01',
    ]))->toThrow(ValidationException::class, 'La remise en pourcentage ne peut pas dépasser 100.');

    expect(ClientCommercialCondition::query()->count())->toBe(0);
});

it('refuse une valeur négative', function (array $overrides): void {
    expect(fn () => createCommercialConditionWithInvalidInput($overrides))
        ->toThrow(ValidationException::class);

    expect(ClientCommercialCondition::query()->count())->toBe(0);
})->with([
    'jours de règlement' => [['payment_term_days' => -1]],
    'taux de pénalité' => [['late_payment_penalty_rate' => '-1.00']],
    'indemnité de recouvrement' => [['recovery_fee_amount' => '-0.01']],
    'remise fixe' => [['discount_type' => 'fixed_amount', 'discount_value' => '-0.01']],
]);

it('refuse un mode d’échéance inconnu', function (): void {
    expect(fn () => createCommercialConditionWithInvalidInput([
        'payment_due_rule' => 'end_of_year',
    ]))->toThrow(ValidationException::class, 'Le mode d’échéance est invalide.');

    expect(ClientCommercialCondition::query()->count())->toBe(0);
});

it('refuse une devise au format invalide', function (string $currency): void {
    expect(fn () => createCommercialConditionWithInvalidInput(['currency' => $currency]))
        ->toThrow(ValidationException::class);

    expect(ClientCommercialCondition::query()->count())->toBe(0);
})->with(['EURO', 'EU', '12', 'EU1']);

it('refuse un taux de pénalité hors précision autorisée', function (string $rate): void {
    expect(fn () => createCommercialConditionWithInvalidInput(['late_payment_penalty_rate' => $rate]))
        ->toThrow(ValidationException::class);

    expect(ClientCommercialCondition::query()->count())->toBe(0);
})->with(['10.555', '1000.00']);

it('refuse un montant de recouvrement hors précision autorisée', function (string $amount): void {
    expect(fn () => createCommercialConditionWithInvalidInput(['recovery_fee_amount' => $amount]))
        ->toThrow(ValidationException::class);

    expect(ClientCommercialCondition::query()->count())->toBe(0);
})->with(['10.555', '10000000000000.00']);

it('refuse un nombre de jours de règlement hors limites ou non entier', function (mixed $days): void {
    expect(fn () => createCommercialConditionWithInvalidInput(['payment_term_days' => $days]))
        ->toThrow(ValidationException::class);

    expect(ClientCommercialCondition::query()->count())->toBe(0);
})->with(['366', '30.5', 'invalide']);

it('refuse un mode de paiement trop long', function (): void {
    expect(fn () => createCommercialConditionWithInvalidInput([
        'payment_method' => str_repeat('a', 51),
    ]))->toThrow(ValidationException::class);

    expect(ClientCommercialCondition::query()->count())->toBe(0);
});

it('refuse une catégorie tarifaire trop longue', function (): void {
    expect(fn () => createCommercialConditionWithInvalidInput([
        'pricing_category' => str_repeat('a', 101),
    ]))->toThrow(ValidationException::class);

    expect(ClientCommercialCondition::query()->count())->toBe(0);
});

it('refuse des notes de facturation trop longues', function (): void {
    expect(fn () => createCommercialConditionWithInvalidInput([
        'billing_notes' => str_repeat('a', 5001),
    ]))->toThrow(ValidationException::class);

    expect(ClientCommercialCondition::query()->count())->toBe(0);
});

it('refuse une adresse de facturation inexistante', function (): void {
    expect(fn () => createCommercialConditionWithInvalidInput([
        'billing_address_id' => 999999,
    ]))->toThrow(ValidationException::class);

    expect(ClientCommercialCondition::query()->count())->toBe(0);
});

it('refuse l’adresse d’un établissement appartenant à un autre client', function (): void {
    $client = Client::factory()->create();
    $otherClient = Client::factory()->create();
    $otherEstablishment = ClientEstablishment::factory()->for($otherClient)->create();
    $address = ClientAddress::factory()->forEstablishment($otherEstablishment->id)->create();

    expect(fn () => app(CreateClientCommercialCondition::class)->handle(
        commercialConditionValidationUser(),
        $client,
        commercialConditionValidationInput(['billing_address_id' => $address->id]),
    ))->toThrow(ValidationException::class);

    expect(ClientCommercialCondition::query()->count())->toBe(0);
});

it('refuse l’adresse d’un établissement archivé du client', function (): void {
    $client = Client::factory()->create();
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $address = ClientAddress::factory()->forEstablishment($establishment->id)->create();
    $establishment->archive();

    expect(fn () => app(CreateClientCommercialCondition::class)->handle(
        commercialConditionValidationUser(),
        $client,
        commercialConditionValidationInput(['billing_address_id' => $address->id]),
    ))->toThrow(ValidationException::class);

    expect(ClientCommercialCondition::query()->count())->toBe(0);
});

it('accepte une devise en minuscules et la normalise', function (): void {
    $condition = app(CreateClientCommercialCondition::class)->handle(
        commercialConditionValidationUser(),
        Client::factory()->create(),
        commercialConditionValidationInput(['currency' => 'usd']),
    );

    expect($condition->currency)->toBe('USD');
});
