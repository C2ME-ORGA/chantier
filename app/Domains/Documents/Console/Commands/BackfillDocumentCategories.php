<?php

namespace App\Domains\Documents\Console\Commands;

use App\Domains\Documents\Services\DocumentCategoryBackfiller;
use Illuminate\Console\Command;

/**
 * Rattache les documents créés sans catégorie par une release antérieure
 * pendant la fenêtre de compatibilité N/N-1.
 */
final class BackfillDocumentCategories extends Command
{
    protected $signature = 'documents:categories:backfill';

    protected $description = 'Rattache les documents sans catégorie à partir de leur type historique';

    public function handle(DocumentCategoryBackfiller $backfiller): int
    {
        $result = $backfiller->run();

        $this->info(sprintf(
            '%d catégorie(s) créée(s), %d document(s) rattaché(s).',
            $result['categories_created'],
            $result['documents_attached'],
        ));

        return self::SUCCESS;
    }
}
