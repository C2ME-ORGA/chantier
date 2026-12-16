<?php

use App\Domains\Clients\Actions\AddClientNote;
use App\Domains\Clients\Actions\CreateClientInteraction;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientInteraction;
use App\Domains\Clients\Services\ClientActivityTimelineReader;
use App\Domains\Documents\Actions\StoreDocument;
use App\Domains\Documents\Actions\StoreDocumentVersion;
use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentCategory;
use App\Domains\Documents\Models\DocumentVersion;
use App\Filament\Pages\ViewClientPage;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Domains\Documents\Support\RootTransactionDatabaseManager;
use Tests\Feature\Domains\Documents\Support\StoreDocumentFixture;

beforeEach(function (): void {
    Storage::fake('documents');
    $this->seed(RbacCatalogSeeder::class);
});

afterEach(function (): void {
    Carbon::setTestNow();
    Storage::fake('documents');
});

function clientDocumentTimelineDirector(): User
{
    $actor = User::factory()->create();
    $actor->assignRole('DIR');
    $actor->saveAppAuthenticationSecret('test-totp-secret');

    return $actor;
}

function clientDocumentTimelineViewer(string ...$permissions): User
{
    $user = User::factory()->create();
    $user->givePermissionTo(array_merge(['identity.admin_panel.access'], array_values($permissions)));
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function clientDocumentTimelineDocument(
    User $actor,
    Client $client,
    string $fileName = 'initial.pdf',
    string $title = 'Contrat de travaux',
): Document {
    $category = DocumentCategory::query()->firstOrCreate(
        ['code' => 'contrat'],
        [
            'name' => 'Contrat',
            'description' => null,
            'is_active' => true,
            'sort_order' => 0,
        ],
    );

    return RootTransactionDatabaseManager::withRootTransaction(
        fn (): Document => app(StoreDocument::class)->handle(
            $actor,
            (int) $client->getKey(),
            StoreDocumentFixture::pdfUpload($fileName),
            [
                'title' => $title,
                'category_id' => $category->getKey(),
                'description' => null,
                'issued_at' => null,
            ],
        ),
    );
}

function clientDocumentTimelineVersion(
    User $actor,
    Document $document,
    string $fileName = 'version-2.pdf',
): DocumentVersion {
    return RootTransactionDatabaseManager::withRootTransaction(
        fn (): DocumentVersion => app(StoreDocumentVersion::class)->handle(
            $actor,
            $document,
            StoreDocumentFixture::pdfUpload($fileName),
        ),
    );
}

it('affiche les événements documentaires avec documents.documents.view', function (): void {
    $actor = clientDocumentTimelineDirector();
    $client = Client::factory()->create();

    $document = clientDocumentTimelineDocument($actor, $client);
    $version = clientDocumentTimelineVersion($actor, $document);

    $viewer = clientDocumentTimelineViewer(
        'clients.clients.view',
        'documents.documents.view',
        'documents.versions.view',
    );

    Livewire::actingAs($viewer)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->assertSee('Document')
        ->assertSee('Document ajouté')
        ->assertSee('Nouvelle version ajoutée')
        ->assertSee('Contrat de travaux')
        ->assertSee('initial.pdf')
        ->assertSee('version-2.pdf')
        ->assertSee('Version 2')
        ->assertSee($actor->name)
        ->assertDontSee('client_document.created')
        ->assertDontSee('client_document.version_added')
        ->assertDontSee($version->storage_path)
        ->assertDontSee($version->storage_name)
        ->assertDontSee($version->storage_operation_id);
});

it('affiche le snapshot du nom de catégorie issu du journal même après renommage', function (): void {
    $actor = clientDocumentTimelineDirector();
    $client = Client::factory()->create();
    $category = DocumentCategory::factory()->create([
        'code' => 'suivi_de_chantier',
        'name' => 'Suivi de chantier',
    ]);

    $document = RootTransactionDatabaseManager::withRootTransaction(
        fn (): Document => app(StoreDocument::class)->handle(
            $actor,
            (int) $client->getKey(),
            StoreDocumentFixture::pdfUpload('suivi.pdf'),
            [
                'title' => 'Compte rendu de chantier',
                'category_id' => $category->id,
                'description' => null,
                'issued_at' => null,
            ],
        ),
    );

    $category->update(['name' => 'Suivi renommé']);

    $viewer = clientDocumentTimelineViewer(
        'clients.clients.view',
        'documents.documents.view',
    );

    Livewire::actingAs($viewer)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->assertSee('Compte rendu de chantier')
        ->assertSee('Suivi de chantier')
        ->assertDontSee('Suivi renommé');

    expect($document->fresh()->category?->name)->toBe('Suivi renommé');
});

it('affiche les anciens événements documentaires stockés avec l’ancien champ document_type', function (): void {
    $actor = clientDocumentTimelineDirector();
    $viewer = clientDocumentTimelineViewer(
        'clients.clients.view',
        'documents.documents.view',
    );
    $client = Client::factory()->create();

    ClientActivityLog::create([
        'subject_type' => $client->getMorphClass(),
        'subject_id' => $client->getKey(),
        'action' => 'client_document.created',
        'actor_user_id' => $actor->getKey(),
        'occurred_at' => '2026-01-10 09:00:00',
        'context' => [
            'document_title' => 'Ancien contrat',
            'document_type' => 'contrat',
            'file_name' => 'ancien.pdf',
        ],
    ]);

    Livewire::actingAs($viewer)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->assertSee('Document ajouté')
        ->assertSee('Ancien contrat')
        ->assertSee('Contrat')
        ->assertSee('ancien.pdf');
});

it('masque les événements documentaires sans documents.documents.view', function (): void {
    $actor = clientDocumentTimelineDirector();
    $client = Client::factory()->create();

    $document = clientDocumentTimelineDocument($actor, $client);
    clientDocumentTimelineVersion($actor, $document);

    $viewer = clientDocumentTimelineViewer('clients.clients.view');

    Livewire::actingAs($viewer)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->assertDontSee('Document ajouté')
        ->assertDontSee('Nouvelle version ajoutée')
        ->assertDontSee('Contrat de travaux')
        ->assertDontSee('initial.pdf')
        ->assertDontSee('version-2.pdf');
});

it('masque les versions documentaires sans documents.versions.view', function (): void {
    $actor = clientDocumentTimelineDirector();
    $client = Client::factory()->create();

    $document = clientDocumentTimelineDocument($actor, $client);
    clientDocumentTimelineVersion($actor, $document);

    $viewer = clientDocumentTimelineViewer(
        'clients.clients.view',
        'documents.documents.view',
    );

    Livewire::actingAs($viewer)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->assertSee('Document ajouté')
        ->assertSee('initial.pdf')
        ->assertDontSee('Nouvelle version ajoutée')
        ->assertDontSee('version-2.pdf')
        ->assertDontSee('Version 2');
});

it('conserve l’historique documentaire d’un client archivé pour un utilisateur autorisé', function (): void {
    $actor = clientDocumentTimelineDirector();
    $client = Client::factory()->create();

    $document = clientDocumentTimelineDocument($actor, $client);
    clientDocumentTimelineVersion($actor, $document);
    $client->archive();

    $viewer = clientDocumentTimelineViewer(
        'clients.clients.view',
        'clients.archives.view',
        'documents.documents.view',
        'documents.versions.view',
    );

    Livewire::actingAs($viewer)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->assertSee('Document ajouté')
        ->assertSee('Nouvelle version ajoutée')
        ->assertSee('Contrat de travaux')
        ->assertSee('version-2.pdf');
});

it('trie les événements documentaires avec les notes, interactions et événements existants', function (): void {
    $actor = clientDocumentTimelineDirector();
    $client = Client::factory()->create();

    Carbon::setTestNow('2026-01-10 09:00:00');
    $document = clientDocumentTimelineDocument($actor, $client);

    $interaction = app(CreateClientInteraction::class)->handle($actor, $client, [
        'category' => ClientInteraction::CATEGORY_CALL,
        'title' => 'Appel de suivi',
        'description' => null,
        'occurred_at' => '2026-01-12 09:00:00',
    ]);

    $note = app(AddClientNote::class)->handle($actor, $client, [
        'content' => 'Note intermédiaire.',
        'noted_at' => '2026-01-15 09:00:00',
    ]);

    $log = ClientActivityLog::create([
        'subject_type' => $client->getMorphClass(),
        'subject_id' => $client->getKey(),
        'action' => 'client.updated',
        'actor_user_id' => $actor->getKey(),
        'occurred_at' => '2026-01-17 09:00:00',
        'context' => [],
    ]);

    Carbon::setTestNow('2026-01-20 09:00:00');
    $version = clientDocumentTimelineVersion($actor, $document, 'version-tardive.pdf');
    Carbon::setTestNow();

    $entries = collect(app(ClientActivityTimelineReader::class)
        ->read($actor, $client, perPage: 100)
        ->items());

    expect($entries)->toHaveCount(5)
        ->and($entries[0]->log?->action)->toBe('client_document.version_added')
        ->and($entries[0]->occurredAt()->format('Y-m-d H:i'))->toBe('2026-01-20 09:00')
        ->and($entries[1]->log?->is($log))->toBeTrue()
        ->and($entries[2]->note?->is($note))->toBeTrue()
        ->and($entries[3]->interaction?->is($interaction))->toBeTrue()
        ->and($entries[4]->log?->action)->toBe('client_document.created')
        ->and($entries[4]->occurredAt()->format('Y-m-d H:i'))->toBe('2026-01-10 09:00')
        ->and($version->version_number)->toBe(2);
});
