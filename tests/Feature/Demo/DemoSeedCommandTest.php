<?php

use App\Domains\Clients\Actions\ArchiveClient;
use App\Domains\Clients\Actions\CreateClient;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientAddressType;
use App\Domains\Clients\Models\ClientCommercialCondition;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientContactFunction;
use App\Domains\Clients\Models\ClientContactFunctionAssignment;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Domains\Clients\Models\ClientNote;
use App\Domains\Clients\Services\ClientActivityTimelineReader;
use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentVersion;
use App\Domains\Identity\Catalog\PermissionCatalog;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\ClientsDemoSeeder;
use Database\Seeders\DemoDataSeeder;
use Database\Seeders\DocumentsDemoSeeder;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Domains\Documents\Support\RootTransactionDatabaseManager;

function demoSeedAdmin(string $email = 'admin@test.com'): User
{
    $user = User::factory()->create([
        'name' => 'Administrateur',
        'email' => $email,
    ]);

    $user->assignRole('DIR');

    return $user;
}

function demoSeedCompanyClient(string $legalName): Client
{
    return Client::query()
        ->whereHas('companyDetails', fn ($query) => $query->where('legal_name', $legalName))
        ->firstOrFail();
}

function demoSeedIndividualClient(string $lastName): Client
{
    return Client::query()
        ->whereHas('individualDetails', fn ($query) => $query->where('last_name', $lastName))
        ->firstOrFail();
}

/**
 * @return array<string, int>
 */
function demoSeedCounts(): array
{
    return [
        'clients' => Client::withArchived()->count(),
        'establishments' => ClientEstablishment::withArchived()->count(),
        'contacts' => ClientContact::withArchived()->count(),
        'addresses' => ClientAddress::withArchived()->count(),
        'notes' => ClientNote::query()->count(),
        'conditions' => ClientCommercialCondition::query()->count(),
        'address_types' => ClientAddressType::withArchived()->count(),
        'contact_functions' => ClientContactFunction::query()->count(),
        'function_assignments' => ClientContactFunctionAssignment::query()->count(),
        'registry' => DB::table('demo_seed_records')->count(),
    ];
}

it('refuse la commande en production avant toute écriture', function (): void {
    $originalEnvironment = app()->environment();
    app()->detectEnvironment(fn (): string => 'production');

    try {
        $this->artisan('demo:seed')
            ->expectsOutputToContain('production')
            ->assertFailed();
    } finally {
        app()->detectEnvironment(fn (): string => $originalEnvironment);
    }

    expect(Client::withArchived()->count())->toBe(0)
        ->and(Document::query()->count())->toBe(0)
        ->and(DB::table('demo_seed_records')->count())->toBe(0);
});

it('échoue si le RBAC n’est pas initialisé', function (): void {
    $this->artisan('demo:seed')
        ->expectsOutputToContain('DIR')
        ->assertFailed();

    expect(Client::withArchived()->count())->toBe(0);
});

it('échoue si aucun acteur DIR n’est disponible', function (): void {
    $this->seed(RbacCatalogSeeder::class);

    $this->artisan('demo:seed')
        ->expectsOutputToContain('Aucun utilisateur avec le rôle DIR')
        ->assertFailed();

    expect(Client::withArchived()->count())->toBe(0);
});

it('échoue si l’acteur ne possède pas les permissions nécessaires', function (): void {
    $this->seed(RbacCatalogSeeder::class);
    User::factory()->create(['email' => 'lecteur@test.com']);

    $this->artisan('demo:seed', ['--actor' => 'lecteur@test.com'])
        ->expectsOutputToContain('ne possède pas les permissions')
        ->assertFailed();

    expect(Client::withArchived()->count())->toBe(0);
});

it('échoue si une permission requise est retirée à l’acteur', function (): void {
    $this->seed(RbacCatalogSeeder::class);
    demoSeedAdmin();

    $role = Role::findByName('DIR', 'web');
    $role->revokePermissionTo('clients.contacts.archive');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $this->artisan('demo:seed', ['--skip-documents' => true])
        ->expectsOutputToContain('ne possède pas les permissions')
        ->assertFailed();

    expect(Client::withArchived()->count())->toBe(0);
});

it('crée le jeu de données clients riche sans documents', function (): void {
    Storage::fake('documents');
    $this->seed(RbacCatalogSeeder::class);
    $admin = demoSeedAdmin();
    $adminBefore = $admin->fresh()?->toArray();
    $originalNow = Carbon::getTestNow();

    $this->artisan('demo:seed', ['--skip-documents' => true])
        ->expectsOutputToContain('Jeu de démonstration créé')
        ->assertSuccessful();

    expect(demoSeedCounts())->toMatchArray([
        'clients' => 10,
        'establishments' => 11,
        'contacts' => 18,
        'addresses' => 16,
        'notes' => 11,
        'conditions' => 7,
        'address_types' => 4,
        'contact_functions' => 5,
        'function_assignments' => 18,
    ]);

    expect(Document::query()->count())->toBe(0)
        ->and(Storage::disk('documents')->allFiles())->toBe([]);

    $batir = demoSeedCompanyClient('[DÉMO] Bâtir Ouest Construction');
    $camille = demoSeedIndividualClient('Dupont (DÉMO)');
    $atelier = demoSeedCompanyClient('[DÉMO] Atelier du Marais');
    $ancienne = Client::withArchived()
        ->whereHas('companyDetails', fn ($query) => $query->where('legal_name', '[DÉMO] Ancienne Structure Vendéenne'))
        ->firstOrFail();

    $batirEstablishmentIds = ClientEstablishment::withArchived()
        ->where('client_id', $batir->getKey())
        ->pluck('id');
    $batirContacts = ClientContact::query()
        ->where(function ($query) use ($batir, $batirEstablishmentIds): void {
            $query->where('client_id', $batir->getKey())
                ->orWhereIn('client_establishment_id', $batirEstablishmentIds);
        })
        ->count();
    $batirAddresses = ClientAddress::query()
        ->where(function ($query) use ($batir, $batirEstablishmentIds): void {
            $query->where('client_id', $batir->getKey())
                ->orWhereIn('client_establishment_id', $batirEstablishmentIds);
        })
        ->count();

    expect($batir->type)->toBe('company')
        ->and($camille->type)->toBe('individual')
        ->and($atelier->establishments()->count())->toBe(0)
        ->and($atelier->contacts()->count())->toBe(1)
        ->and($atelier->addresses()->count())->toBe(1)
        ->and($batir->establishments()->count())->toBe(2)
        ->and($batirContacts)->toBe(3)
        ->and($batirAddresses)->toBe(3)
        ->and($batir->notes()->count())->toBe(2)
        ->and($batir->commercialConditions()->count())->toBe(1)
        ->and($ancienne->archived_at)->not->toBeNull();

    $oldAgency = ClientEstablishment::withArchived()
        ->where('client_id', $batir->getKey())
        ->where('name', 'Ancienne agence de Vannes')
        ->firstOrFail();
    $oldContact = ClientContact::withArchived()
        ->where('client_establishment_id', $oldAgency->getKey())
        ->where('last_name', 'Vasseur')
        ->firstOrFail();
    $oldAddress = ClientAddress::withArchived()
        ->where('client_establishment_id', $oldAgency->getKey())
        ->where('line_1', '3 place des Anciens Ateliers')
        ->firstOrFail();

    expect($oldAgency->archived_at)->not->toBeNull()
        ->and($oldContact->archived_at)->not->toBeNull()
        ->and($oldAddress->archived_at)->not->toBeNull();

    $timelineViewer = User::factory()->create();
    $timelineViewer->givePermissionTo([
        'clients.clients.view',
        'clients.contacts.view',
    ]);
    $entries = collect(app(ClientActivityTimelineReader::class)
        ->read($timelineViewer, $batir, perPage: 100)
        ->items());
    $timelineViewer->delete();
    $notes = $entries->filter(fn ($entry): bool => $entry->note !== null);

    expect($entries->first()?->note?->noted_at?->format('Y-m-d H:i'))->toBe('2026-04-07 15:45')
        ->and($notes)->toHaveCount(2)
        ->and($notes->first()->note?->user?->is($admin))->toBeTrue();

    $creationLog = ClientActivityLog::query()
        ->where('subject_type', $batir->getMorphClass())
        ->where('subject_id', $batir->getKey())
        ->where('action', 'client.created')
        ->first();

    expect($batir->created_at?->format('Y-m-d H:i'))->toBe('2025-09-15 09:00')
        ->and($creationLog)->not->toBeNull()
        ->and($creationLog->occurred_at?->format('Y-m-d H:i'))->toBe('2025-09-15 09:00')
        ->and(Carbon::getTestNow())->toBe($originalNow);

    $condition = $batir->commercialConditions()->first();

    expect($condition)->not->toBeNull()
        ->and($condition->payment_term_days)->toBe(30)
        ->and($condition->payment_due_rule)->toBe('invoice_date')
        ->and($condition->billingAddress?->city)->toBe('Nantes');

    expect(Schema::hasTable('projects'))->toBeFalse()
        ->and(Schema::hasTable('chantiers'))->toBeFalse()
        ->and(Schema::hasTable('purchase_orders'))->toBeFalse()
        ->and(Schema::hasTable('articles'))->toBeFalse()
        ->and(Schema::hasTable('vehicles'))->toBeFalse();

    expect($admin->fresh()?->toArray())->toBe($adminBefore)
        ->and(User::query()->count())->toBe(1)
        ->and(Role::query()->count())->toBe(8)
        ->and(Permission::query()->count())->toBe(count(PermissionCatalog::all()));
});

it('crée les documents et versions via les Actions sans doublon physique', function (): void {
    Storage::fake('documents');
    $this->seed(RbacCatalogSeeder::class);
    $admin = demoSeedAdmin();
    $clients = app(ClientsDemoSeeder::class)->runRich($admin)->clients();

    $firstReport = RootTransactionDatabaseManager::withRootTransaction(
        fn () => app(DocumentsDemoSeeder::class)->runFor($admin, $clients),
    );

    $firstFiles = Storage::disk('documents')->allFiles();
    sort($firstFiles);

    expect($firstReport->counts()['documents']['created'])->toBe(5)
        ->and($firstReport->counts()['document_versions']['created'])->toBe(6)
        ->and(Document::query()->count())->toBe(5)
        ->and(DocumentVersion::query()->count())->toBe(6)
        ->and($firstFiles)->toHaveCount(6);

    $contract = Document::query()
        ->where('title', '[DÉMO] Contrat de travaux — Bâtir Ouest')
        ->firstOrFail();
    $secondVersion = $contract->versions()->where('version_number', 2)->firstOrFail();

    expect($contract->created_at?->format('Y-m-d H:i'))->toBe('2026-03-05 10:00')
        ->and($contract->status)->toBe('draft')
        ->and($contract->versions()->orderBy('version_number')->pluck('version_number')->all())->toBe([1, 2])
        ->and($secondVersion->issued_at?->format('Y-m-d'))->toBe('2026-04-12')
        ->and(Document::query()->pluck('status')->unique()->all())->toBe(['draft']);

    foreach (DocumentVersion::query()->get() as $version) {
        expect(Storage::disk('documents')->exists($version->storage_path))->toBeTrue()
            ->and(Storage::disk('documents')->size($version->storage_path))->toBe($version->size_bytes);
    }

    $secondReport = RootTransactionDatabaseManager::withRootTransaction(
        fn () => app(DocumentsDemoSeeder::class)->runFor($admin, $clients),
    );

    $secondFiles = Storage::disk('documents')->allFiles();
    sort($secondFiles);

    expect($secondReport->counts()['documents']['created'])->toBe(0)
        ->and($secondReport->counts()['documents']['skipped'])->toBe(5)
        ->and($secondReport->counts()['document_versions']['created'])->toBe(0)
        ->and($secondReport->counts()['document_versions']['skipped'])->toBe(6)
        ->and(Document::query()->count())->toBe(5)
        ->and(DocumentVersion::query()->count())->toBe(6)
        ->and($secondFiles)->toBe($firstFiles);
});

it('est idempotent et préserve les données existantes et l’administrateur', function (): void {
    Storage::fake('documents');
    $this->seed(RbacCatalogSeeder::class);
    $admin = demoSeedAdmin();

    app(ClientsDemoSeeder::class)->run();

    $nonDemo = app(CreateClient::class)->handle($admin, [
        'type' => 'company',
        'legal_name' => 'Client Métier Existant',
        'legal_form' => 'SARL',
    ]);
    $nonDemoReference = $nonDemo->reference;
    $nonDemoDetailsBefore = $nonDemo->companyDetails()->firstOrFail()->toArray();

    $legacyBefore = Client::withArchived()
        ->where('reference', 'like', 'DEMO-CLIENT-%')
        ->orderBy('reference')
        ->get()
        ->map(fn (Client $client): array => [
            'reference' => $client->reference,
            'archived_at' => $client->archived_at?->format('Y-m-d H:i:s'),
            'updated_at' => $client->updated_at?->format('Y-m-d H:i:s'),
        ])
        ->all();
    $adminBefore = $admin->fresh()?->toArray();

    $this->artisan('demo:seed', ['--skip-documents' => true])
        ->expectsOutputToContain('Jeu de démonstration créé')
        ->assertSuccessful();

    $countsAfterFirstRun = demoSeedCounts();
    $registryCountAfterFirstRun = DB::table('demo_seed_records')->count();
    $batir = demoSeedCompanyClient('[DÉMO] Bâtir Ouest Construction');
    $batirUpdatedAt = $batir->updated_at?->format('Y-m-d H:i:s');

    $batir->companyDetails()->firstOrFail()->update([
        'legal_name' => '[DÉMO] Bâtir Ouest Construction — modifié',
    ]);

    $atelier = demoSeedCompanyClient('[DÉMO] Atelier du Marais');
    app(ArchiveClient::class)->handle($admin, $atelier);
    $atelierArchivedAt = $atelier->fresh()?->archived_at?->format('Y-m-d H:i:s');

    $this->artisan('demo:seed', ['--skip-documents' => true])
        ->expectsOutputToContain('Aucune donnée créée')
        ->assertSuccessful();

    expect(demoSeedCounts())->toBe($countsAfterFirstRun)
        ->and(DB::table('demo_seed_records')->count())->toBe($registryCountAfterFirstRun)
        ->and($batir->fresh()?->companyDetails?->legal_name)->toBe('[DÉMO] Bâtir Ouest Construction — modifié')
        ->and($batir->fresh()?->updated_at?->format('Y-m-d H:i:s'))->toBe($batirUpdatedAt)
        ->and(Client::withArchived()->find($atelier->getKey())?->archived_at?->format('Y-m-d H:i:s'))->toBe($atelierArchivedAt)
        ->and(Storage::disk('documents')->allFiles())->toBe([]);

    $nonDemoAfter = Client::query()->whereKey($nonDemo->getKey())->firstOrFail();

    expect($nonDemoAfter->reference)->toBe($nonDemoReference)
        ->and($nonDemoAfter->companyDetails?->toArray())->toBe($nonDemoDetailsBefore);

    $legacyAfter = Client::withArchived()
        ->where('reference', 'like', 'DEMO-CLIENT-%')
        ->orderBy('reference')
        ->get()
        ->map(fn (Client $client): array => [
            'reference' => $client->reference,
            'archived_at' => $client->archived_at?->format('Y-m-d H:i:s'),
            'updated_at' => $client->updated_at?->format('Y-m-d H:i:s'),
        ])
        ->all();

    expect($legacyAfter)->toBe($legacyBefore)
        ->and($admin->fresh()?->toArray())->toBe($adminBefore)
        ->and(User::query()->count())->toBe(1)
        ->and(Role::query()->count())->toBe(8)
        ->and(Permission::query()->count())->toBe(count(PermissionCatalog::all()));
});

it('protège aussi les seeders spécialisés contre la production', function (): void {
    $this->seed(RbacCatalogSeeder::class);
    $admin = demoSeedAdmin();
    $originalEnvironment = app()->environment();
    app()->detectEnvironment(fn (): string => 'production');

    try {
        expect(fn () => app(ClientsDemoSeeder::class)->runRich($admin))->toThrow(LogicException::class);
        expect(fn () => app(DocumentsDemoSeeder::class)->runFor($admin, []))->toThrow(LogicException::class);
        expect(fn () => app(DemoDataSeeder::class)->run())->toThrow(LogicException::class);
    } finally {
        app()->detectEnvironment(fn (): string => $originalEnvironment);
    }

    expect(Client::withArchived()->count())->toBe(0);
});
