<?php

use App\\Models\\User;
use Illuminate\\Support\\Facades\\DB;

test('classifies authenticated, anonymous and orphaned legacy sessions separately', function () {
    $user = User::factory()->create();
    $lastActivity = now()->timestamp;

    DB::table('sessions')->insert([
        [
            'id' => 'legacy-authenticated-session',
            'user_id' => $user->getKey(),
            'ip_address' => '192.0.2.10',
            'user_agent' => 'Legacy test browser',
            'payload' => base64_encode('authenticated-payload'),
            'last_activity' => $lastActivity,
            'device_id' => null,
        ],
        [
            'id' => 'legacy-anonymous-session',
            'user_id' => null,
            'ip_address' => '192.0.2.11',
            'user_agent' => 'Anonymous test browser',
            'payload' => base64_encode('anonymous-payload'),
            'last_activity' => $lastActivity,
            'device_id' => null,
        ],
        [
            'id' => 'legacy-orphaned-session',
            'user_id' => 999999999,
            'ip_address' => '192.0.2.12',
            'user_agent' => 'Orphaned test browser',
            'payload' => base64_encode('orphaned-payload'),
            'last_activity' => $lastActivity,
            'device_id' => null,
        ],
    ]);

    $this->artisan('identity:audit-legacy-sessions')
        ->expectsOutputToContain('Sessions historiques sans appareil : 3')
        ->expectsOutputToContain('Sessions authentifiées (utilisateur existant) : 1')
        ->expectsOutputToContain('Sessions anonymes (sans user_id) : 1')
        ->expectsOutputToContain('Sessions orphelines (utilisateur introuvable) : 1')
        ->expectsOutputToContain('Utilisateur #'.$user->getKey().' | '.$user->email)
        ->doesntExpectOutputToContain('legacy-authenticated-session')
        ->doesntExpectOutputToContain('authenticated-payload')
        ->doesntExpectOutputToContain('192.0.2.10')
        ->doesntExpectOutputToContain('Legacy test browser')
        ->assertExitCode(0);

    expect(DB::table('sessions')->whereNull('device_id')->count())->toBe(3);
});

test('reports when no legacy web session needs review', function () {
    $this->artisan('identity:audit-legacy-sessions')
        ->expectsOutputToContain('Sessions historiques sans appareil : 0')
        ->expectsOutputToContain('Sessions authentifiées (utilisateur existant) : 0')
        ->expectsOutputToContain('Sessions anonymes (sans user_id) : 0')
        ->expectsOutputToContain('Sessions orphelines (utilisateur introuvable) : 0')
        ->expectsOutputToContain('Aucune session Web authentifiée à examiner.')
        ->assertExitCode(0);
});
