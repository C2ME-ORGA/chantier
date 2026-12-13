<?php

namespace App\Filament\Pages;

use App\Domains\Documents\Data\DocumentDetail;
use App\Domains\Documents\Data\DocumentVersionItem;
use App\Domains\Documents\Services\DocumentDetailReader;
use App\Domains\Documents\Services\DocumentVersionHistoryReader;
use App\Filament\Pages\Documents\DocumentStatusPresenter;
use App\Filament\Pages\Documents\ReaderPagination;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Number;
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

    public function getTitle(): string
    {
        return $this->documentTitle !== ''
            ? $this->documentTitle
            : 'Document #'.$this->documentId;
    }

    /**
     * @return array<string, mixed>
     */
    public function getViewData(): array
    {
        $this->authorizeAccess();

        $detail = $this->detail();
        $this->documentTitle = $detail->title;

        $canDownload = $this->canDownload();
        $latestVersion = $detail->latestVersion;

        return [
            'document' => $detail,
            'canViewVersions' => $this->canViewVersions(),
            'statusLabel' => DocumentStatusPresenter::label($detail->status),
            'statusColor' => DocumentStatusPresenter::color($detail->status),
            'latestVersionDownloadUrl' => $canDownload && $latestVersion !== null
                ? route('filament.admin.documents.versions.download', [
                    'document' => $detail->id,
                    'version' => $latestVersion->id,
                ])
                : null,
        ];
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

                        return $paginator->through(
                            fn (DocumentVersionItem $item): array => $this->versionRow($item),
                        );
                    },
                );
            })
            ->columns([
                TextColumn::make('version_number')
                    ->label('Version')
                    ->badge()
                    ->alignCenter(),
                TextColumn::make('original_name')
                    ->label('Nom original'),
                TextColumn::make('mime_type')
                    ->label('Type MIME'),
                TextColumn::make('size_bytes')
                    ->label('Taille')
                    ->formatStateUsing(fn (int|string $state): string => Number::fileSize(
                        (int) $state,
                        precision: 1,
                        maxPrecision: 1,
                    )),
                TextColumn::make('issued_at')
                    ->label('Émis le')
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('—'),
                TextColumn::make('created_at')
                    ->label('Créé le')
                    ->dateTime('d/m/Y H:i'),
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
            ->paginated([10, 25, 50, 100])
            ->defaultPaginationPageOption(25)
            ->emptyStateHeading('Aucune version');
    }

    /**
     * @return array<string, mixed>
     */
    private function versionRow(DocumentVersionItem $item): array
    {
        return [
            '__key' => (string) $item->id,
            'id' => $item->id,
            'version_number' => $item->versionNumber,
            'original_name' => $item->originalName,
            'mime_type' => $item->mimeType,
            'size_bytes' => $item->sizeBytes,
            'issued_at' => $item->issuedAt,
            'created_at' => $item->createdAt,
        ];
    }

    private function detail(): DocumentDetail
    {
        $detail = app(DocumentDetailReader::class)->read($this->actor(), $this->documentId);

        if ($detail === null) {
            abort(404);
        }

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
