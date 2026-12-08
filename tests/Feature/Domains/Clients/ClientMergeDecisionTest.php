<?php

use App\Domains\Clients\Actions\MergeClients;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientNote;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function mergeDecisionDirector(): User
{
    $user = User::factory()->create();
    $user->assignRole('DIR');

    return $user;
}

function mergeDecisionCompany(string $legalName): Client
{
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => $legalName]);

    return $client;
}

function mergeDecisionIndividual(string $firstName, string $lastName): Client
{
    $client = Client::factory()->individual()->create();
    $client->individualDetails()->create([
        'first_name' => $firstName,
        'last_name' => $lastName,
    ]);

    return $client;
}

function mergeDecisionPrimaryContact(Client $client): ClientContact
{
    $contact = ClientContact::factory()->for($client)->create();

    DB::transaction(function () use ($contact): void {
        $contact->is_primary = true;
        $contact->save();
    });

    return $contact;
}

/**
 * @return array{0: Client, 1: Client, 2: ClientContact, 3: ClientContact}
 */
function mergeDecisionPrimaryPair(): array
{
    $target = mergeDecisionCompany('Cible');
    $source = mergeDecisionCompany('Cible');
    $targetContact = mergeDecisionPrimaryContact($target);
    $sourceContact = mergeDecisionPrimaryContact($source);

    return [$target, $source, $targetContact, $sourceContact];
}

/**
 * @return array<string, string>
 */
function mergeDecisionPayload(string $key, string $value, ?string $expectedTarget = null, ?string $expectedSource = null): array
{
    return [
        'key' => $key,
        'value' => $value,
        'expected_target_value' => $expectedTarget,
        'expected_source_value' => $expectedSource,
    ];
}

/**
 * @param  callable(): mixed  $callback
 * @return list<string>
 */
function mergeDecisionErrors(callable $callback): array
{
    try {
        $callback();
    } catch (ValidationException $exception) {
        return array_merge(...array_values($exception->errors()));
    }

    return [];
}

it('refuse une décision de démarquage dont l’identifiant est absent des conflits', function (): void {
    $actor = mergeDecisionDirector();
    [$target, $source, $targetContact, $sourceContact] = mergeDecisionPrimaryPair();

    $messages = mergeDecisionErrors(fn () => app(MergeClients::class)->handle($actor, $target, $source, [
        mergeDecisionPayload('primary_contact', (string) ($sourceContact->id + 500)),
    ]));

    expect($messages)->not->toBeEmpty()
        ->and(Client::withArchived()->find($source->id)->merged_at)->toBeNull()
        ->and(ClientActivityLog::query()->count())->toBe(0)
        ->and(ClientContact::withArchived()->find($targetContact->id)->is_primary)->toBeTrue()
        ->and(ClientContact::withArchived()->find($sourceContact->id)->is_primary)->toBeTrue()
        ->and(ClientContact::withArchived()->find($sourceContact->id)->client_id)->toBe($source->id);
});

it('refuse une décision de démarquage visant un contact archivé', function (): void {
    $actor = mergeDecisionDirector();
    $target = mergeDecisionCompany('Cible');
    $source = mergeDecisionCompany('Cible');

    $targetContact = mergeDecisionPrimaryContact($target);

    $archivedPrimary = ClientContact::factory()->for($source)->create();

    DB::transaction(function () use ($archivedPrimary): void {
        $archivedPrimary->is_primary = true;
        $archivedPrimary->save();
        $archivedPrimary->archive();
    });

    $activePrimary = mergeDecisionPrimaryContact($source);

    $messages = mergeDecisionErrors(fn () => app(MergeClients::class)->handle($actor, $target, $source, [
        mergeDecisionPayload('primary_contact', (string) $archivedPrimary->id),
    ]));

    $archivedFresh = ClientContact::withArchived()->find($archivedPrimary->id);

    expect($messages)->not->toBeEmpty()
        ->and(Client::withArchived()->find($source->id)->merged_at)->toBeNull()
        ->and(ClientActivityLog::query()->count())->toBe(0)
        ->and($archivedFresh->archived_at)->not->toBeNull()
        ->and($archivedFresh->is_primary)->toBeTrue()
        ->and($archivedFresh->client_id)->toBe($source->id)
        ->and(ClientContact::withArchived()->find($targetContact->id)->is_primary)->toBeTrue()
        ->and(ClientContact::withArchived()->find($activePrimary->id)->is_primary)->toBeTrue();
});

it('refuse une décision de démarquage visant un contact déjà démarqué', function (): void {
    $actor = mergeDecisionDirector();
    [$target, $source, $targetContact, $sourceContact] = mergeDecisionPrimaryPair();

    DB::transaction(function () use ($sourceContact): void {
        $sourceContact->is_primary = false;
        $sourceContact->save();
    });

    $messages = mergeDecisionErrors(fn () => app(MergeClients::class)->handle($actor, $target, $source, [
        mergeDecisionPayload('primary_contact', (string) $sourceContact->id),
    ]));

    expect($messages)->not->toBeEmpty()
        ->and(Client::withArchived()->find($source->id)->merged_at)->toBeNull()
        ->and(ClientActivityLog::query()->count())->toBe(0)
        ->and(ClientContact::withArchived()->find($targetContact->id)->is_primary)->toBeTrue()
        ->and(ClientContact::withArchived()->find($sourceContact->id)->is_primary)->toBeFalse();
});

it('refuse une décision de démarquage visant un contact d’un autre agrégat', function (): void {
    $actor = mergeDecisionDirector();
    [$target, $source, $targetContact, $sourceContact] = mergeDecisionPrimaryPair();
    $third = mergeDecisionCompany('Tiers');
    $thirdContact = mergeDecisionPrimaryContact($third);

    $messages = mergeDecisionErrors(fn () => app(MergeClients::class)->handle($actor, $target, $source, [
        mergeDecisionPayload('primary_contact', (string) $thirdContact->id),
    ]));

    expect($messages)->not->toBeEmpty()
        ->and(Client::withArchived()->find($source->id)->merged_at)->toBeNull()
        ->and(ClientActivityLog::query()->count())->toBe(0)
        ->and(ClientContact::withArchived()->find($thirdContact->id)->is_primary)->toBeTrue()
        ->and(ClientContact::withArchived()->find($thirdContact->id)->client_id)->toBe($third->id)
        ->and(ClientContact::withArchived()->find($targetContact->id)->is_primary)->toBeTrue()
        ->and(ClientContact::withArchived()->find($sourceContact->id)->is_primary)->toBeTrue();
});

it('refuse une décision malformée sans aucune écriture', function (): void {
    $actor = mergeDecisionDirector();
    $target = mergeDecisionCompany('Cible');
    $source = mergeDecisionCompany('Cible');

    $messages = mergeDecisionErrors(fn () => app(MergeClients::class)->handle($actor, $target, $source, [
        ['value' => 'source'],
    ]));

    expect($messages)->not->toBeEmpty()
        ->and(Client::withArchived()->find($source->id)->merged_at)->toBeNull()
        ->and(ClientActivityLog::query()->count())->toBe(0);
});

it('refuse une décision qui n’est pas un tableau sans aucune écriture', function (): void {
    $actor = mergeDecisionDirector();
    $target = mergeDecisionCompany('Cible');
    $source = mergeDecisionCompany('Cible');

    $messages = mergeDecisionErrors(fn () => app(MergeClients::class)->handle($actor, $target, $source, [
        'trade_name=source',
    ]));

    expect($messages)->not->toBeEmpty()
        ->and(Client::withArchived()->find($source->id)->merged_at)->toBeNull()
        ->and(ClientActivityLog::query()->count())->toBe(0);
});

it('refuse une clé de décision fournie plusieurs fois', function (): void {
    $actor = mergeDecisionDirector();
    $target = mergeDecisionCompany('Cible');
    $target->companyDetails->update(['trade_name' => 'Nom cible']);
    $source = mergeDecisionCompany('Cible');
    $source->companyDetails->update(['trade_name' => 'Nom source']);

    $decision = mergeDecisionPayload('trade_name', 'source', 'Nom cible', 'Nom source');

    $messages = mergeDecisionErrors(fn () => app(MergeClients::class)->handle($actor, $target, $source, [
        $decision,
        $decision,
    ]));

    expect($messages)->not->toBeEmpty()
        ->and(Client::withArchived()->find($source->id)->merged_at)->toBeNull()
        ->and(Client::withArchived()->find($target->id)->companyDetails->trade_name)->toBe('Nom cible')
        ->and(ClientActivityLog::query()->count())->toBe(0);
});

it('conserve la valeur de la cible quand la décision explicite retient target', function (): void {
    $actor = mergeDecisionDirector();
    $target = mergeDecisionCompany('Cible');
    $target->companyDetails->update(['trade_name' => 'Nom cible']);
    $source = mergeDecisionCompany('Cible');
    $source->companyDetails->update(['trade_name' => 'Nom source']);

    $result = app(MergeClients::class)->handle($actor, $target, $source, [
        mergeDecisionPayload('trade_name', 'target', 'Nom cible', 'Nom source'),
    ]);

    $targetDetails = Client::withArchived()->find($target->id)->companyDetails;

    $targetLog = ClientActivityLog::query()
        ->where('subject_id', $target->id)
        ->where('action', 'client.merged_in')
        ->sole();

    expect($result->appliedDecisions)->toBe(['trade_name'])
        ->and($targetDetails->trade_name)->toBe('Nom cible')
        ->and($targetLog->context['decisions'][0]['key'])->toBe('trade_name')
        ->and($targetLog->context['decisions'][0]['value'])->toBe('target')
        ->and($targetLog->context['decisions'][0]['target_value'])->toBe('Nom cible')
        ->and($targetLog->context['decisions'][0]['source_value'])->toBe('Nom source');
});

it('fusionne deux particuliers avec arbitrage du prénom', function (): void {
    $actor = mergeDecisionDirector();
    $target = mergeDecisionIndividual('Jean', 'Dupont');
    $source = mergeDecisionIndividual('Marc', 'Dupont');
    $note = ClientNote::factory()->for($source)->create(['noted_at' => now()->subDays(2)]);

    $result = app(MergeClients::class)->handle($actor, $target, $source, [
        mergeDecisionPayload('first_name', 'source', 'Jean', 'Marc'),
    ]);

    $targetDetails = Client::withArchived()->find($target->id)->individualDetails;
    $sourceFresh = Client::withArchived()->find($source->id);

    expect($result->appliedDecisions)->toBe(['first_name'])
        ->and($targetDetails->first_name)->toBe('Marc')
        ->and($targetDetails->last_name)->toBe('Dupont')
        ->and($sourceFresh->merged_into_client_id)->toBe($target->id)
        ->and($sourceFresh->archived_at)->not->toBeNull()
        ->and(ClientNote::query()->find($note->id)->client_id)->toBe($target->id);
});
