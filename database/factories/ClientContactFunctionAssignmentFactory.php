<?php

namespace Database\Factories;

use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientContactFunctionAssignment;
use App\Domains\Clients\Models\ClientContactFunction;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ClientContactFunctionAssignment> */
class ClientContactFunctionAssignmentFactory extends Factory
{
    protected $model = ClientContactFunctionAssignment::class;

    public function definition(): array
    {
        return [
            'client_contact_id' => ClientContact::factory(),
            'client_contact_function_id' => ClientContactFunction::factory(),
            'is_primary' => false,
        ];
    }

    public function primary(): static
    {
        return $this->state(fn () => ['is_primary' => true]);
    }
}
