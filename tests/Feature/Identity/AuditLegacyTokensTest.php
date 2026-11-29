<?php

use App\Domains\Identity\Console\Commands\AuditLegacyTokens;
use App\Domains\Identity\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Support\Str;

test('inventories legacy user tokens without a device association', function () {
    $user = User::factory()->create();
    $legacyToken = PersonalAccessToken::query()->create([
        'tokenable_type' => User::class,
        'tokenable_id' => $user->getKey(),
        'name' => 'legacy-integration',
        'token' => hash('sha256', Str::random(40)),
        'abilities' => ['*'],
        'device_id' => null,
    ]);

    $this->artisan('identity:audit-legacy-tokens')
        ->expectsOutputToContain('Tokens historiques non associés : 1')
        ->expectsOutputToContain($user->email)
        ->expectsOutputToContain('legacy-integration')
        ->assertExitCode(0);

    expect($legacyToken->fresh())->not->toBeNull()
        ->and($legacyToken->fresh()->device_id)->toBeNull();
});

test('reports when no legacy user token needs migration', function () {
    $this->artisan('identity:audit-legacy-tokens')
        ->expectsOutputToContain('Tokens historiques non associés : 0')
        ->expectsOutputToContain('Aucun token utilisateur à migrer.')
        ->assertExitCode(0);
});

test('does not include token secrets or hashes in the audit output', function () {
    $user = User::factory()->create();
    $secretHash = hash('sha256', Str::random(40));

    PersonalAccessToken::query()->create([
        'tokenable_type' => User::class,
        'tokenable_id' => $user->getKey(),
        'name' => 'legacy-integration',
        'token' => $secretHash,
        'abilities' => ['*'],
        'device_id' => null,
    ]);

    $this->artisan('identity:audit-legacy-tokens')
        ->doesntExpectOutputToContain($secretHash)
        ->assertExitCode(0);
});
