<?php

use App\Domains\Clients\Actions\RunClientDuplicateDetection;
use App\Domains\Clients\Data\ClientComparisonMode;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientDuplicateCandidate;
use App\Domains\Clients\Services\ClientComparisonProfileBuilder;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function runDetectionProfiles(): array
{
    $first = Client::factory()->create(['type' => 'company']);
    $first->companyDetails()->create(['legal_name' => 'Dupont SARL']);
    $second = Client::factory()->create(['type' => 'company']);
    $second->companyDetails()->create(['legal_name' => 'Dupont SAS']);

    $builder = app(ClientComparisonProfileBuilder::class);

    return [
        $builder->build($first),
        $builder->build($second),
    ];
}

it('persiste les candidats pour un utilisateur autorisé', function (): void {
    $actor = User::factory()->create();
    $actor->assignRole('ADM');

    $result = app(RunClientDuplicateDetection::class)->handle(
        $actor,
        runDetectionProfiles(),
    );

    expect($result->created)->toBe(1)
        ->and($result->failed)->toBe(0)
        ->and(ClientDuplicateCandidate::query()->count())->toBe(1);
});

it('refuse la détection à un utilisateur non autorisé', function (): void {
    $actor = User::factory()->create();

    expect(fn () => app(RunClientDuplicateDetection::class)->handle(
        $actor,
        runDetectionProfiles(),
    ))->toThrow(AuthorizationException::class, 'Vous n’êtes pas autorisé à lancer la détection des doublons.');

    expect(ClientDuplicateCandidate::query()->count())->toBe(0);
});

it('refuse le mode archives sans la permission archives.view', function (): void {
    $actor = User::factory()->create();
    $actor->givePermissionTo('clients.doublons.detect');

    expect(fn () => app(RunClientDuplicateDetection::class)->handle(
        $actor,
        runDetectionProfiles(),
        ClientComparisonMode::Archives,
    ))->toThrow(AuthorizationException::class, 'Vous n’êtes pas autorisé à comparer les archives clients.');

    expect(ClientDuplicateCandidate::query()->count())->toBe(0);
});
