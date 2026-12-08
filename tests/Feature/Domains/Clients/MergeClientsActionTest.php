<?php

use App\Domains\Clients\Actions\MergeClients;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientAddressType;
use App\Domains\Clients\Models\ClientAddressTypeAssignment;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientContactFunction;
use App\Domains\Clients\Models\ClientContactFunctionAssignment;
use App\Domains\Clients\Models\ClientContactMethod;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Domains\Clients\Models\ClientNote;
use App\Domains\Clients\Services\ClientMergeExecutor;
use App\Domains\Clients\Services\ClientMergePreflightService;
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

function mergeActionDirector(): User
{
    $user = User::factory()->create();
    $user->assignRole('DIR');

    return $user;
}

function mergeActionAdmin(): User
{
    $user = User::factory()->create();
    $user->assignRole('ADM');

    return $user;
}

function mergeActionCompany(string $legalName): Client
{
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => $legalName]);

    return $client;
}

/**
 * @return array{
 *     active_establishment: ClientEstablishment,
 *     archived_establishment: ClientEstablishment,
 *     establishment_contact: ClientContact,
 *     establishment_address: ClientAddress,
 *     direct_contact: ClientContact,
 *     archived_contact: ClientContact,
 *     method: ClientContactMethod,
 *     function_assignment: ClientContactFunctionAssignment,
 *     direct_address: ClientAddress,
 *     archived_address: ClientAddress,
 *     type_assignment: ClientAddressTypeAssignment,
 *     note: ClientNote
 * }
 */
function mergeActionAggregate(Client $client): array
{
    $activeEstablishment = ClientEstablishment::factory()->for($client)->create(['name' => 'Siège']);
    $archivedEstablishment = ClientEstablishment::factory()->for($client)->create(['name' => 'Agence']);
    $archivedEstablishment->archive();

    $establishmentContact = ClientContact::factory()->forEstablishment($activeEstablishment->id)->create();
    $establishmentAddress = ClientAddress::factory()->forEstablishment($activeEstablishment->id)->create();

    $directContact = ClientContact::factory()->for($client)->create();
    $method = $directContact->methods()->create([
        'channel' => 'email',
        'type' => null,
        'value' => 'contact@example.test',
        'is_primary' => false,
    ]);

    $function = ClientContactFunction::factory()->create();
    $functionAssignment = ClientContactFunctionAssignment::factory()->create([
        'client_contact_id' => $directContact->id,
        'client_contact_function_id' => $function->id,
        'is_primary' => true,
    ]);

    $archivedContact = ClientContact::factory()->for($client)->create();
    $archivedContact->archive();

    $directAddress = ClientAddress::factory()->create(['client_id' => $client->id]);
    $type = ClientAddressType::factory()->create();
    $typeAssignment = ClientAddressTypeAssignment::factory()->create([
        'client_address_id' => $directAddress->id,
        'client_address_type_id' => $type->id,
        'is_primary' => true,
    ]);

    $archivedAddress = ClientAddress::factory()->create(['client_id' => $client->id]);
    $archivedAddress->archive();

    $note = ClientNote::factory()->for($client)->create(['noted_at' => now()->subDays(4)]);

    return [
        'active_establishment' => $activeEstablishment,
        'archived_establishment' => $archivedEstablishment,
        'establishment_contact' => $establishmentContact,
        'establishment_address' => $establishmentAddress,
        'direct_contact' => $directContact,
        'archived_contact' => $archivedContact,
        'method' => $method,
        'function_assignment' => $functionAssignment,
        'direct_address' => $directAddress,
        'archived_address' => $archivedAddress,
        'type_assignment' => $typeAssignment,
        'note' => $note,
    ];
}

it('refuse la fusion sans la permission dédiée', function (): void {
    $source = mergeActionCompany('Cible');
    $target = mergeActionCompany('Cible');
    $actor = mergeActionAdmin();

    expect(fn () => app(MergeClients::class)->handle($actor, $target, $source))
        ->toThrow(AuthorizationException::class);

    expect(Client::withArchived()->find($source->id)->merged_at)->toBeNull()
        ->and(ClientActivityLog::query()->count())->toBe(0);
});

it('fusionne deux fiches en conservant toutes les données associées et leur état', function (): void {
    $actor = mergeActionDirector();
    $target = mergeActionCompany('Cible');
    $source = mergeActionCompany('Cible');
    $source->companyDetails->update(['trade_name' => 'Nom source']);

    $aggregate = mergeActionAggregate($source);

    $sourceReference = $source->reference;
    $targetReference = $target->reference;
    $targetId = $target->id;
    $noteDate = $aggregate['note']->noted_at;

    $result = app(MergeClients::class)->handle($actor, $target, $source, [
        [
            'key' => 'trade_name',
            'value' => 'source',
            'expected_target_value' => null,
            'expected_source_value' => 'Nom source',
        ],
    ]);

    $sourceFresh = Client::withArchived()->find($source->id);
    $targetFresh = Client::withArchived()->find($target->id);

    expect($result->transferred)->toBe([
        'establishments' => 2,
        'contacts' => 2,
        'addresses' => 2,
        'notes' => 1,
    ])
        ->and($result->appliedDecisions)->toBe(['trade_name'])
        ->and($sourceFresh)->not->toBeNull()
        ->and($sourceFresh->merged_into_client_id)->toBe($targetId)
        ->and($sourceFresh->merged_at)->not->toBeNull()
        ->and($sourceFresh->archived_at)->not->toBeNull()
        ->and($sourceFresh->reference)->toBe($sourceReference)
        ->and($targetFresh->id)->toBe($targetId)
        ->and($targetFresh->reference)->toBe($targetReference)
        ->and($targetFresh->type)->toBe('company')
        ->and($targetFresh->merged_at)->toBeNull();

    $activeEstablishment = ClientEstablishment::withArchived()->find($aggregate['active_establishment']->id);
    $archivedEstablishment = ClientEstablishment::withArchived()->find($aggregate['archived_establishment']->id);

    expect($activeEstablishment->client_id)->toBe($targetId)
        ->and($activeEstablishment->archived_at)->toBeNull()
        ->and($archivedEstablishment->client_id)->toBe($targetId)
        ->and($archivedEstablishment->archived_at)->not->toBeNull();

    $establishmentContact = ClientContact::withArchived()->find($aggregate['establishment_contact']->id);
    $establishmentAddress = ClientAddress::withArchived()->find($aggregate['establishment_address']->id);

    expect($establishmentContact->client_id)->toBeNull()
        ->and($establishmentContact->client_establishment_id)->toBe($activeEstablishment->id)
        ->and($establishmentAddress->client_id)->toBeNull()
        ->and($establishmentAddress->client_establishment_id)->toBe($activeEstablishment->id);

    $directContact = ClientContact::withArchived()->find($aggregate['direct_contact']->id);
    $archivedContact = ClientContact::withArchived()->find($aggregate['archived_contact']->id);

    expect($directContact->client_id)->toBe($targetId)
        ->and($directContact->archived_at)->toBeNull()
        ->and($archivedContact->client_id)->toBe($targetId)
        ->and($archivedContact->archived_at)->not->toBeNull();

    expect($aggregate['method']->fresh()->client_contact_id)->toBe($directContact->id)
        ->and($aggregate['function_assignment']->fresh()->client_contact_id)->toBe($directContact->id)
        ->and($aggregate['function_assignment']->fresh()->is_primary)->toBeTrue();

    $directAddress = ClientAddress::withArchived()->find($aggregate['direct_address']->id);
    $archivedAddress = ClientAddress::withArchived()->find($aggregate['archived_address']->id);

    expect($directAddress->client_id)->toBe($targetId)
        ->and($directAddress->archived_at)->toBeNull()
        ->and($archivedAddress->client_id)->toBe($targetId)
        ->and($archivedAddress->archived_at)->not->toBeNull()
        ->and($aggregate['type_assignment']->fresh()->client_address_id)->toBe($directAddress->id)
        ->and($aggregate['type_assignment']->fresh()->is_primary)->toBeTrue();

    $note = ClientNote::query()->find($aggregate['note']->id);

    expect($note->client_id)->toBe($targetId)
        ->and($note->noted_at->equalTo($noteDate))->toBeTrue();

    expect($targetFresh->companyDetails->trade_name)->toBe('Nom source')
        ->and(Client::withArchived()->find($source->id)->companyDetails->trade_name)->toBe('Nom source');
});

it('journalise la fusion sur la cible et sur la source sans toucher aux journaux existants', function (): void {
    $actor = mergeActionDirector();
    $target = mergeActionCompany('Cible');
    $source = mergeActionCompany('Cible');

    $previousLog = ClientActivityLog::create([
        'subject_type' => Client::class,
        'subject_id' => $source->id,
        'action' => 'archived',
        'actor_user_id' => $actor->id,
        'occurred_at' => now()->subDays(2),
        'context' => ['client_id' => $source->id],
    ]);

    app(MergeClients::class)->handle($actor, $target, $source);

    $logs = ClientActivityLog::query()->orderBy('id')->get();

    expect($logs)->toHaveCount(3);

    $targetLog = ClientActivityLog::query()
        ->where('subject_type', Client::class)
        ->where('subject_id', $target->id)
        ->where('action', ClientMergeExecutor::ACTION_MERGED_IN)
        ->sole();

    $sourceLog = ClientActivityLog::query()
        ->where('subject_type', Client::class)
        ->where('subject_id', $source->id)
        ->where('action', ClientMergeExecutor::ACTION_MERGED_INTO)
        ->sole();

    expect($targetLog->actor_user_id)->toBe($actor->id)
        ->and($targetLog->context['source_client_id'])->toBe($source->id)
        ->and($targetLog->context['target_client_id'])->toBe($target->id)
        ->and($targetLog->context['merged_at'])->not->toBeNull()
        ->and($targetLog->context['decisions'])->toBe([])
        ->and($sourceLog->context['source_client_id'])->toBe($source->id)
        ->and($sourceLog->context['target_client_id'])->toBe($target->id);

    $previousLog->refresh();

    expect($previousLog->action)->toBe('archived')
        ->and($previousLog->context)->toBe(['client_id' => $source->id])
        ->and($previousLog->subject_id)->toBe($source->id);
});

it('refuse la fusion quand un arbitrage requis est absent et n’écrit rien', function (): void {
    $actor = mergeActionDirector();
    $target = mergeActionCompany('Cible');
    $target->companyDetails->update(['trade_name' => 'Nom cible']);
    $source = mergeActionCompany('Cible');
    $source->companyDetails->update(['trade_name' => 'Nom source']);
    $establishment = ClientEstablishment::factory()->for($source)->create();

    expect(fn () => app(MergeClients::class)->handle($actor, $target, $source))
        ->toThrow(ValidationException::class, 'Une décision explicite est requise');

    expect(Client::withArchived()->find($source->id)->merged_at)->toBeNull()
        ->and(ClientEstablishment::withArchived()->find($establishment->id)->client_id)->toBe($source->id)
        ->and(ClientActivityLog::query()->count())->toBe(0);
});

it('applique la décision d’arbitrage retenue et laisse la cible intacte sinon', function (): void {
    $actor = mergeActionDirector();
    $target = mergeActionCompany('Cible');
    $target->companyDetails->update(['trade_name' => 'Nom cible', 'website' => 'https://cible.test']);
    $source = mergeActionCompany('Cible');
    $source->companyDetails->update(['trade_name' => 'Nom source']);

    app(MergeClients::class)->handle($actor, $target, $source, [
        [
            'key' => 'trade_name',
            'value' => 'source',
            'expected_target_value' => 'Nom cible',
            'expected_source_value' => 'Nom source',
        ],
    ]);

    $targetDetails = Client::withArchived()->find($target->id)->companyDetails;

    expect($targetDetails->trade_name)->toBe('Nom source')
        ->and($targetDetails->website)->toBe('https://cible.test')
        ->and(Client::withArchived()->find($source->id)->companyDetails->trade_name)->toBe('Nom source');
});

it('conserve les identifiants de la source et laisse la cible inchangée', function (): void {
    $actor = mergeActionDirector();
    $target = mergeActionCompany('Cible');
    $source = mergeActionCompany('Cible');
    $source->companyDetails->update([
        'siren' => '732829320',
        'vat_number' => 'FR44732829320',
    ]);

    $result = app(MergeClients::class)->handle($actor, $target, $source);

    $targetDetails = Client::withArchived()->find($target->id)->companyDetails;
    $sourceDetails = Client::withArchived()->find($source->id)->companyDetails;

    expect($result->transferred)->toBe([
        'establishments' => 0,
        'contacts' => 0,
        'addresses' => 0,
        'notes' => 0,
    ])
        ->and($targetDetails->siren)->toBeNull()
        ->and($targetDetails->vat_number)->toBeNull()
        ->and($sourceDetails->siren)->toBe('732829320')
        ->and($sourceDetails->vat_number)->toBe('FR44732829320');

    $targetLog = ClientActivityLog::query()
        ->where('subject_id', $target->id)
        ->where('action', ClientMergeExecutor::ACTION_MERGED_IN)
        ->sole();

    expect($targetLog->context['limitations'][0]['code'])->toBe('identifier_retained_on_source');
});

it('démarque un contact principal sur décision explicite et conserve la règle d’unicité', function (): void {
    $actor = mergeActionDirector();
    $target = mergeActionCompany('Cible');
    $source = mergeActionCompany('Cible');

    $targetContact = ClientContact::factory()->for($target)->create();
    $sourceContact = ClientContact::factory()->for($source)->create();

    DB::transaction(function () use ($targetContact): void {
        $targetContact->is_primary = true;
        $targetContact->save();
    });

    DB::transaction(function () use ($sourceContact): void {
        $sourceContact->is_primary = true;
        $sourceContact->save();
    });

    app(MergeClients::class)->handle($actor, $target, $source, [
        [
            'key' => 'primary_contact',
            'value' => (string) $sourceContact->id,
            'expected_target_value' => null,
            'expected_source_value' => null,
        ],
    ]);

    $demoted = ClientContact::withArchived()->find($sourceContact->id);
    $kept = ClientContact::withArchived()->find($targetContact->id);

    expect($demoted->client_id)->toBe($target->id)
        ->and($demoted->is_primary)->toBeFalse()
        ->and($kept->is_primary)->toBeTrue()
        ->and(ClientContact::query()->where('client_id', $target->id)->where('is_primary', true)->count())->toBe(1);
});

it('conserve un contact principal archivé sans exiger de décision', function (): void {
    $actor = mergeActionDirector();
    $target = mergeActionCompany('Cible');
    $source = mergeActionCompany('Cible');

    $targetContact = ClientContact::factory()->for($target)->create();

    DB::transaction(function () use ($targetContact): void {
        $targetContact->is_primary = true;
        $targetContact->save();
    });

    $archivedPrimary = ClientContact::factory()->for($source)->create();

    DB::transaction(function () use ($archivedPrimary): void {
        $archivedPrimary->is_primary = true;
        $archivedPrimary->save();
    });

    $archivedPrimary->archive();

    app(MergeClients::class)->handle($actor, $target, $source);

    $archived = ClientContact::withArchived()->find($archivedPrimary->id);

    expect($archived->client_id)->toBe($target->id)
        ->and($archived->archived_at)->not->toBeNull()
        ->and($archived->is_primary)->toBeTrue()
        ->and(ClientContact::query()->where('client_id', $target->id)->where('is_primary', true)->count())->toBe(1);
});

it('refuse la fusion quand les fiches changent entre la préparation et l’exécution', function (): void {
    $actor = mergeActionDirector();
    $target = mergeActionCompany('Cible');
    $source = mergeActionCompany('Cible');
    $source->companyDetails->update(['trade_name' => 'Nom source']);

    $decisions = [
        [
            'key' => 'trade_name',
            'value' => 'source',
            'expected_target_value' => null,
            'expected_source_value' => 'Nom source',
        ],
    ];

    $plan = app(ClientMergePreflightService::class)->prepare($target, $source, $decisions);

    $source->notes()->create(['content' => 'Note ajoutée après le plan', 'noted_at' => now()]);

    expect(fn () => app(MergeClients::class)->handle($actor, $target, $source, $decisions, $plan->fingerprint))
        ->toThrow(ValidationException::class, 'depuis la préparation');

    expect(Client::withArchived()->find($source->id)->merged_at)->toBeNull()
        ->and(ClientActivityLog::query()->count())->toBe(0);
});

it('refuse une seconde fusion de la même source', function (): void {
    $actor = mergeActionDirector();
    $target = mergeActionCompany('Cible');
    $source = mergeActionCompany('Cible');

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

it('refuse puis applique une décision sur un conflit entre contact direct et contact d’établissement', function (): void {
    $actor = mergeActionDirector();
    $target = mergeActionCompany('Cible');
    $source = mergeActionCompany('Cible');
    $establishment = ClientEstablishment::factory()->for($source)->create(['name' => 'Agence']);

    $targetContact = ClientContact::factory()->for($target)->create();

    DB::transaction(function () use ($targetContact): void {
        $targetContact->is_primary = true;
        $targetContact->save();
    });

    $sourceContact = ClientContact::factory()->forEstablishment($establishment->id)->create();

    DB::transaction(function () use ($sourceContact): void {
        $sourceContact->is_primary = true;
        $sourceContact->save();
    });

    expect(fn () => app(MergeClients::class)->handle($actor, $target, $source))
        ->toThrow(ValidationException::class, 'contact principal actif');

    expect(ClientContact::withArchived()->find($targetContact->id)->is_primary)->toBeTrue()
        ->and(ClientContact::withArchived()->find($sourceContact->id)->is_primary)->toBeTrue()
        ->and(ClientEstablishment::withArchived()->find($establishment->id)->client_id)->toBe($source->id)
        ->and(Client::withArchived()->find($source->id)->merged_at)->toBeNull()
        ->and(ClientActivityLog::query()->count())->toBe(0);

    app(MergeClients::class)->handle($actor, $target, $source, [
        [
            'key' => 'primary_contact',
            'value' => (string) $sourceContact->id,
            'expected_target_value' => null,
            'expected_source_value' => null,
        ],
    ]);

    $activePrimaries = ClientContact::query()
        ->where('is_primary', true)
        ->where(function ($query) use ($target): void {
            $query->where('client_id', $target->id)
                ->orWhereIn(
                    'client_establishment_id',
                    ClientEstablishment::query()->where('client_id', $target->id)->select('id'),
                );
        })
        ->count();

    expect(ClientEstablishment::withArchived()->find($establishment->id)->client_id)->toBe($target->id)
        ->and(ClientContact::withArchived()->find($sourceContact->id)->is_primary)->toBeFalse()
        ->and(ClientContact::withArchived()->find($sourceContact->id)->client_establishment_id)->toBe($establishment->id)
        ->and(ClientContact::withArchived()->find($targetContact->id)->is_primary)->toBeTrue()
        ->and($activePrimaries)->toBe(1);
});

it('annule toute la fusion si le transfert des établissements échoue', function (): void {
    $actor = mergeActionDirector();
    $target = mergeActionCompany('Cible');
    $source = mergeActionCompany('Cible');
    $source->companyDetails->update(['trade_name' => 'Nom source']);
    $aggregate = mergeActionAggregate($source);
    $eventName = 'eloquent.updating: '.ClientEstablishment::class;

    Event::listen($eventName, static function (): void {
        throw new RuntimeException('Échec simulé du transfert des établissements.');
    });

    try {
        expect(fn () => app(MergeClients::class)->handle($actor, $target, $source, [
            [
                'key' => 'trade_name',
                'value' => 'source',
                'expected_target_value' => null,
                'expected_source_value' => 'Nom source',
            ],
        ]))->toThrow(RuntimeException::class, 'Échec simulé du transfert des établissements.');
    } finally {
        Event::forget($eventName);
    }

    $sourceFresh = Client::withArchived()->find($source->id);

    expect($sourceFresh->merged_at)->toBeNull()
        ->and($sourceFresh->archived_at)->toBeNull()
        ->and(ClientEstablishment::withArchived()->find($aggregate['active_establishment']->id)->client_id)->toBe($source->id)
        ->and(ClientContact::withArchived()->find($aggregate['direct_contact']->id)->client_id)->toBe($source->id)
        ->and(ClientAddress::withArchived()->find($aggregate['direct_address']->id)->client_id)->toBe($source->id)
        ->and(ClientNote::query()->find($aggregate['note']->id)->client_id)->toBe($source->id)
        ->and(Client::withArchived()->find($target->id)->companyDetails->trade_name)->toBeNull()
        ->and(ClientActivityLog::query()->count())->toBe(0);
});

it('annule toute la fusion si le transfert des contacts échoue', function (): void {
    $actor = mergeActionDirector();
    $target = mergeActionCompany('Cible');
    $source = mergeActionCompany('Cible');
    $source->companyDetails->update(['trade_name' => 'Nom source']);
    $aggregate = mergeActionAggregate($source);
    $eventName = 'eloquent.updating: '.ClientContact::class;

    Event::listen($eventName, static function (): void {
        throw new RuntimeException('Échec simulé du transfert des contacts.');
    });

    try {
        expect(fn () => app(MergeClients::class)->handle($actor, $target, $source, [
            [
                'key' => 'trade_name',
                'value' => 'source',
                'expected_target_value' => null,
                'expected_source_value' => 'Nom source',
            ],
        ]))->toThrow(RuntimeException::class, 'Échec simulé du transfert des contacts.');
    } finally {
        Event::forget($eventName);
    }

    $sourceFresh = Client::withArchived()->find($source->id);

    expect($sourceFresh->merged_at)->toBeNull()
        ->and($sourceFresh->archived_at)->toBeNull()
        ->and(ClientEstablishment::withArchived()->find($aggregate['active_establishment']->id)->client_id)->toBe($source->id)
        ->and(ClientEstablishment::withArchived()->find($aggregate['archived_establishment']->id)->client_id)->toBe($source->id)
        ->and(ClientContact::withArchived()->find($aggregate['direct_contact']->id)->client_id)->toBe($source->id)
        ->and(ClientNote::query()->find($aggregate['note']->id)->client_id)->toBe($source->id)
        ->and(Client::withArchived()->find($target->id)->companyDetails->trade_name)->toBeNull()
        ->and(ClientActivityLog::query()->count())->toBe(0);
});

it('annule toute la fusion si une étape de transfert échoue', function (): void {
    $actor = mergeActionDirector();
    $target = mergeActionCompany('Cible');
    $source = mergeActionCompany('Cible');
    $source->companyDetails->update(['trade_name' => 'Nom source']);
    $aggregate = mergeActionAggregate($source);
    $eventName = 'eloquent.saving: '.ClientNote::class;

    Event::listen($eventName, static function (): void {
        throw new RuntimeException('Échec simulé de transfert.');
    });

    try {
        expect(fn () => app(MergeClients::class)->handle($actor, $target, $source, [
            [
                'key' => 'trade_name',
                'value' => 'source',
                'expected_target_value' => null,
                'expected_source_value' => 'Nom source',
            ],
        ]))->toThrow(RuntimeException::class, 'Échec simulé de transfert.');
    } finally {
        Event::forget($eventName);
    }

    $sourceFresh = Client::withArchived()->find($source->id);

    expect($sourceFresh->merged_at)->toBeNull()
        ->and($sourceFresh->archived_at)->toBeNull()
        ->and(ClientEstablishment::withArchived()->find($aggregate['active_establishment']->id)->client_id)->toBe($source->id)
        ->and(ClientContact::withArchived()->find($aggregate['direct_contact']->id)->client_id)->toBe($source->id)
        ->and(ClientAddress::withArchived()->find($aggregate['direct_address']->id)->client_id)->toBe($source->id)
        ->and(ClientNote::query()->find($aggregate['note']->id)->client_id)->toBe($source->id)
        ->and(Client::withArchived()->find($target->id)->companyDetails->trade_name)->toBeNull()
        ->and(ClientActivityLog::query()->count())->toBe(0);
});

it('annule toute la fusion si la journalisation échoue', function (): void {
    $actor = mergeActionDirector();
    $target = mergeActionCompany('Cible');
    $source = mergeActionCompany('Cible');
    $source->companyDetails->update(['trade_name' => 'Nom source']);
    $aggregate = mergeActionAggregate($source);
    $eventName = 'eloquent.creating: '.ClientActivityLog::class;

    Event::listen($eventName, static function (): void {
        throw new RuntimeException('Échec simulé de journalisation.');
    });

    try {
        expect(fn () => app(MergeClients::class)->handle($actor, $target, $source, [
            [
                'key' => 'trade_name',
                'value' => 'source',
                'expected_target_value' => null,
                'expected_source_value' => 'Nom source',
            ],
        ]))->toThrow(RuntimeException::class, 'Échec simulé de journalisation.');
    } finally {
        Event::forget($eventName);
    }

    $sourceFresh = Client::withArchived()->find($source->id);

    expect($sourceFresh->merged_at)->toBeNull()
        ->and(ClientEstablishment::withArchived()->find($aggregate['archived_establishment']->id)->client_id)->toBe($source->id)
        ->and(ClientNote::query()->where('client_id', $source->id)->count())->toBe(1)
        ->and(Client::withArchived()->find($target->id)->companyDetails->trade_name)->toBeNull()
        ->and(ClientActivityLog::query()->count())->toBe(0);
});
