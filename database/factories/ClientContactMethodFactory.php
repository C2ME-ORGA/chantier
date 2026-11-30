<?php

namespace Database\Factories;

use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientContactMethod;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ClientContactMethod> */
class ClientContactMethodFactory extends Factory
{
    protected $model = ClientContactMethod::class;

    public function definition(): array
    {
        return ['client_contact_id' => ClientContact::factory(), 'channel' => 'email', 'type' => null, 'value' => fake()->safeEmail(), 'is_primary' => false];
    }
}
