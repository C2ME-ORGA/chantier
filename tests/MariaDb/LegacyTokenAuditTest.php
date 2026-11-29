<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

test('inventories legacy Sanctum tokens on MariaDB without exposing their secret', function () {
    $user = User::factory()->create();
    $secret = Str::random(40);
    $secretHash = hash('sha256', $secret);

    $tokenId = DB::table('personal_access_tokens')->insertGetId([
        'tokenable_type' => User::class,
        'tokenable_id' => $user->getKey(),
        'name' => 'mariadb-legacy-integration',
        'token' => $secretHash,
        'abilities' => json_encode(['*'], JSON_THROW_ON_ERROR),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->artisan('identity:audit-legacy-tokens')
        ->expectsOutputToContain('Tokens historiques non associés : 1')
        ->expectsOutputToContain($user->email)
        ->expectsOutputToContain('mariadb-legacy-integration')
        ->doesntExpectOutputToContain($secret)
        ->doesntExpectOutputToContain($secretHash)
        ->assertSuccessful();

    expect(DB::table('personal_access_tokens')->where('id', $tokenId)->value('device_id'))
        ->toBeNull();
});
