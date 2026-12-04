<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientDuplicateCandidate;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use LogicException;

test('le socle de suivi client expose les colonnes et tables attendues', function (): void {
    expect(Schema::hasColumns('clients', ['merged_into_client_id', 'merged_at']))->toBeTrue()
        ->and(Schema::hasTable('client_activity_logs'))->toBeTrue()
        ->and(Schema::hasTable('client_duplicate_candidates'))->toBeTrue();
});

test('les index attendus du socle de suivi client sont présents', function (): void {
    expect(Schema::hasIndex('clients', ['merged_into_client_id']))->toBeTrue()
        ->and(Schema::hasIndex('client_activity_logs', ['subject_type', 'subject_id']))->toBeTrue()
        ->and(Schema::hasIndex('client_activity_logs', ['action']))->toBeTrue()
        ->and(Schema::hasIndex('client_activity_logs', ['occurred_at']))->toBeTrue()
        ->and(Schema::hasIndex('client_duplicate_candidates', ['client_id']))->toBeTrue()
        ->and(Schema::hasIndex('client_duplicate_candidates', ['candidate_client_id']))->toBeTrue()
        ->and(Schema::hasIndex('client_duplicate_candidates', ['status']))->toBeTrue()
        ->and(Schema::hasIndex('client_duplicate_candidates', ['client_id', 'candidate_client_id'], 'unique'))->toBeTrue();
});

test('les clés étrangères du socle de suivi client sont présentes', function (): void {
    $clientForeignKeys = collect(Schema::getForeignKeys('clients'));
    $mergedInto = $clientForeignKeys->first(
        fn (array $foreignKey): bool => $foreignKey['columns'] === ['merged_into_client_id'],
    );

    expect($mergedInto)->not->toBeNull()
        ->and($mergedInto['foreign_table'])->toBe('clients')
        ->and($mergedInto['on_delete'])->toBe('restrict');

    $logForeignKeys = collect(Schema::getForeignKeys('client_activity_logs'));
    $actor = $logForeignKeys->first(
        fn (array $foreignKey): bool => $foreignKey['columns'] === ['actor_user_id'],
    );

    expect($actor)->not->toBeNull()
        ->and($actor['foreign_table'])->toBe('users')
        ->and($actor['on_delete'])->toBe('set null');

    $candidateForeignKeys = collect(Schema::getForeignKeys('client_duplicate_candidates'));
    $client = $candidateForeignKeys->first(
        fn (array $foreignKey): bool => $foreignKey['columns'] === ['client_id'],
    );
    $candidateClient = $candidateForeignKeys->first(
        fn (array $foreignKey): bool => $foreignKey['columns'] === ['candidate_client_id'],
    );
    $reviewer = $candidateForeignKeys->first(
        fn (array $foreignKey): bool => $foreignKey['columns'] === ['reviewed_by_user_id'],
    );

    expect($client)->not->toBeNull()
        ->and($client['foreign_table'])->toBe('clients')
        ->and($client['on_delete'])->toBe('restrict')
        ->and($candidateClient)->not->toBeNull()
        ->and($candidateClient['foreign_table'])->toBe('clients')
        ->and($candidateClient['on_delete'])->toBe('restrict')
        ->and($reviewer)->not->toBeNull()
        ->and($reviewer['foreign_table'])->toBe('users')
        ->and($reviewer['on_delete'])->toBe('set null');
});

test('une fiche client peut être liée à une fiche cible de fusion', function (): void {
    $target = Client::factory()->create();
    $source = Client::factory()->create();
    $mergedAt = now()->startOfSecond();

    $source->forceFill([
        'merged_into_client_id' => $target->getKey(),
        'merged_at' => $mergedAt,
    ])->save();

    $source->refresh();

    expect($source->mergedInto?->is($target))->toBeTrue()
        ->and($source->merged_at)->toBeInstanceOf(CarbonInterface::class)
        ->and($source->merged_at?->equalTo($mergedAt))->toBeTrue()
        ->and($target->mergedSources()->whereKey($source->getKey())->exists())->toBeTrue();
});

test('un journal peut être enregistré sans utilisateur et se rattache à son sujet', function (): void {
    $client = Client::factory()->create();

    $log = ClientActivityLog::create([
        'subject_type' => Client::class,
        'subject_id' => $client->getKey(),
        'action' => 'created',
        'actor_user_id' => null,
        'occurred_at' => now()->startOfSecond(),
        'context' => ['source' => 'test'],
    ]);

    expect($log->actor)->toBeNull()
        ->and($log->subject?->is($client))->toBeTrue()
        ->and($log->context)->toBe(['source' => 'test'])
        ->and($log->occurred_at)->toBeInstanceOf(CarbonInterface::class);
});

test('le journal d’activité client est append-only', function (): void {
    $log = ClientActivityLog::factory()->create();

    expect(fn () => $log->update(['action' => 'updated']))->toThrow(LogicException::class)
        ->and(fn () => $log->delete())->toThrow(LogicException::class);
});

test('un candidat de doublon peut être enregistré sans utilisateur ayant traité et se rattache aux deux clients', function (): void {
    $left = Client::factory()->create();
    $right = Client::factory()->create();

    $candidate = ClientDuplicateCandidate::create([
        'client_id' => $left->getKey(),
        'candidate_client_id' => $right->getKey(),
        'level' => ClientDuplicateCandidate::LEVEL_STRONG,
        'score' => 87,
        'reasons' => ['name' => 'same'],
        'detected_at' => now()->startOfSecond(),
    ]);

    expect($candidate->client?->is($left))->toBeTrue()
        ->and($candidate->candidate?->is($right))->toBeTrue()
        ->and($candidate->reviewedBy)->toBeNull()
        ->and($candidate->status)->toBe(ClientDuplicateCandidate::STATUS_OPEN)
        ->and($candidate->score)->toBe(87)
        ->and($candidate->reasons)->toBe(['name' => 'same'])
        ->and($candidate->detected_at)->toBeInstanceOf(CarbonInterface::class);
});

test('la paire de doublons est canonicalisée et ne peut pas être dupliquée', function (): void {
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

test('un client ne peut pas être candidat à lui-même', function (): void {
    $client = Client::factory()->create();

    expect(fn () => ClientDuplicateCandidate::create([
        'client_id' => $client->getKey(),
        'candidate_client_id' => $client->getKey(),
        'level' => ClientDuplicateCandidate::LEVEL_REVIEW,
        'detected_at' => now(),
    ]))->toThrow(ValidationException::class);
});

test('les clés étrangères refusent les références client et utilisateur inexistantes', function (): void {
    $left = Client::factory()->create();

    expect(fn () => DB::table('client_duplicate_candidates')->insert([
        'client_id' => $left->getKey(),
        'candidate_client_id' => 999999,
        'level' => ClientDuplicateCandidate::LEVEL_REVIEW,
        'status' => ClientDuplicateCandidate::STATUS_OPEN,
        'detected_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);

    expect(fn () => ClientActivityLog::create([
        'subject_type' => Client::class,
        'subject_id' => $left->getKey(),
        'action' => 'created',
        'actor_user_id' => 999999,
        'occurred_at' => now(),
    ]))->toThrow(QueryException::class);

    expect(fn () => ClientDuplicateCandidate::create([
        'client_id' => $left->getKey(),
        'candidate_client_id' => Client::factory()->create()->getKey(),
        'level' => ClientDuplicateCandidate::LEVEL_REVIEW,
        'reviewed_by_user_id' => 999999,
        'detected_at' => now(),
    ]))->toThrow(QueryException::class);
});

test('la clé étrangère de fusion empêche la suppression de la cible', function (): void {
    $target = Client::factory()->create();
    $source = Client::factory()->create();

    $source->forceFill([
        'merged_into_client_id' => $target->getKey(),
        'merged_at' => now(),
    ])->save();

    expect(fn () => DB::table('clients')->where('id', $target->getKey())->delete())
        ->toThrow(QueryException::class);
});
