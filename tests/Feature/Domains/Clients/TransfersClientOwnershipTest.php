<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Domains\Clients\Models\ClientNote;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function ownershipTransferCompany(string $legalName): Client
{
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => $legalName]);

    return $client;
}

it('refuse le transfert quand l’instance porte des modifications non enregistrées', function (): void {
    $source = ownershipTransferCompany('Source');
    $target = ownershipTransferCompany('Cible');
    $contact = ClientContact::factory()->for($source)->create(['last_name' => 'Initial']);

    $contact->last_name = 'Modifié';

    expect(fn () => $contact->transferOwnershipToClient($target))
        ->toThrow(ValidationException::class, 'Cet enregistrement contient des modifications non enregistrées');

    $fresh = ClientContact::withArchived()->find($contact->id);

    expect($fresh->client_id)->toBe($source->id)
        ->and($fresh->last_name)->toBe('Initial');
});

it('refuse le transfert d’un enregistrement qui n’a pas de client propriétaire direct', function (): void {
    $source = ownershipTransferCompany('Source');
    $target = ownershipTransferCompany('Cible');
    $establishment = ClientEstablishment::factory()->for($source)->create();
    $contact = ClientContact::factory()->forEstablishment($establishment->id)->create();

    expect(fn () => $contact->transferOwnershipToClient($target))
        ->toThrow(ValidationException::class, 'Cet enregistrement n’est rattaché à aucun client.');

    expect(ClientContact::withArchived()->find($contact->id)->client_id)->toBeNull()
        ->and(ClientContact::withArchived()->find($contact->id)->client_establishment_id)->toBe($establishment->id);
});

it('refuse le transfert depuis un client propriétaire déjà fusionné', function (): void {
    $owner = ownershipTransferCompany('Propriétaire');
    $receiver = ownershipTransferCompany('Repreneur');
    $target = ownershipTransferCompany('Cible');
    $note = ClientNote::factory()->for($owner)->create();

    $owner->markMergedInto($receiver, now());

    expect(fn () => $note->transferOwnershipToClient($target))
        ->toThrow(ValidationException::class, 'Le client propriétaire est fusionné');

    expect(ClientNote::query()->find($note->id)->client_id)->toBe($owner->id);
});

it('refuse le transfert vers une fiche archivée', function (): void {
    $source = ownershipTransferCompany('Source');
    $target = ownershipTransferCompany('Cible');
    $note = ClientNote::factory()->for($source)->create();
    $target->archive();

    expect(fn () => $note->transferOwnershipToClient($target))
        ->toThrow(ValidationException::class, 'La fiche cible est archivée');

    expect(ClientNote::query()->find($note->id)->client_id)->toBe($source->id);
});

it('refuse le transfert vers une fiche marquée comme fusionnée', function (): void {
    $source = ownershipTransferCompany('Source');
    $target = ownershipTransferCompany('Cible');
    $receiver = ownershipTransferCompany('Repreneur');
    $note = ClientNote::factory()->for($source)->create();

    // The mutation guard allows the very first merge transition from an
    // active client; this reproduces an active but already merged target.
    $target->forceFill([
        'merged_into_client_id' => $receiver->id,
        'merged_at' => now(),
    ])->save();

    expect(fn () => $note->transferOwnershipToClient($target))
        ->toThrow(ValidationException::class, 'La fiche cible est fusionnée');

    expect(ClientNote::query()->find($note->id)->client_id)->toBe($source->id);
});

it('refuse de transférer un enregistrement vers son propriétaire actuel', function (): void {
    $source = ownershipTransferCompany('Source');
    $note = ClientNote::factory()->for($source)->create();

    expect(fn () => $note->transferOwnershipToClient($source))
        ->toThrow(ValidationException::class, 'Cet enregistrement est déjà rattaché à la fiche cible.');
});

it('ne modifie que client_id lors d’un transfert normal', function (): void {
    $source = ownershipTransferCompany('Source');
    $target = ownershipTransferCompany('Cible');
    $contact = ClientContact::factory()->for($source)->create([
        'title' => 'M.',
        'first_name' => 'Jean',
        'last_name' => 'Dupont',
        'job_title' => 'Conducteur',
        'is_primary' => false,
    ]);

    $createdAt = $contact->created_at;

    $contact->transferOwnershipToClient($target);

    $fresh = ClientContact::withArchived()->find($contact->id);

    expect($fresh->client_id)->toBe($target->id)
        ->and($fresh->client_establishment_id)->toBeNull()
        ->and($fresh->title)->toBe('M.')
        ->and($fresh->first_name)->toBe('Jean')
        ->and($fresh->last_name)->toBe('Dupont')
        ->and($fresh->job_title)->toBe('Conducteur')
        ->and($fresh->is_primary)->toBeFalse()
        ->and($fresh->archived_at)->toBeNull()
        ->and($fresh->created_at->equalTo($createdAt))->toBeTrue()
        ->and($contact->getDirty())->toBe([]);
});
