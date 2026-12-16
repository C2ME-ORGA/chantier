<?php

namespace Database\Factories;

use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentCategory;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** @extends Factory<Document> */
class DocumentFactory extends Factory
{
    protected $model = Document::class;

    public function definition(): array
    {
        return [
            'client_id' => fn (): int => $this->createClient(),
            'category_id' => null,
            'original_name' => fake()->word().'.pdf',
            'title' => fake()->sentence(4),
            'description' => null,
            'type' => 'plan',
            'mime_type' => 'application/pdf',
            'status' => 'draft',
            'created_by_user_id' => null,
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (Document $document): void {
            if ($document->category_id !== null) {
                return;
            }

            $type = trim($document->type);

            if ($type === '') {
                return;
            }

            $categoryId = $this->resolveCategoryId($type);
            $document->newQuery()
                ->whereKey($document->getKey())
                ->update(['category_id' => $categoryId]);
            $document->setAttribute('category_id', $categoryId);
            $document->syncOriginalAttribute('category_id');
        });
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

    public function forCategory(DocumentCategory $category): static
    {
        return $this->state(fn (): array => [
            'category_id' => $category->getKey(),
            'type' => $category->code,
        ]);
    }

    private function resolveCategoryId(string $type): int
    {
        $name = Str::headline($type);
        $baseCode = Str::snake(Str::ascii($name));
        $code = $baseCode === '' ? 'categorie' : mb_substr($baseCode, 0, 50);

        return (int) DocumentCategory::query()->firstOrCreate(
            ['code' => $code],
            [
                'name' => $name,
                'description' => null,
                'is_active' => true,
                'sort_order' => 0,
            ],
        )->getKey();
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
