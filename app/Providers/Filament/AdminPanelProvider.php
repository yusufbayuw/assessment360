<?php

namespace App\Providers\Filament;

use App\Filament\Widgets\MonitoringOverview;
use App\Http\Middleware\AssessmentLocale;
use App\Models\ApplicationSetting;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->authGuard('web')
            ->login()
            ->brandName(fn (): string => ApplicationSetting::current()->application_name)
            ->brandLogo(fn (): ?string => ApplicationSetting::current()->logo_path ? route('branding.asset', 'logo') : null)
            ->brandLogoHeight('2.75rem')
            ->favicon(fn (): ?string => ApplicationSetting::current()->favicon_path ? route('branding.asset', 'favicon') : null)
            ->colors(fn (): array => ['primary' => ApplicationSetting::current()->primary_color])
            ->sidebarWidth('17rem')
            ->viteTheme('resources/css/assessment-admin.css')
            ->navigationGroups(['Master Data', 'Persiapan Penilaian', 'Pelaksanaan', 'Hasil dan Evaluasi', 'Alat Bantu', 'Sistem'])
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): View => view('filament.assessment-style'))
            ->renderHook(PanelsRenderHook::PAGE_HEADER_WIDGETS_BEFORE, fn (): View => view('filament.dashboard-workspace'), scopes: Dashboard::class)
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->widgets([
                MonitoringOverview::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                AssessmentLocale::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
