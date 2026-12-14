<?php

use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

it('crée un compte administrateur de test avec le rôle Direction existant', function (): void {
    $this->seed(RbacCatalogSeeder::class);

    $existing = User::factory()->create([
        'name' => 'Compte Existant',
        'email' => 'existing@example.test',
    ]);
    $existingSnapshot = $existing->fresh()->getAttributes();
    $password = Str::password(24);

    $this->artisan('app:create-admin-test')
        ->expectsQuestion('Nom affiché de l’administrateur de test', 'Administrateur Test')
        ->expectsQuestion('Adresse e-mail de test', 'admin-test@example.test')
        ->expectsQuestion('Mot de passe (minimum 12 caractères)', $password)
        ->expectsQuestion('Confirmer le mot de passe', $password)
        ->assertExitCode(0);

    $user = User::query()->where('email', 'admin-test@example.test')->sole();

    expect($user->name)->toBe('Administrateur Test')
        ->and(Hash::check($password, $user->password))->toBeTrue()
        ->and(Auth::validate(['email' => 'admin-test@example.test', 'password' => $password]))->toBeTrue()
        ->and($user->hasRole('DIR'))->toBeTrue()
        ->and($user->can('identity.admin_panel.access'))->toBeTrue()
        ->and($user->can('clients.clients.view'))->toBeTrue()
        ->and($user->can('clients.clients.update'))->toBeTrue()
        ->and($user->can('clients.clients.archive'))->toBeTrue()
        ->and($user->can('clients.clients.merge'))->toBeTrue()
        ->and($user->canAccessPanel(Filament::getPanel('admin')))->toBeTrue()
        ->and($user->email_verified_at)->not->toBeNull()
        ->and(User::query()->count())->toBe(2)
        ->and($existing->fresh()->getAttributes())->toBe($existingSnapshot);

    $this->actingAs($user)
        ->get('/admin')
        ->assertRedirect(route('filament.admin.auth.multi-factor-authentication.set-up-required'));
});

it('refuse une adresse e-mail déjà utilisée sans modifier le compte existant', function (): void {
    $this->seed(RbacCatalogSeeder::class);

    $existing = User::factory()->create([
        'name' => 'Compte Existant',
        'email' => 'existing@example.test',
    ]);
    $existingSnapshot = $existing->fresh()->getAttributes();

    $this->artisan('app:create-admin-test')
        ->expectsQuestion('Nom affiché de l’administrateur de test', 'Administrateur Test')
        ->expectsQuestion('Adresse e-mail de test', 'existing@example.test')
        ->expectsOutputToContain('déjà utilisée')
        ->assertExitCode(1);

    expect(User::query()->count())->toBe(1)
        ->and($existing->fresh()->getAttributes())->toBe($existingSnapshot)
        ->and($existing->fresh()->hasRole('DIR'))->toBeFalse();
});

it('refuse un mot de passe trop court', function (): void {
    $this->seed(RbacCatalogSeeder::class);

    $this->artisan('app:create-admin-test')
        ->expectsQuestion('Nom affiché de l’administrateur de test', 'Administrateur Test')
        ->expectsQuestion('Adresse e-mail de test', 'admin-test@example.test')
        ->expectsQuestion('Mot de passe (minimum 12 caractères)', 'short')
        ->expectsQuestion('Confirmer le mot de passe', 'short')
        ->expectsOutputToContain('12')
        ->assertExitCode(1);

    expect(User::query()->count())->toBe(0);
});

it('refuse une confirmation de mot de passe différente', function (): void {
    $this->seed(RbacCatalogSeeder::class);

    $password = Str::password(24);

    $this->artisan('app:create-admin-test')
        ->expectsQuestion('Nom affiché de l’administrateur de test', 'Administrateur Test')
        ->expectsQuestion('Adresse e-mail de test', 'admin-test@example.test')
        ->expectsQuestion('Mot de passe (minimum 12 caractères)', $password)
        ->expectsQuestion('Confirmer le mot de passe', $password.'-different')
        ->expectsOutputToContain('ne correspondent pas')
        ->assertExitCode(1);

    expect(User::query()->count())->toBe(0);
});

it('refuse de créer un compte lorsque le rôle Direction est absent', function (): void {
    $this->artisan('app:create-admin-test')
        ->expectsOutputToContain('rôle DIR est introuvable')
        ->assertExitCode(1);

    expect(User::query()->count())->toBe(0);
});

it('refuse toute création en production', function (): void {
    $this->app['env'] = 'production';

    $this->artisan('app:create-admin-test')
        ->expectsOutputToContain('production')
        ->assertExitCode(1);

    expect(User::query()->count())->toBe(0);
});
