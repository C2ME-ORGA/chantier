<?php

namespace App\Domains\Documents\Services;

use App\Domains\Documents\Data\DocumentAlertCandidate;
use App\Domains\Documents\Data\DocumentAlertSettingsData;
use App\Domains\Documents\Data\DocumentAlertType;
use App\Domains\Documents\Models\DocumentVersion;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Identifie les documents dont l'échéance déclenche une alerte à une date
 * donnée, selon la configuration applicable.
 *
 * Seule la version courante (numéro le plus élevé) d'un document non archivé
 * est examinée. Les documents sans date d'expiration sont ignorés. Les
 * versions sont lues par lots afin de ne jamais charger l'ensemble du parc en
 * mémoire.
 */
final class DocumentAlertDetector
{
    private const CHUNK_SIZE = 200;

    private const ARCHIVED_STATUS = 'archived';

    public function __construct(
        private readonly DocumentExpirationService $expiration,
    ) {}

    /**
     * @return Generator<int, DocumentAlertCandidate>
     */
    public function detect(
        CarbonImmutable $today,
        DocumentAlertSettingsData $settings,
    ): Generator {
        $exactDates = [];

        foreach ($settings->beforeExpirationRules as $rule) {
            if (! $rule->isEnabled) {
                continue;
            }

            $exactDates[$today->addDays($rule->daysBefore)->toDateString()] = $rule->daysBefore;
        }

        if ($settings->onExpirationEnabled) {
            $exactDates[$today->toDateString()] = null;
        }

        $afterEnabled = $settings->afterExpirationEnabled;

        if ($exactDates === [] && ! $afterEnabled) {
            return;
        }

        $todayString = $today->toDateString();
        $query = DocumentVersion::query()
            ->join('documents', 'documents.id', '=', 'document_versions.document_id')
            ->leftJoin('document_categories', 'document_categories.id', '=', 'documents.category_id')
            ->whereNotNull('document_versions.expires_at')
            ->where('documents.status', '!=', self::ARCHIVED_STATUS)
            ->whereNotExists(static function (QueryBuilder $query): void {
                $query->selectRaw('1')
                    ->from('document_versions as newer_versions')
                    ->whereColumn('newer_versions.document_id', 'document_versions.document_id')
                    ->whereColumn('newer_versions.version_number', '>', 'document_versions.version_number');
            })
            ->where(static function (EloquentBuilder $query) use ($exactDates, $afterEnabled, $todayString): void {
                $hasExactCondition = false;

                if ($exactDates !== []) {
                    $query->whereIn('document_versions.expires_at', array_keys($exactDates));
                    $hasExactCondition = true;
                }

                if ($afterEnabled) {
                    if ($hasExactCondition) {
                        $query->orWhere('document_versions.expires_at', '<', $todayString);
                    } else {
                        $query->where('document_versions.expires_at', '<', $todayString);
                    }
                }
            })
            ->select([
                'document_versions.id',
                'document_versions.document_id',
                'document_versions.version_number',
                'document_versions.expires_at',
                'documents.client_id as alert_client_id',
                'documents.title as alert_document_title',
                'document_categories.name as alert_category_name',
            ]);

        foreach ($query->lazyById(self::CHUNK_SIZE, 'document_versions.id') as $version) {
            $candidate = $this->candidateFor($version, $today, $settings);

            if ($candidate instanceof DocumentAlertCandidate) {
                yield $candidate;
            }
        }
    }

    private function candidateFor(
        DocumentVersion $version,
        CarbonImmutable $today,
        DocumentAlertSettingsData $settings,
    ): ?DocumentAlertCandidate {
        $expiresAt = $version->expires_at;

        if (! $expiresAt instanceof CarbonImmutable) {
            return null;
        }

        $daysUntil = $this->expiration->calendarDaysBetween($today, $expiresAt);
        $alertType = null;
        $daysBefore = null;

        if ($daysUntil > 0) {
            foreach ($settings->beforeExpirationRules as $rule) {
                if (! $rule->isEnabled || $rule->daysBefore !== $daysUntil) {
                    continue;
                }

                $alertType = DocumentAlertType::BeforeExpiration;
                $daysBefore = $rule->daysBefore;

                break;
            }
        } elseif ($daysUntil === 0) {
            if ($settings->onExpirationEnabled) {
                $alertType = DocumentAlertType::OnExpiration;
            }
        } elseif ($settings->afterExpirationEnabled) {
            $alertType = DocumentAlertType::AfterExpiration;
        }

        if (! $alertType instanceof DocumentAlertType) {
            return null;
        }

        $categoryName = $version->getAttribute('alert_category_name');

        return new DocumentAlertCandidate(
            documentId: (int) $version->document_id,
            documentVersionId: (int) $version->getKey(),
            clientId: (int) $version->getAttribute('alert_client_id'),
            documentTitle: (string) $version->getAttribute('alert_document_title'),
            categoryName: is_string($categoryName) && $categoryName !== '' ? $categoryName : null,
            expiresAt: $expiresAt,
            alertType: $alertType,
            daysBefore: $daysBefore,
        );
    }
}
