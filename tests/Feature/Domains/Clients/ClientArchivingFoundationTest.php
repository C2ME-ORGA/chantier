<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientDuplicateCandidate;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

function clientFoundationIndexNames(string $table): array
{
    return array_column(Schema::getIndexes($table), 'name');
}

test('le socle clients expose les colonnes, tables et index de CHAN-52', function (): void {
    expect(Schema::hasColumns('clients', ['merged_into_client_id', 'merged_at']))->toBeTrue()
        ->and(Schema::hasTable('client_activity_logs'))->toBeTrue()
        ->and(Schema::hasTable('client_duplicate_candidates'))->toBeTrue()
        ->and(Schema::hasColumns('client_activity_logs', [
            'subject_type',
            'subject_id',
            'action',
            'actor_user_id',
            'occurred_at',
            'context',
        ]))->toBeTrue()
        ->and(Schema::hasColumns('client_duplicate_candidates', [
            'client_id',
            'candidate_client_id',
            'level',
            'score',
            'reasons',
            'status',
            'detected_at',
            'reviewed_by_user_id',
            'reviewed_at',
            'canonical_client_id',
            'canonical_candidate_client_id',
        ]))->toBeTrue();

    expect(clientFoundationIndexNames('clients'))
        ->toContain('clients_merged_into_client_id_index');

    expect(clientFoundationIndexNames('client_activity_logs'))
        ->toContain(
            'client_activity_logs_subject_type_subject_id_index',
            'client_activity_logs_action_index',
            'client_activity_logs_occurred_at_index',
        );

    expect(clientFoundationIndexNames('client_duplicate_candidates'))
        ->toContain(
            'client_duplicate_candidates_client_id_status_index',
            'client_duplicate_candidates_candidate_client_id_status_index',
            'client_duplicate_candidates_status_index',
            'client_duplicate_candidates_pair_unique',
        );
});

test('les relations de fusion, journal et rapprochement sont navigables', function (): void {
    $actor = User::factory()->create();
    $source = Client::factory()->create();
    $target = Client::factory()->create();

    $source->forceFill([
        'merged_into_client_id' => $target->id,
        'merged_at' => now(),
    ])->save();

    $log = $source->activityLogs()->create([
        'action' => 'created',
        'occurred_at' => now(),
        'context' => ['origin' => 'test'],
    ]);

    $actedLog = $source->activityLogs()->create([
        'action' => 'updated',
        'actor_user_id' => $actor->id,
        'occurred_at' => now(),
    ]);

    $candidate = ClientDuplicateCandidate::create([
        'client_id' => $source->id,
        'candidate_client_id' => $target->id,
        'level' => 'review',
        'score' => 0.875,
        'reasons' => ['name' => 'similar'],
        'status' => 'open',
        'detected_at' => now(),
    ]);

    expect($source->fresh()->mergedInto->is($target))->toBeTrue()
        ->and($target->fresh()->mergedClients)->toHaveCount(1)
        ->and($log->fresh()->subject->is($source))->toBeTrue()
        ->and($log->fresh()->actor)->toBeNull()
        ->and($log->fresh()->context)->toBe(['origin' => 'test'])
        ->and($actedLog->fresh()->actor->is($actor))->toBeTrue()
        ->and($candidate->fresh()->client->is($source))->toBeTrue()
        ->and($candidate->fresh()->candidateClient->is($target))->toBeTrue()
        ->and($source->fresh()->duplicateCandidates)->toHaveCount(1)
        ->and($target->fresh()->candidateForDuplicateCandidates)->toHaveCount(1);
});

test('les acteurs et réviseurs sont facultatifs et neutralisés à la suppression', function (): void {
    $user = User::factory()->create();
    $client = Client::factory()->create();
    $candidateClient = Client::factory()->create();

    $log = $client->activityLogs()->create([
        'action' => 'created',
        'actor_user_id' => $user->id,
        'occurred_at' => now(),
    ]);

    $candidate = ClientDuplicateCandidate::create([
        'client_id' => $client->id,
        'candidate_client_id' => $candidateClient->id,
        'level' => 'exact',
        'status' => 'open',
        'detected_at' => now(),
        'reviewed_by_user_id' => $user->id,
    ]);

    $user->delete();

    expect($log->fresh()->actor_user_id)->toBeNull()
        ->and($candidate->fresh()->reviewed_by_user_id)->toBeNull();
});

test('la paire de doublons est canonicalisée et unique dans les deux sens', function (): void {
    $first = Client::factory()->create();
    $second = Client::factory()->create();
    $lowId = min($first->id, $second->id);
    $highId = max($first->id, $second->id);

    $candidate = ClientDuplicateCandidate::create([
        'client_id' => $highId,
        'candidate_client_id' => $lowId,
        'level' => 'strong',
        'status' => 'open',
        'detected_at' => now(),
    ]);

    expect($candidate->client_id)->toBe($lowId)
        ->and($candidate->candidate_client_id)->toBe($highId)
        ->and($candidate->fresh()->canonical_client_id)->toBe($lowId)
        ->and($candidate->fresh()->canonical_candidate_client_id)->toBe($highId);

    expect(fn () => DB::table('client_duplicate_candidates')->insert([
        'client_id' => $highId,
        'candidate_client_id' => $lowId,
        'level' => 'review',
        'status' => 'open',
        'detected_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

test('un client ne peut pas être son propre candidat', function (): void {
    $client = Client::factory()->create();

    expect(fn () => ClientDuplicateCandidate::create([
        'client_id' => $client->id,
        'candidate_client_id' => $client->id,
        'level' => 'exact',
        'status' => 'open',
        'detected_at' => now(),
    ]))->toThrow(ValidationException::class, 'Un client ne peut pas être candidat de lui-même.');
});

test('la base refuse une paire identique insérée directement sans le modèle', function (): void {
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

test('la base refuse de rendre identique une paire existante par mise à jour directe', function (): void {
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
