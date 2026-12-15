<?php

namespace App\Filament\Pages;

use Filament\Pages\Dashboard as BaseDashboard;
use Illuminate\Contracts\View\View;

class Dashboard extends BaseDashboard
{
    protected string $view = 'filament.pages.dashboard';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-squares-2x2';

    protected static ?string $navigationLabel = 'Tableau de bord';

    protected static string|\UnitEnum|null $navigationGroup = 'Pilotage';

    protected static ?int $navigationSort = 1;

    protected static ?string $title = 'Tableau de bord';

    public function getHeader(): ?View
    {
        return view('filament.pages.partials.dashboard-header');
    }

    public function getColumns(): int
    {
        return 1;
    }
}
