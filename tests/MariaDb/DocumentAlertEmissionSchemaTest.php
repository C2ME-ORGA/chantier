<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Documents\Data\DocumentAlertChannel;
use App\Domains\Documents\Data\DocumentAlertEmissionStatus;
use App\Domains\Documents\Data\DocumentAlertType;
use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentAlertEmission;
use App\Domains\Documents\Models\DocumentVersion;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function documentAlertEmissionMariaDbColumns(string $table): array
{
    $columns = DB::select(
        'SELECT COLUMN_NAME, COLUMN_TYPE, DATA_TYPE, IS_NULLABLE '
        .'FROM information_schema.COLUMNS '
        .'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
        [$table],
    );

    return collect($columns)->keyBy(static fn (object $column): string => $column->COLUMN_NAME)->all();
}

it('expose le schéma du registre des alertes documentaires sur MariaDB', function (): void {
    $columns = documentAlertEmissionMariaDbColumns('document_alert_emissions');

    expect($columns['document_id']->COLUMN_TYPE)->toContain('bigint')
        ->and($columns['document_id']->IS_NULLABLE)->toBe('NO')
        ->and($columns['document_version_id']->COLUMN_TYPE)->toContain('bigint')
        ->and($columns['alert_type']->COLUMN_TYPE)->toBe('varchar(30)')
        ->and($columns['days_before']->COLUMN_TYPE)->toContain('unsigned')
        ->and($columns['expires_at']->DATA_TYPE)->toBe('date')
        ->and($columns['expires_at']->IS_NULLABLE)->toBe('NO')
        ->and($columns['user_id']->COLUMN_TYPE)->toContain('bigint')
        ->and($columns['channel']->COLUMN_TYPE)->toBe('varchar(20)')
        ->and($columns['status']->COLUMN_TYPE)->toBe('varchar(20)')
        ->and($columns['claim_token']->COLUMN_TYPE)->toBe('varchar(64)')
        ->and($columns['claim_token']->IS_NULLABLE)->toBe('YES')
        ->and($columns['lease_expires_at']->DATA_TYPE)->toBe('timestamp')
        ->and($columns['lease_expires_at']->IS_NULLABLE)->toBe('YES')
        ->and($columns['attempts']->COLUMN_TYPE)->toContain('unsigned')
        ->and($columns['last_error']->IS_NULLABLE)->toBe('YES')
        ->and($columns['sent_at']->IS_NULLABLE)->toBe('YES');
});

it('déclare les index uniques, index de traitement et clés étrangères restrictives sur MariaDB', function (): void {
    $indexes = DB::select(
        'SELECT INDEX_NAME, COLUMN_NAME, NON_UNIQUE, SEQ_IN_INDEX '
        .'FROM information_schema.STATISTICS '
        .'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? '
        .'ORDER BY INDEX_NAME, SEQ_IN_INDEX',
        ['document_alert_emissions'],
    );

    $indexMap = collect($indexes)->groupBy('INDEX_NAME')->map(
        static fn ($rows): array => [
            'columns' => $rows->pluck('COLUMN_NAME')->all(),
            'unique' => (int) $rows->first()->NON_UNIQUE === 0,
        ],
    )->all();

    expect($indexMap['document_alert_emissions_idempotency_unique']['columns'])->toBe([
        'document_version_id',
        'expires_at',
        'alert_type',
        'days_before',
        'user_id',
        'channel',
    ])
        ->and($indexMap['document_alert_emissions_idempotency_unique']['unique'])->toBeTrue()
        ->and($indexMap)->toHaveKey('document_alert_emissions_status_updated_index')
        ->and($indexMap)->toHaveKey('document_alert_emissions_document_expires_index')
        ->and($indexMap['document_alert_emissions_claim_token_unique']['columns'])->toBe(['claim_token'])
        ->and($indexMap['document_alert_emissions_claim_token_unique']['unique'])->toBeTrue()
        ->and($indexMap['document_alert_emissions_status_lease_expires_index']['columns'])->toBe([
            'status',
            'lease_expires_at',
        ]);

    $foreignKeys = DB::select(
        'SELECT k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, r.DELETE_RULE '
        .'FROM information_schema.KEY_COLUMN_USAGE k '
        .'INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS r '
        .'ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME '
        .'WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = ?',
        ['document_alert_emissions'],
    );
    $foreignKeyMap = collect($foreignKeys)->keyBy(
        static fn (object $foreignKey): string => $foreignKey->COLUMN_NAME,
    );

    expect($foreignKeyMap['document_id']->REFERENCED_TABLE_NAME)->toBe('documents')
        ->and($foreignKeyMap['document_id']->DELETE_RULE)->toBe('RESTRICT')
        ->and($foreignKeyMap['document_version_id']->REFERENCED_TABLE_NAME)->toBe('document_versions')
        ->and($foreignKeyMap['document_version_id']->DELETE_RULE)->toBe('RESTRICT')
        ->and($foreignKeyMap['user_id']->REFERENCED_TABLE_NAME)->toBe('users')
        ->and($foreignKeyMap['user_id']->DELETE_RULE)->toBe('RESTRICT');
});

it('garantit l’unicité d’idempotence en base sur MariaDB', function (): void {
    $client = Client::factory()->create();
    $document = Document::factory()->forClient($client->id)->create(['status' => 'active']);
    $version = DocumentVersion::factory()->forDocument($document)->create([
        'version_number' => 1,
        'expires_at' => '2027-01-31',
    ]);
    $user = User::factory()->create();

    $attributes = [
        'document_id' => $document->id,
        'document_version_id' => $version->id,
        'alert_type' => DocumentAlertType::BeforeExpiration,
        'days_before' => 30,
        'expires_at' => '2027-01-31',
        'user_id' => $user->id,
        'channel' => DocumentAlertChannel::InApp,
        'status' => DocumentAlertEmissionStatus::Pending,
    ];

    DocumentAlertEmission::query()->create($attributes);

    expect(fn () => DocumentAlertEmission::query()->create($attributes))
        ->toThrow(QueryException::class)
        ->and(fn () => DB::table('documents')->where('id', $document->id)->delete())
        ->toThrow(QueryException::class);

    expect(DocumentAlertEmission::query()->count())->toBe(1);
});
