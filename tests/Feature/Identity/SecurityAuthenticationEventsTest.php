<?php

use App\Domains\Identity\Actions\RecordSecurityEvent;
use App\Domains\Identity\Services\DeviceActivityTracker;
use App\Models\User;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

it('journalise les connexions et déconnexions Web via les événements Laravel', function (): void {
    $user = User::factory()->create();

    Event::dispatch(new Login('web', $user, false));
    Event::dispatch(new Logout('web', $user));

    expect($user->fresh()->securityEvents()->orderBy('id')->pluck('event')->all())
        ->toBe(['login.succeeded', 'logout.succeeded'])
        ->and($user->fresh()->securityEvents()->pluck('channel')->unique()->all())
        ->toBe(['web']);
});

it('journalise un échec Web sans conserver les identifiants soumis', function (): void {
    $user = User::factory()->create();

    Event::dispatch(new Failed('web', $user, [
        'email' => $user->email,
        'password' => 'must-not-be-recorded',
    ]));

    $event = $user->fresh()->securityEvents()->sole();

    expect($event->event)->toBe('login.failed')
        ->and($event->channel)->toBe('web')
        ->and($event->context)->toBe([
            'method' => 'password_or_guard',
            'failure_code' => 'authentication_failed',
            'source' => 'laravel_auth',
        ])
        ->and(json_encode($event->context))->not->toContain('must-not-be-recorded')
        ->and(json_encode($event->context))->not->toContain($user->email);
});

it('journalise les connexions API sans enregistrer de secret de token', function (): void {
    $user = User::factory()->create();

    Event::dispatch(new Login('sanctum', $user, false));

    $event = $user->fresh()->securityEvents()->sole();

    expect($event->event)->toBe('login.succeeded')
        ->and($event->channel)->toBe('api')
        ->and($event->context)->toBe([
            'method' => 'password_or_guard',
            'source' => 'laravel_auth',
        ]);
});

it('associe un événement de connexion à l’appareil actif déjà connu', function (): void {
    $user = User::factory()->create();
    $uuid = (string) Str::uuid();
    $device = $user->devices()->create([
        'uuid' => $uuid,
        'trusted_at' => now(),
    ]);

    request()->cookies->set(DeviceActivityTracker::COOKIE_NAME, $uuid);

    Event::dispatch(new Login('web', $user, false));

    $event = $user->fresh()->securityEvents()->sole();

    expect($event->event)->toBe('login.succeeded')
        ->and($event->user_device_id)->toBe($device->getKey())
        ->and($event->channel)->toBe('web');
});

it('ne duplique pas la journalisation du login Filament géré après le MFA', function (): void {
    $user = User::factory()->create();

    request()->server->set('REQUEST_URI', '/admin/login');
    Event::dispatch(new Login('web', $user, false));

    expect($user->fresh()->securityEvents()->count())->toBe(0);
});

it('journalise la création et la révocation d’un token Sanctum', function (): void {
    $user = User::factory()->create();
    $uuid = (string) Str::uuid();

    $user->devices()->create([
        'uuid' => $uuid,
        'name' => 'Security event test browser',
        'trusted_at' => now(),
    ]);

    request()->cookies->set(DeviceActivityTracker::COOKIE_NAME, $uuid);

    $token = $user->createToken('integration-test');
    $createdEvent = $user->fresh()->securityEvents()->where('event', 'token.created')->sole();

    expect($createdEvent->channel)->toBe('api')
        ->and($createdEvent->context)->toHaveKey('source', 'sanctum');

    $token->accessToken->delete();

    $revokedEvent = $user->fresh()->securityEvents()->where('event', 'token.revoked')->sole();

    expect($revokedEvent->channel)->toBe('api')
        ->and($revokedEvent->context)->toHaveKey('source', 'sanctum')
        ->and($revokedEvent->context)->not->toHaveKey('token');
});

it('enregistre les métadonnées réseau et filtre les secrets du contexte', function (): void {
    $user = User::factory()->create();
    $occurredAt = Carbon::parse('2026-11-29 10:15:00');

    request()->server->set('REMOTE_ADDR', '203.0.113.42');
    request()->headers->set('User-Agent', 'CHAN-45 security test agent');

    $event = app(RecordSecurityEvent::class)->handle(
        'login.failed',
        'web',
        $user,
        context: [
            'method' => 'password',
            'source' => 'security_test',
            'password' => 'must-not-be-recorded',
            'token' => 'secret-token',
            'authorization' => 'Bearer secret',
            'nested' => ['password' => 'nested-secret'],
        ],
        occurredAt: $occurredAt,
    );

    expect($event->ip_address)->toBe('203.0.113.42')
        ->and($event->user_agent)->toBe('CHAN-45 security test agent')
        ->and($event->occurred_at->equalTo($occurredAt))->toBeTrue()
        ->and($event->context)->toBe([
            'method' => 'password',
            'source' => 'security_test',
        ])
        ->and(json_encode($event->context))->not->toContain('must-not-be-recorded')
        ->and(json_encode($event->context))->not->toContain('secret-token')
        ->and(json_encode($event->context))->not->toContain('nested-secret');
});
