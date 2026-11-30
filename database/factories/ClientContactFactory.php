<?php

namespace Database\Factories;

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientContact;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ClientContact> */
class ClientContactFactory extends Factory
{
    protected $model = ClientContact::class;

    public function definition(): array
    {
        return ['client_id' => Client::factory(), 'client_establishment_id' => null, 'title' => 'M.', 'first_name' => fake()->firstName(), 'last_name' => fake()->lastName(), 'job_title' => fake()->jobTitle(), 'is_primary' => false];
    }

    public function forEstablishment(int $establishmentId): static
    {
        return $this->state(fn () => ['client_id' => null, 'client_establishment_id' => $establishmentId]);
    }

    public function primary(): static
    {
        return $this->state(fn () => ['is_primary' => true]);
    }
}
