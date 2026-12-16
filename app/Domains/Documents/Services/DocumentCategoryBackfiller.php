<?php

namespace App\Domains\Documents\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Rattache les documents historiques ou créés par une version antérieure
 * (category_id NULL) à leur catégorie documentaire.
 *
 * L'opération est idempotente et reprenable : elle peut être rejouée après la
 * fenêtre de compatibilité N/N-1 pour rattacher les documents créés sans
 * catégorie par une release précédente.
 */
final class DocumentCategoryBackfiller
{
    private const LEGACY_LABELS = [
        'plan' => 'Plan',
        'contrat' => 'Contrat',
        'commande' => 'Commande',
        'certificat' => 'Certificat',
        'facture' => 'Facture',
        'devis' => 'Devis',
        'rapport' => 'Rapport',
        'autre' => 'Autre',
    ];

    private const FALLBACK_KEY = '';

    private const FALLBACK_CODE = 'non_categorise';

    private const FALLBACK_NAME = 'Non catégorisé';

    private const MAX_CODE_LENGTH = 50;

    /**
     * @return array{categories_created: int, documents_attached: int}
     */
    public function run(): array
    {
        $groups = [];

        DB::table('documents')
            ->whereNull('category_id')
            ->select(['id', 'type'])
            ->orderBy('id')
            ->chunkById(500, function ($documents) use (&$groups): void {
                foreach ($documents as $document) {
                    $rawType = is_string($document->type) ? trim($document->type) : '';
                    $groupKey = $this->groupKey($rawType);

                    if (! array_key_exists($groupKey, $groups)) {
                        $groups[$groupKey] = $rawType;
                    }
                }
            });

        if ($groups === []) {
            return ['categories_created' => 0, 'documents_attached' => 0];
        }

        uksort($groups, static function (string $left, string $right): int {
            if ($left === self::FALLBACK_KEY) {
                return $right === self::FALLBACK_KEY ? 0 : 1;
            }

            if ($right === self::FALLBACK_KEY) {
                return -1;
            }

            return strcmp($left, $right);
        });

        $categoryIds = [];
        $categoriesCreated = 0;
        $nextSortOrder = ((int) DB::table('document_categories')->max('sort_order')) + 1;

        foreach ($groups as $groupKey => $rawType) {
            $isFallback = $groupKey === self::FALLBACK_KEY;
            $code = $isFallback ? self::FALLBACK_CODE : $this->deterministicCode($groupKey);
            $name = $isFallback ? self::FALLBACK_NAME : $this->displayName($rawType);

            [$categoryId, $created] = $this->resolveCategory(
                $code,
                $name,
                ! $isFallback,
                $nextSortOrder,
            );

            if ($created) {
                $categoriesCreated++;
            }

            $categoryIds[$groupKey] = $categoryId;
        }

        $attached = 0;

        DB::table('documents')
            ->whereNull('category_id')
            ->select(['id', 'type'])
            ->orderBy('id')
            ->chunkById(500, function ($documents) use ($categoryIds, &$attached): void {
                foreach ($documents as $document) {
                    $rawType = is_string($document->type) ? trim($document->type) : '';
                    $categoryId = $categoryIds[$this->groupKey($rawType)] ?? null;

                    if ($categoryId === null) {
                        continue;
                    }

                    $attached += DB::table('documents')
                        ->where('id', (int) $document->id)
                        ->whereNull('category_id')
                        ->update(['category_id' => $categoryId]);
                }
            });

        return [
            'categories_created' => $categoriesCreated,
            'documents_attached' => $attached,
        ];
    }

    /**
     * @return array{0: int, 1: bool}
     */
    private function resolveCategory(
        string $code,
        string $name,
        bool $isActive,
        int &$nextSortOrder,
    ): array {
        $existingId = DB::table('document_categories')
            ->where('code', $code)
            ->value('id');

        if ($existingId !== null) {
            return [(int) $existingId, false];
        }

        return [(int) DB::table('document_categories')->insertGetId([
            'code' => $code,
            'name' => $name,
            'description' => null,
            'is_active' => $isActive,
            'sort_order' => $nextSortOrder++,
            'created_at' => now(),
            'updated_at' => now(),
        ]), true];
    }

    private function groupKey(string $rawType): string
    {
        return mb_strtolower($rawType);
    }

    private function displayName(string $rawType): string
    {
        $normalized = mb_strtolower($rawType);

        if (array_key_exists($normalized, self::LEGACY_LABELS)) {
            return self::LEGACY_LABELS[$normalized];
        }

        return Str::headline($rawType);
    }

    private function deterministicCode(string $groupKey): string
    {
        $baseCode = $this->baseCode($groupKey);

        if ($baseCode === $groupKey) {
            return $baseCode;
        }

        // La normalisation est lossy (espaces, ponctuation, accents, casse,
        // troncature) : un suffixe dérivé de la valeur historique garantit une
        // correspondance stable même si le backfill est interrompu puis repris.
        $suffix = '_'.substr(hash('sha256', $groupKey), 0, 10);

        return mb_substr($baseCode, 0, self::MAX_CODE_LENGTH - strlen($suffix)).$suffix;
    }

    private function baseCode(string $rawType): string
    {
        $ascii = Str::ascii(trim($rawType));
        $ascii = mb_strtolower($ascii);
        $ascii = (string) preg_replace('/[^a-z0-9]+/', '_', $ascii);
        $ascii = trim($ascii, '_');

        if ($ascii === '') {
            return 'categorie';
        }

        if (ctype_digit($ascii)) {
            $prefix = 'categorie_';

            return $prefix.mb_substr($ascii, 0, self::MAX_CODE_LENGTH - strlen($prefix));
        }

        return mb_substr($ascii, 0, self::MAX_CODE_LENGTH);
    }
}
