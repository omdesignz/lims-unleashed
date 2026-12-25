<?php

namespace App\Jobs;

use App\Models\InventorySupplierAssessment;
use App\Support\SupplierAssessmentNotifier;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class CheckSupplierAssessmentDeadlines implements ShouldQueue
{
    use Queueable;

    public function handle(SupplierAssessmentNotifier $notifier): void
    {
        InventorySupplierAssessment::current()
            ->with('supplier:id,name')
            ->whereHas('supplier')
            ->whereNotNull('next_review_at')
            ->whereDate('next_review_at', '<=', now()->addDays(14))
            ->lazyById(100)
            ->each(function (InventorySupplierAssessment $assessment) use ($notifier): void {
                if ($assessment->next_review_at?->isBefore(today())) {
                    $notifier->notifyOverdue($assessment);

                    return;
                }

                $notifier->notifyDueSoon($assessment);
            });

        InventorySupplierAssessment::whereIn('action_state', ['open', 'verification'])->with('supplier:id,name')
            ->whereDate('follow_up_due_at', '<=', today()->addDays(14))
            ->lazyById(100)
            ->each(fn (InventorySupplierAssessment $assessment) => $notifier->notifyFollowUp($assessment));

        InventorySupplierAssessment::current()
            ->with('supplier:id,name')
            ->where('risk_level', 'critical')
            ->whereHas('supplier')
            ->lazyById(100)
            ->each(fn (InventorySupplierAssessment $assessment) => $notifier->notifyCriticalRisk($assessment));
    }
}
