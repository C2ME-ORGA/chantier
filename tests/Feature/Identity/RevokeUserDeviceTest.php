<?php

use App\Domains\Identity\Actions\RevokeUserDevice;
use App\Domains\Identity\Models\UserSecurityEvent;
use App\Domains\Identity\Notifications\DeviceRevokedNotification;
use App\Domains\Identity\Services\DeviceActivityTracker;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

beforeEach(function (): void {
    config(['session.driver' => 'database', 'session.connection' => null]);
});

test('revokes a device, its tokens and records a notification and security event', function (): void {
    $user = User::factory()->create();
    $uuid = (string) Str::uuid();
    $device = $user->devices()->create([
        'uuid' => $uuid,
        'name' => 'Chrome desktop',
        'trusted_at' => now(),
    ]);

    request()->cookies->set(DeviceActivityTracker::COOKIE_NAME, $uuid);
    $token = $user->createToken('test token')->accessToken;

    app(RevokeUserDevice::class)->handle($user, $device);

    expect($device->fresh()->revoked_at)->not->toBeNull()
        ->and($user->tokens()->whereKey($token->getKey())->exists())->toBeFalse()
        ->and(UserSecurityEvent::query()->where('event', 'device.revoked')->count())->toBe(1)
        ->and(UserSecurityEvent::query()->where('event', 'token.revoked')->count())->toBe(1)
        ->and($user->notifications()->where('type', DeviceRevokedNotification::class)->count())->toBe(1);
});

test('refuses to revoke another users device', function (): void {
    $owner = User::factory()->create();
    $actor = User::factory()->create();
    $device = $owner->devices()->create(['uuid' => (string) Str::uuid()]);

    expect(fn () => app(RevokeUserDevice::class)->handle($actor, $device))
        ->toThrow(AuthorizationException::class);

    expect($device->fresh()->revoked_at)->toBeNull()
        ->and($owner->notifications()->count())->toBe(0)
        ->and(UserSecurityEvent::query()->count())->toBe(0);
});

test('repeated revocation is idempotent and does not duplicate records', function (): void {
    $user = User::factory()->create();
    $device = $user->devices()->create(['uuid' => (string) Str::uuid()]);

    app(RevokeUserDevice::class)->handle($user, $device);
    app(RevokeUserDevice::class)->handle($user, $device->fresh());

    expect(UserSecurityEvent::query()->where('event', 'device.revoked')->count())->toBe(1)
        ->and($user->notifications()->where('type', DeviceRevokedNotification::class)->count())->toBe(1);
});

test('deletes every database session associated with the revoked device', function (): void {
    $user = User::factory()->create();
    $device = $user->devices()->create(['uuid' => (string) Str::uuid()]);

    DB::table(config('session.table', 'sessions'))->insert([
        'id' => (string) Str::uuid(),
        'user_id' => $user->getKey(),
        'device_id' => $device->getKey(),
        'ip_address' => '127.0.0.1',
        'user_agent' => 'Pest',
        'payload' => '',
        'last_activity' => now()->timestamp,
    ]);

    app(RevokeUserDevice::class)->handle($user, $device);

    expect(DB::table(config('session.table', 'sessions'))
        ->where('device_id', $device->getKey())->exists())->toBeFalse()
        ->and(UserSecurityEvent::query()->where('event', 'session.revoked')->count())->toBe(1);
});

test('fails closed when the configured session driver cannot revoke database sessions', function (): void {
    $user = User::factory()->create();
    $device = $user->devices()->create(['uuid' => (string) Str::uuid()]);
    config(['session.driver' => 'array']);

    expect(fn () => app(RevokeUserDevice::class)->handle($user, $device))
        ->toThrow(LogicException::class, 'SESSION_DRIVER=database');

    expect($device->fresh()->revoked_at)->toBeNull()
        ->and(UserSecurityEvent::query()->count())->toBe(0);
});

test('fails closed when sessions use a different database connection', function (): void {
    $user = User::factory()->create();
    $device = $user->devices()->create(['uuid' => (string) Str::uuid()]);
    config(['session.connection' => 'secondary']);

    expect(fn () => app(RevokeUserDevice::class)->handle($user, $device))
        ->toThrow(LogicException::class, 'identique');

    expect($device->fresh()->revoked_at)->toBeNull()
        ->and(UserSecurityEvent::query()->count())->toBe(0);
});

test('rejects API access when the bearer token belongs to a revoked device', function (): void {
    $user = User::factory()->create();
    $uuid = (string) Str::uuid();
    $device = $user->devices()->create([
        'uuid' => $uuid,
        'trusted_at' => now(),
    ]);

    request()->cookies->set(DeviceActivityTracker::COOKIE_NAME, $uuid);
    $newToken = $user->createToken('revoked device token');

    app(RevokeUserDevice::class)->handle($user, $device);

    $this->withToken($newToken->plainTextToken)
        ->getJson('/api/user')
        ->assertUnauthorized();
});

test('rejects legacy API tokens without a device association', function (): void {
    $user = User::factory()->create();
    $plainSecret = Str::random(40);
    $tokenId = DB::table('personal_access_tokens')->insertGetId([
        'tokenable_type' => User::class,
        'tokenable_id' => $user->getKey(),
        'name' => 'legacy unbound token',
        'token' => hash('sha256', $plainSecret),
        'abilities' => json_encode(['*'], JSON_THROW_ON_ERROR),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->withToken($tokenId.'|'.$plainSecret)
        ->getJson('/api/user')
        ->assertUnauthorized();
});
