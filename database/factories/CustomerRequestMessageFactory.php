<?php

namespace Database\Factories;

use App\Models\CustomerRequest;
use App\Models\CustomerRequestMessage;
use App\Models\PortalServiceInvitation;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<CustomerRequestMessage> */
class CustomerRequestMessageFactory extends Factory
{
    public function definition(): array
    {
        return [
            'customer_request_id' => function (): int {
                $recipient = PortalServiceInvitation::factory()->create();

                return CustomerRequest::create($recipient->only('lab_id', 'customer_id', 'warehouse_id') + [
                    'title' => fake()->sentence(), 'status' => 'pending', 'submitted_at' => now(),
                ])->id;
            },
            'body' => fake()->sentence(),
        ];
    }

    public function fromStaff(User $user): static
    {
        return $this->state(['staff_id' => $user->id]);
    }
}
