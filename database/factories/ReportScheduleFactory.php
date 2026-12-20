<?php

namespace Database\Factories;

use App\Models\ReportSchedule;
use App\Models\User;
use App\Models\VAPLab;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ReportSchedule> */
class ReportScheduleFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'lab_id' => VAPLab::factory(),
            'created_by_id' => User::factory(),
            'report' => 'activity',
            'frequency' => 'monthly',
            'recipient_ids' => fn (array $attributes): array => [$attributes['created_by_id']],
            'next_run_on' => ReportSchedule::nextRun('monthly')->toDateString(),
        ];
    }
}
