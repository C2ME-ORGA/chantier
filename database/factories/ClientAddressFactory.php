<?php

namespace Database\Factories;

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientAddress;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ClientAddress> */
class ClientAddressFactory extends Factory
{
    protected $model = ClientAddress::class;

    public function definition(): array
    {
        return ['client_id' => Client::factory(), 'client_establishment_id' => null, 'label' => 'Siège social', 'line_1' => fake()->streetAddress(), 'line_2' => null, 'line_3' => null, 'postal_code' => fake()->postcode(), 'city' => fake()->city(), 'region' => 'Pays de la Loire', 'country_code' => 'FR', 'country' => 'France'];
    }

    public function forEstablishment(int $establishmentId): static
    {
        return $this->state(fn () => ['client_id' => null, 'client_establishment_id' => $establishmentId]);
    }
}
