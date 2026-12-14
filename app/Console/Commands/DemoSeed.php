<?php

namespace App\Console\Commands;

use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Console\Command;
use Throwable;

final class DemoSeed extends Command
{
    protected $signature = 'demo:seed
                            {--actor= : Adresse e-mail de l’utilisateur à utiliser comme acteur}
                            {--skip-documents : Ne pas créer les documents de démonstration}';

    protected $description = 'Crée un jeu de données fictif de démonstration (local uniquement).';

    public function handle(): int
    {
        if (app()->isProduction()) {
            $this->components->error('Cette commande est interdite en production.');

            return self::FAILURE;
        }

        $seeder = app(DemoDataSeeder::class);
        $actorOption = $this->option('actor');
        $seeder->usingActor(is_string($actorOption) ? $actorOption : null);
        $seeder->withoutDocuments((bool) $this->option('skip-documents'));

        try {
            $seeder->preflight();
        } catch (Throwable $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info('Jeu de données de démonstration C2ME');
        $this->line('Environnement : '.app()->environment());
        $this->line('Connexion : '.((string) config('database.default')));
        $this->printActor($seeder->actor());

        try {
            $seeder->run();
        } catch (Throwable $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $report = $seeder->report();
        $domains = $report->domains();
        $rows = [];

        foreach ($report->counts() as $domain => $count) {
            $rows[] = [
                $domains[$domain] ?? $domain,
                $count['created'],
                $count['skipped'],
            ];
        }

        $this->newLine();
        $this->table(['Domaine', 'Créés', 'Ignorés'], $rows);

        $clients = $report->clients();

        if ($clients !== []) {
            $clientRows = [];

            foreach ($clients as $client) {
                $clientRows[] = [$client['reference'], $client['label']];
            }

            $this->table(['Référence', 'Client de démonstration'], $clientRows);
        }

        if ($report->totalCreated() === 0) {
            $this->components->info('Aucune donnée créée : le jeu de démonstration existe déjà.');
        } else {
            $this->components->info(sprintf('Jeu de démonstration créé : %d éléments.', $report->totalCreated()));
        }

        $this->line('Éléments ignorés (déjà présents) : '.$report->totalSkipped());
        $this->components->warn('Données fictives — ne pas utiliser en production.');

        return self::SUCCESS;
    }

    private function printActor(?User $actor): void
    {
        if (! $actor instanceof User) {
            return;
        }

        $this->line('Acteur : '.$actor->name.' <'.$actor->email.'>');
    }
}
