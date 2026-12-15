<?php

namespace Database\Factories;

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientInteraction;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ClientInteraction> */
class ClientInteractionFactory extends Factory
{
    protected $model = ClientInteraction::class;

    public function definition(): array
    {
        return [
            'client_id' => Client::factory(),
            'contact_id' => null,
            'category' => ClientInteraction::CATEGORY_CALL,
            'title' => fake()->sentence(4),
            'description' => null,
            'occurred_at' => now(),
            'actor_user_id' => User::factory(),
        ];
    }
}
