<?php

use App\Domains\Identity\Models\UserSecurityEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

test('MariaDB conserve les événements lorsque leur appareil est purgé', function (): void {
    $user = User::factory()->create();
    $device = $user->devices()->create([
        'uuid' => (string) Str::uuid(),
        'revoked_at' => now()->subMonths(13),
    ]);

    $event = UserSecurityEvent::query()->create([
        'user_id' => $user->getKey(),
        'user_device_id' => $device->getKey(),
        'event' => 'device.revoked',
        'channel' => 'web',
        'occurred_at' => now()->subMonths(2),
    ]);

    DB::table('user_devices')->where('id', $device->getKey())->delete();

    expect(UserSecurityEvent::query()->whereKey($event->getKey())->value('user_device_id'))->toBeNull();
});

test('MariaDB persiste les métadonnées de conservation', function (): void {
    $columns = DB::getSchemaBuilder()->getColumnListing('user_security_events');

    expect($columns)->toContain('preserved_at', 'preservation_reason');

    $event = UserSecurityEvent::query()->create([
        'event' => 'login.failed',
        'channel' => 'web',
        'occurred_at' => now()->subYears(2),
    ]);

    DB::table('user_security_events')->where('id', $event->getKey())->update([
        'preserved_at' => now(),
        'preservation_reason' => 'Investigation MariaDB',
    ]);

    expect(DB::table('user_security_events')->where('id', $event->getKey())->value('preservation_reason'))
        ->toBe('Investigation MariaDB');
});


test('MariaDB exécute la purge réelle avec seuil strict, préservation et appareils révoqués', function (): void {
    $now = Illuminate\\Support\\Carbon::parse('2026-11-29 12:00:00');
    Illuminate\\Support\\Carbon::setTestNow($now);

    try {
        $user = User::factory()->create();
        $expiredEvent = UserSecurityEvent::query()->create([
            'event' => 'login.failed',
            'channel' => 'web',
            'occurred_at' => $now->copy()->subMonths(12)->subSecond(),
        ]);
        $boundaryEvent = UserSecurityEvent::query()->create([
            'event' => 'login.failed',
            'channel' => 'web',
            'occurred_at' => $now->copy()->subMonths(12),
        ]);
        $preservedEvent = UserSecurityEvent::query()->create([
            'event' => 'login.failed',
            'channel' => 'web',
            'occurred_at' => $now->copy()->subYears(2),
        ]);

        app(\\App\\Domains\\Identity\\Actions\\PreserveSecurityEvent::class)
            ->handle($preservedEvent, 'Investigation MariaDB CHAN-45');

        $expiredDevice = $user->devices()->create([
            'uuid' => (string) Str::uuid(),
            'revoked_at' => $now->copy()->subMonths(13),
        ]);
        $activeDevice = $user->devices()->create([
            'uuid' => (string) Str::uuid(),
        ]);
        $deviceEvent = UserSecurityEvent::query()->create([
            'user_id' => $user->getKey(),
            'user_device_id' => $expiredDevice->getKey(),
            'event' => 'device.revoked',
            'channel' => 'web',
            'occurred_at' => $now->copy()->subMonths(2),
        ]);

        $this->artisan('identity:purge-security-events', [
            '--execute' => true,
            '--chunk' => 1,
        ])
            ->expectsOutputToContain('Événements supprimés : 1')
            ->expectsOutputToContain('Appareils révoqués supprimés : 1')
            ->assertSuccessful();

        expect(UserSecurityEvent::query()->whereKey($expiredEvent->getKey())->exists())->toBeFalse()
            ->and(UserSecurityEvent::query()->whereKey($boundaryEvent->getKey())->exists())->toBeTrue()
            ->and(UserSecurityEvent::query()->whereKey($preservedEvent->getKey())->exists())->toBeTrue()
            ->and(UserSecurityEvent::query()->whereKey($deviceEvent->getKey())->value('user_device_id'))->toBeNull()
            ->and(\\App\\Domains\\Identity\\Models\\UserDevice::query()->whereKey($expiredDevice->getKey())->exists())->toBeFalse()
            ->and(\\App\\Domains\\Identity\\Models\\UserDevice::query()->whereKey($activeDevice->getKey())->exists())->toBeTrue();
    } finally {
        Illuminate\\Support\\Carbon::setTestNow();
    }
});
