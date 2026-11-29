<?php

use App\Domains\Identity\Services\DeviceActivityTracker;
use App\Models\User;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

function issueMariaDbDeviceBoundToken(User $user, string $name): string
{
    $uuid = (string) Str::uuid();

    $user->devices()->create([
        'uuid' => $uuid,
        'name' => 'MariaDB test client',
        'device_type' => 'browser',
        'trusted_at' => now(),
    ]);

    request()->cookies->set(DeviceActivityTracker::COOKIE_NAME, $uuid);

    return $user->createToken($name)->plainTextToken;
}

test('applique le schéma des tokens personnels sur MariaDB', function () {
    expect(Schema::hasTable('personal_access_tokens'))->toBeTrue()
        ->and(Schema::hasColumns('personal_access_tokens', [
            'id',
            'tokenable_type',
            'tokenable_id',
            'name',
            'token',
            'abilities',
            'device_id',
            'last_used_at',
            'expires_at',
            'created_at',
            'updated_at',
        ]))->toBeTrue();
});

test('authentifie et révoque un token personnel associé sur MariaDB', function () {
    $user = User::factory()->create();
    $plainTextToken = issueMariaDbDeviceBoundToken($user, 'mariadb-api-test');

    $this->withToken($plainTextToken)
        ->getJson('/api/user')
        ->assertOk()
        ->assertJsonPath('email', $user->email);

    $token = $user->tokens()->where('name', 'mariadb-api-test')->sole();
    $token->delete();

    // Chaque requête HTTP réelle repart d'un guard vierge ; ces assertions
    // enchaînent plusieurs requêtes dans le même processus de test.
    app('auth')->forgetGuards();

    $this->withToken($plainTextToken)
        ->getJson('/api/user')
        ->assertUnauthorized();
});
