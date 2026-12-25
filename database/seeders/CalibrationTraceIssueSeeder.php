<?php

namespace Database\Seeders;

use App\Models\CalibrationTraceIssue;
use Illuminate\Database\Seeder;

class CalibrationTraceIssueSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment(['local', 'testing'])) {
            CalibrationTraceIssue::factory()->create();
        }
    }
}
