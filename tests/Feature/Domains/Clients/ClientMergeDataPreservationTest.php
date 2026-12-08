<?php

use App\Domains\Clients\Actions\MergeClients;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientAddressType;
use App\Domains\Clients\Models\ClientAddressTypeAssignment;
use App\Domains\Clients\Models\ClientCompanyDetail;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientContactFunction;
use App\Domains\Clients\Models\ClientContactFunctionAssignment;
use App\Domains\Clients\Models\ClientContactMethod;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Domains\Clients\Models\ClientNote;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function mergePreservationDirector(): User
{
    $user = User::factory()->create();
    $user->assignRole('DIR');

    return $user;
}

function mergePreservationCompany(string $legalName): Client
{
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => $legalName]);

    return $client;
}

/**
 * @return array<string, int>
 */
function mergePreservationCounts(): array
{
    return [
        'clients' => Client::withArchived()->count(),
        'company_details' => ClientCompanyDetail::query()->count(),
        'establishments' => ClientEstablishment::withArchived()->count(),
        'contacts' => ClientContact::withArchived()->count(),
        'contact_methods' => ClientContactMethod::withArchived()->count(),
        'contact_function_assignments' => ClientContactFunctionAssignment::query()->count(),
        'addresses' => ClientAddress::withArchived()->count(),
        'address_type_assignments' => ClientAddressTypeAssignment::query()->count(),
        'notes' => ClientNote::query()->count(),
        'activity_logs' => ClientActivityLog::query()->count(),
    ];
}

/**
 * @return array{
 *     establishment: ClientEstablishment,
 *     establishment_contact: ClientContact,
 *     establishment_address: ClientAddress,
 *     archived_contact: ClientContact,
 *     archived_address: ClientAddress,
 *     method: ClientContactMethod,
 *     function_assignment: ClientContactFunctionAssignment,
 *     type_assignment: ClientAddressTypeAssignment,
 *     note: ClientNote
 * }
 */
function mergePreservationAggregate(Client $client): array
{
    $establishment = ClientEstablishment::factory()->for($client)->create(['name' => 'Siège']);
    $establishmentContact = ClientContact::factory()->forEstablishment($establishment->id)->create();
    $establishmentAddress = ClientAddress::factory()->forEstablishment($establishment->id)->create();

    $archivedContact = ClientContact::factory()->for($client)->create();
    $method = $archivedContact->methods()->create([
        'channel' => 'email',
        'type' => null,
        'value' => 'archive@example.test',
        'is_primary' => false,
    ]);

    $function = ClientContactFunction::factory()->create();
    $functionAssignment = ClientContactFunctionAssignment::factory()->create([
        'client_contact_id' => $archivedContact->id,
        'client_contact_function_id' => $function->id,
        'is_primary' => false,
    ]);

    $archivedContact->archive();

    $archivedAddress = ClientAddress::factory()->create(['client_id' => $client->id]);
    $type = ClientAddressType::factory()->create();
    $typeAssignment = ClientAddressTypeAssignment::factory()->create([
        'client_address_id' => $archivedAddress->id,
        'client_address_type_id' => $type->id,
        'is_primary' => false,
    ]);

    $archivedAddress->archive();

    $note = ClientNote::factory()->for($client)->create(['noted_at' => now()->subDays(10)]);

    return [
        'establishment' => $establishment,
        'establishment_contact' => $establishmentContact,
        'establishment_address' => $establishmentAddress,
        'archived_contact' => $archivedContact,
        'archived_address' => $archivedAddress,
        'method' => $method,
        'function_assignment' => $functionAssignment,
        'type_assignment' => $typeAssignment,
        'note' => $note,
    ];
}

it('ne supprime ni ne recrée aucune ligne lors de la fusion', function (): void {
    $actor = mergePreservationDirector();
    $target = mergePreservationCompany('Cible');
    $source = mergePreservationCompany('Cible');
    $source->companyDetails->update(['trade_name' => 'Nom source']);
    mergePreservationAggregate($source);

    $countsBefore = mergePreservationCounts();

    app(MergeClients::class)->handle($actor, $target, $source, [
        [
            'key' => 'trade_name',
            'value' => 'source',
            'expected_target_value' => null,
            'expected_source_value' => 'Nom source',
        ],
    ]);

    $countsAfter = mergePreservationCounts();

    expect($countsAfter['clients'])->toBe($countsBefore['clients'])
        ->and($countsAfter['company_details'])->toBe($countsBefore['company_details'])
        ->and($countsAfter['establishments'])->toBe($countsBefore['establishments'])
        ->and($countsAfter['contacts'])->toBe($countsBefore['contacts'])
        ->and($countsAfter['contact_methods'])->toBe($countsBefore['contact_methods'])
        ->and($countsAfter['contact_function_assignments'])->toBe($countsBefore['contact_function_assignments'])
        ->and($countsAfter['addresses'])->toBe($countsBefore['addresses'])
        ->and($countsAfter['address_type_assignments'])->toBe($countsBefore['address_type_assignments'])
        ->and($countsAfter['notes'])->toBe($countsBefore['notes'])
        ->and($countsAfter['activity_logs'])->toBe($countsBefore['activity_logs'] + 2);
});

it('conserve les données historiques de la source et de ses enfants', function (): void {
    $actor = mergePreservationDirector();
    $target = mergePreservationCompany('Cible');
    $source = mergePreservationCompany('Cible');
    $source->companyDetails->update([
        'trade_name' => 'Nom source',
        'siren' => '732829320',
        'vat_number' => 'FR44732829320',
    ]);

    $aggregate = mergePreservationAggregate($source);

    $sourceAttributes = Client::withArchived()->find($source->id)->companyDetails->getAttributes();
    $noteNotedAt = $aggregate['note']->noted_at;
    $contactCreatedAt = $aggregate['archived_contact']->created_at;
    $addressCreatedAt = $aggregate['archived_address']->created_at;

    app(MergeClients::class)->handle($actor, $target, $source, [
        [
            'key' => 'trade_name',
            'value' => 'source',
            'expected_target_value' => null,
            'expected_source_value' => 'Nom source',
        ],
    ]);

    $sourceFresh = Client::withArchived()->find($source->id);
    $contact = ClientContact::withArchived()->find($aggregate['archived_contact']->id);
    $address = ClientAddress::withArchived()->find($aggregate['archived_address']->id);
    $note = ClientNote::query()->find($aggregate['note']->id);

    expect($sourceFresh->companyDetails->getAttributes())->toBe($sourceAttributes)
        ->and($sourceFresh->companyDetails->siren)->toBe('732829320')
        ->and($sourceFresh->companyDetails->vat_number)->toBe('FR44732829320')
        ->and($contact->archived_at)->not->toBeNull()
        ->and($contact->created_at->equalTo($contactCreatedAt))->toBeTrue()
        ->and($address->archived_at)->not->toBeNull()
        ->and($address->created_at->equalTo($addressCreatedAt))->toBeTrue()
        ->and($note->noted_at->equalTo($noteNotedAt))->toBeTrue();
});

it('laisse tous les journaux historiques sur leur fiche d’origine', function (): void {
    $actor = mergePreservationDirector();
    $target = mergePreservationCompany('Cible');
    $source = mergePreservationCompany('Cible');

    $sourceLog = ClientActivityLog::create([
        'subject_type' => Client::class,
        'subject_id' => $source->id,
        'action' => 'archived',
        'actor_user_id' => $actor->id,
        'occurred_at' => now()->subDays(3),
        'context' => ['client_id' => $source->id],
    ]);

    $targetLog = ClientActivityLog::create([
        'subject_type' => Client::class,
        'subject_id' => $target->id,
        'action' => 'restored',
        'actor_user_id' => $actor->id,
        'occurred_at' => now()->subDays(1),
        'context' => ['client_id' => $target->id],
    ]);

    app(MergeClients::class)->handle($actor, $target, $source);

    $sourceLog->refresh();
    $targetLog->refresh();

    expect($sourceLog->subject_id)->toBe($source->id)
        ->and($sourceLog->action)->toBe('archived')
        ->and($sourceLog->context)->toBe(['client_id' => $source->id])
        ->and($targetLog->subject_id)->toBe($target->id)
        ->and($targetLog->action)->toBe('restored')
        ->and(ClientActivityLog::query()->where('subject_type', Client::class)->where('subject_id', $source->id)->count())->toBe(2)
        ->and(ClientActivityLog::query()->where('subject_type', Client::class)->where('subject_id', $target->id)->count())->toBe(2);
});

it('conserve le rattachement des contacts et adresses à leur établissement transféré', function (): void {
    $actor = mergePreservationDirector();
    $target = mergePreservationCompany('Cible');
    $source = mergePreservationCompany('Cible');
    $aggregate = mergePreservationAggregate($source);

    app(MergeClients::class)->handle($actor, $target, $source);

    $establishment = ClientEstablishment::withArchived()->find($aggregate['establishment']->id);
    $contact = ClientContact::withArchived()->find($aggregate['establishment_contact']->id);
    $address = ClientAddress::withArchived()->find($aggregate['establishment_address']->id);

    expect($establishment->client_id)->toBe($target->id)
        ->and($contact->client_id)->toBeNull()
        ->and($contact->client_establishment_id)->toBe($establishment->id)
        ->and($contact->establishment->client_id)->toBe($target->id)
        ->and($address->client_id)->toBeNull()
        ->and($address->client_establishment_id)->toBe($establishment->id)
        ->and($address->establishment->client_id)->toBe($target->id);
});

it('réactive le garde de mutation sur les enfants archivés après la fusion', function (): void {
    $actor = mergePreservationDirector();
    $target = mergePreservationCompany('Cible');
    $source = mergePreservationCompany('Cible');
    $aggregate = mergePreservationAggregate($source);

    app(MergeClients::class)->handle($actor, $target, $source);

    $archivedContact = ClientContact::withArchived()->find($aggregate['archived_contact']->id);
    $archivedAddress = ClientAddress::withArchived()->find($aggregate['archived_address']->id);

    expect(fn () => $archivedContact->update(['last_name' => 'Modifié']))
        ->toThrow(ValidationException::class, 'Cette fiche archivée ne peut pas être modifiée.');

    expect(fn () => $archivedAddress->update(['city' => 'Nantes']))
        ->toThrow(ValidationException::class, 'Cette fiche archivée ne peut pas être modifiée.');
});

it('actualise updated_at et conserve created_at lors du transfert', function (): void {
    $actor = mergePreservationDirector();
    $target = mergePreservationCompany('Cible');
    $source = mergePreservationCompany('Cible');
    $contact = ClientContact::factory()->for($source)->create();

    $createdAt = $contact->created_at;
    $updatedAt = $contact->updated_at;

    $this->travel(5)->minutes();

    app(MergeClients::class)->handle($actor, $target, $source);

    $fresh = ClientContact::withArchived()->find($contact->id);

    expect($fresh->client_id)->toBe($target->id)
        ->and($fresh->created_at->equalTo($createdAt))->toBeTrue()
        ->and($fresh->updated_at->greaterThan($updatedAt))->toBeTrue();
});
