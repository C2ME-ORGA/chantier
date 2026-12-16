<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Documents\Actions\StoreDocument;
use App\Domains\Documents\Models\DocumentCategory;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Tests\Feature\Domains\Documents\Support\RootTransactionDatabaseManager;
use Tests\Feature\Domains\Documents\Support\StoreDocumentFixture;

it('verrouille la ligne client avant l insertion documentaire', function (): void {
    Storage::fake('documents');

    $actor = User::factory()->create();
    $actor->givePermissionTo(
        Permission::findOrCreate('documents.documents.create', 'web'),
    );
    $client = Client::factory()->create();
    $category = DocumentCategory::factory()->create([
        'code' => 'contrat',
        'name' => 'Contrat',
        'is_active' => true,
    ]);

    expect(DB::transactionLevel())->toBeGreaterThan(0);

    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $document = RootTransactionDatabaseManager::withRootTransaction(
            fn () => app(StoreDocument::class)->handle(
                $actor,
                (int) $client->getKey(),
                StoreDocumentFixture::pdfUpload(),
                [
                    'title' => 'Document verrouillé',
                    'category_id' => $category->id,
                    'description' => null,
                    'issued_at' => null,
                ],
            ),
        );
    } finally {
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
    }

    $lockIndex = null;
    $insertIndex = null;

    foreach ($queries as $index => $query) {
        $sql = strtolower((string) $query['query']);

        if ($lockIndex === null
            && str_contains($sql, 'clients')
            && str_contains($sql, 'for update')) {
            $lockIndex = $index;
        }

        if ($insertIndex === null
            && str_contains($sql, 'insert into')
            && str_contains($sql, '`documents`')) {
            $insertIndex = $index;
        }
    }

    expect($document->client_id)->toBe($client->id)
        ->and($lockIndex)->not->toBeNull()
        ->and($insertIndex)->not->toBeNull()
        ->and($lockIndex)->toBeLessThan($insertIndex)
        ->and(DB::transactionLevel())->toBeGreaterThan(0);
});
