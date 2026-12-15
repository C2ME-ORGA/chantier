<?php

use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Filament\Auth\Pages\PasswordReset\ResetPassword;
use Illuminate\Support\Facades\Password;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function c2meAuthScreensUser(): User
{
    $user = User::factory()->create();
    $user->assignRole('DIR');
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

it('harmonise les libellés de la demande de réinitialisation en français', function (): void {
    $this->get('/admin/password-reset/request')
        ->assertOk()
        ->assertSee('Adresse e-mail')
        ->assertSee("Envoyer l'e-mail")
        ->assertDontSee('Adresse Email')
        ->assertDontSee("Envoyer l'email");
});

it('harmonise les libellés du formulaire de nouveau mot de passe', function (): void {
    $user = User::factory()->create();
    $user->assignRole('DIR');
    $token = Password::broker('users')->createToken($user);

    Livewire::test(ResetPassword::class, [
        'email' => $user->email,
        'token' => $token,
    ])
        ->assertSee('Adresse e-mail')
        ->assertDontSee('Adresse Email');
});

it('harmonise les libellés du profil utilisateur', function (): void {
    $actor = c2meAuthScreensUser();

    $this->actingAs($actor)
        ->get('/admin/profile')
        ->assertOk()
        ->assertSee('Adresse e-mail')
        ->assertSee('Enregistrer les modifications')
        ->assertDontSee('Adresse Email')
        ->assertDontSee('Sauvegarder les modifications');
});
