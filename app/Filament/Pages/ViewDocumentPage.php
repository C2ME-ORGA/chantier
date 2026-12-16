<?php

namespace App\Filament\Pages;

use App\Domains\Clients\Contracts\ClientSummaries;
use App\Domains\Clients\Contracts\ClientSummary;
use App\Domains\Documents\Data\DocumentDetail;
use App\Domains\Documents\Data\DocumentVersionItem;
use App\Domains\Documents\Services\DocumentDetailReader;
use App\Domains\Documents\Services\DocumentVersionHistoryReader;
use App\Filament\Pages\Documents\DocumentClientPresenter;
use App\Filament\Pages\Documents\DocumentFilePresenter;
use App\Filament\Pages\Documents\DocumentStatusPresenter;
use App\Filament\Pages\Documents\DocumentTypePresenter;
use App\Filament\Pages\Documents\ReaderPagination;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;

class ViewDocumentPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.documents.view';

    protected static ?string $slug = 'documents/{document}/consultation';

    protected static bool $shouldRegisterNavigation = false;

    #[Locked]
    public int $documentId = 0;

    #[Locked]
    public string $documentTitle = '';

    private ?DocumentDetail $cachedDetail = null;

    /**
     * @var array<string, mixed>|null
     */
    private ?array $cachedPresentationData = null;

    public static function canAccess(): bool
    {
        return Auth::user()?->can('documents.documents.view') ?? false;
    }

    public function mount(int|string $document): void
    {
        $this->authorizeAccess();
        $this->documentId = max(1, (int) $document);
        $this->documentTitle = $this->detail()->title;
    }

    public function hydrate(): void
    {
        $this->authorizeAccess();
    }

    public function getHeader(): ?View
    {
        $this->authorizeAccess();

        return view('filament.pages.documents.partials.detail-header', $this->presentationData());
    }

    public function getTitle(): string
    {
        return $this->documentTitle !== ''
            ? $this->documentTitle
            : 'Document';
    }

    /**
     * @return array<string, mixed>
     */
    public function getViewData(): array
    {
        $this->authorizeAccess();

        return $this->presentationData();
    }

    public function table(Table $table): Table
    {
        $canDownload = $this->canDownload();

        return $table
            ->records(function (
                int|string $page,
                int|string $recordsPerPage,
            ): LengthAwarePaginator {
                abort_unless($this->canViewVersions(), 403);

                $actor = $this->actor();
                $perPage = max(1, (int) $recordsPerPage);

                return ReaderPagination::atPage(
                    $page,
                    function () use ($actor, $perPage): LengthAwarePaginator {
                        $paginator = app(DocumentVersionHistoryReader::class)
                            ->read($actor, $this->documentId, $perPage);

                        if ($paginator === null) {
                            abort(404);
                        }

                        $latestVersionId = $this->detail()->latestVersion?->id;
                        $userIds = collect($paginator->items())
                            ->pluck('uploadedByUserId')
                            ->filter()
                            ->unique()
                            ->values()
                            ->all();
                        $userNames = $userIds === []
                            ? []
                            : User::query()->whereIn('id', $userIds)->pluck('name', 'id')->all();

                        return $paginator->through(
                            fn (DocumentVersionItem $item): array => $this->versionRow($item, $latestVersionId, $userNames),
                        );
                    },
                );
            })
            ->columns([
                TextColumn::make('version_number')
                    ->label('Version')
                    ->badge()
                    ->formatStateUsing(fn (int|string $state): string => 'v'.(int) $state)
                    ->color('primary')
                    ->alignCenter(),
                TextColumn::make('is_current')
                    ->label('Statut')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Version courante' : 'Historique')
                    ->color(fn (bool $state): string => $state ? 'success' : 'gray'),
                TextColumn::make('original_name')
                    ->label('Fichier')
                    ->weight('medium')
                    ->wrap()
                    ->description(fn (array $record): string => DocumentFilePresenter::typeLabel($record['mime_type'])),
                TextColumn::make('size_bytes')
                    ->label('Taille')
                    ->formatStateUsing(fn (int|string $state): string => DocumentFilePresenter::sizeLabel((int) $state)),
                TextColumn::make('uploaded_by_name')
                    ->label('Auteur')
                    ->placeholder('Non renseigné'),
                TextColumn::make('created_at')
                    ->label('Ajoutée le')
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('—'),
            ])
            ->recordActions([
                Action::make('download')
                    ->label('Télécharger')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->url(fn (array $record): string => route(
                        'filament.admin.documents.versions.download',
                        [
                            'document' => $this->documentId,
                            'version' => $record['id'],
                        ],
                    ))
                    ->openUrlInNewTab()
                    ->visible(fn (): bool => $canDownload),
            ])
            ->recordActionsColumnLabel('Actions')
            ->stackedOnMobile()
            ->paginated([10, 25, 50, 100])
            ->defaultPaginationPageOption(25)
            ->emptyStateHeading('Aucune version')
            ->emptyStateDescription('Ce document ne possède aucune version enregistrée.')
            ->emptyStateIcon('heroicon-o-document');
    }

    /**
     * @return array<string, mixed>
     */
    private function presentationData(): array
    {
        if ($this->cachedPresentationData !== null) {
            return $this->cachedPresentationData;
        }

        $detail = $this->detail();
        $this->documentTitle = $detail->title;

        $actor = $this->actor();
        $canViewClients = $actor->can('clients.clients.view');
        $clientSummary = null;

        if ($canViewClients) {
            $clientSummary = app(ClientSummaries::class)->read($actor, [$detail->clientId])[$detail->clientId] ?? null;
        }

        $clientSummary = $clientSummary instanceof ClientSummary ? $clientSummary : null;
        $clientUrl = $clientSummary !== null
            ? ViewClientPage::getUrl(['client' => $clientSummary->id])
            : null;
        $creatorName = $this->userName($detail->createdByUserId);
        $canDownload = $this->canDownload();
        $latestVersion = $detail->latestVersion;
        $lastDepositAuthorName = $this->userName($latestVersion?->uploadedByUserId);
        $latestVersionDownloadUrl = $canDownload && $latestVersion !== null
            ? route('filament.admin.documents.versions.download', [
                'document' => $detail->id,
                'version' => $latestVersion->id,
            ])
            : null;

        $this->cachedPresentationData = [
            'document' => $detail,
            'canViewVersions' => $this->canViewVersions(),
            'canDownload' => $canDownload,
            'canViewClient' => $canViewClients,
            'clientSummary' => $clientSummary,
            'clientUrl' => $clientUrl,
            'clientTypeLabel' => DocumentClientPresenter::typeLabel($clientSummary?->type),
            'creatorName' => $creatorName,
            'lastDepositAuthorName' => $lastDepositAuthorName,
            'categoryLabel' => $detail->categoryName ?? DocumentTypePresenter::label($detail->type),
            'categoryBadgeColor' => $detail->categoryName !== null
                ? ($detail->categoryIsActive === false ? 'gray' : 'primary')
                : DocumentTypePresenter::badgeColor($detail->type),
            'statusLabel' => DocumentStatusPresenter::label($detail->status),
            'statusColor' => DocumentStatusPresenter::color($detail->status),
            'statusBadgeColor' => DocumentStatusPresenter::badgeColor($detail->status),
            'fileTypeLabel' => DocumentFilePresenter::typeLabel($latestVersion->mimeType ?? $detail->mimeType),
            'fileSizeLabel' => $latestVersion !== null
                ? DocumentFilePresenter::sizeLabel($latestVersion->sizeBytes)
                : null,
            'currentVersionLabel' => $latestVersion !== null
                ? 'Version '.$latestVersion->versionNumber
                : 'Aucune version disponible',
            'latestVersionDownloadUrl' => $latestVersionDownloadUrl,
        ];

        return $this->cachedPresentationData;
    }

    /**
     * @param  array<int|string, string>  $userNames
     * @return array<string, mixed>
     */
    private function versionRow(DocumentVersionItem $item, ?int $latestVersionId, array $userNames): array
    {
        $authorName = $item->uploadedByUserId !== null
            ? ($userNames[$item->uploadedByUserId] ?? null)
            : null;

        return [
            '__key' => (string) $item->id,
            'id' => $item->id,
            'version_number' => $item->versionNumber,
            'is_current' => $latestVersionId !== null && $item->id === $latestVersionId,
            'original_name' => $item->originalName,
            'mime_type' => $item->mimeType,
            'size_bytes' => $item->sizeBytes,
            'uploaded_by_name' => is_string($authorName) && trim($authorName) !== ''
                ? $authorName
                : 'Non renseigné',
            'issued_at' => $item->issuedAt,
            'created_at' => $item->createdAt,
        ];
    }

    private function userName(?int $userId): ?string
    {
        if ($userId === null) {
            return null;
        }

        $name = User::query()->whereKey($userId)->value('name');

        return is_string($name) && trim($name) !== '' ? $name : null;
    }

    private function detail(): DocumentDetail
    {
        if ($this->cachedDetail instanceof DocumentDetail) {
            return $this->cachedDetail;
        }

        $detail = app(DocumentDetailReader::class)->read($this->actor(), $this->documentId);

        if ($detail === null) {
            abort(404);
        }

        $this->cachedDetail = $detail;

        return $detail;
    }

    private function authorizeAccess(): void
    {
        abort_unless(self::canAccess(), 403);
    }

    private function canViewVersions(): bool
    {
        return Auth::user()?->can('documents.versions.view') ?? false;
    }

    private function canDownload(): bool
    {
        return Auth::user()?->can('documents.versions.download') ?? false;
    }

    private function actor(): User
    {
        $actor = Auth::user();

        abort_unless($actor instanceof User, 403);

        return $actor;
    }
}
