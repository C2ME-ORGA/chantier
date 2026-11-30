<?php

namespace Database\\Seeders;

use Illuminate\\Database\\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(RbacCatalogSeeder::class);

        // Demo data is loaded automatically only in local/test environments.
        // On a dedicated test server, run ClientsDemoSeeder explicitly.
        if (app()->environment(['local', 'testing'])) {
            $this->call(ClientsDemoSeeder::class);
        }
    }
}
