<?php

namespace App\Jobs;

use App\Models\ProficiencyTest;
use App\Support\ProficiencyTestNotifier;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class CheckProficiencyTestDeadlines implements ShouldQueue
{
    use Queueable;

    public function handle(ProficiencyTestNotifier $notifier): void
    {
        $rounds = ProficiencyTest::query()
            ->whereIn('status', ['planned', 'in_progress'])
            ->whereRaw(ProficiencyTest::DEADLINE_SQL.' < ?', [today()->addDays(ProficiencyTest::REMINDER_DAYS + 1)])
            ->lazyById(100);

        foreach ($rounds as $test) {
            if ($test->deadlineState() === 'overdue') {
                $notifier->notifyOverdue($test);
            } else {
                $notifier->notifyDueSoon($test);
            }
        }
    }
}
