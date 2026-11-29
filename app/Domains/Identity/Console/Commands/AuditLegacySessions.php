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
        $sessions = DB::table('sessions as sessions')
            ->leftJoin('users', 'users.id', '=', 'sessions.user_id')
            ->whereNull('sessions.device_id')
            ->whereNotNull('sessions.user_id')
            ->orderBy('sessions.last_activity')
            ->get([
                'sessions.user_id',
                'users.email',
                'sessions.last_activity',
            ]);

        $total = DB::table('sessions')->whereNull('device_id')->count();
        $anonymous = $total - $sessions->count();

        $this->components->info('Sessions historiques sans appareil : '.$total);
        $this->line('Sessions authentifiées : '.$sessions->count());
        $this->line('Sessions anonymes ou sans utilisateur correspondant : '.$anonymous);

        if ($sessions->isEmpty()) {
            $this->line('Aucune session Web authentifiée à examiner.');

            return self::SUCCESS;
        }

        $this->table(
            ['ID utilisateur', 'E-mail', 'Dernière activité'],
            $sessions->map(fn (object $session): array => [
                $session->user_id,
                $session->email ?? '(utilisateur introuvable)',
                date('Y-m-d H:i:s', (int) $session->last_activity),
            ])->all(),
        );

        $this->newLine();
        $this->comment('Audit en lecture seule : identifiants de session, payloads, IP et User-Agent non exposés.');

        return self::SUCCESS;
    }
}
