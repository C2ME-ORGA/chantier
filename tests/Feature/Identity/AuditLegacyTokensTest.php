<?php

use App\\Models\\User;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Str;

test('inventories legacy user tokens without a device association', function () {
    $user = User::factory()->create();
    $secret = Str::random(40);
    $createdAt = now();

    $tokenId = DB::table('personal_access_tokens')->insertGetId([
        'tokenable_type' => User::class,
        'tokenable_id' => $user->getKey(),
        'name' => 'legacy-integration',
        'token' => hash('sha256', $secret),
        'abilities' => json_encode(['*'], JSON_THROW_ON_ERROR),
        'created_at' => $createdAt,
        'updated_at' => $createdAt,
    ]);

    $this->artisan('identity:audit-legacy-tokens')
        ->expectsOutputToContain('Tokens historiques non associés : 1')
        ->expectsTable(
            ['ID token', 'ID utilisateur', 'E-mail', 'Nom', 'Créé le', 'Dernière utilisation', 'Expire le'],
            [[
                $tokenId,
                $user->getKey(),
                $user->email,
                'legacy-integration',
                $createdAt->toDateTimeString(),
                'Jamais',
                'Non défini',
            ]],
        )
        ->assertExitCode(0);

    expect(DB::table('personal_access_tokens')->where('id', $tokenId)->value('device_id'))
        ->toBeNull();
});

test('reports when no legacy user token needs migration', function () {
    $this->artisan('identity:audit-legacy-tokens')
        ->expectsOutputToContain('Tokens historiques non associés : 0')
        ->expectsOutputToContain('Aucun token utilisateur à migrer.')
        ->assertExitCode(0);
});

test('does not include token secrets or hashes in the audit output', function () {
    $user = User::factory()->create();
    $secret = Str::random(40);
    $secretHash = hash('sha256', $secret);

    DB::table('personal_access_tokens')->insert([
        'tokenable_type' => User::class,
        'tokenable_id' => $user->getKey(),
        'name' => 'legacy-integration',
        'token' => $secretHash,
        'abilities' => json_encode(['*'], JSON_THROW_ON_ERROR),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->artisan('identity:audit-legacy-tokens')
        ->doesntExpectOutputToContain($secret)
        ->doesntExpectOutputToContain($secretHash)
        ->assertExitCode(0);
});
