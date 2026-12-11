<?php

namespace Database\Factories;

use App\Domains\Clients\Models\Client;
use App\Domains\Documents\Models\Document;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Document> */
class DocumentFactory extends Factory
{
    protected $model = Document::class;

    public function definition(): array
    {
        return [
            'client_id' => Client::factory(),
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

    public function forClient(Client $client): static
    {
        return $this->state(fn (): array => ['client_id' => $client->getKey()]);
    }

    public function createdBy(User $user): static
    {
        return $this->state(fn (): array => ['created_by_user_id' => $user->getKey()]);
    }
}
