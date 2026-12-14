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
use App\Domains\Clients\Models\ClientAddressType;
use App\Domains\Clients\Models\ClientAddressTypeAssignment;
use App\Domains\Clients\Models\ClientCompanyDetail;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientContactMethod;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Domains\Clients\Models\ClientIndividualDetail;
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

function expectClientActivityLogWriteFailure(callable $operation): void
{
    $event = 'eloquent.creating: '.ClientActivityLog::class;

    Event::listen($event, static function (): void {
        throw new RuntimeException('Échec simulé du journal.');
    });

    try {
        expect($operation)->toThrow(RuntimeException::class, 'Échec simulé du journal.');
    } finally {
        Event::forget($event);
    }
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

it('journalise la création d’une adresse avec ses champs métier et ses types', function (): void {
    $actor = clientActivityActor();
    $client = Client::factory()->create();
    $billing = ClientAddressType::factory()->create(['code' => 'FACTURATION', 'name' => 'Facturation']);

    $address = app(CreateClientAddress::class)->handle($actor, $client, [
        'label' => 'Siège',
        'line_1' => '1 rue de la Paix',
        'postal_code' => '75001',
        'city' => 'Paris',
        'country_code' => 'fr',
        'types' => [
            ['client_address_type_id' => $billing->id, 'is_primary' => true],
        ],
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
            'address_types',
        ])
        ->and($log->context['client_id'])->toBe($client->getKey())
        ->and($log->context['client_address_id'])->toBe($address->getKey())
        ->and($log->context['line_1'])->toBe('1 rue de la Paix')
        ->and($log->context['country_code'])->toBe('FR')
        ->and($log->context['country'])->toBe('France')
        ->and($log->context['address_types'])->toBe([
            ['id' => $billing->id, 'code' => 'FACTURATION', 'name' => 'Facturation', 'is_primary' => true],
        ]);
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

it('journalise la conversion d’un client entreprise en particulier', function (): void {
    $actor = clientActivityActor();
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create([
        'legal_name' => 'Entreprise Initiale',
        'trade_name' => 'Nom Commercial',
        'siren' => '123456782',
        'vat_number' => 'FR 11 123456782',
        'legal_form' => 'SARL',
        'share_capital' => '15000.50',
        'ape_code' => '4120A',
        'incorporation_date' => '2020-01-15',
        'website' => 'https://example.test',
    ]);

    $updated = app(UpdateClient::class)->handle($actor, $client, [
        'type' => 'individual',
        'title' => 'Mme',
        'first_name' => 'Camille',
        'last_name' => 'Martin',
    ]);

    $changedFields = [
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
        'title',
        'first_name',
        'last_name',
    ];

    $log = ClientActivityLog::query()->sole();

    expect($updated->type)->toBe('individual')
        ->and($updated->companyDetails)->toBeNull()
        ->and($updated->individualDetails->title)->toBe('Mme')
        ->and($updated->individualDetails->first_name)->toBe('Camille')
        ->and($updated->individualDetails->last_name)->toBe('Martin')
        ->and(ClientCompanyDetail::query()->where('client_id', $client->getKey())->exists())->toBeFalse()
        ->and($log->action)->toBe(ClientActivityRecorder::ACTION_CLIENT_UPDATED)
        ->and($log->subject_type)->toBe($client->getMorphClass())
        ->and((int) $log->subject_id)->toBe($client->getKey())
        ->and($log->context['changed_fields'])->toEqualCanonicalizing($changedFields)
        ->and(array_keys($log->context))->toEqualCanonicalizing([
            'client_id',
            'changed_fields',
            ...array_map(static fn (string $field): string => 'previous_'.$field, $changedFields),
            ...$changedFields,
        ])
        ->and($log->context['previous_type'])->toBe('company')
        ->and($log->context['type'])->toBe('individual')
        ->and($log->context['previous_legal_name'])->toBe('Entreprise Initiale')
        ->and($log->context['legal_name'])->toBeNull()
        ->and($log->context['previous_trade_name'])->toBe('Nom Commercial')
        ->and($log->context['trade_name'])->toBeNull()
        ->and($log->context['previous_siren'])->toBe('123456782')
        ->and($log->context['siren'])->toBeNull()
        ->and($log->context['previous_vat_number'])->toBe('FR11123456782')
        ->and($log->context['vat_number'])->toBeNull()
        ->and($log->context['previous_legal_form'])->toBe('SARL')
        ->and($log->context['legal_form'])->toBeNull()
        ->and($log->context['previous_share_capital'])->toBe('15000.50')
        ->and($log->context['share_capital'])->toBeNull()
        ->and($log->context['previous_ape_code'])->toBe('4120A')
        ->and($log->context['ape_code'])->toBeNull()
        ->and($log->context['previous_incorporation_date'])->toBe('2020-01-15')
        ->and($log->context['incorporation_date'])->toBeNull()
        ->and($log->context['previous_website'])->toBe('https://example.test')
        ->and($log->context['website'])->toBeNull()
        ->and($log->context['previous_title'])->toBeNull()
        ->and($log->context['title'])->toBe('Mme')
        ->and($log->context['previous_first_name'])->toBeNull()
        ->and($log->context['first_name'])->toBe('Camille')
        ->and($log->context['previous_last_name'])->toBeNull()
        ->and($log->context['last_name'])->toBe('Martin')
        ->and(ClientActivityLog::query()->count())->toBe(1);
});

it('journalise la conversion d’un client particulier en entreprise', function (): void {
    $actor = clientActivityActor();
    $client = Client::factory()->create(['type' => 'individual']);
    $client->individualDetails()->create([
        'title' => 'M.',
        'first_name' => 'Jean',
        'last_name' => 'Dupont',
    ]);

    $updated = app(UpdateClient::class)->handle($actor, $client, [
        'type' => 'company',
        'legal_name' => 'Entreprise Convertie',
        'trade_name' => 'Nouveau Nom',
        'siren' => '123456782',
        'vat_number' => 'FR 11 123456782',
        'legal_form' => 'SAS',
        'share_capital' => '15000.50',
        'ape_code' => '6201Z',
        'incorporation_date' => '2020-01-15',
        'website' => 'https://example.test',
    ]);

    $changedFields = [
        'type',
        'title',
        'first_name',
        'last_name',
        'legal_name',
        'trade_name',
        'siren',
        'vat_number',
        'legal_form',
        'share_capital',
        'ape_code',
        'incorporation_date',
        'website',
    ];

    $log = ClientActivityLog::query()->sole();

    expect($updated->type)->toBe('company')
        ->and($updated->individualDetails)->toBeNull()
        ->and($updated->companyDetails->legal_name)->toBe('Entreprise Convertie')
        ->and($updated->companyDetails->trade_name)->toBe('Nouveau Nom')
        ->and($updated->companyDetails->siren)->toBe('123456782')
        ->and($updated->companyDetails->vat_number)->toBe('FR11123456782')
        ->and($updated->companyDetails->legal_form)->toBe('SAS')
        ->and($updated->companyDetails->share_capital)->toBe('15000.50')
        ->and($updated->companyDetails->ape_code)->toBe('6201Z')
        ->and($updated->companyDetails->incorporation_date->format('Y-m-d'))->toBe('2020-01-15')
        ->and($updated->companyDetails->website)->toBe('https://example.test')
        ->and(ClientIndividualDetail::query()->where('client_id', $client->getKey())->exists())->toBeFalse()
        ->and($log->action)->toBe(ClientActivityRecorder::ACTION_CLIENT_UPDATED)
        ->and($log->subject_type)->toBe($client->getMorphClass())
        ->and((int) $log->subject_id)->toBe($client->getKey())
        ->and($log->context['changed_fields'])->toEqualCanonicalizing($changedFields)
        ->and(array_keys($log->context))->toEqualCanonicalizing([
            'client_id',
            'changed_fields',
            ...array_map(static fn (string $field): string => 'previous_'.$field, $changedFields),
            ...$changedFields,
        ])
        ->and($log->context['previous_type'])->toBe('individual')
        ->and($log->context['type'])->toBe('company')
        ->and($log->context['previous_title'])->toBe('M.')
        ->and($log->context['title'])->toBeNull()
        ->and($log->context['previous_first_name'])->toBe('Jean')
        ->and($log->context['first_name'])->toBeNull()
        ->and($log->context['previous_last_name'])->toBe('Dupont')
        ->and($log->context['last_name'])->toBeNull()
        ->and($log->context['previous_legal_name'])->toBeNull()
        ->and($log->context['legal_name'])->toBe('Entreprise Convertie')
        ->and($log->context['previous_trade_name'])->toBeNull()
        ->and($log->context['trade_name'])->toBe('Nouveau Nom')
        ->and($log->context['previous_siren'])->toBeNull()
        ->and($log->context['siren'])->toBe('123456782')
        ->and($log->context['previous_vat_number'])->toBeNull()
        ->and($log->context['vat_number'])->toBe('FR11123456782')
        ->and($log->context['previous_legal_form'])->toBeNull()
        ->and($log->context['legal_form'])->toBe('SAS')
        ->and($log->context['previous_share_capital'])->toBeNull()
        ->and($log->context['share_capital'])->toBe('15000.50')
        ->and($log->context['previous_ape_code'])->toBeNull()
        ->and($log->context['ape_code'])->toBe('6201Z')
        ->and($log->context['previous_incorporation_date'])->toBeNull()
        ->and($log->context['incorporation_date'])->toBe('2020-01-15')
        ->and($log->context['previous_website'])->toBeNull()
        ->and($log->context['website'])->toBe('https://example.test')
        ->and(ClientActivityLog::query()->count())->toBe(1);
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

    $methods = $contact->fresh()->methods;

    expect(ClientActivityLog::query()->count())->toBe(0)
        ->and($methods)->toHaveCount(1)
        ->and($methods->first()->value)->toBe('nouveau@example.test')
        ->and(json_encode(ClientActivityLog::query()->get()))->not->toContain('nouveau@example.test');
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
        ->and($log->context['line_1'])->toBe('2 rue de la Paix')
        ->and($log->context)->not->toHaveKey('address_types_changed');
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

it('ne journalise aucune modification d’établissement sans changement', function (): void {
    $actor = clientActivityActor();
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Entreprise Établissement Inchangé', 'siren' => '123456782']);
    $establishment = ClientEstablishment::factory()->for($client)->create([
        'name' => 'Nom Inchangé',
        'siret' => '12345678200002',
        'is_head_office' => false,
    ]);

    app(UpdateClientEstablishment::class)->handle($actor, $client, $establishment->getKey(), [
        'name' => 'Nom Inchangé',
        'siret' => '12345678200002',
        'is_head_office' => false,
    ]);

    $fresh = $establishment->fresh();

    expect(ClientActivityLog::query()->count())->toBe(0)
        ->and($fresh->name)->toBe('Nom Inchangé')
        ->and($fresh->siret)->toBe('12345678200002')
        ->and($fresh->is_head_office)->toBeFalse();
});

it('ne journalise aucune modification de contact sans changement', function (): void {
    $actor = clientActivityActor();
    $client = Client::factory()->create();
    $contact = ClientContact::factory()->for($client)->create([
        'title' => 'M.',
        'first_name' => 'Jean',
        'last_name' => 'Dupont',
        'job_title' => 'Acheteur',
        'is_primary' => false,
    ]);

    app(UpdateClientContact::class)->handle($actor, $client, $contact->getKey(), [
        'title' => 'M.',
        'first_name' => 'Jean',
        'last_name' => 'Dupont',
        'job_title' => 'Acheteur',
        'is_primary' => false,
    ]);

    $fresh = $contact->fresh();

    expect(ClientActivityLog::query()->count())->toBe(0)
        ->and($fresh->title)->toBe('M.')
        ->and($fresh->first_name)->toBe('Jean')
        ->and($fresh->last_name)->toBe('Dupont')
        ->and($fresh->job_title)->toBe('Acheteur')
        ->and($fresh->is_primary)->toBeFalse();
});

it('ne journalise aucune modification d’adresse sans changement', function (): void {
    $actor = clientActivityActor();
    $client = Client::factory()->create();
    $type = ClientAddressType::factory()->create(['code' => 'FACTURATION', 'name' => 'Facturation']);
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
    $assignment = $address->typeAssignments()->create([
        'client_address_type_id' => $type->id,
        'is_primary' => false,
    ]);

    app(UpdateClientAddress::class)->handle($actor, $client, $address->getKey(), [
        'label' => 'Siège',
        'line_1' => '1 rue de la Paix',
        'postal_code' => '75001',
        'city' => 'Paris',
        'region' => 'Île-de-France',
        'country_code' => 'FR',
        'country' => 'France',
        'types' => [
            ['id' => $assignment->id, 'client_address_type_id' => $type->id, 'is_primary' => false],
        ],
    ]);

    $fresh = $address->fresh();

    expect(ClientActivityLog::query()->count())->toBe(0)
        ->and($fresh->label)->toBe('Siège')
        ->and($fresh->line_1)->toBe('1 rue de la Paix')
        ->and($fresh->typeAssignments)->toHaveCount(1)
        ->and($fresh->typeAssignments->first()->client_address_type_id)->toBe($type->id);
});

it('ne journalise aucun changement lorsque l’ordre des types d’adresse varie', function (): void {
    $actor = clientActivityActor();
    $client = Client::factory()->create();
    $billing = ClientAddressType::factory()->create(['code' => 'FACTURATION', 'name' => 'Facturation']);
    $delivery = ClientAddressType::factory()->create(['code' => 'LIVRAISON', 'name' => 'Livraison']);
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
    $billingAssignment = $address->typeAssignments()->create([
        'client_address_type_id' => $billing->id,
        'is_primary' => false,
    ]);
    $deliveryAssignment = $address->typeAssignments()->create([
        'client_address_type_id' => $delivery->id,
        'is_primary' => false,
    ]);

    app(UpdateClientAddress::class)->handle($actor, $client, $address->getKey(), [
        'label' => 'Siège',
        'line_1' => '1 rue de la Paix',
        'postal_code' => '75001',
        'city' => 'Paris',
        'region' => 'Île-de-France',
        'country_code' => 'FR',
        'country' => 'France',
        'types' => [
            ['id' => $deliveryAssignment->id, 'client_address_type_id' => $delivery->id, 'is_primary' => false],
            ['id' => $billingAssignment->id, 'client_address_type_id' => $billing->id, 'is_primary' => false],
        ],
    ]);

    expect(ClientActivityLog::query()->count())->toBe(0)
        ->and($address->fresh()->typeAssignments)->toHaveCount(2);
});

it('journalise le déplacement d’un contact entre le client et ses établissements', function (): void {
    $actor = clientActivityActor();
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Entreprise Contact Déplacé', 'siren' => '123456782']);
    $firstEstablishment = ClientEstablishment::factory()->for($client)->create(['name' => 'Établissement A']);
    $secondEstablishment = ClientEstablishment::factory()->for($client)->create(['name' => 'Établissement B']);
    $contact = ClientContact::factory()->for($client)->create([
        'title' => 'M.',
        'first_name' => 'Jean',
        'last_name' => 'Dupont',
        'job_title' => 'Acheteur',
        'is_primary' => false,
    ]);

    $data = [
        'title' => 'M.',
        'first_name' => 'Jean',
        'last_name' => 'Dupont',
        'job_title' => 'Acheteur',
        'is_primary' => false,
    ];

    app(UpdateClientContact::class)->handle($actor, $client, $contact->getKey(), [
        ...$data,
        'client_establishment_id' => $firstEstablishment->id,
    ]);

    app(UpdateClientContact::class)->handle($actor, $client, $contact->getKey(), [
        ...$data,
        'client_establishment_id' => $secondEstablishment->id,
    ]);

    $logs = ClientActivityLog::query()->orderBy('id')->get();

    expect($logs)->toHaveCount(2)
        ->and($logs[0]->context['changed_fields'])->toBe([])
        ->and($logs[0]->context['attachment_changed'])->toBeTrue()
        ->and($logs[0]->context['previous_client_establishment_id'])->toBeNull()
        ->and($logs[0]->context['client_establishment_id'])->toBe($firstEstablishment->id)
        ->and($logs[1]->context['changed_fields'])->toBe([])
        ->and($logs[1]->context['attachment_changed'])->toBeTrue()
        ->and($logs[1]->context['previous_client_establishment_id'])->toBe($firstEstablishment->id)
        ->and($logs[1]->context['client_establishment_id'])->toBe($secondEstablishment->id)
        ->and($contact->fresh()->client_id)->toBeNull()
        ->and($contact->fresh()->client_establishment_id)->toBe($secondEstablishment->id);
});

it('journalise le déplacement d’une adresse entre le client et ses établissements', function (): void {
    $actor = clientActivityActor();
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Entreprise Adresse Déplacée', 'siren' => '123456782']);
    $firstEstablishment = ClientEstablishment::factory()->for($client)->create(['name' => 'Établissement A']);
    $secondEstablishment = ClientEstablishment::factory()->for($client)->create(['name' => 'Établissement B']);
    $type = ClientAddressType::factory()->create(['code' => 'FACTURATION', 'name' => 'Facturation']);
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
    $assignment = $address->typeAssignments()->create([
        'client_address_type_id' => $type->id,
        'is_primary' => false,
    ]);

    $data = [
        'label' => 'Siège',
        'line_1' => '1 rue de la Paix',
        'postal_code' => '75001',
        'city' => 'Paris',
        'region' => 'Île-de-France',
        'country_code' => 'FR',
        'country' => 'France',
        'types' => [
            ['id' => $assignment->id, 'client_address_type_id' => $type->id, 'is_primary' => false],
        ],
    ];

    app(UpdateClientAddress::class)->handle($actor, $client, $address->getKey(), [
        ...$data,
        'client_establishment_id' => $firstEstablishment->id,
    ]);

    app(UpdateClientAddress::class)->handle($actor, $client, $address->getKey(), [
        ...$data,
        'client_establishment_id' => $secondEstablishment->id,
    ]);

    $logs = ClientActivityLog::query()->orderBy('id')->get();

    expect($logs)->toHaveCount(2)
        ->and($logs[0]->context['changed_fields'])->toBe([])
        ->and($logs[0]->context['attachment_changed'])->toBeTrue()
        ->and($logs[0]->context['previous_client_establishment_id'])->toBeNull()
        ->and($logs[0]->context['client_establishment_id'])->toBe($firstEstablishment->id)
        ->and($logs[0]->context)->not->toHaveKey('address_types_changed')
        ->and($logs[1]->context['changed_fields'])->toBe([])
        ->and($logs[1]->context['attachment_changed'])->toBeTrue()
        ->and($logs[1]->context['previous_client_establishment_id'])->toBe($firstEstablishment->id)
        ->and($logs[1]->context['client_establishment_id'])->toBe($secondEstablishment->id)
        ->and($address->fresh()->client_id)->toBeNull()
        ->and($address->fresh()->client_establishment_id)->toBe($secondEstablishment->id);
});

it('journalise le remplacement d’un type d’adresse sans autre modification', function (): void {
    $actor = clientActivityActor();
    $client = Client::factory()->create();
    $billing = ClientAddressType::factory()->create(['code' => 'FACTURATION', 'name' => 'Facturation']);
    $delivery = ClientAddressType::factory()->create(['code' => 'LIVRAISON', 'name' => 'Livraison']);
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
    $address->typeAssignments()->create([
        'client_address_type_id' => $billing->id,
        'is_primary' => false,
    ]);

    app(UpdateClientAddress::class)->handle($actor, $client, $address->getKey(), [
        'label' => 'Siège',
        'line_1' => '1 rue de la Paix',
        'postal_code' => '75001',
        'city' => 'Paris',
        'region' => 'Île-de-France',
        'country_code' => 'FR',
        'country' => 'France',
        'types' => [
            ['client_address_type_id' => $delivery->id, 'is_primary' => false],
        ],
    ]);

    $log = ClientActivityLog::query()->sole();
    $fresh = $address->fresh();

    expect($log->action)->toBe(ClientActivityRecorder::ACTION_ADDRESS_UPDATED)
        ->and($log->context['changed_fields'])->toBe([])
        ->and($log->context['address_types_changed'])->toBeTrue()
        ->and($log->context['previous_address_types'])->toBe([
            ['id' => $billing->id, 'code' => 'FACTURATION', 'name' => 'Facturation', 'is_primary' => false],
        ])
        ->and($log->context['address_types'])->toBe([
            ['id' => $delivery->id, 'code' => 'LIVRAISON', 'name' => 'Livraison', 'is_primary' => false],
        ])
        ->and(array_keys($log->context['address_types'][0]))->toBe(['id', 'code', 'name', 'is_primary'])
        ->and($fresh->typeAssignments)->toHaveCount(1)
        ->and($fresh->typeAssignments->first()->client_address_type_id)->toBe($delivery->id)
        ->and(json_encode($log->context))->not->toContain('"pivot"')
        ->and(json_encode($log->context))->not->toContain('"created_at"')
        ->and(json_encode($log->context))->not->toContain('"updated_at"');
});

it('enregistre l’auteur serveur pour les créations et modifications de contacts et d’adresses', function (): void {
    $actor = clientActivityActor();
    $forgedActor = User::factory()->create();
    $client = Client::factory()->create();
    $forgedPayload = [
        'actor_user_id' => $forgedActor->id,
        'actor' => $forgedActor->id,
    ];

    $contact = app(CreateClientContact::class)->handle($actor, $client, [
        ...$forgedPayload,
        'first_name' => 'Camille',
        'last_name' => 'Martin',
    ]);

    $address = app(CreateClientAddress::class)->handle($actor, $client, [
        ...$forgedPayload,
        'line_1' => '1 rue de la Paix',
        'postal_code' => '75001',
        'city' => 'Paris',
    ]);

    app(UpdateClientContact::class)->handle($actor, $client, $contact->getKey(), [
        ...$forgedPayload,
        'first_name' => 'Camille',
        'last_name' => 'Durand',
    ]);

    app(UpdateClientAddress::class)->handle($actor, $client, $address->getKey(), [
        ...$forgedPayload,
        'line_1' => '2 rue de la Paix',
        'postal_code' => '75001',
        'city' => 'Paris',
    ]);

    $logs = ClientActivityLog::query()->orderBy('id')->get();

    expect($logs)->toHaveCount(4)
        ->and($logs->pluck('action')->all())->toBe([
            ClientActivityRecorder::ACTION_CONTACT_CREATED,
            ClientActivityRecorder::ACTION_ADDRESS_CREATED,
            ClientActivityRecorder::ACTION_CONTACT_UPDATED,
            ClientActivityRecorder::ACTION_ADDRESS_UPDATED,
        ])
        ->and($logs->every(
            static fn (ClientActivityLog $log): bool => (int) $log->actor_user_id === $actor->getKey(),
        ))->toBeTrue()
        ->and($logs->contains(
            static fn (ClientActivityLog $log): bool => (int) $log->actor_user_id === $forgedActor->getKey(),
        ))->toBeFalse()
        ->and($logs->contains(
            static fn (ClientActivityLog $log): bool => array_key_exists('actor_user_id', $log->context)
                || array_key_exists('actor', $log->context),
        ))->toBeFalse();
});

it('annule la modification du client si l’écriture de l’activité échoue', function (): void {
    $actor = clientActivityActor();
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Raison conservée']);

    expectClientActivityLogWriteFailure(
        fn () => app(UpdateClient::class)->handle($actor, $client, [
            'type' => 'company',
            'legal_name' => 'Raison modifiée',
        ]),
    );

    expect(ClientActivityLog::query()->count())->toBe(0)
        ->and($client->fresh()->companyDetails?->legal_name)->toBe('Raison conservée');
});

it('annule la création de l’établissement si l’écriture de l’activité échoue', function (): void {
    $actor = clientActivityActor();
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Entreprise Établissement', 'siren' => '123456782']);

    expectClientActivityLogWriteFailure(
        fn () => app(CreateClientEstablishment::class)->handle($actor, $client, [
            'name' => 'Établissement annulé',
            'siret' => '12345678200002',
            'is_head_office' => false,
        ]),
    );

    expect(ClientEstablishment::query()->where('client_id', $client->getKey())->count())->toBe(0)
        ->and(ClientActivityLog::query()->count())->toBe(0);
});

it('annule la modification de l’établissement si l’écriture de l’activité échoue', function (): void {
    $actor = clientActivityActor();
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Entreprise Établissement', 'siren' => '123456782']);
    $establishment = ClientEstablishment::factory()->for($client)->create([
        'name' => 'Nom conservé',
        'siret' => '12345678200002',
        'is_head_office' => false,
    ]);

    expectClientActivityLogWriteFailure(
        fn () => app(UpdateClientEstablishment::class)->handle($actor, $client, $establishment->getKey(), [
            'name' => 'Nom annulé',
            'siret' => '12345678200002',
            'is_head_office' => true,
        ]),
    );

    $fresh = $establishment->fresh();

    expect(ClientActivityLog::query()->count())->toBe(0)
        ->and($fresh->name)->toBe('Nom conservé')
        ->and($fresh->siret)->toBe('12345678200002')
        ->and($fresh->is_head_office)->toBeFalse();
});

it('annule la création du contact si l’écriture de l’activité échoue', function (): void {
    $actor = clientActivityActor();
    $client = Client::factory()->create();

    expectClientActivityLogWriteFailure(
        fn () => app(CreateClientContact::class)->handle($actor, $client, [
            'first_name' => 'Camille',
            'last_name' => 'Contact annulé',
            'methods' => [
                ['channel' => 'email', 'type' => 'professional', 'value' => 'annule@example.test', 'is_primary' => false],
            ],
        ]),
    );

    expect(ClientContact::query()->count())->toBe(0)
        ->and(ClientContactMethod::query()->count())->toBe(0)
        ->and(ClientActivityLog::query()->count())->toBe(0);
});

it('annule la modification du contact si l’écriture de l’activité échoue', function (): void {
    $actor = clientActivityActor();
    $client = Client::factory()->create();
    $contact = ClientContact::factory()->for($client)->create([
        'first_name' => 'Jean',
        'last_name' => 'Nom conservé',
    ]);
    $method = ClientContactMethod::factory()->for($contact, 'contact')->create([
        'channel' => 'email',
        'type' => 'professional',
        'value' => 'ancien@example.test',
        'is_primary' => false,
    ]);

    expectClientActivityLogWriteFailure(
        fn () => app(UpdateClientContact::class)->handle($actor, $client, $contact->getKey(), [
            'first_name' => 'Jean',
            'last_name' => 'Nom annulé',
            'methods' => [
                ['id' => $method->id, 'channel' => 'email', 'type' => 'professional', 'value' => 'nouveau@example.test', 'is_primary' => false],
            ],
        ]),
    );

    expect(ClientActivityLog::query()->count())->toBe(0)
        ->and($contact->fresh()->last_name)->toBe('Nom conservé')
        ->and($method->fresh()->value)->toBe('ancien@example.test');
});

it('annule la création de l’adresse si l’écriture de l’activité échoue', function (): void {
    $actor = clientActivityActor();
    $client = Client::factory()->create();
    $type = ClientAddressType::factory()->create(['code' => 'FACTURATION', 'name' => 'Facturation']);

    expectClientActivityLogWriteFailure(
        fn () => app(CreateClientAddress::class)->handle($actor, $client, [
            'line_1' => 'Adresse annulée',
            'postal_code' => '75001',
            'city' => 'Paris',
            'country_code' => 'FR',
            'types' => [
                ['client_address_type_id' => $type->id, 'is_primary' => false],
            ],
        ]),
    );

    expect(ClientAddress::query()->count())->toBe(0)
        ->and(ClientAddressTypeAssignment::query()->count())->toBe(0)
        ->and(ClientActivityLog::query()->count())->toBe(0);
});

it('annule la modification de l’adresse si l’écriture de l’activité échoue', function (): void {
    $actor = clientActivityActor();
    $client = Client::factory()->create();
    $type = ClientAddressType::factory()->create(['code' => 'FACTURATION', 'name' => 'Facturation']);
    $address = ClientAddress::factory()->create([
        'client_id' => $client->getKey(),
        'line_1' => 'Ligne conservée',
        'postal_code' => '75001',
        'city' => 'Paris',
        'country_code' => 'FR',
        'country' => 'France',
    ]);
    $assignment = $address->typeAssignments()->create([
        'client_address_type_id' => $type->id,
        'is_primary' => false,
    ]);

    expectClientActivityLogWriteFailure(
        fn () => app(UpdateClientAddress::class)->handle($actor, $client, $address->getKey(), [
            'line_1' => 'Ligne annulée',
            'postal_code' => '75002',
            'city' => 'Paris',
            'country_code' => 'FR',
            'country' => 'France',
            'types' => [
                ['id' => $assignment->id, 'client_address_type_id' => $type->id, 'is_primary' => false],
            ],
        ]),
    );

    $fresh = $address->fresh();

    expect(ClientActivityLog::query()->count())->toBe(0)
        ->and($fresh->line_1)->toBe('Ligne conservée')
        ->and($fresh->postal_code)->toBe('75001')
        ->and($fresh->typeAssignments)->toHaveCount(1)
        ->and($fresh->typeAssignments->first()->id)->toBe($assignment->id);
});

it('annule le client et ses détails lorsqu’une écriture métier ultérieure échoue', function (): void {
    $actor = clientActivityActor();

    expect(fn () => clientActivityCreateClient($actor, [
        'siren' => '123456789',
    ]))->toThrow(ValidationException::class);

    expect(Client::query()->count())->toBe(0)
        ->and(ClientCompanyDetail::query()->count())->toBe(0)
        ->and(ClientActivityLog::query()->count())->toBe(0);
});

it('annule la création du client si l’écriture de l’activité échoue', function (): void {
    $actor = clientActivityActor();

    expectClientActivityLogWriteFailure(
        fn () => clientActivityCreateClient($actor),
    );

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
