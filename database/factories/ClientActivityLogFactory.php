<?php

namespace Database\Factories;

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ClientActivityLog> */
class ClientActivityLogFactory extends Factory
{
    protected $model = ClientActivityLog::class;

    public function definition(): array
    {
        return [
            'subject_type' => Client::class,
            'subject_id' => Client::factory(),
            'action' => 'created',
            'actor_user_id' => User::factory(),
            'occurred_at' => now(),
            'context' => null,
        ];
    }
}
