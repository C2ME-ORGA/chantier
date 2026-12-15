<?php

use App\Domains\Identity\Models\UserDevice;
use App\Domains\Identity\Models\UserSecurityEvent;
use App\Filament\Pages\DeviceManagementPage;
use App\Filament\Pages\MyDevicesPage;
use App\Filament\Pages\MySecurityEventsPage;
use App\Filament\Pages\SecurityEventsPage;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

function identityInterfaceUser(string $role = 'DIR'): User
{
    $user = User::factory()->create();
    $user->assignRole($role);
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function identityInterfaceDevice(User $user, array $attributes = []): UserDevice
{
    return UserDevice::query()->create(array_merge([
        'user_id' => $user->getKey(),
        'uuid' => (string) str()->uuid(),
        'name' => 'Poste de contrôle',
        'platform' => 'Windows',
        'device_type' => 'browser',
        'trusted_at' => now(),
        'last_seen_at' => now(),
    ], $attributes));
}

function identityInterfaceEvent(User $user, array $attributes = []): UserSecurityEvent
{
    return $user->securityEvents()->create(array_merge([
        'event' => 'login.succeeded',
        'channel' => 'filament',
        'ip_address' => '127.0.0.1',
        'occurred_at' => now(),
    ], $attributes));
}

it('affiche les titres français et les en-têtes C2ME des quatre pages de sécurité', function (): void {
    $actor = identityInterfaceUser();

    $this->actingAs($actor)
        ->get(SecurityEventsPage::getUrl())
        ->assertOk()
        ->assertSee('Journal de sécurité global')
        ->assertSee('Administration · Sécurité')
        ->assertSee('c2me-page-header', escape: false)
        ->assertSee('c2me-identity-page', escape: false)
        ->assertDontSee('Security Events Page');

    $this->actingAs($actor)
        ->get(DeviceManagementPage::getUrl())
        ->assertOk()
        ->assertSee('Gestion des appareils')
        ->assertSee('Administration · Sécurité')
        ->assertSee('c2me-page-header', escape: false)
        ->assertSee('c2me-identity-page', escape: false)
        ->assertDontSee('Device Management Page');

    $this->actingAs($actor)
        ->get(MyDevicesPage::getUrl())
        ->assertOk()
        ->assertSee('Mes appareils')
        ->assertSee('Mon compte · Sécurité')
        ->assertSee('c2me-page-header', escape: false)
        ->assertDontSee('My Devices Page');

    $this->actingAs($actor)
        ->get(MySecurityEventsPage::getUrl())
        ->assertOk()
        ->assertSee('Mon historique de sécurité')
        ->assertSee('Mon compte · Sécurité')
        ->assertSee('c2me-page-header', escape: false)
        ->assertDontSee('My Security Events Page');
});

it('présente les libellés métier des événements, canaux et appareils', function (): void {
    $actor = identityInterfaceUser();
    $device = identityInterfaceDevice($actor);
    $event = identityInterfaceEvent($actor, [
        'user_device_id' => $device->getKey(),
        'event' => 'device.registered',
        'channel' => 'filament',
    ]);
    $loginEvent = identityInterfaceEvent($actor, [
        'event' => 'mfa.challenge.succeeded',
    ]);

    Livewire::actingAs($actor)
        ->test(SecurityEventsPage::class)
        ->assertSee('Journal de sécurité global')
        ->assertTableColumnFormattedStateSet('event', 'Nouvel appareil enregistré', $event)
        ->assertTableColumnFormattedStateSet('event', 'Validation MFA réussie', $loginEvent)
        ->assertTableColumnFormattedStateSet('channel', 'Filament', $event);

    Livewire::actingAs($actor)
        ->test(MySecurityEventsPage::class)
        ->assertSee('Mon historique de sécurité')
        ->assertTableColumnFormattedStateSet('event', 'Nouvel appareil enregistré', $event)
        ->assertTableColumnFormattedStateSet('event', 'Validation MFA réussie', $loginEvent)
        ->assertTableColumnFormattedStateSet('channel', 'Filament', $event);
});

it('affiche les états Actif et Révoqué ainsi que le type lisible des appareils', function (): void {
    $actor = identityInterfaceUser();
    $activeDevice = identityInterfaceDevice($actor, ['name' => 'Poste actif']);
    $revokedDevice = identityInterfaceDevice($actor, [
        'name' => 'Poste révoqué',
        'revoked_at' => now(),
    ]);

    Livewire::actingAs($actor)
        ->test(MyDevicesPage::class)
        ->assertSee('Mes appareils')
        ->assertTableColumnFormattedStateSet('device_type', 'Navigateur web', $activeDevice)
        ->assertTableColumnFormattedStateSet('revoked_at', 'Actif', $activeDevice)
        ->assertTableColumnFormattedStateSet('revoked_at', 'Révoqué', $revokedDevice)
        ->assertActionVisible(TestAction::make('revoke')->table($activeDevice))
        ->assertActionHidden(TestAction::make('revoke')->table($revokedDevice));

    Livewire::actingAs($actor)
        ->test(DeviceManagementPage::class)
        ->assertSee('Gestion des appareils')
        ->assertTableColumnFormattedStateSet('device_type', 'Navigateur web', $activeDevice)
        ->assertTableColumnFormattedStateSet('revoked_at', 'Actif', $activeDevice)
        ->assertTableColumnFormattedStateSet('revoked_at', 'Révoqué', $revokedDevice)
        ->assertActionVisible(TestAction::make('revoke')->table($activeDevice));
});

it('affiche les états vides C2ME et conserve les actions et filtres', function (): void {
    $actor = identityInterfaceUser();
    $device = identityInterfaceDevice($actor);

    Livewire::actingAs($actor)
        ->test(SecurityEventsPage::class)
        ->assertSee('Aucun événement de sécurité')
        ->assertSee('c2me-empty-state', escape: false)
        ->assertSee('Filtres');

    Livewire::actingAs($actor)
        ->test(DeviceManagementPage::class)
        ->assertSee('Gestion des appareils')
        ->assertSee('Filtres')
        ->assertActionVisible(TestAction::make('revoke')->table($device));

    Livewire::actingAs($actor)
        ->test(MySecurityEventsPage::class)
        ->assertSee('c2me-empty-state', escape: false)
        ->assertSee('Aucun événement de sécurité');
});

it('affiche l’état vide C2ME sur les pages personnelles sans appareil', function (): void {
    $actor = identityInterfaceUser();

    Livewire::actingAs($actor)
        ->test(MyDevicesPage::class)
        ->assertSee('Mes appareils')
        ->assertSee('Aucun appareil enregistré')
        ->assertSee('c2me-empty-state', escape: false);

    Livewire::actingAs($actor)
        ->test(DeviceManagementPage::class)
        ->assertSee('Gestion des appareils')
        ->assertSee('Aucun appareil enregistré')
        ->assertSee('c2me-empty-state', escape: false);
});
