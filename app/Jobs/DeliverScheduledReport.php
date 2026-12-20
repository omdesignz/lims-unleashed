<?php

namespace App\Jobs;

use App\Mail\ScheduledReportMail;
use App\Models\ReportSchedule;
use App\Models\User;
use App\Services\LaboratoryWorkflowOwnership;
use App\Support\Reports\ReportCatalogue;
use App\Support\Reports\ReportDocument;
use App\Support\Reports\ReportPeriod;
use App\Support\Reports\ReportScope;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;
use Throwable;

/** Writes the report as that person would read it today, and sends it to them alone. */
class DeliverScheduledReport implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 180;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(
        public readonly int $scheduleId,
        public readonly int $recipientId,
        public readonly string $from,
        public readonly string $to,
    ) {
        $this->onQueue('mail');
    }

    public function handle(ReportCatalogue $reports, LaboratoryWorkflowOwnership $ownership): void
    {
        $schedule = ReportSchedule::query()->with('laboratory')->find($this->scheduleId);
        if (! $schedule?->laboratory || ! in_array($this->recipientId, $schedule->recipient_ids, true)) {
            return;
        }
        $reader = $ownership->eligibleUsers($schedule->lab_id)->find($this->recipientId);
        $report = $reports->all()->get($schedule->report);
        // Access may have ended since this was set up.
        if (! $reader || ! $report?->allows($reader)) {
            $name = $reader?->name ?? User::query()->withTrashed()->whereKey($this->recipientId)->value('name');
            $schedule->update(['last_problem' => "{$name} já não tem acesso a este relatório e não o recebeu."]);

            return;
        }

        $period = ReportPeriod::between($this->from, $this->to);
        $content = $reports->run($report, new ReportScope($reader, $schedule->lab_id, $period, $schedule->customer_id));
        $document = new ReportDocument($content, $schedule->laboratory->name, $reader->name);
        Mail::to($reader->email)->send(new ScheduledReportMail($content, $schedule->laboratory->name, $document->filename('pdf'), $document->pdf()->output()));
        $schedule->update(['last_sent_at' => now()]);
    }

    public function failed(?Throwable $problem): void
    {
        $name = User::query()->withTrashed()->whereKey($this->recipientId)->value('name');
        ReportSchedule::query()->whereKey($this->scheduleId)->update(['last_problem' => "Não foi possível enviar a {$name}."]);
    }
}
