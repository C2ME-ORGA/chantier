<?php

namespace App\Providers\Filament;

use App\Filament\Auth\TrackedLogin;
use App\Filament\AvatarProviders\C2meAvatarProvider;
use App\Filament\Pages\MyDevicesPage;
use App\Filament\Pages\MySecurityEventsPage;
use App\Http\Controllers\Documents\DownloadDocumentVersionController;
use App\Http\Middleware\TrackAuthenticatedDevice;
use Filament\Actions\Action;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Filament\Widgets\AccountWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->brandName('Chantier C2ME')
            ->brandLogo(fn () => view('components.c2me.brand-logo', ['variant' => 'light']))
            ->darkModeBrandLogo(fn () => view('components.c2me.brand-logo', ['variant' => 'dark']))
            ->brandLogoHeight('2.5rem')
            ->favicon(fn (): string => asset('favicon.svg'))
            ->login(TrackedLogin::class)
            ->passwordReset()
            ->authGuard('web')
            ->authPasswordBroker('users')
            ->profile()
            ->defaultAvatarProvider(C2meAvatarProvider::class)
            ->multiFactorAuthenticationRequiredMiddlewareName(TrackAuthenticatedDevice::class)
            ->multiFactorAuthentication([
                AppAuthentication::make()
                    ->brandName('C2ME')
                    ->recoverable(),
            ], isRequired: true)
            ->colors([
                'primary' => [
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
                ],
                'gray' => Color::Slate,
                'info' => Color::Sky,
                'success' => Color::Emerald,
                'warning' => Color::Amber,
                'danger' => Color::Rose,
            ])
            ->sidebarCollapsibleOnDesktop()
            ->sidebarWidth('16.5rem')
            ->collapsedSidebarWidth('4.5rem')
            ->collapsibleNavigationGroups()
            ->navigationGroups([
                'Pilotage' => NavigationGroup::make('Pilotage')->collapsible(),
                'Gestion commerciale' => NavigationGroup::make('Commercial')->collapsible(),
                'Gestion documentaire' => NavigationGroup::make('Documentaire')->collapsible(),
                'Administration sécurité' => NavigationGroup::make('Administration')->collapsible(),
                'Sécurité' => NavigationGroup::make('Mon compte')->collapsible(),
            ])
            ->userMenuItems([
                'devices' => Action::make('devices')
                    ->label('Mes appareils')
                    ->icon('heroicon-o-device-tablet')
                    ->url(fn (): string => MyDevicesPage::getUrl()),
                'security' => Action::make('security')
                    ->label('Mon historique de sécurité')
                    ->icon('heroicon-o-shield-check')
                    ->url(fn (): string => MySecurityEventsPage::getUrl()),
            ])
            ->renderHook(
                PanelsRenderHook::GLOBAL_SEARCH_BEFORE,
                fn () => view('filament.partials.topbar-mobile-brand'),
            )
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                AccountWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ])
            ->authenticatedRoutes(function (): void {
                Route::get(
                    'documents/{document}/versions/{version}/download',
                    DownloadDocumentVersionController::class,
                )
                    ->whereNumber(['document', 'version'])
                    ->middleware(TrackAuthenticatedDevice::class)
                    ->name('documents.versions.download');
            });
    }
}
