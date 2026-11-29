<?php

use App\\Models\\User;
use Illuminate\\Support\\Facades\\DB;

test('classifies legacy sessions on MariaDB without exposing session identifiers or payloads', function () {
    $user = User::factory()->create();
    $lastActivity = now()->timestamp;

    DB::table('sessions')->insert([
        [
            'id' => 'mariadb-authenticated-session',
            'user_id' => $user->getKey(),
            'ip_address' => '192.0.2.20',
            'user_agent' => 'MariaDB test browser',
            'payload' => base64_encode('mariadb-authenticated-payload'),
            'last_activity' => $lastActivity,
            'device_id' => null,
        ],
        [
            'id' => 'mariadb-anonymous-session',
            'user_id' => null,
            'ip_address' => '192.0.2.21',
            'user_agent' => 'MariaDB anonymous browser',
            'payload' => base64_encode('mariadb-anonymous-payload'),
            'last_activity' => $lastActivity,
            'device_id' => null,
        ],
        [
            'id' => 'mariadb-orphaned-session',
            'user_id' => 999999999,
            'ip_address' => '192.0.2.22',
            'user_agent' => 'MariaDB orphaned browser',
            'payload' => base64_encode('mariadb-orphaned-payload'),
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
        ->doesntExpectOutputToContain('mariadb-authenticated-session')
        ->doesntExpectOutputToContain('mariadb-authenticated-payload')
        ->doesntExpectOutputToContain('192.0.2.20')
        ->doesntExpectOutputToContain('MariaDB test browser')
        ->assertSuccessful();

    expect(DB::table('sessions')->whereNull('device_id')->count())->toBe(3);
});
