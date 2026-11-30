<?php

namespace Database\Factories;

use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientAddressType;
use App\Domains\Clients\Models\ClientAddressTypeAssignment;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ClientAddressTypeAssignment> */
class ClientAddressTypeAssignmentFactory extends Factory
{
    protected $model = ClientAddressTypeAssignment::class;

    public function definition(): array
    {
        return [
            'client_address_id' => ClientAddress::factory(),
            'client_address_type_id' => ClientAddressType::factory(),
            'is_primary' => false,
        ];
    }

    public function primary(): static
    {
        return $this->state(fn () => ['is_primary' => true]);
    }
}
