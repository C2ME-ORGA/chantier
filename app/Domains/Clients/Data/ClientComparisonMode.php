<?php

namespace App\Domains\Clients\Data;

/**
 * Explicit comparison scope.
 *
 * The caller is responsible for checking `clients.archives.view` before
 * requesting the archives mode. The builder itself stays authorization-free.
 */
enum ClientComparisonMode: string
{
    case Active = 'active';
    case Archives = 'archives';

    public function includesArchived(): bool
    {
        return $this === self::Archives;
    }
}
