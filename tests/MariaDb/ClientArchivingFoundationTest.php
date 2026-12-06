<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientDuplicateCandidate;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

test('les tables CHAN-52 et leurs colonnes sont présentes sur MariaDB', function (): void {
    expect(Schema::hasColumns('clients', ['merged_into_client_id', 'merged_at']))->toBeTrue()
        ->and(Schema::hasTable('client_activity_logs'))->toBeTrue()
        ->and(Schema::hasTable('client_duplicate_candidates'))->toBeTrue();

    $foreignKeys = DB::select(
        "SELECT TABLE_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME
         FROM information_schema.KEY_COLUMN_USAGE
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME IN ('clients', 'client_activity_logs', 'client_duplicate_candidates')
           AND REFERENCED_TABLE_NAME IS NOT NULL"
    );

    $foreignKeyMap = collect($foreignKeys)
        ->mapWithKeys(fn (object $foreignKey): array => [
            $foreignKey->TABLE_NAME.'.'.$foreignKey->COLUMN_NAME => $foreignKey->REFERENCED_TABLE_NAME,
        ]);

    expect($foreignKeyMap['clients.merged_into_client_id'])->toBe('clients')
        ->and($foreignKeyMap['client_activity_logs.actor_user_id'])->toBe('users')
        ->and($foreignKeyMap['client_duplicate_candidates.client_id'])->toBe('clients')
        ->and($foreignKeyMap['client_duplicate_candidates.candidate_client_id'])->toBe('clients')
        ->and($foreignKeyMap['client_duplicate_candidates.reviewed_by_user_id'])->toBe('users');
});

test('MariaDB refuse une seconde représentation de la même paire', function (): void {
    $first = Client::factory()->create();
    $second = Client::factory()->create();

    ClientDuplicateCandidate::create([
        'client_id' => $first->id,
        'candidate_client_id' => $second->id,
        'level' => 'strong',
        'status' => 'open',
        'detected_at' => now(),
    ]);

    expect(fn () => DB::table('client_duplicate_candidates')->insert([
        'client_id' => $second->id,
        'candidate_client_id' => $first->id,
        'level' => 'review',
        'status' => 'open',
        'detected_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

test('MariaDB refuse une paire identique insérée directement', function (): void {
    $client = Client::factory()->create();

    expect(fn () => DB::table('client_duplicate_candidates')->insert([
        'client_id' => $client->id,
        'candidate_client_id' => $client->id,
        'level' => 'exact',
        'status' => 'open',
        'detected_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);

    expect(DB::table('client_duplicate_candidates')->count())->toBe(0);
});

test('MariaDB refuse de rendre identique une paire existante par mise à jour directe', function (): void {
    $first = Client::factory()->create();
    $second = Client::factory()->create();

    $candidateId = DB::table('client_duplicate_candidates')->insertGetId([
        'client_id' => $first->id,
        'candidate_client_id' => $second->id,
        'level' => 'exact',
        'status' => 'open',
        'detected_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(fn () => DB::table('client_duplicate_candidates')
        ->where('id', $candidateId)
        ->update(['candidate_client_id' => $first->id]))
        ->toThrow(QueryException::class);

    $candidate = DB::table('client_duplicate_candidates')->where('id', $candidateId)->first();

    expect($candidate)->not->toBeNull()
        ->and((int) $candidate->client_id)->toBe($first->id)
        ->and((int) $candidate->candidate_client_id)->toBe($second->id);
});
