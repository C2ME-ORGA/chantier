<?php

namespace App\Filament\Pages;

use App\Domains\Documents\Actions\UpdateDocumentAlertSettings;
use App\Domains\Documents\Services\DocumentAlertRecipientDirectory;
use App\Domains\Documents\Services\DocumentAlertSettingsReader;
use App\Filament\Pages\Documents\DocumentAlertSettingsForm;
use App\Filament\Pages\Documents\DocumentAlertSettingsFormErrors;
use App\Models\User;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Administration de la configuration globale des alertes documentaires.
 */
class DocumentAlertSettingsPage extends Page
{
    protected string $view = 'filament.pages.documents.alerts';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-bell-alert';

    protected static ?string $navigationLabel = 'Alertes documentaires';

    protected static string|\UnitEnum|null $navigationGroup = 'Gestion documentaire';

    protected static ?int $navigationSort = 30;

    protected static ?string $slug = 'documents/alertes';

    protected static ?string $title = 'Alertes documentaires';

    /** @var array<string, mixed> */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return Auth::user()?->can('documents.alerts.manage') ?? false;
    }

    public function mount(): void
    {
        $this->authorizeManage();
        $actor = $this->actor();

        $this->alertForm()->fill(
            DocumentAlertSettingsForm::fromData(
                app(DocumentAlertSettingsReader::class)->read($actor),
            ),
        );
    }

    public function hydrate(): void
    {
        $this->authorizeManage();
    }

    public function form(Schema $schema): Schema
    {
        $actor = $this->actor();

        return $schema
            ->statePath('data')
            ->components(DocumentAlertSettingsForm::components(
                app(DocumentAlertRecipientDirectory::class)->options($actor),
            ));
    }

    public function getTitle(): string
    {
        return 'Alertes documentaires';
    }

    public function getHeader(): ?View
    {
        return view('filament.pages.documents.partials.alerts-header');
    }

    public function save(): void
    {
        $this->authorizeManage();
        $actor = $this->actor();
        $state = $this->alertForm()->getState();

        try {
            app(UpdateDocumentAlertSettings::class)->handle(
                $actor,
                DocumentAlertSettingsForm::toData($state),
            );
        } catch (AuthorizationException) {
            abort(403);
        } catch (ValidationException $exception) {
            DocumentAlertSettingsFormErrors::rethrow($exception, 'data');
        }

        $this->alertForm()->fill(
            DocumentAlertSettingsForm::fromData(
                app(DocumentAlertSettingsReader::class)->read($actor),
            ),
        );

        Notification::make()
            ->success()
            ->title('Paramètres des alertes documentaires enregistrés')
            ->send();
    }

    private function alertForm(): Schema
    {
        $form = $this->getSchema('form');

        if (! $form instanceof Schema) {
            throw new LogicException('Le formulaire des alertes documentaires est introuvable.');
        }

        return $form;
    }

    private function authorizeManage(): void
    {
        abort_unless(self::canAccess(), 403);
    }

    private function actor(): User
    {
        $actor = Auth::user();

        abort_unless($actor instanceof User && $actor->can('documents.alerts.manage'), 403);

        return $actor;
    }
}
