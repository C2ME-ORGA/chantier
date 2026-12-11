<?php

use App\Domains\Clients\Actions\CreateClientCommercialCondition;
use App\Domains\Clients\Actions\UpdateClientCommercialCondition;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientCommercialCondition;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Domains\Clients\Services\ClientActivityTimeline;
use App\Domains\Clients\Services\ClientCommercialConditionActivityRecorder;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Support\Facades\Event;
use RuntimeException;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function commercialConditionActivityManager(): User
{
    $user = User::factory()->create();
    $user->assignRole('ADM');

    return $user;
}

function commercialConditionActivityInput(array $overrides = []): array
{
    return array_merge([
        'payment_term_days' => 45,
        'payment_due_rule' => 'end_of_month',
        'payment_method' => 'bank_transfer',
        'late_payment_penalty_rate' => '12.75',
        'recovery_fee_amount' => '40.00',
        'discount_type' => 'percentage',
        'discount_value' => '7.50',
        'pricing_category' => 'Grands comptes',
        'currency' => 'EUR',
        'billing_notes' => 'Facturation centralisée.',
        'commercial_notes' => 'Remise négociée annuellement.',
    ], $overrides);
}

it('enregistre la création dans l’activité du client avec les valeurs initiales', function (): void {
    $actor = commercialConditionActivityManager();
    $client = Client::factory()->create();
    $address = ClientAddress::factory()->create([
        'client_id' => $client->id,
        'label' => 'Siège social',
        'city' => 'Paris',
    ]);

    $condition = app(CreateClientCommercialCondition::class)->handle(
        $actor,
        $client,
        commercialConditionActivityInput(['billing_address_id' => $address->id]),
    );

    $log = ClientActivityLog::query()
        ->where('action', ClientCommercialConditionActivityRecorder::ACTION_CREATED)
        ->sole();

    expect($log->subject_type)->toBe($client->getMorphClass())
        ->and((int) $log->subject_id)->toBe($client->id)
        ->and((int) $log->actor_user_id)->toBe($actor->id)
        ->and($log->occurred_at)->not->toBeNull()
        ->and($log->context['client_id'])->toBe($client->id)
        ->and($log->context['client_commercial_condition_id'])->toBe($condition->id)
        ->and($log->context['payment_term_days'])->toBe(45)
        ->and($log->context['payment_due_rule'])->toBe('end_of_month')
        ->and($log->context['payment_method'])->toBe('bank_transfer')
        ->and($log->context['billing_address_id'])->toBe($address->id)
        ->and($log->context['billing_address_label'])->toBe('Siège social — Paris')
        ->and($log->context['late_payment_penalty_rate'])->toBe('12.75')
        ->and($log->context['recovery_fee_amount'])->toBe('40.00')
        ->and($log->context['discount_type'])->toBe('percentage')
        ->and($log->context['discount_value'])->toBe('7.50')
        ->and($log->context['pricing_category'])->toBe('Grands comptes')
        ->and($log->context['currency'])->toBe('EUR')
        ->and($log->context['billing_notes'])->toBe('Facturation centralisée.')
        ->and($log->context['commercial_notes'])->toBe('Remise négociée annuellement.');
});

it('conserve les valeurs nulles distinctes des chaînes vides à la création', function (): void {
    $actor = commercialConditionActivityManager();
    $client = Client::factory()->create();

    app(CreateClientCommercialCondition::class)->handle($actor, $client, []);

    $log = ClientActivityLog::query()
        ->where('action', ClientCommercialConditionActivityRecorder::ACTION_CREATED)
        ->sole();

    foreach ([
        'payment_term_days',
        'payment_due_rule',
        'payment_method',
        'billing_address_id',
        'late_payment_penalty_rate',
        'recovery_fee_amount',
        'discount_type',
        'discount_value',
        'pricing_category',
        'billing_notes',
        'commercial_notes',
    ] as $field) {
        expect(array_key_exists($field, $log->context))->toBeTrue("Le champ {$field} est absent du contexte.")
            ->and($log->context[$field])->toBeNull("Le champ {$field} devrait être null.");
    }

    expect($log->context['billing_address_label'])->toBeNull()
        ->and($log->context['currency'])->toBe('EUR');
});

it('n’enregistre que les champs réellement modifiés avec leurs anciennes et nouvelles valeurs', function (): void {
    $actor = commercialConditionActivityManager();
    $client = Client::factory()->create();
    $condition = ClientCommercialCondition::factory()->forClient($client)->create([
        'payment_term_days' => 30,
        'payment_due_rule' => 'invoice_date',
        'currency' => 'EUR',
        'billing_notes' => 'Ancienne note',
    ]);

    app(UpdateClientCommercialCondition::class)->handle(
        $actor,
        $client,
        $condition->id,
        [
            'payment_term_days' => 45,
            'billing_notes' => 'Nouvelle note',
        ],
    );

    $log = ClientActivityLog::query()
        ->where('action', ClientCommercialConditionActivityRecorder::ACTION_UPDATED)
        ->sole();

    expect($log->context['changed_fields'])->toBe(['payment_term_days', 'billing_notes'])
        ->and($log->context['previous_payment_term_days'])->toBe(30)
        ->and($log->context['payment_term_days'])->toBe(45)
        ->and($log->context['previous_billing_notes'])->toBe('Ancienne note')
        ->and($log->context['billing_notes'])->toBe('Nouvelle note')
        ->and($log->context)->not->toHaveKey('previous_currency')
        ->and($log->context)->not->toHaveKey('currency')
        ->and($log->context)->not->toHaveKey('previous_payment_due_rule')
        ->and($log->context)->not->toHaveKey('payment_due_rule');
});

it('représente correctement une modification portant sur plusieurs champs', function (): void {
    $actor = commercialConditionActivityManager();
    $client = Client::factory()->create();
    $condition = ClientCommercialCondition::factory()->forClient($client)->create([
        'payment_due_rule' => 'invoice_date',
        'discount_type' => 'percentage',
        'discount_value' => '5.00',
        'currency' => 'EUR',
        'commercial_notes' => 'Ancienne note commerciale',
    ]);

    app(UpdateClientCommercialCondition::class)->handle(
        $actor,
        $client,
        $condition->id,
        [
            'payment_due_rule' => 'end_of_month',
            'discount_type' => 'percentage',
            'discount_value' => '7.50',
            'currency' => 'CHF',
            'commercial_notes' => 'Nouvelle note commerciale',
        ],
    );

    $log = ClientActivityLog::query()
        ->where('action', ClientCommercialConditionActivityRecorder::ACTION_UPDATED)
        ->sole();

    expect($log->context['changed_fields'])->toBe([
        'payment_due_rule',
        'discount_value',
        'currency',
        'commercial_notes',
    ])
        ->and($log->context['previous_payment_due_rule'])->toBe('invoice_date')
        ->and($log->context['payment_due_rule'])->toBe('end_of_month')
        ->and($log->context['previous_discount_value'])->toBe('5.00')
        ->and($log->context['discount_value'])->toBe('7.50')
        ->and($log->context['previous_currency'])->toBe('EUR')
        ->and($log->context['currency'])->toBe('CHF')
        ->and($log->context['previous_commercial_notes'])->toBe('Ancienne note commerciale')
        ->and($log->context['commercial_notes'])->toBe('Nouvelle note commerciale')
        ->and($log->context)->not->toHaveKey('previous_discount_type')
        ->and($log->context)->not->toHaveKey('discount_type');
});

it('ne crée aucun événement lorsqu’aucune valeur ne change réellement', function (): void {
    $client = Client::factory()->create();
    $condition = ClientCommercialCondition::factory()->forClient($client)->create([
        'payment_term_days' => 30,
        'currency' => 'EUR',
        'billing_notes' => 'Note identique',
    ]);

    app(UpdateClientCommercialCondition::class)->handle(
        commercialConditionActivityManager(),
        $client,
        $condition->id,
        [
            'payment_term_days' => '30',
            'currency' => 'eur',
            'billing_notes' => 'Note identique',
        ],
    );

    expect(ClientActivityLog::query()->count())->toBe(0)
        ->and(ClientCommercialCondition::query()->count())->toBe(1);
});

it('trace un changement d’adresse de facturation avec une description lisible', function (): void {
    $client = Client::factory()->create();
    $oldAddress = ClientAddress::factory()->create([
        'client_id' => $client->id,
        'label' => 'Facturation siège',
        'city' => 'Paris',
    ]);
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $newAddress = ClientAddress::factory()->forEstablishment($establishment->id)->create([
        'label' => 'Facturation atelier',
        'city' => 'Nantes',
    ]);
    $condition = ClientCommercialCondition::factory()->forClient($client)->create([
        'billing_address_id' => $oldAddress->id,
    ]);

    app(UpdateClientCommercialCondition::class)->handle(
        commercialConditionActivityManager(),
        $client,
        $condition->id,
        ['billing_address_id' => $newAddress->id],
    );

    $log = ClientActivityLog::query()
        ->where('action', ClientCommercialConditionActivityRecorder::ACTION_UPDATED)
        ->sole();

    expect($log->context['changed_fields'])->toBe(['billing_address_id'])
        ->and($log->context['previous_billing_address_id'])->toBe($oldAddress->id)
        ->and($log->context['billing_address_id'])->toBe($newAddress->id)
        ->and($log->context['previous_billing_address_label'])->toBe('Facturation siège — Paris')
        ->and($log->context['billing_address_label'])->toBe('Facturation atelier — Nantes');
});

it('représente une adresse de facturation remise à null', function (): void {
    $client = Client::factory()->create();
    $address = ClientAddress::factory()->create([
        'client_id' => $client->id,
        'label' => 'Facturation',
        'city' => 'Lyon',
    ]);
    $condition = ClientCommercialCondition::factory()->forClient($client)->create([
        'billing_address_id' => $address->id,
    ]);

    app(UpdateClientCommercialCondition::class)->handle(
        commercialConditionActivityManager(),
        $client,
        $condition->id,
        ['billing_address_id' => null],
    );

    $log = ClientActivityLog::query()
        ->where('action', ClientCommercialConditionActivityRecorder::ACTION_UPDATED)
        ->sole();

    expect(array_key_exists('billing_address_id', $log->context))->toBeTrue()
        ->and($log->context['billing_address_id'])->toBeNull()
        ->and($log->context['previous_billing_address_id'])->toBe($address->id)
        ->and($log->context['previous_billing_address_label'])->toBe('Facturation — Lyon')
        ->and($log->context['billing_address_label'])->toBeNull();
});

it('représente une valeur métier remise à null', function (): void {
    $client = Client::factory()->create();
    $condition = ClientCommercialCondition::factory()->forClient($client)->create([
        'payment_term_days' => 30,
    ]);

    app(UpdateClientCommercialCondition::class)->handle(
        commercialConditionActivityManager(),
        $client,
        $condition->id,
        ['payment_term_days' => null],
    );

    $log = ClientActivityLog::query()
        ->where('action', ClientCommercialConditionActivityRecorder::ACTION_UPDATED)
        ->sole();

    expect(array_key_exists('payment_term_days', $log->context))->toBeTrue()
        ->and($log->context['payment_term_days'])->toBeNull()
        ->and($log->context['previous_payment_term_days'])->toBe(30);
});

it('rend les événements visibles dans la chronologie du client selon la permission dédiée', function (): void {
    $client = Client::factory()->create();
    $actor = commercialConditionActivityManager();

    app(CreateClientCommercialCondition::class)->handle($actor, $client, [
        'payment_term_days' => 30,
    ]);

    $condition = ClientCommercialCondition::query()->sole();

    app(UpdateClientCommercialCondition::class)->handle($actor, $client, $condition->id, [
        'payment_term_days' => 45,
    ]);

    $timeline = app(ClientActivityTimeline::class);

    expect($timeline->forClient($client)->count())->toBe(0)
        ->and($timeline->forClient($client, true)->pluck('action')->all())->toBe([
            ClientCommercialConditionActivityRecorder::ACTION_UPDATED,
            ClientCommercialConditionActivityRecorder::ACTION_CREATED,
        ]);

    $entries = $timeline->forClientWithChildren($client, true, false, true);

    expect($entries)->toHaveCount(2)
        ->and($entries->pluck('log.action')->all())->toBe([
            ClientCommercialConditionActivityRecorder::ACTION_UPDATED,
            ClientCommercialConditionActivityRecorder::ACTION_CREATED,
        ])
        ->and($entries->pluck('category')->unique()->all())->toBe(['Client'])
        ->and($entries->pluck('subjectLabel')->unique()->all())->toBe([$client->reference])
        ->and($timeline->forClientWithChildren($client)->count())->toBe(0);
});

it('annule la création lorsque l’écriture de l’activité échoue', function (): void {
    $client = Client::factory()->create();
    $event = 'eloquent.creating: '.ClientActivityLog::class;

    Event::listen($event, static function (): void {
        throw new RuntimeException('Échec simulé du journal.');
    });

    try {
        expect(fn () => app(CreateClientCommercialCondition::class)->handle(
            commercialConditionActivityManager(),
            $client,
            [],
        ))->toThrow(RuntimeException::class);
    } finally {
        Event::forget($event);
    }

    expect(ClientCommercialCondition::query()->count())->toBe(0)
        ->and(ClientActivityLog::query()->count())->toBe(0);
});

it('annule la modification lorsque l’écriture de l’activité échoue', function (): void {
    $client = Client::factory()->create();
    $condition = ClientCommercialCondition::factory()->forClient($client)->create([
        'billing_notes' => 'Ancienne note',
    ]);
    $event = 'eloquent.creating: '.ClientActivityLog::class;

    Event::listen($event, static function (): void {
        throw new RuntimeException('Échec simulé du journal.');
    });

    try {
        expect(fn () => app(UpdateClientCommercialCondition::class)->handle(
            commercialConditionActivityManager(),
            $client,
            $condition->id,
            ['billing_notes' => 'Nouvelle note'],
        ))->toThrow(RuntimeException::class);
    } finally {
        Event::forget($event);
    }

    expect($condition->fresh()->billing_notes)->toBe('Ancienne note')
        ->and(ClientActivityLog::query()->count())->toBe(0);
});

it('ne laisse aucun événement lorsque la création des conditions échoue', function (): void {
    $client = Client::factory()->create();
    $event = 'eloquent.creating: '.ClientCommercialCondition::class;

    Event::listen($event, static function (): void {
        throw new RuntimeException('Échec simulé de la fiche.');
    });

    try {
        expect(fn () => app(CreateClientCommercialCondition::class)->handle(
            commercialConditionActivityManager(),
            $client,
            [],
        ))->toThrow(RuntimeException::class);
    } finally {
        Event::forget($event);
    }

    expect(ClientCommercialCondition::query()->count())->toBe(0)
        ->and(ClientActivityLog::query()->count())->toBe(0);
});

it('ne laisse aucun événement lorsque la modification des conditions échoue', function (): void {
    $client = Client::factory()->create();
    $condition = ClientCommercialCondition::factory()->forClient($client)->create([
        'billing_notes' => 'Ancienne note',
    ]);
    $event = 'eloquent.updating: '.ClientCommercialCondition::class;

    Event::listen($event, static function (): void {
        throw new RuntimeException('Échec simulé de la fiche.');
    });

    try {
        expect(fn () => app(UpdateClientCommercialCondition::class)->handle(
            commercialConditionActivityManager(),
            $client,
            $condition->id,
            ['billing_notes' => 'Nouvelle note'],
        ))->toThrow(RuntimeException::class);
    } finally {
        Event::forget($event);
    }

    expect($condition->fresh()->billing_notes)->toBe('Ancienne note')
        ->and(ClientActivityLog::query()->count())->toBe(0);
});
