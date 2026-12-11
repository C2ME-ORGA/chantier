<?php

use App\Domains\Clients\Actions\CreateClientCommercialCondition;
use App\Domains\Clients\Actions\UpdateClientCommercialCondition;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientCommercialCondition;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use RuntimeException;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function commercialConditionActionManager(): User
{
    $user = User::factory()->create();
    $user->assignRole('ADM');

    return $user;
}

function commercialConditionActionInput(array $overrides = []): array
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

it('crée une fiche complète avec ses conditions de règlement et sa remise', function (): void {
    $client = Client::factory()->create();
    $address = ClientAddress::factory()->create(['client_id' => $client->id]);

    $condition = app(CreateClientCommercialCondition::class)->handle(
        commercialConditionActionManager(),
        $client,
        commercialConditionActionInput([
            'billing_address_id' => $address->id,
            'discount_type' => 'percentage',
            'discount_value' => 7.5,
            'pricing_category' => 'Grands comptes',
            'billing_notes' => 'Facturation centralisée.',
            'commercial_notes' => 'Remise négociée annuellement.',
        ]),
    );

    expect($condition->client_id)->toBe($client->id)
        ->and($condition->payment_term_days)->toBe(30)
        ->and($condition->payment_due_rule)->toBe('invoice_date')
        ->and($condition->payment_method)->toBe('bank_transfer')
        ->and($condition->billing_address_id)->toBe($address->id)
        ->and($condition->late_payment_penalty_rate)->toBe('10.50')
        ->and($condition->recovery_fee_amount)->toBe('40.00')
        ->and($condition->discount_type)->toBe('percentage')
        ->and($condition->discount_value)->toBe('7.50')
        ->and($condition->pricing_category)->toBe('Grands comptes')
        ->and($condition->currency)->toBe('EUR')
        ->and($condition->billing_notes)->toBe('Facturation centralisée.')
        ->and($condition->commercial_notes)->toBe('Remise négociée annuellement.');
});

it('crée une fiche minimale avec la devise EUR par défaut', function (): void {
    $client = Client::factory()->create();

    $condition = app(CreateClientCommercialCondition::class)->handle(
        commercialConditionActionManager(),
        $client,
        [],
    );

    expect($condition->client_id)->toBe($client->id)
        ->and($condition->payment_term_days)->toBeNull()
        ->and($condition->payment_due_rule)->toBeNull()
        ->and($condition->payment_method)->toBeNull()
        ->and($condition->billing_address_id)->toBeNull()
        ->and($condition->late_payment_penalty_rate)->toBeNull()
        ->and($condition->recovery_fee_amount)->toBeNull()
        ->and($condition->discount_type)->toBeNull()
        ->and($condition->discount_value)->toBeNull()
        ->and($condition->pricing_category)->toBeNull()
        ->and($condition->currency)->toBe('EUR')
        ->and(ClientCommercialCondition::query()->count())->toBe(1);
});

it('crée une fiche avec une remise en pourcentage', function (): void {
    $condition = app(CreateClientCommercialCondition::class)->handle(
        commercialConditionActionManager(),
        Client::factory()->create(),
        ['discount_type' => 'percentage', 'discount_value' => '12.5'],
    );

    expect($condition->discount_type)->toBe('percentage')
        ->and($condition->discount_value)->toBe('12.50');
});

it('crée une fiche avec une remise en montant fixe', function (): void {
    $condition = app(CreateClientCommercialCondition::class)->handle(
        commercialConditionActionManager(),
        Client::factory()->create(),
        ['discount_type' => 'fixed_amount', 'discount_value' => 250],
    );

    expect($condition->discount_type)->toBe('fixed_amount')
        ->and($condition->discount_value)->toBe('250.00');
});

it('accepte les deux modes d’échéance', function (string $rule): void {
    $condition = app(CreateClientCommercialCondition::class)->handle(
        commercialConditionActionManager(),
        Client::factory()->create(),
        ['payment_due_rule' => $rule],
    );

    expect($condition->payment_due_rule)->toBe($rule);
})->with(['invoice_date', 'end_of_month']);

it('accepte une adresse portée par un établissement du client', function (): void {
    $client = Client::factory()->create();
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $address = ClientAddress::factory()->forEstablishment($establishment->id)->create();

    $condition = app(CreateClientCommercialCondition::class)->handle(
        commercialConditionActionManager(),
        $client,
        ['billing_address_id' => $address->id],
    );

    expect($condition->billing_address_id)->toBe($address->id);
});

it('refuse une seconde fiche pour le même client', function (): void {
    $client = Client::factory()->create();
    $action = app(CreateClientCommercialCondition::class);

    $action->handle(commercialConditionActionManager(), $client, []);

    expect(fn () => $action->handle(commercialConditionActionManager(), $client, []))
        ->toThrow(ValidationException::class, 'Ce client possède déjà une fiche de conditions commerciales.');

    expect(ClientCommercialCondition::query()->where('client_id', $client->id)->count())->toBe(1);
});

it('traduit une violation concurrente d’unicité en erreur métier', function (): void {
    $client = Client::factory()->create();
    $inserted = false;
    $event = 'eloquent.creating: '.ClientCommercialCondition::class;

    Event::listen($event, function (ClientCommercialCondition $condition) use (&$inserted, $client): void {
        if ($inserted) {
            return;
        }

        $inserted = true;

        DB::table('client_commercial_conditions')->insert([
            'client_id' => $client->id,
            'currency' => 'EUR',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    });

    try {
        expect(fn () => app(CreateClientCommercialCondition::class)->handle(
            commercialConditionActionManager(),
            $client,
            [],
        ))->toThrow(ValidationException::class, 'Ce client possède déjà une fiche de conditions commerciales.');
    } finally {
        Event::forget($event);
    }

    expect(ClientCommercialCondition::query()->count())->toBe(0);
});

it('refuse de créer des conditions pour un client archivé', function (): void {
    $client = Client::factory()->create();
    $client->archive();

    expect(fn () => app(CreateClientCommercialCondition::class)->handle(
        commercialConditionActionManager(),
        $client,
        [],
    ))->toThrow(ValidationException::class, 'Le client est archivé : aucune modification n’est autorisée.');

    expect(ClientCommercialCondition::query()->count())->toBe(0);
});

it('refuse de créer des conditions pour un client fusionné', function (): void {
    $client = Client::factory()->create();
    $client->markMergedInto(Client::factory()->create(), now());

    expect(fn () => app(CreateClientCommercialCondition::class)->handle(
        commercialConditionActionManager(),
        $client,
        [],
    ))->toThrow(ValidationException::class, 'Le client est fusionné : aucune modification n’est autorisée.');

    expect(ClientCommercialCondition::query()->count())->toBe(0);
});

it('refuse de créer des conditions sans autorisation', function (): void {
    $client = Client::factory()->create();
    $user = User::factory()->create();

    expect(fn () => app(CreateClientCommercialCondition::class)->handle($user, $client, []))
        ->toThrow(AuthorizationException::class);

    expect(ClientCommercialCondition::query()->count())->toBe(0);
});

it('refuse une adresse de facturation appartenant à un autre client', function (): void {
    $client = Client::factory()->create();
    $otherClient = Client::factory()->create();
    $address = ClientAddress::factory()->create(['client_id' => $otherClient->id]);

    expect(fn () => app(CreateClientCommercialCondition::class)->handle(
        commercialConditionActionManager(),
        $client,
        ['billing_address_id' => $address->id],
    ))->toThrow(ValidationException::class, 'L’adresse de facturation est introuvable, archivée ou n’appartient pas à ce client.');

    expect(ClientCommercialCondition::query()->count())->toBe(0);
});

it('refuse une adresse de facturation archivée', function (): void {
    $client = Client::factory()->create();
    $address = ClientAddress::factory()->create(['client_id' => $client->id]);
    $address->archive();

    expect(fn () => app(CreateClientCommercialCondition::class)->handle(
        commercialConditionActionManager(),
        $client,
        ['billing_address_id' => $address->id],
    ))->toThrow(ValidationException::class);

    expect(ClientCommercialCondition::query()->count())->toBe(0);
});

it('modifie entièrement une fiche existante', function (): void {
    $client = Client::factory()->create();
    $address = ClientAddress::factory()->create(['client_id' => $client->id]);
    $condition = ClientCommercialCondition::factory()->forClient($client)->create([
        'payment_term_days' => 30,
        'payment_due_rule' => 'invoice_date',
        'billing_notes' => 'Ancienne note',
    ]);

    $updated = app(UpdateClientCommercialCondition::class)->handle(
        commercialConditionActionManager(),
        $client,
        $condition->id,
        commercialConditionActionInput([
            'payment_term_days' => 45,
            'payment_due_rule' => 'end_of_month',
            'payment_method' => 'cheque',
            'billing_address_id' => $address->id,
            'late_payment_penalty_rate' => '12.75',
            'recovery_fee_amount' => '50.00',
            'discount_type' => 'fixed_amount',
            'discount_value' => 250,
            'pricing_category' => 'PME',
            'currency' => 'usd',
            'billing_notes' => 'Nouvelle note',
            'commercial_notes' => 'Note commerciale',
        ]),
    );

    expect($updated->payment_term_days)->toBe(45)
        ->and($updated->payment_due_rule)->toBe('end_of_month')
        ->and($updated->payment_method)->toBe('cheque')
        ->and($updated->billing_address_id)->toBe($address->id)
        ->and($updated->late_payment_penalty_rate)->toBe('12.75')
        ->and($updated->recovery_fee_amount)->toBe('50.00')
        ->and($updated->discount_type)->toBe('fixed_amount')
        ->and($updated->discount_value)->toBe('250.00')
        ->and($updated->pricing_category)->toBe('PME')
        ->and($updated->currency)->toBe('USD')
        ->and($updated->billing_notes)->toBe('Nouvelle note')
        ->and($updated->commercial_notes)->toBe('Note commerciale');
});

it('modifie partiellement une fiche sans altérer les autres champs', function (): void {
    $client = Client::factory()->create();
    $condition = ClientCommercialCondition::factory()->forClient($client)->create([
        'payment_term_days' => 30,
        'payment_due_rule' => 'invoice_date',
        'discount_type' => 'percentage',
        'discount_value' => '5.00',
        'billing_notes' => 'Ancienne note',
    ]);

    $updated = app(UpdateClientCommercialCondition::class)->handle(
        commercialConditionActionManager(),
        $client,
        $condition->id,
        ['billing_notes' => 'Note partielle'],
    );

    expect($updated->billing_notes)->toBe('Note partielle')
        ->and($updated->payment_term_days)->toBe(30)
        ->and($updated->payment_due_rule)->toBe('invoice_date')
        ->and($updated->discount_type)->toBe('percentage')
        ->and($updated->discount_value)->toBe('5.00')
        ->and(ClientCommercialCondition::query()->where('client_id', $client->id)->count())->toBe(1);
});

it('refuse la modification d’une fiche inexistante sans la créer', function (): void {
    $client = Client::factory()->create();

    expect(fn () => app(UpdateClientCommercialCondition::class)->handle(
        commercialConditionActionManager(),
        $client,
        999999,
        ['billing_notes' => 'Note'],
    ))->toThrow(ValidationException::class, 'La fiche de conditions commerciales est introuvable ou n’appartient pas à ce client.');

    expect(ClientCommercialCondition::query()->count())->toBe(0);
});

it('refuse la modification d’une fiche appartenant à un autre client', function (): void {
    $client = Client::factory()->create();
    $otherClient = Client::factory()->create();
    $condition = ClientCommercialCondition::factory()->forClient($otherClient)->create([
        'billing_notes' => 'Note du client B',
    ]);

    expect(fn () => app(UpdateClientCommercialCondition::class)->handle(
        commercialConditionActionManager(),
        $client,
        $condition->id,
        ['billing_notes' => 'Note forgée'],
    ))->toThrow(ValidationException::class);

    expect($condition->fresh()->billing_notes)->toBe('Note du client B');
});

it('refuse la modification pour un client archivé', function (): void {
    $client = Client::factory()->create();
    $condition = ClientCommercialCondition::factory()->forClient($client)->create([
        'billing_notes' => 'Ancienne note',
    ]);
    $client->archive();

    expect(fn () => app(UpdateClientCommercialCondition::class)->handle(
        commercialConditionActionManager(),
        $client,
        $condition->id,
        ['billing_notes' => 'Nouvelle note'],
    ))->toThrow(ValidationException::class, 'Le client est archivé : aucune modification n’est autorisée.');

    expect($condition->fresh()->billing_notes)->toBe('Ancienne note');
});

it('refuse la modification pour un client fusionné', function (): void {
    $client = Client::factory()->create();
    $condition = ClientCommercialCondition::factory()->forClient($client)->create([
        'billing_notes' => 'Ancienne note',
    ]);
    $client->markMergedInto(Client::factory()->create(), now());

    expect(fn () => app(UpdateClientCommercialCondition::class)->handle(
        commercialConditionActionManager(),
        $client,
        $condition->id,
        ['billing_notes' => 'Nouvelle note'],
    ))->toThrow(ValidationException::class, 'Le client est fusionné : aucune modification n’est autorisée.');

    expect($condition->fresh()->billing_notes)->toBe('Ancienne note');
});

it('refuse la modification sans autorisation', function (): void {
    $client = Client::factory()->create();
    $condition = ClientCommercialCondition::factory()->forClient($client)->create([
        'billing_notes' => 'Ancienne note',
    ]);
    $user = User::factory()->create();

    expect(fn () => app(UpdateClientCommercialCondition::class)->handle(
        $user,
        $client,
        $condition->id,
        ['billing_notes' => 'Nouvelle note'],
    ))->toThrow(AuthorizationException::class);

    expect($condition->fresh()->billing_notes)->toBe('Ancienne note');
});

it('refuse une adresse de facturation étrangère lors d’une modification', function (): void {
    $client = Client::factory()->create();
    $address = ClientAddress::factory()->create(['client_id' => $client->id]);
    $otherAddress = ClientAddress::factory()->create(['client_id' => Client::factory()->create()->id]);
    $condition = ClientCommercialCondition::factory()->forClient($client)->create([
        'billing_address_id' => $address->id,
    ]);

    expect(fn () => app(UpdateClientCommercialCondition::class)->handle(
        commercialConditionActionManager(),
        $client,
        $condition->id,
        ['billing_address_id' => $otherAddress->id],
    ))->toThrow(ValidationException::class);

    expect($condition->fresh()->billing_address_id)->toBe($address->id);
});

it('refuse une modification de remise incohérente sans altérer la fiche', function (): void {
    $client = Client::factory()->create();
    $condition = ClientCommercialCondition::factory()->forClient($client)->create([
        'discount_type' => 'percentage',
        'discount_value' => '5.00',
    ]);

    expect(fn () => app(UpdateClientCommercialCondition::class)->handle(
        commercialConditionActionManager(),
        $client,
        $condition->id,
        ['discount_type' => 'percentage', 'discount_value' => '150.00'],
    ))->toThrow(ValidationException::class);

    expect($condition->fresh()->discount_value)->toBe('5.00');
});

it('annule aucune écriture lorsque la création échoue après insertion', function (): void {
    $client = Client::factory()->create();
    $event = 'eloquent.created: '.ClientCommercialCondition::class;

    Event::listen($event, static function (): void {
        throw new RuntimeException('Échec simulé après insertion.');
    });

    try {
        expect(fn () => app(CreateClientCommercialCondition::class)->handle(
            commercialConditionActionManager(),
            $client,
            [],
        ))->toThrow(RuntimeException::class);
    } finally {
        Event::forget($event);
    }

    expect(ClientCommercialCondition::query()->count())->toBe(0);
});

it('annule aucune écriture lorsque la modification échoue après mise à jour', function (): void {
    $client = Client::factory()->create();
    $condition = ClientCommercialCondition::factory()->forClient($client)->create([
        'billing_notes' => 'Ancienne note',
    ]);
    $event = 'eloquent.updated: '.ClientCommercialCondition::class;

    Event::listen($event, static function (): void {
        throw new RuntimeException('Échec simulé après mise à jour.');
    });

    try {
        expect(fn () => app(UpdateClientCommercialCondition::class)->handle(
            commercialConditionActionManager(),
            $client,
            $condition->id,
            ['billing_notes' => 'Nouvelle note'],
        ))->toThrow(RuntimeException::class);
    } finally {
        Event::forget($event);
    }

    expect($condition->fresh()->billing_notes)->toBe('Ancienne note');
});
