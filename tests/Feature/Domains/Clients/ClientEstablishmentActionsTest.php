<?php

use App\Domains\Clients\Actions\CreateClientEstablishment;
use App\Domains\Clients\Actions\UpdateClientEstablishment;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function establishmentManagementUser(): User
{
    $user = User::factory()->create();
    $user->assignRole('ADM');

    return $user;
}

it('crée un établissement en normalisant son SIRET cohérent avec le SIREN', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Entreprise Établissement', 'siren' => '123456782']);

    $establishment = app(CreateClientEstablishment::class)->handle(establishmentManagementUser(), $client, [
        'name' => 'Siège social',
        'siret' => '123 456 782 00002',
        'is_head_office' => true,
    ]);

    expect($establishment->siret)->toBe('12345678200002')
        ->and($establishment->is_head_office)->toBeTrue()
        ->and($establishment->client_id)->toBe($client->id);
});

it('refuse un SIRET incohérent avec le SIREN du client', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Entreprise SIRET Incohérent', 'siren' => '123456782']);

    expect(fn () => app(CreateClientEstablishment::class)->handle(establishmentManagementUser(), $client, [
        'name' => 'Établissement incohérent',
        'siret' => '98765432400001',
    ]))->toThrow(ValidationException::class, 'Le SIRET ne correspond pas au SIREN de l’entreprise.');
});

it('refuse un établissement rattaché à un particulier', function (): void {
    $client = Client::factory()->create(['type' => 'individual']);

    expect(fn () => app(CreateClientEstablishment::class)->handle(establishmentManagementUser(), $client, [
        'name' => 'Établissement interdit',
    ]))->toThrow(ValidationException::class);
});

it('refuse la création et la modification sur un client archivé', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Entreprise Archivée']);
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $client->archive();

    expect(fn () => app(CreateClientEstablishment::class)->handle(establishmentManagementUser(), $client, [
        'name' => 'Nouvel établissement',
    ]))->toThrow(ValidationException::class);

    expect(fn () => app(UpdateClientEstablishment::class)->handle(
        establishmentManagementUser(),
        $client,
        $establishment->id,
        ['name' => 'Modification interdite'],
    ))->toThrow(ValidationException::class);
});

it('refuse la modification d’un établissement archivé', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Entreprise Établissement Archivé']);
    $establishment = ClientEstablishment::factory()->for($client)->create(['name' => 'Ancien nom']);
    $establishment->archive();

    expect(fn () => app(UpdateClientEstablishment::class)->handle(
        establishmentManagementUser(),
        $client,
        $establishment->id,
        ['name' => 'Nouveau nom'],
    ))->toThrow(ValidationException::class);
});

it('refuse la modification d’un établissement appartenant à un autre client', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client A']);
    $otherClient = Client::factory()->create(['type' => 'company']);
    $otherClient->companyDetails()->create(['legal_name' => 'Client B']);
    $establishment = ClientEstablishment::factory()->for($otherClient)->create();

    expect(fn () => app(UpdateClientEstablishment::class)->handle(
        establishmentManagementUser(),
        $client,
        $establishment->id,
        ['name' => 'Tentative de rattachement croisé'],
    ))->toThrow(ValidationException::class);

    expect($establishment->fresh()->name)->not->toBe('Tentative de rattachement croisé');
});

it('refuse la gestion des établissements sans autorisation', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Entreprise Sans Droit']);
    $establishment = ClientEstablishment::factory()->for($client)->create(['name' => 'Ancien nom']);
    $user = User::factory()->create();

    expect(fn () => app(CreateClientEstablishment::class)->handle($user, $client, [
        'name' => 'Établissement non autorisé',
    ]))->toThrow(AuthorizationException::class);

    expect(fn () => app(UpdateClientEstablishment::class)->handle($user, $client, $establishment->id, [
        'name' => 'Modification non autorisée',
    ]))->toThrow(AuthorizationException::class);

    expect($establishment->fresh()->name)->toBe('Ancien nom');
});

it('verrouille le client puis l’établissement dans la transaction avant la capture', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client Verrouillage Établissement']);
    $establishment = ClientEstablishment::factory()->for($client)->create([
        'name' => 'Ancien nom',
        'is_head_office' => false,
    ]);

    $queries = [];

    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = [
            'sql' => $query->sql,
            'transaction_level' => DB::transactionLevel(),
        ];
    });

    app(UpdateClientEstablishment::class)->handle(
        establishmentManagementUser(),
        $client,
        $establishment->id,
        ['name' => 'Nouveau nom'],
    );

    $clientQueryIndex = collect($queries)->search(
        static fn (array $query): bool => str_contains($query['sql'], 'from "clients"'),
    );
    $establishmentQueryIndex = collect($queries)->search(
        static fn (array $query): bool => str_contains($query['sql'], 'from "client_establishments"')
            && str_contains($query['sql'], '"id" = ?'),
    );

    expect($clientQueryIndex)->not->toBeFalse()
        ->and($establishmentQueryIndex)->not->toBeFalse()
        ->and($clientQueryIndex)->toBeLessThan($establishmentQueryIndex)
        ->and($queries[$clientQueryIndex]['transaction_level'])->toBeGreaterThan(0)
        ->and($queries[$establishmentQueryIndex]['transaction_level'])->toBeGreaterThan(0);
});

it('met à jour un établissement avec un SIRET valide et normalisé', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create([
        'legal_name' => 'Entreprise Mise à Jour Établissement',
        'siren' => '732829320',
    ]);

    $establishment = ClientEstablishment::factory()->for($client)->create([
        'name' => 'Ancien nom',
        'siret' => null,
        'is_head_office' => false,
    ]);

    $contact = ClientContact::factory()->forEstablishment($establishment->id)->create();
    $address = ClientAddress::factory()->forEstablishment($establishment->id)->create();

    $updated = app(UpdateClientEstablishment::class)->handle(
        establishmentManagementUser(),
        $client,
        $establishment->id,
        [
            'name' => 'Nouveau nom',
            'siret' => '732 829 320 00074',
            'is_head_office' => true,
        ],
    );

    expect($updated->name)->toBe('Nouveau nom')
        ->and($updated->siret)->toBe('73282932000074')
        ->and($updated->is_head_office)->toBeTrue()
        ->and($updated->client_id)->toBe($client->id)
        ->and($establishment->fresh()->contacts->pluck('id')->all())->toBe([$contact->id])
        ->and($establishment->fresh()->addresses->pluck('id')->all())->toBe([$address->id]);
});

it('refuse un SIRET mal formé lors de la modification sans modifier l’établissement', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create([
        'legal_name' => 'Entreprise SIRET Mal Formé',
        'siren' => '732829320',
    ]);

    $establishment = ClientEstablishment::factory()->for($client)->create([
        'name' => 'Nom conservé',
        'siret' => '73282932000074',
        'is_head_office' => false,
    ]);

    try {
        app(UpdateClientEstablishment::class)->handle(
            establishmentManagementUser(),
            $client,
            $establishment->id,
            [
                'name' => 'Nom interdit',
                'siret' => '7328293200007A',
                'is_head_office' => true,
            ],
        );

        $this->fail('Une ValidationException était attendue pour un SIRET mal formé.');
    } catch (ValidationException $exception) {
        expect($exception->errors())
            ->toHaveKey('siret')
            ->and($exception->errors()['siret'])
            ->toContain('Le SIRET doit contenir uniquement des chiffres et des séparateurs autorisés.');
    }

    $fresh = $establishment->fresh();

    expect($fresh->name)->toBe('Nom conservé')
        ->and($fresh->siret)->toBe('73282932000074')
        ->and($fresh->is_head_office)->toBeFalse();
});

it('refuse une clé de contrôle SIRET invalide lors de la modification sans modifier l’établissement', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create([
        'legal_name' => 'Entreprise Clé SIRET Invalide',
        'siren' => '732829320',
    ]);

    $establishment = ClientEstablishment::factory()->for($client)->create([
        'name' => 'Nom conservé',
        'siret' => '73282932000074',
        'is_head_office' => false,
    ]);

    try {
        app(UpdateClientEstablishment::class)->handle(
            establishmentManagementUser(),
            $client,
            $establishment->id,
            [
                'name' => 'Nom interdit',
                'siret' => '73282932000075',
                'is_head_office' => true,
            ],
        );

        $this->fail('Une ValidationException était attendue pour une clé de contrôle SIRET invalide.');
    } catch (ValidationException $exception) {
        expect($exception->errors())
            ->toHaveKey('siret')
            ->and($exception->errors()['siret'])
            ->toContain('La clé de contrôle du SIRET est invalide.');
    }

    $fresh = $establishment->fresh();

    expect($fresh->name)->toBe('Nom conservé')
        ->and($fresh->siret)->toBe('73282932000074')
        ->and($fresh->is_head_office)->toBeFalse();
});

it('refuse un SIRET incohérent avec le SIREN lors de la modification sans modifier l’établissement', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create([
        'legal_name' => 'Entreprise SIRET Incohérent en Modification',
        'siren' => '123456782',
    ]);

    $establishment = ClientEstablishment::factory()->for($client)->create([
        'name' => 'Nom conservé',
        'siret' => '12345678200002',
        'is_head_office' => false,
    ]);

    try {
        app(UpdateClientEstablishment::class)->handle(
            establishmentManagementUser(),
            $client,
            $establishment->id,
            [
                'name' => 'Nom interdit',
                'siret' => '73282932000074',
                'is_head_office' => true,
            ],
        );

        $this->fail('Une ValidationException était attendue pour un SIRET incohérent avec le SIREN.');
    } catch (ValidationException $exception) {
        expect($exception->errors())
            ->toHaveKey('siret')
            ->and($exception->errors()['siret'])
            ->toContain('Le SIRET ne correspond pas au SIREN de l’entreprise.');
    }

    $fresh = $establishment->fresh();

    expect($fresh->name)->toBe('Nom conservé')
        ->and($fresh->siret)->toBe('12345678200002')
        ->and($fresh->is_head_office)->toBeFalse();
});

it('conserve les relations de l’établissement après un échec de modification', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create([
        'legal_name' => 'Entreprise Relations Conservées',
        'siren' => '732829320',
    ]);

    $establishment = ClientEstablishment::factory()->for($client)->create([
        'name' => 'Établissement Relationnel',
        'siret' => '73282932000074',
    ]);

    $contact = ClientContact::factory()->forEstablishment($establishment->id)->create();
    $address = ClientAddress::factory()->forEstablishment($establishment->id)->create();

    try {
        app(UpdateClientEstablishment::class)->handle(
            establishmentManagementUser(),
            $client,
            $establishment->id,
            [
                'name' => 'Nom interdit',
                'siret' => '73282932000075',
            ],
        );

        $this->fail('Une ValidationException était attendue pour une clé de contrôle SIRET invalide.');
    } catch (ValidationException $exception) {
        expect($exception->errors())
            ->toHaveKey('siret')
            ->and($exception->errors()['siret'])
            ->toContain('La clé de contrôle du SIRET est invalide.');
    }

    expect(ClientContact::query()->whereKey($contact->id)->exists())->toBeTrue()
        ->and(ClientAddress::query()->whereKey($address->id)->exists())->toBeTrue()
        ->and(ClientContact::query()->where('client_establishment_id', $establishment->id)->count())->toBe(1)
        ->and(ClientAddress::query()->where('client_establishment_id', $establishment->id)->count())->toBe(1);
});
