<?php

namespace App\Domains\Identity\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Spatie\Permission\Models\Role;

final class CreateAdminTest extends Command
{
    private const ADMIN_ROLE = 'DIR';

    private const PANEL_PERMISSION = 'identity.admin_panel.access';

    protected $signature = 'app:create-admin-test';

    protected $description = 'Crée un compte administrateur de test local avec le rôle Direction existant.';

    public function handle(): int
    {
        if (app()->isProduction()) {
            $this->components->error('Cette commande est interdite en production.');

            return self::FAILURE;
        }

        $role = Role::query()
            ->where('name', self::ADMIN_ROLE)
            ->where('guard_name', 'web')
            ->first();

        if (! $role instanceof Role) {
            $this->components->error(
                'Le rôle '.self::ADMIN_ROLE.' est introuvable. Exécutez d’abord le RbacCatalogSeeder.',
            );

            return self::FAILURE;
        }

        if (! $role->permissions()
            ->where('name', self::PANEL_PERMISSION)
            ->where('guard_name', 'web')
            ->exists()) {
            $this->components->error(
                'Le rôle '.self::ADMIN_ROLE.' ne possède pas la permission d’accès au panneau Filament.',
            );

            return self::FAILURE;
        }

        $name = trim((string) $this->ask('Nom affiché de l’administrateur de test'));
        $email = Str::lower(trim((string) $this->ask('Adresse e-mail de test')));

        $identityValidator = Validator::make(
            ['name' => $name, 'email' => $email],
            [
                'name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'string', 'email', 'max:255'],
            ],
        );

        if ($identityValidator->fails()) {
            foreach ($identityValidator->errors()->all() as $error) {
                $this->components->error($error);
            }

            return self::FAILURE;
        }

        if (User::query()->where('email', $email)->exists()) {
            $this->components->error(
                'Cette adresse e-mail est déjà utilisée. Aucun compte n’a été modifié.',
            );

            return self::FAILURE;
        }

        $password = (string) $this->secret('Mot de passe (minimum 12 caractères)');
        $confirmation = (string) $this->secret('Confirmer le mot de passe');

        if ($password !== $confirmation) {
            $this->components->error('Les deux mots de passe ne correspondent pas.');

            return self::FAILURE;
        }

        $passwordValidator = Validator::make(
            ['password' => $password],
            ['password' => ['required', 'string', Password::min(12)]],
        );

        if ($passwordValidator->fails()) {
            foreach ($passwordValidator->errors()->all() as $error) {
                $this->components->error($error);
            }

            return self::FAILURE;
        }

        $user = DB::transaction(function () use ($name, $email, $password, $role): User {
            $user = User::create([
                'name' => $name,
                'email' => $email,
                'password' => $password,
            ]);

            $user->forceFill(['email_verified_at' => now()])->save();
            $user->assignRole($role);

            return $user;
        });

        $this->components->info('Compte administrateur de test créé.');
        $this->line('Nom : '.$user->name);
        $this->line('E-mail : '.$user->email);
        $this->line('Rôle : '.$role->name);
        $this->line('MFA : à configurer lors de la première connexion.');

        return self::SUCCESS;
    }
}
