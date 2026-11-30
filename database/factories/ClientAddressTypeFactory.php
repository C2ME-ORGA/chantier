<?php

namespace Database\Factories;

use App\Domains\Clients\Models\ClientAddressType;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ClientAddressType> */
class ClientAddressTypeFactory extends Factory
{
    protected $model = ClientAddressType::class;

    public function definition(): array
    {
        return ['code' => strtoupper(fake()->unique()->lexify('ADDR????')), 'name' => fake()->randomElement(['Facturation', 'Livraison', 'Chantier']), 'is_system' => false, 'is_active' => true];
    }
}
