<?php

use App\Domains\Clients\Actions\CreateClient;
use App\Domains\Clients\Actions\CreateClientAddress;
use App\Domains\Clients\Actions\CreateClientContact;
use App\Domains\Clients\Actions\CreateClientEstablishment;
use App\Domains\Clients\Actions\UpdateClient;
use App\Domains\Clients\Actions\UpdateClientAddress;
use App\Domains\Clients\Actions\UpdateClientContact;
use App\Domains\Clients\Actions\UpdateClientEstablishment;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Domains\Clients\Services\ClientActivityRecorder;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use RuntimeException;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function clientActivityActor(): User
{
    $user = User::factory()->create();
    $user->assignRole('ADM');

    return $user;
}

function clientActivityCreateClient(User $actor, array $overrides = []): Client
{
    return app(CreateClient::class)->handle($actor, array_merge([
        'type' => 'company',
        'legal_name' => 'Société Activité',
    ], $overrides));
}

it('journalise la création d’un client entreprise avec les seuls champs métier autorisés', function (): void {
    $actor = clientActivityActor();

    $client = clientActivityCreateClient($actor, [
        'trade_name' => 'Activité',
        'siren' => '123 456 782',
        'vat_number' => 'FR 11 123456782',
        'legal_form' => 'SARL',
        'share_capital' => '15000.50',
        'ape_code' => '4120A',
        'incorporation_date' => '2020-01-15',
        'website' => 'https://example.test',
    ]);

    $log = ClientActivityLog::query()->sole();

    expect($log->action)->toBe(ClientActivityRecorder::ACTION_CLIENT_CREATED)
        ->and($log->subject_type)->toBe($client->getMorphClass())
        ->and((int) $log->subject_id)->toBe($client->getKey())
        ->and((int) $log->actor_user_id)->toBe($actor->getKey())
        ->and($log->occurred_at)->not->toBeNull()
        ->and(array_keys($log->context))->toEqualCanonicalizing([
            'client_id',
            'type',
            'legal_name',
            'trade_name',
            'siren',
            'vat_number',
            'legal_form',
            'share_capital',
            'ape_code',
            'incorporation_date',
            'website',
        ])
        ->and($log->context['client_id'])->toBe($client->getKey())
        ->and($log->context['type'])->toBe('company')
        ->and($log->context['legal_name'])->toBe('Société Activité')
        ->and($log->context['siren'])->toBe('123456782')
        ->and($log->context['vat_number'])->toBe('FR11123456782')
        ->and($log->context['share_capital'])->toBe('15000.50')
        ->and($log->context['incorporation_date'])->toBe('2020-01-15')
        ->and($log->context)->not->toHaveKey('reference')
        ->and($log->context)->not->toHaveKey('id')
        ->and($log->context)->not->toHaveKey('created_at')
        ->and($log->context)->not->toHaveKey('updated_at')
        ->and($log->context)->not->toHaveKey('archived_at');
});

it('journalise la création d’un client particulier avec son identité', function (): void {
    $actor = clientActivityActor();

    $client = clientActivityCreateClient($actor, [
        'type' => 'individual',
        'title' => 'Mme',
        'first_name' => 'Camille',
        'last_name' => 'Martin',
    ]);

    $log = ClientActivityLog::query()->sole();

    expect($log->action)->toBe(ClientActivityRecorder::ACTION_CLIENT_CREATED)
        ->and(array_keys($log->context))->toEqualCanonicalizing([
            'client_id',
            'type',
            'title',
            'first_name',
            'last_name',
        ])
        ->and($log->context['type'])->toBe('individual')
        ->and($log->context['first_name'])->toBe('Camille')
        ->and($log->context['last_name'])->toBe('Martin')
        ->and($log->context)->not->toHaveKey('legal_name');
});

it('journalise la création d’un établissement rattaché au client', function (): void {
    $actor = clientActivityActor();
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Entreprise Établissement', 'siren' => '123456782']);

    $establishment = app(CreateClientEstablishment::class)->handle($actor, $client, [
        'name' => 'Siège social',
        'siret' => '123 456 782 00002',
        'is_head_office' => true,
    ]);

    $log = ClientActivityLog::query()->sole();

    expect($log->action)->toBe(ClientActivityRecorder::ACTION_ESTABLISHMENT_CREATED)
        ->and($log->subject_type)->toBe($establishment->getMorphClass())
        ->and((int) $log->subject_id)->toBe($establishment->getKey())
        ->and((int) $log->actor_user_id)->toBe($actor->getKey())
        ->and(array_keys($log->context))->toEqualCanonicalizing([
            'client_id',
            'client_establishment_id',
            'name',
            'siret',
            'is_head_office',
        ])
        ->and($log->context['client_id'])->toBe($client->getKey())
        ->and($log->context['client_establishment_id'])->toBe($establishment->getKey())
        ->and($log->context['siret'])->toBe('12345678200002')
        ->and($log->context['is_head_office'])->toBeTrue();
});

it('journalise la création d’un contact sans exposer ses coordonnées', function (): void {
    $actor = clientActivityActor();
    $client = Client::factory()->create();

    $contact = app(CreateClientContact::class)->handle($actor, $client, [
        'title' => 'Mme',
        'first_name' => 'Camille',
        'last_name' => 'Martin',
        'job_title' => 'Direction',
        'is_primary' => true,
        'methods' => [
            ['channel' => 'email', 'type' => 'professional', 'value' => 'contact@example.test', 'is_primary' => true],
            ['channel' => 'phone', 'type' => 'mobile', 'value' => '06 12 34 56 78', 'is_primary' => true],
        ],
    ]);

    $log = ClientActivityLog::query()->sole();

    expect($log->action)->toBe(ClientActivityRecorder::ACTION_CONTACT_CREATED)
        ->and($log->subject_type)->toBe($contact->getMorphClass())
        ->and((int) $log->subject_id)->toBe($contact->getKey())
        ->and(array_keys($log->context))->toEqualCanonicalizing([
            'client_id',
            'client_establishment_id',
            'client_contact_id',
            'title',
            'first_name',
            'last_name',
            'job_title',
            'is_primary',
        ])
        ->and($log->context['client_id'])->toBe($client->getKey())
        ->and($log->context['client_contact_id'])->toBe($contact->getKey())
        ->and($log->context['first_name'])->toBe('Camille')
        ->and($log->context['is_primary'])->toBeTrue()
        ->and($log->context)->not->toHaveKey('methods')
        ->and(json_encode($log->context))->not->toContain('contact@example.test')
        ->and(json_encode($log->context))->not->toContain('+33612345678');
});

it('journalise la création d’une adresse avec ses champs métier', function (): void {
    $actor = clientActivityActor();
    $client = Client::factory()->create();

    $address = app(CreateClientAddress::class)->handle($actor, $client, [
        'label' => 'Siège',
        'line_1' => '1 rue de la Paix',
        'postal_code' => '75001',
        'city' => 'Paris',
        'country_code' => 'fr',
    ]);

    $log = ClientActivityLog::query()->sole();

    expect($log->action)->toBe(ClientActivityRecorder::ACTION_ADDRESS_CREATED)
        ->and($log->subject_type)->toBe($address->getMorphClass())
        ->and((int) $log->subject_id)->toBe($address->getKey())
        ->and(array_keys($log->context))->toEqualCanonicalizing([
            'client_id',
            'client_establishment_id',
            'client_address_id',
            'label',
            'line_1',
            'line_2',
            'line_3',
            'postal_code',
            'city',
            'region',
            'country_code',
            'country',
        ])
        ->and($log->context['client_id'])->toBe($client->getKey())
        ->and($log->context['client_address_id'])->toBe($address->getKey())
        ->and($log->context['line_1'])->toBe('1 rue de la Paix')
        ->and($log->context['country_code'])->toBe('FR')
        ->and($log->context['country'])->toBe('France');
});

it('journalise une modification de client avec les valeurs précédentes et nouvelles', function (): void {
    $actor = clientActivityActor();
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Ancienne raison sociale']);

    app(UpdateClient::class)->handle($actor, $client, [
        'type' => 'company',
        'legal_name' => 'Nouvelle raison sociale',
        'trade_name' => 'Nouveau nom commercial',
    ]);

    $log = ClientActivityLog::query()->sole();

    expect($log->action)->toBe(ClientActivityRecorder::ACTION_CLIENT_UPDATED)
        ->and(array_keys($log->context))->toEqualCanonicalizing([
            'client_id',
            'changed_fields',
            'previous_legal_name',
            'legal_name',
            'previous_trade_name',
            'trade_name',
        ])
        ->and($log->context['changed_fields'])->toBe(['legal_name', 'trade_name'])
        ->and($log->context['previous_legal_name'])->toBe('Ancienne raison sociale')
        ->and($log->context['legal_name'])->toBe('Nouvelle raison sociale')
        ->and($log->context['previous_trade_name'])->toBeNull()
        ->and($log->context['trade_name'])->toBe('Nouveau nom commercial');
});

it('ne journalise aucune modification de client sans changement autorisé', function (): void {
    $actor = clientActivityActor();
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Raison Inchangée']);

    app(UpdateClient::class)->handle($actor, $client, [
        'type' => 'company',
        'legal_name' => 'Raison Inchangée',
    ]);

    expect(ClientActivityLog::query()->count())->toBe(0);
});

it('journalise une modification d’établissement', function (): void {
    $actor = clientActivityActor();
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Entreprise Établissement', 'siren' => '123456782']);
    $establishment = ClientEstablishment::factory()->for($client)->create([
        'name' => 'Ancien nom',
        'siret' => '12345678200002',
        'is_head_office' => false,
    ]);

    app(UpdateClientEstablishment::class)->handle($actor, $client, $establishment->getKey(), [
        'name' => 'Nouveau nom',
        'siret' => '12345678200002',
        'is_head_office' => true,
    ]);

    $log = ClientActivityLog::query()->sole();

    expect($log->action)->toBe(ClientActivityRecorder::ACTION_ESTABLISHMENT_UPDATED)
        ->and($log->context['changed_fields'])->toBe(['name', 'is_head_office'])
        ->and($log->context['previous_name'])->toBe('Ancien nom')
        ->and($log->context['name'])->toBe('Nouveau nom')
        ->and($log->context['previous_is_head_office'])->toBeFalse()
        ->and($log->context['is_head_office'])->toBeTrue();
});

it('journalise une modification de contact avec un seul événement multi-champs', function (): void {
    $actor = clientActivityActor();
    $client = Client::factory()->create();
    $contact = ClientContact::factory()->for($client)->create([
        'title' => 'M.',
        'first_name' => 'Jean',
        'last_name' => 'Dupont',
        'job_title' => 'Acheteur',
    ]);

    app(UpdateClientContact::class)->handle($actor, $client, $contact->getKey(), [
        'title' => 'M.',
        'first_name' => 'Jean',
        'last_name' => 'Martin',
        'job_title' => 'Directeur',
        'is_primary' => false,
    ]);

    $log = ClientActivityLog::query()->sole();

    expect($log->action)->toBe(ClientActivityRecorder::ACTION_CONTACT_UPDATED)
        ->and($log->context['changed_fields'])->toBe(['last_name', 'job_title'])
        ->and($log->context['previous_last_name'])->toBe('Dupont')
        ->and($log->context['last_name'])->toBe('Martin')
        ->and($log->context['previous_job_title'])->toBe('Acheteur')
        ->and($log->context['job_title'])->toBe('Directeur')
        ->and($log->context)->not->toHaveKey('methods');
});

it('ne journalise pas une modification limitée aux coordonnées du contact', function (): void {
    $actor = clientActivityActor();
    $client = Client::factory()->create();
    $contact = ClientContact::factory()->for($client)->create([
        'title' => 'M.',
        'first_name' => 'Jean',
        'last_name' => 'Dupont',
        'job_title' => 'Acheteur',
    ]);

    app(UpdateClientContact::class)->handle($actor, $client, $contact->getKey(), [
        'title' => 'M.',
        'first_name' => 'Jean',
        'last_name' => 'Dupont',
        'job_title' => 'Acheteur',
        'is_primary' => false,
        'methods' => [
            ['channel' => 'email', 'type' => 'professional', 'value' => 'nouveau@example.test', 'is_primary' => true],
        ],
    ]);

    expect(ClientActivityLog::query()->count())->toBe(0)
        ->and($contact->fresh()->methods)->toHaveCount(1);
});

it('journalise une modification d’adresse', function (): void {
    $actor = clientActivityActor();
    $client = Client::factory()->create();
    $address = ClientAddress::factory()->create([
        'client_id' => $client->getKey(),
        'label' => 'Siège',
        'line_1' => '1 rue de la Paix',
        'postal_code' => '75001',
        'city' => 'Paris',
        'region' => 'Île-de-France',
        'country_code' => 'FR',
        'country' => 'France',
    ]);

    app(UpdateClientAddress::class)->handle($actor, $client, $address->getKey(), [
        'label' => 'Siège social',
        'line_1' => '2 rue de la Paix',
        'postal_code' => '75002',
        'city' => 'Paris',
        'region' => 'Île-de-France',
        'country_code' => 'FR',
        'country' => 'France',
    ]);

    $log = ClientActivityLog::query()->sole();

    expect($log->action)->toBe(ClientActivityRecorder::ACTION_ADDRESS_UPDATED)
        ->and($log->context['changed_fields'])->toBe(['label', 'line_1', 'postal_code'])
        ->and($log->context['previous_label'])->toBe('Siège')
        ->and($log->context['label'])->toBe('Siège social')
        ->and($log->context['previous_line_1'])->toBe('1 rue de la Paix')
        ->and($log->context['line_1'])->toBe('2 rue de la Paix');
});

it('ne journalise aucun doublon lorsqu’une modification est rejouée à l’identique', function (): void {
    $actor = clientActivityActor();
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Ancienne raison sociale']);

    app(UpdateClient::class)->handle($actor, $client, [
        'type' => 'company',
        'legal_name' => 'Nouvelle raison sociale',
    ]);

    app(UpdateClient::class)->handle($actor, $client->fresh(), [
        'type' => 'company',
        'legal_name' => 'Nouvelle raison sociale',
    ]);

    expect(ClientActivityLog::query()->count())->toBe(1);
});

it('annule la création du client si l’écriture de l’activité échoue', function (): void {
    $actor = clientActivityActor();
    $event = 'eloquent.creating: '.ClientActivityLog::class;

    Event::listen($event, static function (): void {
        throw new RuntimeException('Échec simulé du journal.');
    });

    try {
        expect(fn () => clientActivityCreateClient($actor))->toThrow(RuntimeException::class);
    } finally {
        Event::forget($event);
    }

    expect(Client::query()->count())->toBe(0)
        ->and(ClientActivityLog::query()->count())->toBe(0);
});

it('ne laisse aucun événement lorsque la création métier échoue', function (): void {
    $actor = clientActivityActor();

    expect(fn () => app(CreateClient::class)->handle($actor, [
        'type' => 'company',
    ]))->toThrow(ValidationException::class);

    expect(Client::query()->count())->toBe(0)
        ->and(ClientActivityLog::query()->count())->toBe(0);
});

it('conserve les autorisations existantes et ne journalise aucun refus', function (): void {
    $actor = User::factory()->create();

    expect(fn () => app(CreateClient::class)->handle($actor, [
        'type' => 'company',
        'legal_name' => 'Société Non Autorisée',
    ]))->toThrow(AuthorizationException::class);

    expect(ClientActivityLog::query()->count())->toBe(0);
});
