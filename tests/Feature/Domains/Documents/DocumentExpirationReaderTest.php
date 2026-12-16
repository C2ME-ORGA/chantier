<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Documents\Data\DocumentExpirationFilter;
use App\Domains\Documents\Data\DocumentExpirationState;
use App\Domains\Documents\Data\DocumentListCriteria;
use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentVersion;
use App\Domains\Documents\Services\DocumentDetailReader;
use App\Domains\Documents\Services\DocumentListReader;
use App\Domains\Documents\Services\DocumentVersionHistoryReader;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-16 10:00:00', 'UTC'));
    $this->seed(RbacCatalogSeeder::class);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function chan102ExpirationReaderActor(): User
{
    $actor = User::factory()->create();
    $actor->assignRole('DIR');

    return $actor;
}

function chan102ExpirationDocument(string $title): Document
{
    return Document::factory()->forClient(Client::factory()->create()->id)->create([
        'title' => $title,
        'status' => 'active',
        'type' => 'contrat',
    ]);
}

function chan102ExpirationVersion(Document $document, int $number, ?string $expiresAt, ?string $issuedAt = null): DocumentVersion
{
    return DocumentVersion::factory()->forDocument($document)->create([
        'version_number' => $number,
        'issued_at' => $issuedAt,
        'expires_at' => $expiresAt,
    ]);
}

it('expose la date et l état de la version au numéro le plus élevé dans le détail', function (): void {
    $actor = chan102ExpirationReaderActor();
    $document = chan102ExpirationDocument('Dossier');
    chan102ExpirationVersion($document, 1, '2026-01-01');
    chan102ExpirationVersion($document, 3, '2027-01-15', '2026-12-01');
    chan102ExpirationVersion($document, 2, '2028-01-01');

    $detail = app(DocumentDetailReader::class)->read($actor, $document->id);

    expect($detail?->latestVersion?->versionNumber)->toBe(3)
        ->and($detail?->latestVersion?->issuedAt?->toDateString())->toBe('2026-12-01')
        ->and($detail?->latestVersion?->expiresAt?->toDateString())->toBe('2027-01-15')
        ->and($detail?->latestVersion?->expirationState)->toBe(DocumentExpirationState::DueSoon)
        ->and(get_object_vars($detail->latestVersion))->not->toHaveKey('storage_path');
});

it('retourne les dates et états propres à chaque version dans l historique', function (): void {
    $actor = chan102ExpirationReaderActor();
    $document = chan102ExpirationDocument('Historique');
    chan102ExpirationVersion($document, 1, '2026-12-15');
    chan102ExpirationVersion($document, 2, '2027-02-01');
    chan102ExpirationVersion($document, 3, null);

    $items = app(DocumentVersionHistoryReader::class)->read($actor, $document->id)?->items() ?? [];

    expect(array_map(static fn ($item): int => $item->versionNumber, $items))->toBe([3, 2, 1])
        ->and($items[0]->expiresAt)->toBeNull()
        ->and($items[0]->expirationState)->toBe(DocumentExpirationState::None)
        ->and($items[1]->expiresAt?->toDateString())->toBe('2027-02-01')
        ->and($items[1]->expirationState)->toBe(DocumentExpirationState::Valid)
        ->and($items[2]->expiresAt?->toDateString())->toBe('2026-12-15')
        ->and($items[2]->expirationState)->toBe(DocumentExpirationState::Expired);
});

it('calcule l état global de la liste sur la dernière version uniquement', function (): void {
    $actor = chan102ExpirationReaderActor();

    $validAfterExpired = chan102ExpirationDocument('Ancienne expirée, courante valide');
    chan102ExpirationVersion($validAfterExpired, 1, '2026-01-01');
    chan102ExpirationVersion($validAfterExpired, 2, '2027-02-01');

    $withoutExpiration = chan102ExpirationDocument('Dernière sans échéance');
    chan102ExpirationVersion($withoutExpiration, 1, '2026-01-01');
    chan102ExpirationVersion($withoutExpiration, 2, null);

    $withoutVersion = chan102ExpirationDocument('Sans version');

    $items = collect(app(DocumentListReader::class)
        ->read($actor, new DocumentListCriteria)
        ->items())
        ->keyBy('id');

    expect($items[$validAfterExpired->id]->expirationState)->toBe(DocumentExpirationState::Valid)
        ->and($items[$validAfterExpired->id]->latestVersionExpiresAt?->toDateString())->toBe('2027-02-01')
        ->and($items[$validAfterExpired->id]->latestVersionNumber)->toBe(2)
        ->and($items[$withoutExpiration->id]->expirationState)->toBe(DocumentExpirationState::None)
        ->and($items[$withoutExpiration->id]->latestVersionExpiresAt)->toBeNull()
        ->and($items[$withoutVersion->id]->expirationState)->toBe(DocumentExpirationState::None)
        ->and($items[$withoutVersion->id]->latestVersionNumber)->toBeNull();
});

it('filtre en SQL chaque état avant pagination sans confondre les anciennes versions', function (): void {
    $actor = chan102ExpirationReaderActor();

    $valid = chan102ExpirationDocument('A valide');
    chan102ExpirationVersion($valid, 1, '2026-01-01');
    chan102ExpirationVersion($valid, 2, '2027-02-01');

    $expired = chan102ExpirationDocument('B expiré');
    $expired->update(['status' => 'archived']);
    chan102ExpirationVersion($expired, 1, '2026-12-15');

    $dueToday = chan102ExpirationDocument('C aujourd’hui');
    $dueToday->update(['status' => 'draft']);
    chan102ExpirationVersion($dueToday, 1, '2026-12-16');

    $dueLimit = chan102ExpirationDocument('D J+30');
    chan102ExpirationVersion($dueLimit, 1, '2027-01-15');

    $validLimit = chan102ExpirationDocument('E J+31');
    chan102ExpirationVersion($validLimit, 1, '2027-01-16');

    $latestWithoutExpiration = chan102ExpirationDocument('F dernière nulle');
    chan102ExpirationVersion($latestWithoutExpiration, 1, '2026-01-01');
    chan102ExpirationVersion($latestWithoutExpiration, 2, null);

    $withoutVersion = chan102ExpirationDocument('G sans version');

    $reader = app(DocumentListReader::class);
    $ids = static fn (DocumentExpirationFilter $filter): array => collect(
        $reader->read(
            $actor,
            new DocumentListCriteria(
                expirationFilter: $filter,
                sort: 'title',
                direction: 'asc',
            ),
        )->items(),
    )->pluck('id')->all();

    expect($ids(DocumentExpirationFilter::Expired))->toBe([$expired->id])
        ->and($ids(DocumentExpirationFilter::DueSoon))->toBe([$dueToday->id, $dueLimit->id])
        ->and($ids(DocumentExpirationFilter::Valid))->toBe([$valid->id, $validLimit->id])
        ->and($ids(DocumentExpirationFilter::WithoutExpiration))->toBe([$latestWithoutExpiration->id, $withoutVersion->id]);

    $firstValidPage = $reader->read(
        $actor,
        new DocumentListCriteria(
            expirationFilter: DocumentExpirationFilter::Valid,
            sort: 'title',
            direction: 'asc',
            perPage: 1,
        ),
    );

    Paginator::currentPageResolver(static fn (): int => 2);

    try {
        $secondValidPage = $reader->read(
            $actor,
            new DocumentListCriteria(
                expirationFilter: DocumentExpirationFilter::Valid,
                sort: 'title',
                direction: 'asc',
                perPage: 1,
            ),
        );
    } finally {
        Paginator::currentPageResolver(static fn (): int => 1);
    }

    expect($firstValidPage->total())->toBe(2)
        ->and(collect($firstValidPage->items())->pluck('id')->all())->toBe([$valid->id])
        ->and(collect($secondValidPage->items())->pluck('id')->all())->toBe([$validLimit->id]);
});

it('charge la dernière version sans requête par document', function (): void {
    $actor = chan102ExpirationReaderActor();
    $reader = app(DocumentListReader::class);

    $first = chan102ExpirationDocument('Premier');
    chan102ExpirationVersion($first, 1, '2027-02-01');
    $actor->can('documents.documents.view');

    DB::flushQueryLog();
    DB::enableQueryLog();
    $reader->read($actor, new DocumentListCriteria);
    $queriesForOne = count(DB::getQueryLog());
    DB::disableQueryLog();

    foreach (range(2, 5) as $index) {
        $document = chan102ExpirationDocument('Document '.$index);
        chan102ExpirationVersion($document, 1, '2027-02-01');
    }

    DB::flushQueryLog();
    DB::enableQueryLog();
    $reader->read($actor, new DocumentListCriteria);
    $queriesForFive = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($queriesForFive)->toBe($queriesForOne);
});
