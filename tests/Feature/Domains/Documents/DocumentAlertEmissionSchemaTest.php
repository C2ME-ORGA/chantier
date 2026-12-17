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
use Illuminate\Support\Facades\Schema;

function chan102AlertEmissionTarget(): array
{
    $client = Client::factory()->create();
    $document = Document::factory()->forClient($client->id)->create([
        'status' => 'active',
    ]);
    $version = DocumentVersion::factory()->forDocument($document)->create([
        'version_number' => 1,
        'expires_at' => '2027-01-31',
    ]);
    $user = User::factory()->create();

    return ['document' => $document, 'version' => $version, 'user' => $user];
}

it('expose le schéma du registre des alertes documentaires', function (): void {
    expect(Schema::hasTable('document_alert_emissions'))->toBeTrue()
        ->and(Schema::hasColumns('document_alert_emissions', [
            'id',
            'document_id',
            'document_version_id',
            'alert_type',
            'days_before',
            'expires_at',
            'user_id',
            'channel',
            'status',
            'claim_token',
            'lease_expires_at',
            'attempts',
            'last_error',
            'sent_at',
            'created_at',
            'updated_at',
        ]))->toBeTrue();

    $columns = collect(Schema::getColumns('document_alert_emissions'))->keyBy('name');

    expect($columns['document_id']['nullable'])->toBeFalse()
        ->and($columns['document_version_id']['nullable'])->toBeFalse()
        ->and($columns['days_before']['nullable'])->toBeFalse()
        ->and($columns['expires_at']['nullable'])->toBeFalse()
        ->and($columns['claim_token']['nullable'])->toBeTrue()
        ->and($columns['lease_expires_at']['nullable'])->toBeTrue()
        ->and($columns['last_error']['nullable'])->toBeTrue()
        ->and($columns['sent_at']['nullable'])->toBeTrue();
});

it('déclare l’unicité d’idempotence, les index utiles et les clés étrangères restrictives', function (): void {
    $indexes = collect(Schema::getIndexes('document_alert_emissions'))->keyBy('name');

    expect($indexes['document_alert_emissions_idempotency_unique']['unique'])->toBeTrue()
        ->and($indexes['document_alert_emissions_idempotency_unique']['columns'])->toBe([
            'document_version_id',
            'expires_at',
            'alert_type',
            'days_before',
            'user_id',
            'channel',
        ])
        ->and($indexes)->toHaveKey('document_alert_emissions_status_updated_index')
        ->and($indexes)->toHaveKey('document_alert_emissions_document_expires_index')
        ->and($indexes['document_alert_emissions_claim_token_unique']['unique'])->toBeTrue()
        ->and($indexes['document_alert_emissions_claim_token_unique']['columns'])->toBe(['claim_token'])
        ->and($indexes['document_alert_emissions_status_lease_expires_index']['columns'])->toBe([
            'status',
            'lease_expires_at',
        ]);

    $foreignKeys = collect(Schema::getForeignKeys('document_alert_emissions'))->keyBy(
        static fn (array $foreignKey): string => implode(',', $foreignKey['columns']),
    );

    expect($foreignKeys['document_id']['foreign_table'])->toBe('documents')
        ->and($foreignKeys['document_version_id']['foreign_table'])->toBe('document_versions')
        ->and($foreignKeys['user_id']['foreign_table'])->toBe('users');
});

it('applique et rétablit la migration additive du jeton de réservation', function (): void {
    $migration = require database_path(
        'migrations/2026_12_17_120000_add_claim_token_to_document_alert_emissions_table.php',
    );

    $migration->down();

    expect(Schema::hasColumn('document_alert_emissions', 'claim_token'))->toBeFalse()
        ->and(Schema::hasColumn('document_alert_emissions', 'lease_expires_at'))->toBeFalse();

    $migration->up();

    expect(Schema::hasColumn('document_alert_emissions', 'claim_token'))->toBeTrue()
        ->and(Schema::hasColumn('document_alert_emissions', 'lease_expires_at'))->toBeTrue();
});

it('refuse en base deux émissions pour la même clé d’idempotence', function (): void {
    $target = chan102AlertEmissionTarget();
    $attributes = [
        'document_id' => $target['document']->id,
        'document_version_id' => $target['version']->id,
        'alert_type' => DocumentAlertType::BeforeExpiration,
        'days_before' => 30,
        'expires_at' => '2027-01-31',
        'user_id' => $target['user']->id,
        'channel' => DocumentAlertChannel::InApp,
        'status' => DocumentAlertEmissionStatus::Pending,
    ];

    DocumentAlertEmission::query()->create($attributes);

    expect(fn () => DocumentAlertEmission::query()->create($attributes))
        ->toThrow(QueryException::class);

    $secondThreshold = DocumentAlertEmission::query()->create(
        array_merge($attributes, ['days_before' => 15]),
    );
    $secondChannel = DocumentAlertEmission::query()->create(
        array_merge($attributes, ['channel' => DocumentAlertChannel::Email]),
    );

    expect(DocumentAlertEmission::query()->count())->toBe(3)
        ->and($secondThreshold->days_before)->toBe(15)
        ->and($secondChannel->channel)->toBe(DocumentAlertChannel::Email);
});

it('empêche la suppression d’un document, d’une version ou d’un destinataire historisé', function (): void {
    $target = chan102AlertEmissionTarget();

    DocumentAlertEmission::query()->create([
        'document_id' => $target['document']->id,
        'document_version_id' => $target['version']->id,
        'alert_type' => DocumentAlertType::OnExpiration,
        'days_before' => 0,
        'expires_at' => '2027-01-31',
        'user_id' => $target['user']->id,
        'channel' => DocumentAlertChannel::InApp,
        'status' => DocumentAlertEmissionStatus::Sent,
        'sent_at' => now(),
    ]);

    expect(fn () => DB::table('documents')->where('id', $target['document']->id)->delete())
        ->toThrow(QueryException::class)
        ->and(fn () => DB::table('document_versions')->where('id', $target['version']->id)->delete())
        ->toThrow(QueryException::class)
        ->and(fn () => DB::table('users')->where('id', $target['user']->id)->delete())
        ->toThrow(QueryException::class)
        ->and(DocumentAlertEmission::query()->count())->toBe(1);
});
