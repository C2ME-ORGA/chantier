<?php

use App\\Models\\User;
use Illuminate\\Support\\Facades\\DB;

test('inventories authenticated legacy web sessions without exposing session identifiers or payloads', function () {
    $user = User::factory()->create();
    $sessionId = 'legacy-session-secret-id';
    $payload = base64_encode('sensitive-session-payload');
    $lastActivity = now()->timestamp;

    DB::table('sessions')->insert([
        'id' => $sessionId,
        'user_id' => $user->getKey(),
        'ip_address' => '192.0.2.10',
        'user_agent' => 'Legacy test browser',
        'payload' => $payload,
        'last_activity' => $lastActivity,
        'device_id' => null,
    ]);

    $this->artisan('identity:audit-legacy-sessions')
        ->expectsOutputToContain('Sessions historiques sans appareil : 1')
        ->expectsOutputToContain('Sessions authentifiées : 1')
        ->expectsTable(
            ['ID utilisateur', 'E-mail', 'Dernière activité'],
            [[
                $user->getKey(),
                $user->email,
                date('Y-m-d H:i:s', $lastActivity),
            ]],
        )
        ->doesntExpectOutputToContain($sessionId)
        ->doesntExpectOutputToContain($payload)
        ->doesntExpectOutputToContain('192.0.2.10')
        ->assertExitCode(0);

    expect(DB::table('sessions')->where('id', $sessionId)->value('device_id'))
        ->toBeNull();
});

test('reports when no legacy web session needs review', function () {
    $this->artisan('identity:audit-legacy-sessions')
        ->expectsOutputToContain('Sessions historiques sans appareil : 0')
        ->expectsOutputToContain('Aucune session Web authentifiée à examiner.')
        ->assertExitCode(0);
});
