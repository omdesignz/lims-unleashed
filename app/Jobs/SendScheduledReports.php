<?php

namespace App\Jobs;

use App\Models\ReportSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/** Every morning: hands out the reports whose period ended, one delivery for each person. */
class SendScheduledReports implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        ReportSchedule::query()->whereDate('next_run_on', '<=', today())->orderBy('id')->pluck('id')->each(fn (int $id) => DB::transaction(function () use ($id): void {
            $schedule = ReportSchedule::query()->lockForUpdate()->find($id);
            // Another run may have taken it in the meantime.
            if (! $schedule || $schedule->next_run_on->isAfter(today())) {
                return;
            }
            $period = $schedule->period();
            foreach ($schedule->recipient_ids as $recipient) {
                DeliverScheduledReport::dispatch($schedule->id, $recipient, $period->from->toDateString(), $period->to->toDateString())->afterCommit();
            }
            $schedule->update(['next_run_on' => ReportSchedule::nextRun($schedule->frequency, CarbonImmutable::today()), 'last_problem' => null]);
        }));
    }
}
