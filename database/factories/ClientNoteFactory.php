<?php

namespace Database\Factories;

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientNote;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ClientNote> */
class ClientNoteFactory extends Factory
{
    protected $model = ClientNote::class;

    public function definition(): array
    {
        return ['client_id' => Client::factory(), 'user_id' => User::factory(), 'content' => fake()->paragraph(), 'noted_at' => now()];
    }
}
