<?php

namespace App\\Domains\\Identity\\Console\\Commands;

use Illuminate\\Console\\Command;
use Illuminate\\Support\\Facades\\DB;

final class AuditLegacySessions extends Command
{
    protected $signature = 'identity:audit-legacy-sessions';

    protected $description = 'Inventorie les sessions Web sans appareil associé, sans exposer leur identifiant ni leur contenu.';

    public function handle(): int
    {
        $baseQuery = DB::table('sessions')->whereNull('device_id');

        $total = (clone $baseQuery)->count();
        $anonymous = (clone $baseQuery)->whereNull('user_id')->count();
        $orphaned = (clone $baseQuery)
            ->leftJoin('users', 'users.id', '=', 'sessions.user_id')
            ->whereNotNull('sessions.user_id')
            ->whereNull('users.id')
            ->count();
        $authenticated = (clone $baseQuery)
            ->join('users', 'users.id', '=', 'sessions.user_id')
            ->count();

        $this->components->info('Sessions historiques sans appareil : '.$total);
        $this->line('Sessions authentifiées (utilisateur existant) : '.$authenticated);
        $this->line('Sessions anonymes (sans user_id) : '.$anonymous);
        $this->line('Sessions orphelines (utilisateur introuvable) : '.$orphaned);

        if ($authenticated === 0) {
            $this->line('Aucune session Web authentifiée à examiner.');

            return self::SUCCESS;
        }

        $this->line('Détail des sessions authentifiées :');

        (clone $baseQuery)
            ->join('users', 'users.id', '=', 'sessions.user_id')
            ->orderBy('sessions.id')
            ->select([
                'sessions.id',
                'sessions.user_id',
                'users.email',
                'sessions.last_activity',
            ])
            ->lazyById(500, 'sessions.id', 'id')
            ->each(function (object $session): void {
                $this->line(sprintf(
                    '- Utilisateur #%s | %s | dernière activité : %s',
                    $session->user_id,
                    $session->email,
                    date('Y-m-d H:i:s', (int) $session->last_activity),
                ));
            });

        $this->newLine();
        $this->comment('Audit en lecture seule : identifiants de session, payloads, IP et User-Agent non exposés.');

        return self::SUCCESS;
    }
}
