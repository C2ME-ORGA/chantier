<?php

namespace Database\Factories;

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientEstablishment;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ClientEstablishment> */
class ClientEstablishmentFactory extends Factory
{
    protected $model = ClientEstablishment::class;

    public function definition(): array
    {
        return ['client_id' => Client::factory(), 'name' => fake()->city(), 'siret' => null, 'is_head_office' => false];
    }
}
