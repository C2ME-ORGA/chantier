<?php

use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\MultiFactorChallenge;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RbacCatalogSeeder::class);
});

test('redirige un visiteur non authentifié vers la page de connexion du panel', function () {
    $this->get('/admin')
        ->assertRedirect(route('filament.admin.auth.login'));
});

test('affiche la page de connexion du panel', function () {
    $this->get('/admin/login')
        ->assertOk();
});

test('charge le thème C2ME et les assets Filament sur la page de connexion', function () {
    $manifestPath = public_path('build/manifest.json');

    if (! is_file($manifestPath)) {
        $this->markTestSkipped('Manifest Vite absent : exécutez `npm run build` avant le test.');
    }

    if (is_file(public_path('hot'))) {
        $this->markTestSkipped('Serveur Vite actif (public/hot) : test du build ignoré.');
    }

    $manifest = json_decode((string) file_get_contents($manifestPath), true);

    $this->get('/admin/login')
        ->assertOk()
        ->assertSee('build/'.$manifest['resources/css/filament/admin/theme.css']['file'], false)
        ->assertDontSee('/css/filament/filament/app.css', false)
        ->assertSee('/js/filament/filament/app.js', false)
        ->assertSee('/fonts/filament/', false);

    expect(public_path('css/filament/filament/app.css'))->toBeFile()
        ->and(public_path('js/filament/filament/app.js'))->toBeFile()
        ->and(public_path('fonts/filament/filament/inter/index.css'))->toBeFile();
});

test('requires the TOTP challenge after validating the password', function () {
    $user = User::factory()->create();
    $user->assignRole('ADM');

    $provider = AppAuthentication::make();
    $secret = $provider->generateSecret();
    $provider->saveSecret($user, $secret);

    $component = Livewire::test(Login::class)
        ->fillForm([
            'email' => $user->email,
            'password' => 'password',
        ])
        ->call('authenticate')
        ->assertHasNoFormErrors();

    $component->assertSet('userUndertakingMultiFactorAuthentication', fn ($value) => filled($value));

    $this->assertGuest();

    $code = $provider->getCurrentCode($user, $secret);

    $component
        ->fillForm(['app' => ['code' => $code]], 'multiFactorChallengeForm')
        ->call('authenticate')
        ->assertHasNoFormErrors();

    $this->assertAuthenticatedAs($user);
});

test('rejects reuse of an already accepted TOTP code', function () {
    $user = User::factory()->create();
    $user->assignRole('ADM');

    $provider = AppAuthentication::make();
    $secret = $provider->generateSecret();
    $provider->saveSecret($user, $secret);
    $code = $provider->getCurrentCode($user, $secret);

    Livewire::test(Login::class)
        ->fillForm([
            'email' => $user->email,
            'password' => 'password',
        ])
        ->call('authenticate')
        ->assertHasNoFormErrors()
        ->fillForm(['app' => ['code' => $code]], 'multiFactorChallengeForm')
        ->call('authenticate')
        ->assertHasNoFormErrors();

    $this->assertAuthenticatedAs($user);

    $this->post(route('filament.admin.auth.logout'));

    $this->assertGuest();

    Livewire::test(Login::class)
        ->fillForm([
            'email' => $user->email,
            'password' => 'password',
        ])
        ->call('authenticate')
        ->assertHasNoFormErrors()
        ->fillForm(['app' => ['code' => $code]], 'multiFactorChallengeForm')
        ->call('authenticate')
        ->assertHasErrors(['data.multiFactor.app.code']);

    $this->assertGuest();
});

test('rate limits MFA challenges after five attempts', function () {
    $user = User::factory()->create();
    $user->assignRole('ADM');

    $provider = AppAuthentication::make();
    $provider->saveSecret($user, $provider->generateSecret());

    $challenge = MultiFactorChallenge::make();

    foreach (range(1, 5) as $attempt) {
        $challenge->hitRateLimiter($user);
    }

    $component = Livewire::test(Login::class)
        ->fillForm([
            'email' => $user->email,
            'password' => 'password',
        ])
        ->call('authenticate')
        ->assertHasNoFormErrors();

    $component
        ->fillForm(['app' => ['code' => '000000']], 'multiFactorChallengeForm')
        ->call('authenticate')
        ->assertNotified(__('filament-panels::auth/pages/login.notifications.throttled.title'));

    $this->assertGuest();
});

test('allows login with a one-time recovery code', function () {
    $user = User::factory()->create();
    $user->assignRole('ADM');

    $provider = AppAuthentication::make()->recoverable();
    $provider->saveSecret($user, $provider->generateSecret());

    $recoveryCode = 'recovery-code-for-login';
    $provider->saveRecoveryCodes($user, [$recoveryCode, 'unused-recovery-code']);

    $component = Livewire::test(Login::class)
        ->fillForm([
            'email' => $user->email,
            'password' => 'password',
        ])
        ->call('authenticate')
        ->assertHasNoFormErrors();

    $this->assertGuest();

    $component
        ->fillForm([
            'app' => [
                'useRecoveryCode' => true,
                'recoveryCode' => $recoveryCode,
            ],
        ], 'multiFactorChallengeForm')
        ->call('authenticate')
        ->assertHasNoFormErrors();

    $this->assertAuthenticatedAs($user);
    expect($user->fresh()->getAppAuthenticationRecoveryCodes())->toHaveCount(1);
});

test('redirects an authenticated user without MFA enrollment to mandatory setup', function () {
    $user = User::factory()->create();
    $user->assignRole('ADM');

    Livewire::test(Login::class)
        ->fillForm([
            'email' => $user->email,
            'password' => 'password',
        ])
        ->call('authenticate')
        ->assertHasNoFormErrors();

    $this->assertAuthenticatedAs($user);

    $this->get('/admin')
        ->assertRedirect(route('filament.admin.auth.multi-factor-authentication.set-up-required'));
});

test('rejects an invalid TOTP code without authenticating the user', function () {
    $user = User::factory()->create();
    $user->assignRole('ADM');

    $provider = AppAuthentication::make();
    $secret = $provider->generateSecret();
    $provider->saveSecret($user, $secret);
    $invalidCode = str_pad((string) (((int) $provider->getCurrentCode($user, $secret) + 500000) % 1000000), 6, '0', STR_PAD_LEFT);

    Livewire::test(Login::class)
        ->fillForm([
            'email' => $user->email,
            'password' => 'password',
        ])
        ->call('authenticate')
        ->assertHasNoFormErrors()
        ->fillForm(['app' => ['code' => $invalidCode]], 'multiFactorChallengeForm')
        ->call('authenticate')
        ->assertHasErrors(['data.multiFactor.app.code']);

    $this->assertGuest();
});

test('denies access to a user without the panel permission', function () {
    $user = User::factory()->create();

    expect($user->canAccessPanel(Filament::getPanel('admin')))->toBeFalse();
});

test('refuse l’accès direct au panel à un salarié authentifié sans permission panel', function () {
    $user = User::factory()->create();
    $user->assignRole('SAL');

    $this->actingAs($user)
        ->get('/admin')
        ->assertForbidden();
});

test('allows a user with panel permission and an enrolled MFA secret', function () {
    $user = User::factory()->create();
    $user->assignRole('ADM');
    $user->saveAppAuthenticationSecret('test-totp-secret');

    expect($user->canAccessPanel(Filament::getPanel('admin')))->toBeTrue();

    $this->actingAs($user)
        ->get('/admin')
        ->assertOk();
});

test('logs out an authorized user', function () {
    $user = User::factory()->create();
    $user->assignRole('ADM');

    $this->actingAs($user)
        ->post(route('filament.admin.auth.logout'))
        ->assertRedirect(route('filament.admin.auth.login'));

    $this->assertGuest();
});

test('redirects to login after logout', function () {
    $user = User::factory()->create();
    $user->assignRole('ADM');

    $this->actingAs($user)
        ->post(route('filament.admin.auth.logout'));

    $this->get('/admin')
        ->assertRedirect(route('filament.admin.auth.login'));
});
