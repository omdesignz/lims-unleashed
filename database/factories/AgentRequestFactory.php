<?php

namespace Database\Factories;

use App\Models\AgentRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AgentRequest>
 */
class AgentRequestFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'token_id' => fake()->numberBetween(1, 100000),
            'agent' => 'Claude',
            'tool' => 'find-records',
            'writes' => false,
            'arguments' => ['type' => 'samples'],
            'fingerprint' => hash('sha256', fake()->uuid()),
            'outcome' => AgentRequest::DONE,
            'ip' => fake()->ipv4(),
            'duration_ms' => fake()->numberBetween(20, 900),
        ];
    }

    public function writing(): static
    {
        return $this->state(['writes' => true, 'tool' => 'create-nonconformity']);
    }
}
