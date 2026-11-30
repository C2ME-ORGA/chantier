<?php

namespace Database\Factories;

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientIndividualDetail;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ClientIndividualDetail> */
class ClientIndividualDetailFactory extends Factory
{
    protected $model = ClientIndividualDetail::class;

    public function definition(): array
    {
        return ['client_id' => Client::factory()->individual(), 'title' => fake()->randomElement(['M.', 'Mme']), 'first_name' => fake()->firstName(), 'last_name' => fake()->lastName()];
    }
}
