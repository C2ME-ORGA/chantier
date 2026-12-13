<?php

namespace Tests\MariaDbIntegration;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Base des tests d'intégration MariaDB sans transaction englobante.
 *
 * Ces tests utilisent des connexions dédiées et nettoient explicitement leurs
 * données. Ils ne doivent jamais cibler une base de développement ou de
 * production.
 */
abstract class MariaDbIntegrationTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $connection = DB::connection();

        if ($connection->getDriverName() !== 'mariadb') {
            $this->fail(sprintf(
                'Les tests d’intégration MariaDB doivent utiliser le pilote « mariadb », pilote reçu : « %s ».',
                $connection->getDriverName(),
            ));
        }

        if ($connection->getDatabaseName() !== 'chantier_test') {
            $this->fail(sprintf(
                'Les tests d’intégration MariaDB doivent cibler la base isolée « chantier_test », base reçue : « %s ».',
                $connection->getDatabaseName(),
            ));
        }

        if (! Schema::hasTable('migrations') || ! Schema::hasTable('users')) {
            $this->fail('La base MariaDB d’intégration n’est pas migrée.');
        }
    }
}
