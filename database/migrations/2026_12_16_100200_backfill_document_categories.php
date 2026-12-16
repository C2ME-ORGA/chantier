<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Backfill des catégories documentaires à partir des types historiques.
 *
 * Rollback : cette migration de données ne supprime jamais de catégorie ni de
 * rattachement. Si des documents sont déjà rattachés, down() refuse
 * explicitement de retirer la migration afin de protéger l’historique ; une
 * remise en état antérieure relève d’une sauvegarde/restauration validée ou
 * d’une migration dédiée, jamais d’une suppression silencieuse de données.
 *
 * @phase migrate
 *
 * @ticket CHAN-102
 */
return new class extends Migration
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

    public function up(): void
    {
        if (! Schema::hasTable('document_categories') || ! Schema::hasColumn('documents', 'category_id')) {
            throw new RuntimeException(
                'La table document_categories et la colonne documents.category_id doivent exister avant le backfill.',
            );
        }

        $maxDocumentId = (int) (DB::table('documents')->max('id') ?? 0);

        if ($maxDocumentId === 0) {
            return;
        }

        $this->backfill();

        $missingCategory = DB::table('documents')
            ->whereNull('category_id')
            ->where('id', '<=', $maxDocumentId)
            ->count();

        if ($missingCategory > 0) {
            throw new RuntimeException(sprintf(
                '%d document(s) existant(s) conservent une catégorie NULL après le backfill.',
                $missingCategory,
            ));
        }
    }

    public function down(): void
    {
        if (DB::table('documents')->whereNotNull('category_id')->exists()) {
            throw new RuntimeException(
                'Le backfill des catégories documentaires est volontairement irréversible : des documents sont rattachés. Aucune catégorie ni aucun rattachement n’est supprimé ; restaurez une sauvegarde validée ou appliquez une migration dédiée.',
            );
        }
    }

    private function backfill(): void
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
            return;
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
        $nextSortOrder = ((int) DB::table('document_categories')->max('sort_order')) + 1;

        foreach ($groups as $groupKey => $rawType) {
            $isFallback = $groupKey === self::FALLBACK_KEY;
            $code = $isFallback ? self::FALLBACK_CODE : $this->deterministicCode($groupKey);
            $name = $isFallback ? self::FALLBACK_NAME : $this->displayName($rawType);

            $categoryIds[$groupKey] = $this->resolveCategory(
                $code,
                $name,
                ! $isFallback,
                $nextSortOrder,
            );
        }

        DB::table('documents')
            ->whereNull('category_id')
            ->select(['id', 'type'])
            ->orderBy('id')
            ->chunkById(500, function ($documents) use ($categoryIds): void {
                foreach ($documents as $document) {
                    $rawType = is_string($document->type) ? trim($document->type) : '';
                    $groupKey = $this->groupKey($rawType);
                    $categoryId = $categoryIds[$groupKey] ?? null;

                    if ($categoryId === null) {
                        throw new RuntimeException(sprintf(
                            'Document %d : aucune catégorie n’a pu être résolue pour le type historique.',
                            (int) $document->id,
                        ));
                    }

                    DB::table('documents')
                        ->where('id', (int) $document->id)
                        ->whereNull('category_id')
                        ->update(['category_id' => $categoryId]);
                }
            });
    }

    private function resolveCategory(
        string $code,
        string $name,
        bool $isActive,
        int &$nextSortOrder,
    ): int {
        $existingId = DB::table('document_categories')
            ->where('code', $code)
            ->value('id');

        if ($existingId !== null) {
            return (int) $existingId;
        }

        return (int) DB::table('document_categories')->insertGetId([
            'code' => $code,
            'name' => $name,
            'description' => null,
            'is_active' => $isActive,
            'sort_order' => $nextSortOrder++,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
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
};
