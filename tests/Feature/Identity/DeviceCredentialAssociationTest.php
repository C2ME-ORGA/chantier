<?php

use App\Domains\Identity\Models\PersonalAccessToken;
use App\Domains\Identity\Services\DeviceActivityTracker;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

test('adds nullable device references to sessions and Sanctum tokens', function () {
    expect(Schema::hasColumn('sessions', 'device_id'))->toBeTrue()
        ->and(Schema::hasColumn('personal_access_tokens', 'device_id'))->toBeTrue();
});

test('associates a newly issued Sanctum token with the registered active device cookie', function () {
    $user = User::factory()->create();
    $uuid = (string) Str::uuid();

    $device = $user->devices()->create([
        'uuid' => $uuid,
        'name' => 'Test browser',
        'trusted_at' => now(),
        'last_seen_at' => now(),
    ]);

    request()->cookies->set(DeviceActivityTracker::COOKIE_NAME, $uuid);

    $newToken = $user->createToken('device token');

    expect($newToken->accessToken)
        ->toBeInstanceOf(PersonalAccessToken::class)
        ->and($newToken->accessToken->device_id)->toBe($device->getKey());
});

test('refuses to issue a token without a registered device cookie', function () {
    $user = User::factory()->create();

    expect(fn () => $user->createToken('unbound token'))
        ->toThrow(AuthorizationException::class);

    expect($user->tokens()->exists())->toBeFalse();
});

test('refuses to issue a token for a revoked device', function () {
    $user = User::factory()->create();
    $uuid = (string) Str::uuid();

    $user->devices()->create([
        'uuid' => $uuid,
        'name' => 'Revoked browser',
        'trusted_at' => now(),
        'revoked_at' => now(),
    ]);

    request()->cookies->set(DeviceActivityTracker::COOKIE_NAME, $uuid);

    expect(fn () => $user->createToken('revoked device token'))
        ->toThrow(AuthorizationException::class);

    expect($user->tokens()->exists())->toBeFalse();
});

test('refuses to persist a token associated with another users device', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $otherDevice = $otherUser->devices()->create([
        'uuid' => (string) Str::uuid(),
    ]);

    expect(fn () => PersonalAccessToken::query()->create([
        'tokenable_type' => User::class,
        'tokenable_id' => $user->getKey(),
        'name' => 'forged device token',
        'token' => hash('sha256', Str::random(40)),
        'abilities' => ['*'],
        'device_id' => $otherDevice->getKey(),
    ]))->toThrow(QueryException::class);

    expect($user->tokens()->exists())->toBeFalse();
});
