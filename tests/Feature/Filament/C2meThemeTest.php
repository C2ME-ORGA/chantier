<?php

use App\Filament\AvatarProviders\C2meAvatarProvider;
use App\Filament\Pages\Dashboard;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Filament\Facades\Filament;
use Filament\Support\Colors\Color;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;
use Illuminate\Contracts\Support\Htmlable;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function c2mePanelUser(string ...$permissions): User
{
    $user = User::factory()->create();

    if ($permissions !== []) {
        $user->givePermissionTo($permissions);
    }

    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

test('configure le thème Filament C2ME, la marque et la palette', function (): void {
    $panel = Filament::getPanel('admin');

    expect($panel->getViteTheme())->toBe('resources/css/filament/admin/theme.css')
        ->and($panel->getBrandName())->toBe('Chantier C2ME')
        ->and($panel->getBrandLogo())->toBeInstanceOf(Htmlable::class)
        ->and($panel->getDarkModeBrandLogo())->toBeInstanceOf(Htmlable::class)
        ->and($panel->getBrandLogoHeight())->toBe('2.5rem')
        ->and($panel->getFavicon())->toBe(asset('favicon.svg'))
        ->and($panel->getSidebarWidth())->toBe('16.5rem')
        ->and($panel->getCollapsedSidebarWidth())->toBe('4.5rem')
        ->and($panel->isSidebarCollapsibleOnDesktop())->toBeTrue()
        ->and($panel->hasCollapsibleNavigationGroups())->toBeTrue()
        ->and($panel->getDefaultAvatarProvider())->toBe(C2meAvatarProvider::class);

    $colors = $panel->getColors();

    expect($colors['primary'])->toBe([
        50 => '#F1F7FA',
        100 => '#DCEBF2',
        200 => '#B9D7E5',
        300 => '#8CBBD1',
        400 => '#5A97B4',
        500 => '#3A7A97',
        600 => '#2C617B',
        700 => '#244E63',
        800 => '#1E4051',
        900 => '#1A3543',
        950 => '#0F222C',
    ])
        ->and($colors['gray'])->toBe(Color::Slate)
        ->and($colors['success'])->toBe(Color::Emerald)
        ->and($colors['warning'])->toBe(Color::Amber)
        ->and($colors['danger'])->toBe(Color::Rose)
        ->and($colors['info'])->toBe(Color::Sky);

    expect($panel->getWidgets())
        ->toContain(AccountWidget::class)
        ->not->toContain(FilamentInfoWidget::class);

    expect($panel->getPages())->toContain(Dashboard::class);
});

test('charge le thème C2ME compilé sur la page de connexion', function (): void {
    $manifestPath = public_path('build/manifest.json');

    if (! is_file($manifestPath)) {
        $this->markTestSkipped('Manifest Vite absent : exécutez `npm run build` avant le test.');
    }

    if (is_file(public_path('hot'))) {
        $this->markTestSkipped('Serveur Vite actif (public/hot) : test du build ignoré.');
    }

    $manifest = json_decode((string) file_get_contents($manifestPath), true);

    expect($manifest)->toHaveKey('resources/css/filament/admin/theme.css');

    $this->get('/admin/login')
        ->assertOk()
        ->assertSee('build/'.$manifest['resources/css/filament/admin/theme.css']['file'], false)
        ->assertDontSee('/css/filament/filament/app.css', false)
        ->assertSee('/js/filament/filament/app.js', false)
        ->assertSee('/fonts/filament/', false)
        ->assertSee('favicon.svg', false)
        ->assertSee('Chantier C2ME');
});

test('organise la navigation par groupes C2ME dans le bon ordre', function (): void {
    $user = User::factory()->create();
    $user->assignRole('DIR');
    $user->saveAppAuthenticationSecret('test-totp-secret');

    $this->actingAs($user)
        ->get('/admin')
        ->assertOk()
        ->assertSeeInOrder([
            'Pilotage',
            'Tableau de bord',
            'Commercial',
            'Clients',
            'Doublons clients',
            'Champs personnalisés',
            'Documentaire',
            'Documents',
            'Administration',
            'Journal de sécurité global',
            'Gestion des appareils',
            'Mon compte',
            'Mes appareils',
            'Mon historique de sécurité',
        ], false);
});

test('respecte les permissions de navigation existantes', function (): void {
    $user = c2mePanelUser('identity.admin_panel.access');

    $this->actingAs($user)
        ->get('/admin')
        ->assertOk()
        ->assertSee('Mon compte')
        ->assertSee(route('filament.admin.pages.my-devices-page'), false)
        ->assertSee(route('filament.admin.pages.my-security-events-page'), false)
        ->assertDontSee(route('filament.admin.pages.clients'), false)
        ->assertDontSee(route('filament.admin.pages.documents'), false)
        ->assertDontSee(route('filament.admin.pages.security-events-page'), false)
        ->assertDontSee(route('filament.admin.pages.device-management-page'), false)
        ->assertDontSee(route('filament.admin.pages.clients.champs-personnalises'), false);
});

test('affiche le tableau de bord C2ME avec le compte utilisateur sans widget technique', function (): void {
    $user = User::factory()->create();
    $user->assignRole('DIR');
    $user->saveAppAuthenticationSecret('test-totp-secret');

    $response = $this->actingAs($user)
        ->get('/admin')
        ->assertOk()
        ->assertSee('Tableau de bord')
        ->assertSee('Indicateurs de pilotage')
        ->assertSee('Bienvenue sur Chantier C2ME')
        ->assertSee('Déconnexion');

    expect($response->getContent())
        ->not->toContain('fi-filament-info-widget')
        ->not->toContain('FilamentInfoWidget');
});

test('fournit un avatar local sans appel à un service externe', function (): void {
    $user = new User(['name' => 'Alice Martin']);

    $url = app(C2meAvatarProvider::class)->get($user);

    expect($url)->toStartWith('data:image/svg+xml;base64,')
        ->not->toContain('ui-avatars.com');

    $svg = base64_decode(substr($url, strlen('data:image/svg+xml;base64,')), true);

    expect($svg)->toBeString()
        ->toContain('>AM</text>');
});
