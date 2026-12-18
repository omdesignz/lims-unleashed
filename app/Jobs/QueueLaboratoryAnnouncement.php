<?php

namespace App\Jobs;

use App\Actions\IssueLaboratoryNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class QueueLaboratoryAnnouncement implements ShouldQueue
{
    use Queueable;

    /**
     * @param  array<string, mixed>  $intent
     * @param  array<int, string>  $deliveryIds  Notification UUIDs keyed by recipient ID
     */
    public function __construct(
        private readonly int $announcementId,
        private readonly array $intent,
        private readonly array $deliveryIds,
    ) {
        $this->onConnection('database')->onQueue(ProcessNotificationOutbox::QUEUE)->beforeCommit();
    }

    public function handle(IssueLaboratoryNotification $action): void
    {
        $action->deliver($this->announcementId, $this->intent, $this->deliveryIds);
    }
}
