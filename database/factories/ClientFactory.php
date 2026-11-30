<?php

namespace Database\Factories;

use App\Domains\Clients\Models\Client;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Client> */
class ClientFactory extends Factory
{
    protected $model = Client::class;

    public function definition(): array
    {
        return ['reference' => 'CLI-'.fake()->unique()->numerify('######'), 'type' => 'company'];
    }

    public function individual(): static
    {
        return $this->state(fn () => ['type' => 'individual']);
    }
}
