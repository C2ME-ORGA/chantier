<?php

namespace App\Filament\Pages\Documents;

use Closure;
use Illuminate\Pagination\Paginator;

/**
 * Exécute un Reader dans le contexte de pagination d'une table Filament.
 *
 * Les Readers utilisent le resolver global de Laravel. Filament conserve la
 * page courante dans l'état Livewire du tableau. Le resolver est donc remplacé
 * le temps de l'appel puis restauré dans un finally.
 */
final class ReaderPagination
{
    /**
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    public static function atPage(int|string $page, Closure $read): mixed
    {
        Paginator::currentPageResolver(
            static fn (): int => max(1, (int) $page),
        );

        try {
            return $read();
        } finally {
            Paginator::currentPageResolver(
                static fn (string $pageName = 'page'): int => (int) request()->input($pageName, 1),
            );
        }
    }
}
