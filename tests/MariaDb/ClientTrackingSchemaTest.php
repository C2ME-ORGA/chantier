<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientDuplicateCandidate;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

function clientTrackingMariaDbForeignKey(string $table, string $column): ?object
{
    return DB::selectOne(
        'SELECT COLUMN_NAME AS column_name, REFERENCED_TABLE_NAME AS referenced_table, '
        .'REFERENCED_COLUMN_NAME AS referenced_column '
        .'FROM information_schema.KEY_COLUMN_USAGE '
        .'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? '
        .'AND REFERENCED_TABLE_NAME IS NOT NULL',
        [$table, $column],
    );
}

test('le socle de suivi client est présent sur MariaDB', function (): void {
    expect(DB::connection()->getDriverName())->toBe('mariadb')
        ->and(Schema::hasColumns('clients', ['merged_into_client_id', 'merged_at']))->toBeTrue()
        ->and(Schema::hasTable('client_activity_logs'))->toBeTrue()
        ->and(Schema::hasTable('client_duplicate_candidates'))->toBeTrue();
});

test('les index du socle de suivi client sont présents sur MariaDB', function (): void {
    expect(Schema::hasIndex('clients', ['merged_into_client_id']))->toBeTrue()
        ->and(Schema::hasIndex('client_activity_logs', ['subject_type', 'subject_id']))->toBeTrue()
        ->and(Schema::hasIndex('client_activity_logs', ['action']))->toBeTrue()
        ->and(Schema::hasIndex('client_activity_logs', ['occurred_at']))->toBeTrue()
        ->and(Schema::hasIndex('client_duplicate_candidates', ['client_id', 'candidate_client_id'], 'unique'))->toBeTrue()
        ->and(Schema::hasIndex('client_duplicate_candidates', ['status']))->toBeTrue();
});

test('les clés étrangères du socle de suivi client sont présentes sur MariaDB', function (): void {
    expect(clientTrackingMariaDbForeignKey('clients', 'merged_into_client_id'))->not->toBeNull()
        ->and(clientTrackingMariaDbForeignKey('clients', 'merged_into_client_id')?->referenced_table)->toBe('clients')
        ->and(clientTrackingMariaDbForeignKey('client_activity_logs', 'actor_user_id')?->referenced_table)->toBe('users')
        ->and(clientTrackingMariaDbForeignKey('client_duplicate_candidates', 'client_id')?->referenced_table)->toBe('clients')
        ->and(clientTrackingMariaDbForeignKey('client_duplicate_candidates', 'candidate_client_id')?->referenced_table)->toBe('clients')
        ->and(clientTrackingMariaDbForeignKey('client_duplicate_candidates', 'reviewed_by_user_id')?->referenced_table)->toBe('users');
});

test('la paire de doublons est canonicalisée et unique sur MariaDB', function (): void {
    $left = Client::factory()->create();
    $right = Client::factory()->create();

    $candidate = ClientDuplicateCandidate::create([
        'client_id' => $right->getKey(),
        'candidate_client_id' => $left->getKey(),
        'level' => ClientDuplicateCandidate::LEVEL_REVIEW,
        'detected_at' => now(),
    ]);

    expect($candidate->fresh()->client_id)->toBe(min($left->getKey(), $right->getKey()))
        ->and($candidate->fresh()->candidate_client_id)->toBe(max($left->getKey(), $right->getKey()));

    expect(fn () => ClientDuplicateCandidate::create([
        'client_id' => $left->getKey(),
        'candidate_client_id' => $right->getKey(),
        'level' => ClientDuplicateCandidate::LEVEL_REVIEW,
        'detected_at' => now(),
    ]))->toThrow(QueryException::class);
});

test('un client ne peut pas être candidat à lui-même sur MariaDB', function (): void {
    $client = Client::factory()->create();

    expect(fn () => ClientDuplicateCandidate::create([
        'client_id' => $client->getKey(),
        'candidate_client_id' => $client->getKey(),
        'level' => ClientDuplicateCandidate::LEVEL_REVIEW,
        'detected_at' => now(),
    ]))->toThrow(ValidationException::class);
});

test('le journal et les candidats acceptent les utilisateurs nullables sur MariaDB', function (): void {
    $client = Client::factory()->create();

    $log = ClientActivityLog::create([
        'subject_type' => Client::class,
        'subject_id' => $client->getKey(),
        'action' => 'created',
        'actor_user_id' => null,
        'occurred_at' => now(),
    ]);

    $candidate = ClientDuplicateCandidate::create([
        'client_id' => $client->getKey(),
        'candidate_client_id' => Client::factory()->create()->getKey(),
        'level' => ClientDuplicateCandidate::LEVEL_REVIEW,
        'reviewed_by_user_id' => null,
        'reviewed_at' => null,
        'detected_at' => now(),
    ]);

    expect($log->fresh()->actor_user_id)->toBeNull()
        ->and($candidate->fresh()->reviewed_by_user_id)->toBeNull();
});

test('la clé étrangère de fusion empêche la suppression de la cible sur MariaDB', function (): void {
    $target = Client::factory()->create();
    $source = Client::factory()->create();

    $source->forceFill([
        'merged_into_client_id' => $target->getKey(),
        'merged_at' => now(),
    ])->save();

    expect(fn () => DB::table('clients')->where('id', $target->getKey())->delete())
        ->toThrow(QueryException::class);
});
