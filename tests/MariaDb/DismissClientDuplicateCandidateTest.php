<?php

use App\Domains\Clients\Actions\DismissClientDuplicateCandidate;
use App\Domains\Clients\Data\ClientDuplicateCandidateStatus;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientDuplicateCandidate;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

/**
 * @return array{0: User, 1: ClientDuplicateCandidate}
 */
function mariaDbDismissCandidate(): array
{
    $actor = User::factory()->create();
    $actor->assignRole('DIR');
    $first = Client::factory()->create(['type' => 'company']);
    $second = Client::factory()->create(['type' => 'company']);
    $candidate = ClientDuplicateCandidate::create([
        'client_id' => min($first->id, $second->id),
        'candidate_client_id' => max($first->id, $second->id),
        'level' => 'probable',
        'score' => 80,
        'reasons' => ['schema_version' => 1],
        'status' => ClientDuplicateCandidateStatus::Open,
        'detected_at' => now(),
    ]);

    return [$actor, $candidate];
}

test('rejette un candidat de façon atomique et idempotente sur le moteur configuré', function (): void {
    [$actor, $candidate] = mariaDbDismissCandidate();
    $action = app(DismissClientDuplicateCandidate::class);

    expect($action->handle($actor, $candidate))->toBeTrue()
        ->and($candidate->refresh()->status)->toBe(ClientDuplicateCandidateStatus::Dismissed)
        ->and(ClientActivityLog::query()->where('action', DismissClientDuplicateCandidate::ACTION_DISMISSED)->count())->toBe(1);

    expect($action->handle($actor, $candidate))->toBeFalse()
        ->and(ClientActivityLog::query()->where('action', DismissClientDuplicateCandidate::ACTION_DISMISSED)->count())->toBe(1);
});

test('annule la décision et son journal sur le moteur configuré', function (): void {
    [$actor, $candidate] = mariaDbDismissCandidate();
    $eventName = 'eloquent.creating: '.ClientActivityLog::class;

    Event::listen($eventName, function (): void {
        throw new RuntimeException('Journal indisponible.');
    });

    try {
        expect(fn () => app(DismissClientDuplicateCandidate::class)->handle($actor, $candidate))
            ->toThrow(RuntimeException::class, 'Journal indisponible.');
    } finally {
        Event::forget($eventName);
    }

    $candidate->refresh();

    expect($candidate->status)->toBe(ClientDuplicateCandidateStatus::Open)
        ->and($candidate->reviewed_by_user_id)->toBeNull()
        ->and($candidate->reviewed_at)->toBeNull()
        ->and(ClientActivityLog::query()->count())->toBe(0);
});
