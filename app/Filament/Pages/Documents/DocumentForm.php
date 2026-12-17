<?php

namespace App\Filament\Pages\Documents;

use App\Domains\Clients\Contracts\ClientSummaries;
use App\Domains\Clients\Contracts\ClientSummary;
use App\Domains\Documents\Data\DocumentFileFormat;
use App\Domains\Documents\Services\DocumentCategoryReferenceReader;
use App\Models\User;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Illuminate\Support\Facades\Auth;

/**
 * Formulaire de création d'un document et de sa première version.
 */
final class DocumentForm
{
    /**
     * @return array<int, mixed>
     */
    public static function schema(): array
    {
        return [
            Select::make('client_id')
                ->label('Client')
                ->required()
                ->searchable()
                ->searchPrompt('Rechercher un client actif…')
                ->getSearchResultsUsing(fn (string $search): array => self::clientOptions($search))
                ->getOptionLabelUsing(fn (mixed $value): ?string => self::clientLabel($value)),
            Select::make('category_id')
                ->label('Catégorie')
                ->required()
                ->searchable()
                ->options(fn (): array => self::categoryOptions()),
            TextInput::make('title')
                ->label('Titre')
                ->required()
                ->maxLength(255),
            Textarea::make('description')
                ->label('Description')
                ->rows(3)
                ->columnSpanFull(),
            self::fileField(),
            DatePicker::make('issued_at')
                ->label('Date d’émission')
                ->helperText('Date facultative au format AAAA-MM-JJ.'),
            DatePicker::make('expires_at')
                ->label('Date d’expiration')
                ->helperText('Date facultative au format AAAA-MM-JJ.'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'client_id' => null,
            'category_id' => null,
            'title' => '',
            'description' => null,
            'file' => null,
            'issued_at' => null,
            'expires_at' => null,
        ];
    }

    public static function fileField(): FileUpload
    {
        return FileUpload::make('file')
            ->label('Fichier')
            ->required()
            ->storeFiles(false)
            ->acceptedFileTypes(array_map(
                static fn (DocumentFileFormat $format): string => $format->mimeType(),
                DocumentFileFormat::cases(),
            ))
            ->maxSize(25 * 1024)
            ->helperText('Formats acceptés : PDF, JPEG, PNG, DOCX ou XLSX, dans la limite de 25 Mo.');
    }

    /**
     * @return array<int, string>
     */
    private static function clientOptions(string $search): array
    {
        $actor = self::clientActor();

        if (! $actor instanceof User) {
            return [];
        }

        $options = [];

        foreach (app(ClientSummaries::class)->searchAvailable($actor, $search, 50) as $summary) {
            $options[$summary->id] = self::summaryLabel($summary);
        }

        return $options;
    }

    private static function clientLabel(mixed $value): ?string
    {
        $actor = self::clientActor();

        if (! $actor instanceof User || ! is_numeric($value)) {
            return null;
        }

        $summary = app(ClientSummaries::class)->findAvailable($actor, max(1, (int) $value));

        return $summary instanceof ClientSummary ? self::summaryLabel($summary) : null;
    }

    private static function clientActor(): ?User
    {
        $actor = Auth::user();

        return $actor instanceof User && $actor->can('clients.clients.view') ? $actor : null;
    }

    private static function summaryLabel(ClientSummary $summary): string
    {
        return $summary->reference.' — '.$summary->displayName;
    }

    /**
     * @return array<int, string>
     */
    private static function categoryOptions(): array
    {
        $actor = Auth::user();

        if (! $actor instanceof User) {
            return [];
        }

        $options = [];

        foreach (app(DocumentCategoryReferenceReader::class)->consultationOptions($actor) as $option) {
            if ($option->isActive) {
                $options[$option->id] = $option->label();
            }
        }

        return $options;
    }
}
