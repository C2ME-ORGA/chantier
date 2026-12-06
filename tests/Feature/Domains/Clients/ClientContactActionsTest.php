<?php

use App\Domains\Clients\Actions\CreateClientContact;
use App\Domains\Clients\Actions\UpdateClientContact;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientContactMethod;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function contactManagementUser(): User
{
    $user = User::factory()->create();
    $user->assignRole('ADM');

    return $user;
}

it('crée un contact direct avec des moyens de communication normalisés', function (): void {
    $client = Client::factory()->create();
    $client->companyDetails()->create(['legal_name' => 'Client Contacts']);

    $contact = app(CreateClientContact::class)->handle(contactManagementUser(), $client, [
        'title' => 'Mme',
        'first_name' => 'Camille',
        'last_name' => 'Martin',
        'job_title' => 'Direction',
        'is_primary' => true,
        'methods' => [
            ['channel' => 'email', 'type' => 'professional', 'value' => ' Contact@Example.Test ', 'is_primary' => true],
            ['channel' => 'phone', 'type' => 'mobile', 'value' => '06 12 34 56 78', 'is_primary' => true],
        ],
    ]);

    expect($contact->client_id)->toBe($client->id)
        ->and($contact->client_establishment_id)->toBeNull()
        ->and($contact->is_primary)->toBeTrue()
        ->and($contact->methods)->toHaveCount(2);

    expect($contact->methods->firstWhere('channel', 'email')->value)->toBe('contact@example.test')
        ->and($contact->methods->firstWhere('channel', 'phone')->value)->toBe('+33612345678');
});

it('crée un contact rattaché à un établissement du client', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client Établissement']);
    $establishment = ClientEstablishment::factory()->for($client)->create();

    $contact = app(CreateClientContact::class)->handle(contactManagementUser(), $client, [
        'client_establishment_id' => $establishment->id,
        'last_name' => 'Martin',
    ]);

    expect($contact->client_id)->toBeNull()
        ->and($contact->client_establishment_id)->toBe($establishment->id);
});

it('refuse un rattachement à un établissement d’un autre client', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client A']);
    $otherClient = Client::factory()->create(['type' => 'company']);
    $otherClient->companyDetails()->create(['legal_name' => 'Client B']);
    $otherEstablishment = ClientEstablishment::factory()->for($otherClient)->create();
    $before = ClientContact::query()->count();

    expect(fn () => app(CreateClientContact::class)->handle(contactManagementUser(), $client, [
        'client_establishment_id' => $otherEstablishment->id,
        'last_name' => 'Martin',
    ]))->toThrow(ValidationException::class);

    expect(ClientContact::query()->count())->toBe($before);
});

it('refuse un identifiant d’établissement mal formé', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client Identifiant Invalide']);

    expect(fn () => app(CreateClientContact::class)->handle(contactManagementUser(), $client, [
        'client_establishment_id' => 'invalide',
        'last_name' => 'Martin',
    ]))->toThrow(ValidationException::class, 'L’identifiant de l’établissement est invalide.');
});

it('refuse deux contacts principaux dans le périmètre du client et de ses établissements', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client Principal']);
    $establishment = ClientEstablishment::factory()->for($client)->create();

    ClientContact::factory()->for($client)->create(['is_primary' => true]);

    expect(fn () => app(CreateClientContact::class)->handle(contactManagementUser(), $client, [
        'client_establishment_id' => $establishment->id,
        'last_name' => 'Second Principal',
        'is_primary' => true,
    ]))->toThrow(ValidationException::class, 'Un seul contact principal est autorisé par client.');
});

it('conserve l’unicité du contact principal lors d’un déplacement vers un établissement', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client Déplacement']);
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $contact = ClientContact::factory()->for($client)->create(['is_primary' => true]);

    $updated = app(UpdateClientContact::class)->handle(contactManagementUser(), $client, $contact->id, [
        'client_establishment_id' => $establishment->id,
        'last_name' => $contact->last_name,
        'is_primary' => true,
    ]);

    expect($updated->client_id)->toBeNull()
        ->and($updated->client_establishment_id)->toBe($establishment->id)
        ->and($updated->is_primary)->toBeTrue();
});

it('conserve l’unicité du contact principal lors d’un déplacement vers le client', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client Retour Direct']);
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $contact = ClientContact::factory()->forEstablishment($establishment->id)->create(['is_primary' => true]);

    $updated = app(UpdateClientContact::class)->handle(contactManagementUser(), $client, $contact->id, [
        'last_name' => $contact->last_name,
        'is_primary' => true,
    ]);

    expect($updated->client_id)->toBe($client->id)
        ->and($updated->client_establishment_id)->toBeNull()
        ->and($updated->is_primary)->toBeTrue();
});

it('refuse le déplacement d’un contact principal si un autre principal existe déjà', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client Conflit']);
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $existingPrimary = ClientContact::factory()->for($client)->create(['is_primary' => true]);
    $secondary = ClientContact::factory()->forEstablishment($establishment->id)->create(['is_primary' => false]);

    expect(fn () => app(UpdateClientContact::class)->handle(contactManagementUser(), $client, $secondary->id, [
        'client_establishment_id' => $establishment->id,
        'last_name' => $secondary->last_name,
        'is_primary' => true,
    ]))->toThrow(ValidationException::class);

    expect($existingPrimary->fresh()->is_primary)->toBeTrue()
        ->and($secondary->fresh()->is_primary)->toBeFalse();
});

it('met à jour un contact et ses moyens de communication sans créer de doublon', function (): void {
    $client = Client::factory()->create();
    $contact = ClientContact::factory()->for($client)->create(['last_name' => 'Ancien nom']);
    $method = ClientContactMethod::factory()->for($contact, 'contact')->create([
        'channel' => 'email',
        'type' => 'professional',
        'value' => 'ancien@example.test',
    ]);

    $updated = app(UpdateClientContact::class)->handle(contactManagementUser(), $client, $contact->id, [
        'last_name' => 'Nouveau nom',
        'job_title' => 'Direction',
        'methods' => [
            ['id' => $method->id, 'channel' => 'email', 'type' => 'professional', 'value' => 'nouveau@example.test', 'is_primary' => true],
            ['channel' => 'phone', 'type' => 'mobile', 'value' => '01 23 45 67 89', 'is_primary' => true],
        ],
    ]);

    expect($updated->last_name)->toBe('Nouveau nom')
        ->and($updated->methods)->toHaveCount(2)
        ->and($updated->methods->firstWhere('channel', 'email')->value)->toBe('nouveau@example.test')
        ->and($updated->methods->firstWhere('channel', 'phone')->value)->toBe('+33123456789');
});

it('ignore les lignes de moyens de communication laissées vides', function (): void {
    $client = Client::factory()->create();

    $contact = app(CreateClientContact::class)->handle(contactManagementUser(), $client, [
        'last_name' => 'Martin',
        'methods' => [
            ['channel' => null, 'type' => null, 'value' => null, 'is_primary' => false],
            ['channel' => 'email', 'type' => 'professional', 'value' => 'valide@example.test', 'is_primary' => false],
        ],
    ]);

    expect($contact->methods)->toHaveCount(1)
        ->and($contact->methods->first()->value)->toBe('valide@example.test');
});

it('refuse un identifiant de moyen de communication mal formé', function (): void {
    $client = Client::factory()->create();

    expect(fn () => app(CreateClientContact::class)->handle(contactManagementUser(), $client, [
        'last_name' => 'Martin',
        'methods' => [
            ['id' => 'invalide', 'channel' => 'email', 'type' => 'professional', 'value' => 'valide@example.test', 'is_primary' => false],
        ],
    ]))->toThrow(ValidationException::class, 'L’identifiant d’un moyen de communication est invalide.');
});

it('refuse un identifiant de moyen de communication fourni à la création', function (): void {
    $client = Client::factory()->create();

    expect(fn () => app(CreateClientContact::class)->handle(contactManagementUser(), $client, [
        'last_name' => 'Martin',
        'methods' => [
            ['id' => 999999, 'channel' => 'email', 'type' => 'professional', 'value' => 'valide@example.test', 'is_primary' => false],
        ],
    ]))->toThrow(ValidationException::class, 'Un moyen de communication existant ne peut pas être fourni à la création.');
});

it('refuse un identifiant de moyen de communication inexistant', function (): void {
    $client = Client::factory()->create();
    $contact = ClientContact::factory()->for($client)->create();

    expect(fn () => app(UpdateClientContact::class)->handle(contactManagementUser(), $client, $contact->id, [
        'last_name' => $contact->last_name,
        'methods' => [
            ['id' => 999999, 'channel' => 'email', 'type' => 'professional', 'value' => 'valide@example.test', 'is_primary' => false],
        ],
    ]))->toThrow(ValidationException::class, 'Un moyen de communication est introuvable, archivé ou n’appartient pas à ce contact.');
});

it('refuse un moyen de communication archivé', function (): void {
    $client = Client::factory()->create();
    $contact = ClientContact::factory()->for($client)->create();
    $method = ClientContactMethod::factory()->for($contact, 'contact')->create([
        'channel' => 'email',
        'value' => 'archive@example.test',
    ]);
    $method->archive();

    expect(fn () => app(UpdateClientContact::class)->handle(contactManagementUser(), $client, $contact->id, [
        'last_name' => $contact->last_name,
        'methods' => [
            ['id' => $method->id, 'channel' => 'email', 'type' => null, 'value' => 'nouveau@example.test', 'is_primary' => false],
        ],
    ]))->toThrow(ValidationException::class, 'Un moyen de communication est introuvable, archivé ou n’appartient pas à ce contact.');
});

it('refuse un moyen de communication appartenant à un autre contact', function (): void {
    $client = Client::factory()->create();
    $contact = ClientContact::factory()->for($client)->create();
    $otherContact = ClientContact::factory()->for($client)->create();
    $otherMethod = ClientContactMethod::factory()->for($otherContact, 'contact')->create([
        'channel' => 'email',
        'value' => 'autre@example.test',
    ]);

    expect(fn () => app(UpdateClientContact::class)->handle(contactManagementUser(), $client, $contact->id, [
        'last_name' => $contact->last_name,
        'methods' => [
            ['id' => $otherMethod->id, 'channel' => 'email', 'type' => null, 'value' => 'nouveau@example.test', 'is_primary' => false],
        ],
    ]))->toThrow(ValidationException::class, 'Un moyen de communication est introuvable, archivé ou n’appartient pas à ce contact.');

    expect($otherMethod->fresh()->value)->toBe('autre@example.test');
});

it('préserve les moyens de communication qui ne sont pas modifiés', function (): void {
    $client = Client::factory()->create();
    $contact = ClientContact::factory()->for($client)->create();
    $untouched = ClientContactMethod::factory()->for($contact, 'contact')->create([
        'channel' => 'phone',
        'value' => '0123456789',
    ]);
    $updated = ClientContactMethod::factory()->for($contact, 'contact')->create([
        'channel' => 'email',
        'value' => 'ancien@example.test',
    ]);

    app(UpdateClientContact::class)->handle(contactManagementUser(), $client, $contact->id, [
        'last_name' => $contact->last_name,
        'methods' => [
            ['id' => $updated->id, 'channel' => 'email', 'type' => null, 'value' => 'nouveau@example.test', 'is_primary' => false],
        ],
    ]);

    expect($untouched->fresh()->value)->toBe('+33123456789')
        ->and($updated->fresh()->value)->toBe('nouveau@example.test');
});

it('refuse une structure de moyens de communication invalide sans modifier le contact', function (mixed $methods): void {
    $client = Client::factory()->create();
    $contact = ClientContact::factory()->for($client)->create(['last_name' => 'Ancien nom']);
    $email = ClientContactMethod::factory()->for($contact, 'contact')->create([
        'channel' => 'email',
        'value' => 'ancien@example.test',
    ]);
    $phone = ClientContactMethod::factory()->for($contact, 'contact')->create([
        'channel' => 'phone',
        'value' => '0123456789',
    ]);

    expect(fn () => app(UpdateClientContact::class)->handle(contactManagementUser(), $client, $contact->id, [
        'last_name' => 'Nouveau nom',
        'methods' => $methods,
    ]))->toThrow(ValidationException::class, 'La structure des moyens de communication est invalide.');

    expect($contact->fresh()->last_name)->toBe('Ancien nom')
        ->and($email->fresh()->value)->toBe('ancien@example.test')
        ->and($phone->fresh()->value)->toBe('+33123456789');
})->with([
    'chaîne' => ['invalid'],
    'entier' => [123],
    'booléen' => [false],
    'objet' => [new stdClass],
]);

it('traite null et une liste vide de moyens comme une modification partielle', function (mixed $methods): void {
    $client = Client::factory()->create();
    $contact = ClientContact::factory()->for($client)->create(['last_name' => 'Ancien nom']);
    $email = ClientContactMethod::factory()->for($contact, 'contact')->create([
        'channel' => 'email',
        'value' => 'ancien@example.test',
    ]);
    $phone = ClientContactMethod::factory()->for($contact, 'contact')->create([
        'channel' => 'phone',
        'value' => '0123456789',
    ]);

    $updated = app(UpdateClientContact::class)->handle(contactManagementUser(), $client, $contact->id, [
        'last_name' => 'Nouveau nom',
        'methods' => $methods,
    ]);

    expect($updated->last_name)->toBe('Nouveau nom')
        ->and($updated->methods)->toHaveCount(2)
        ->and($email->fresh()->value)->toBe('ancien@example.test')
        ->and($phone->fresh()->value)->toBe('+33123456789');
})->with([
    'null' => [null],
    'tableau vide' => [[]],
]);

it('ne laisse aucun contact partiel lorsqu’un moyen de communication est invalide', function (): void {
    $client = Client::factory()->create();
    $beforeContacts = ClientContact::query()->count();
    $beforeMethods = ClientContactMethod::query()->count();

    expect(fn () => app(CreateClientContact::class)->handle(contactManagementUser(), $client, [
        'last_name' => 'Martin',
        'methods' => [
            ['channel' => 'phone', 'type' => 'mobile', 'value' => '06 12 34 56 78', 'is_primary' => false],
            ['channel' => 'email', 'type' => 'professional', 'value' => 'adresse-invalide', 'is_primary' => false],
        ],
    ]))->toThrow(ValidationException::class);

    expect(ClientContact::query()->count())->toBe($beforeContacts)
        ->and(ClientContactMethod::query()->count())->toBe($beforeMethods);
});

it('refuse la modification d’un contact appartenant à un autre client', function (): void {
    $client = Client::factory()->create();
    $otherClient = Client::factory()->create();
    $contact = ClientContact::factory()->for($otherClient)->create(['last_name' => 'Martin']);

    expect(fn () => app(UpdateClientContact::class)->handle(contactManagementUser(), $client, $contact->id, [
        'last_name' => 'Modification interdite',
    ]))->toThrow(ValidationException::class);

    expect($contact->fresh()->last_name)->toBe('Martin');
});

it('refuse la modification d’un contact archivé', function (): void {
    $client = Client::factory()->create();
    $contact = ClientContact::factory()->for($client)->create(['last_name' => 'Ancien nom']);
    $contact->archive();

    expect(fn () => app(UpdateClientContact::class)->handle(contactManagementUser(), $client, $contact->id, [
        'last_name' => 'Nouveau nom',
    ]))->toThrow(ValidationException::class);
});

it('refuse la modification, le détachement et le déplacement d’un contact sous établissement archivé', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client Contact Parent Archivé']);
    $archivedEstablishment = ClientEstablishment::factory()->for($client)->create();
    $targetEstablishment = ClientEstablishment::factory()->for($client)->create();
    $contact = ClientContact::factory()->forEstablishment($archivedEstablishment->id)->create([
        'last_name' => 'Ancien nom',
    ]);
    $archivedEstablishment->archive();

    expect(fn () => app(UpdateClientContact::class)->handle(contactManagementUser(), $client, $contact->id, [
        'last_name' => 'Nouveau nom',
    ]))->toThrow(ValidationException::class);

    expect(fn () => app(UpdateClientContact::class)->handle(contactManagementUser(), $client, $contact->id, [
        'last_name' => 'Nouveau nom',
        'client_establishment_id' => null,
    ]))->toThrow(ValidationException::class);

    expect(fn () => app(UpdateClientContact::class)->handle(contactManagementUser(), $client, $contact->id, [
        'last_name' => 'Nouveau nom',
        'client_establishment_id' => $targetEstablishment->id,
    ]))->toThrow(ValidationException::class);

    expect($contact->fresh()->last_name)->toBe('Ancien nom')
        ->and($contact->fresh()->client_establishment_id)->toBe($archivedEstablishment->id);
});

it('refuse la création d’un contact sous un établissement archivé', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client Établissement Archivé']);
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $establishment->archive();

    expect(fn () => app(CreateClientContact::class)->handle(contactManagementUser(), $client, [
        'client_establishment_id' => $establishment->id,
        'last_name' => 'Martin',
    ]))->toThrow(ValidationException::class);
});

it('refuse la gestion des contacts sans autorisation', function (): void {
    $client = Client::factory()->create();
    $contact = ClientContact::factory()->for($client)->create(['last_name' => 'Ancien nom']);
    $user = User::factory()->create();

    expect(fn () => app(CreateClientContact::class)->handle($user, $client, [
        'last_name' => 'Martin',
    ]))->toThrow(AuthorizationException::class);

    expect(fn () => app(UpdateClientContact::class)->handle($user, $client, $contact->id, [
        'last_name' => 'Modification non autorisée',
    ]))->toThrow(AuthorizationException::class);

    expect($contact->fresh()->last_name)->toBe('Ancien nom');
});
