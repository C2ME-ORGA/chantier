<?php

namespace App\Domains\Identity\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class AuditLegacyTokens extends Command
{
    protected $signature = 'identity:audit-legacy-tokens';

    protected $description = 'Inventorie les tokens Sanctum utilisateur non associés à un appareil, sans modifier les données.';

    public function handle(): int
    {
        $tokens = DB::table('personal_access_tokens as tokens')
            ->leftJoin('users', 'users.id', '=', 'tokens.tokenable_id')
            ->where('tokens.tokenable_type', User::class)
            ->whereNull('tokens.device_id')
            ->orderBy('tokens.id')
            ->get([
                'tokens.id',
                'tokens.tokenable_id as user_id',
                'users.email',
                'tokens.name',
                'tokens.created_at',
                'tokens.last_used_at',
                'tokens.expires_at',
            ]);

        $this->components->info('Tokens historiques non associés : '.$tokens->count());

        if ($tokens->isEmpty()) {
            $this->line('Aucun token utilisateur à migrer.');

            return self::SUCCESS;
        }

        $this->table(
            ['ID token', 'ID utilisateur', 'E-mail', 'Nom', 'Créé le', 'Dernière utilisation', 'Expire le'],
            $tokens->map(fn (object $token): array => [
                $token->id,
                $token->user_id,
                $token->email ?? '(utilisateur introuvable)',
                $token->name,
                $token->created_at,
                $token->last_used_at ?? 'Jamais',
                $token->expires_at ?? 'Non défini',
            ])->all(),
        );

        $this->newLine();
        $this->comment('Audit en lecture seule : aucun secret ni hash de token n’est affiché.');

        return self::SUCCESS;
    }
}
