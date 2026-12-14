<?php

namespace Database\Seeders;

use App\Models\User;
use Database\Seeders\Support\DemoSeedReport;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Throwable;

/**
 * Main demonstration dataset orchestrator.
 *
 * The seeder is intentionally explicit-only: DatabaseSeeder is not modified.
 * It never deletes data, never restores archived records and never edits an
 * existing registered demonstration record.
 */
class DemoDataSeeder extends Seeder
{
    private ?string $actorEmail = null;

    private bool $skipDocuments = false;

    private ?User $resolvedActor = null;

    private DemoSeedReport $report;

    public function __construct()
    {
        $this->report = new DemoSeedReport;
    }

    public function usingActor(?string $email): static
    {
        $email = $email === null ? null : Str::lower(trim($email));
        $this->actorEmail = $email === '' ? null : $email;

        return $this;
    }

    public function withoutDocuments(bool $skip = true): static
    {
        $this->skipDocuments = $skip;

        return $this;
    }

    public function actor(): ?User
    {
        return $this->resolvedActor;
    }

    public function report(): DemoSeedReport
    {
        return $this->report;
    }

    public function preflight(): void
    {
        if (app()->isProduction()) {
            throw new LogicException('DemoDataSeeder is disabled in production.');
        }

        $this->assertSchema();
        $this->assertClientReferenceSequence();
        $this->assertRbac();
        $this->resolveActor();
        $this->assertDocumentsDisk();
    }

    public function run(): void
    {
        $this->preflight();

        $actor = $this->resolvedActor;

        if (! $actor instanceof User) {
            throw new LogicException('Aucun acteur de démonstration n’a été résolu.');
        }

        $this->report = new DemoSeedReport;
        $clientsReport = app(ClientsDemoSeeder::class)->runRich($actor);
        $this->report->merge($clientsReport);

        if (! $this->skipDocuments) {
            $this->report->merge(
                app(DocumentsDemoSeeder::class)->runFor($actor, $clientsReport->clients()),
            );
        }
    }

    private function assertSchema(): void
    {
        $missingTables = array_values(array_filter(
            $this->requiredTables(),
            static fn (string $table): bool => ! Schema::hasTable($table),
        ));

        if ($missingTables !== []) {
            throw new RuntimeException(
                'Tables de démonstration manquantes : '.implode(', ', $missingTables).'. Exécutez php artisan migrate.',
            );
        }

        foreach ($this->requiredColumns() as $table => $columns) {
            $missingColumns = array_values(array_filter(
                $columns,
                static fn (string $column): bool => ! Schema::hasColumn($table, $column),
            ));

            if ($missingColumns !== []) {
                throw new RuntimeException(sprintf(
                    'Colonnes manquantes dans la table %s : %s. Exécutez php artisan migrate.',
                    $table,
                    implode(', ', $missingColumns),
                ));
            }
        }
    }

    /**
     * @return list<string>
     */
    private function requiredTables(): array
    {
        $tables = [
            'users',
            'roles',
            'permissions',
            'model_has_roles',
            'role_has_permissions',
            'clients',
            'client_company_details',
            'client_individual_details',
            'client_establishments',
            'client_contacts',
            'client_contact_methods',
            'client_contact_functions',
            'client_contact_function_assignments',
            'client_addresses',
            'client_address_types',
            'client_address_type_assignments',
            'client_notes',
            'client_activity_logs',
            'client_commercial_conditions',
            'client_reference_sequences',
            'demo_seed_records',
        ];

        if (! $this->skipDocuments) {
            $tables[] = 'documents';
            $tables[] = 'document_versions';
        }

        return $tables;
    }

    /**
     * @return array<string, list<string>>
     */
    private function requiredColumns(): array
    {
        $columns = [
            'clients' => ['reference', 'type', 'archived_at', 'merged_into_client_id', 'merged_at'],
            'client_company_details' => ['client_id', 'legal_name'],
            'client_individual_details' => ['client_id', 'first_name', 'last_name'],
            'client_establishments' => ['client_id', 'name', 'is_head_office', 'archived_at'],
            'client_contacts' => ['client_id', 'client_establishment_id', 'last_name', 'is_primary', 'archived_at'],
            'client_contact_methods' => ['client_contact_id', 'channel', 'value', 'is_primary'],
            'client_contact_functions' => ['code', 'name', 'is_active'],
            'client_contact_function_assignments' => ['client_contact_id', 'client_contact_function_id', 'is_primary'],
            'client_addresses' => ['client_id', 'client_establishment_id', 'line_1', 'archived_at'],
            'client_address_types' => ['code', 'name', 'is_active', 'archived_at'],
            'client_address_type_assignments' => ['client_address_id', 'client_address_type_id', 'is_primary'],
            'client_notes' => ['client_id', 'user_id', 'content', 'noted_at'],
            'client_activity_logs' => ['subject_type', 'subject_id', 'action', 'occurred_at'],
            'client_commercial_conditions' => ['client_id', 'payment_term_days'],
            'client_reference_sequences' => ['name', 'next_value'],
            'demo_seed_records' => ['registry_key', 'kind', 'subject_type', 'subject_id'],
        ];

        if (! $this->skipDocuments) {
            $columns['documents'] = ['client_id', 'title', 'type', 'status', 'original_name'];
            $columns['document_versions'] = ['document_id', 'version_number', 'storage_path', 'storage_name', 'size_bytes', 'uploaded_by_user_id'];
        }

        return $columns;
    }

    private function assertClientReferenceSequence(): void
    {
        if (! DB::table('client_reference_sequences')->where('name', 'client')->exists()) {
            throw new RuntimeException(
                'La séquence de références clients est absente. Exécutez php artisan migrate.',
            );
        }
    }

    private function assertRbac(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $role = Role::query()
            ->where('name', 'DIR')
            ->where('guard_name', 'web')
            ->first();

        if (! $role instanceof Role) {
            throw new RuntimeException(
                'Le rôle DIR est introuvable. Exécutez d’abord le RbacCatalogSeeder.',
            );
        }

        $existingPermissions = Permission::query()
            ->where('guard_name', 'web')
            ->whereIn('name', $this->requiredPermissions())
            ->pluck('name')
            ->all();

        $missingPermissions = array_values(array_diff($this->requiredPermissions(), $existingPermissions));

        if ($missingPermissions !== []) {
            throw new RuntimeException(
                'Permissions RBAC manquantes : '.implode(', ', $missingPermissions).'. Exécutez d’abord le RbacCatalogSeeder.',
            );
        }
    }

    private function resolveActor(): void
    {
        if ($this->actorEmail !== null) {
            $actor = User::query()->where('email', $this->actorEmail)->first();

            if (! $actor instanceof User) {
                throw new RuntimeException(sprintf(
                    'L’utilisateur [%s] est introuvable. Utilisez --actor avec une adresse existante.',
                    $this->actorEmail,
                ));
            }
        } else {
            $actor = User::role('DIR')->orderBy('id')->first();

            if (! $actor instanceof User) {
                throw new RuntimeException(
                    'Aucun utilisateur avec le rôle DIR n’est disponible. Créez d’abord le compte administrateur de test.',
                );
            }
        }

        $missingPermissions = [];

        foreach ($this->requiredPermissions() as $permission) {
            if (! $actor->can($permission)) {
                $missingPermissions[] = $permission;
            }
        }

        if ($missingPermissions !== []) {
            throw new RuntimeException(sprintf(
                'L’acteur [%s] ne possède pas les permissions nécessaires : %s.',
                $actor->email,
                implode(', ', $missingPermissions),
            ));
        }

        $this->resolvedActor = $actor;
    }

    /**
     * @return list<string>
     */
    private function requiredPermissions(): array
    {
        $permissions = [
            'clients.clients.create',
            'clients.clients.update',
            'clients.clients.archive',
            'clients.contacts.create',
            'clients.contacts.archive',
            'clients.conditions_commerciales.create',
        ];

        if (! $this->skipDocuments) {
            $permissions[] = 'documents.documents.create';
            $permissions[] = 'documents.versions.create';
        }

        return $permissions;
    }

    private function assertDocumentsDisk(): void
    {
        if ($this->skipDocuments) {
            return;
        }

        try {
            $root = Storage::disk('documents')->path('');
        } catch (Throwable $exception) {
            throw new RuntimeException(
                'Le disque documents n’est pas configuré correctement : '.$exception->getMessage(),
                0,
                $exception,
            );
        }

        $root = rtrim($root, '/\\');

        if ($root === '') {
            throw new RuntimeException('Le disque documents ne possède pas de chemin local exploitable.');
        }

        if (is_dir($root)) {
            if (! is_writable($root)) {
                throw new RuntimeException(sprintf('Le répertoire documents n’est pas accessible en écriture : %s.', $root));
            }

            return;
        }

        $parent = dirname($root);

        if (! is_dir($parent) || ! is_writable($parent)) {
            throw new RuntimeException(sprintf(
                'Le répertoire parent du disque documents n’est pas accessible en écriture : %s.',
                $parent,
            ));
        }
    }
}
