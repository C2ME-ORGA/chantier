<?php

use App\Domains\Identity\Services\DeviceActivityTracker;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

function issueDeviceBoundSanctumToken(User $user, string $name): string
{
    $uuid = (string) Str::uuid();

    $user->devices()->create([
        'uuid' => $uuid,
        'name' => 'Test client',
        'device_type' => 'browser',
        'trusted_at' => now(),
    ]);

    request()->cookies->set(DeviceActivityTracker::COOKIE_NAME, $uuid);

    return $user->createToken($name)->plainTextToken;
}

test('crée un token personnel associé à un appareil actif', function () {
    $user = User::factory()->create();

    $plainTextToken = issueDeviceBoundSanctumToken($user, 'api-test');
    [, $tokenSecret] = explode('|', $plainTextToken, 2);
    $token = $user->tokens()->where('name', 'api-test')->sole();

    expect($plainTextToken)->toBeString()->not->toBeEmpty()
        ->and($token->tokenable_id)->toBe($user->getKey())
        ->and($token->token)->toBe(hash('sha256', $tokenSecret))
        ->and($token->device_id)->not->toBeNull();

    $this->assertDatabaseHas('personal_access_tokens', [
        'tokenable_type' => User::class,
        'tokenable_id' => $user->getKey(),
        'name' => 'api-test',
        'device_id' => $token->device_id,
    ]);
});

test('refuse la création d un token sans appareil actif associé', function () {
    $user = User::factory()->create();

    expect(fn () => $user->createToken('api-test'))
        ->toThrow(AuthorizationException::class);

    expect($user->tokens()->exists())->toBeFalse();
});

test('authentifie une requête avec un Bearer Token valide et associé', function () {
    $user = User::factory()->create();
    $plainTextToken = issueDeviceBoundSanctumToken($user, 'api-test');

    $this->withToken($plainTextToken)
        ->getJson('/api/user')
        ->assertOk()
        ->assertJsonPath('id', $user->getKey())
        ->assertJsonPath('email', $user->email)
        ->assertJsonMissingPath('password');
});

test('refuse un Bearer Token invalide', function () {
    $this->withToken('token-invalide')
        ->getJson('/api/user')
        ->assertUnauthorized();
});

test('révoque un token sans affecter les autres tokens de l utilisateur', function () {
    $user = User::factory()->create();
    $revokedToken = issueDeviceBoundSanctumToken($user, 'api-test-revoque');
    $activeToken = issueDeviceBoundSanctumToken($user, 'api-test-actif');
    $revokedTokenModel = $user->tokens()->where('name', 'api-test-revoque')->sole();

    $this->withToken($revokedToken)
        ->getJson('/api/user')
        ->assertOk();

    $revokedTokenModel->delete();

    $this->assertDatabaseMissing('personal_access_tokens', [
        'id' => $revokedTokenModel->getKey(),
    ]);

    // Chaque requête HTTP réelle repart d'un guard vierge ; ces assertions
    // enchaînent plusieurs requêtes dans le même processus de test.
    app('auth')->forgetGuards();

    $this->withToken($revokedToken)
        ->getJson('/api/user')
        ->assertUnauthorized();

    app('auth')->forgetGuards();

    $this->withToken($activeToken)
        ->getJson('/api/user')
        ->assertOk();
});

test('expire un token après 30 jours', function () {
    expect(config('sanctum.expiration'))->toBe(60 * 24 * 30);

    $user = User::factory()->create();
    $plainTextToken = issueDeviceBoundSanctumToken($user, 'api-test');

    $this->travel(29)->days();

    $this->withToken($plainTextToken)
        ->getJson('/api/user')
        ->assertOk();

    $this->travel(2)->days();

    app('auth')->forgetGuards();

    $this->withToken($plainTextToken)
        ->getJson('/api/user')
        ->assertUnauthorized();
});

test('refuse l accès anonyme aux routes protégées par Sanctum', function () {
    $this->getJson('/api/user')->assertUnauthorized();
});

test('conserve les rôles et permissions Spatie pour un utilisateur authentifié par token', function () {
    $permission = Permission::create(['name' => 'chantiers.consulter']);
    $role = Role::create(['name' => 'conducteur']);
    $role->givePermissionTo($permission);

    $user = User::factory()->create();
    $user->assignRole($role);
    $plainTextToken = issueDeviceBoundSanctumToken($user, 'api-test');

    Route::middleware('auth:sanctum')->get('/api/permission-check', function (Request $request) {
        return response()->json([
            'has_role' => $request->user()->hasRole('conducteur'),
            'has_permission' => $request->user()->hasPermissionTo('chantiers.consulter'),
        ]);
    });

    $this->withToken($plainTextToken)
        ->getJson('/api/permission-check')
        ->assertOk()
        ->assertJson([
            'has_role' => true,
            'has_permission' => true,
        ]);
});
