<?php

namespace Database\Factories;

use App\Domains\Documents\Models\Document;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;

/** @extends Factory<Document> */
class DocumentFactory extends Factory
{
    protected $model = Document::class;

    public function definition(): array
    {
        return [
            'client_id' => fn (): int => $this->createClient(),
            'original_name' => fake()->word().'.pdf',
            'title' => fake()->sentence(4),
            'description' => null,
            'type' => 'plan',
            'mime_type' => 'application/pdf',
            'status' => 'draft',
            'created_by_user_id' => null,
        ];
    }

    public function active(): static
    {
        return $this->state(fn (): array => ['status' => 'active']);
    }

    public function archived(): static
    {
        return $this->state(fn (): array => ['status' => 'archived']);
    }

    public function forClient(int $clientId): static
    {
        return $this->state(fn (): array => ['client_id' => $clientId]);
    }

    public function createdBy(User $user): static
    {
        return $this->state(fn (): array => ['created_by_user_id' => $user->getKey()]);
    }

    /**
     * Crée un client minimal sans dépendre des classes internes du domaine Clients.
     *
     * Seules les colonnes nécessaires à la contrainte de clé étrangère sont
     * renseignées. La factory Documents ne doit pas importer le modèle Client.
     */
    private function createClient(): int
    {
        return (int) DB::table('clients')->insertGetId([
            'reference' => 'CLI-'.strtoupper(bin2hex(random_bytes(5))),
            'type' => 'company',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
