<?php

namespace App\Notifications;

use App\Jobs\ProcessNotificationOutbox;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\BroadcastMessage;

trait QueuesInboxDelivery
{
    /** @return list<string> */
    public function via(object $notifiable): array
    {
        $channels = $this->deliveryChannels($notifiable);

        if (config('queue.default') !== 'redis' || $notifiable instanceof AnonymousNotifiable || ! array_intersect($channels, InboxChannel::CHANNELS)) {
            return $channels;
        }

        return [InboxChannel::class, ...array_diff($channels, InboxChannel::CHANNELS)];
    }

    /** @return array<class-string, string> */
    public function viaConnections(): array
    {
        return [InboxChannel::class => 'database'];
    }

    /** @return array<class-string, string> */
    public function viaQueues(): array
    {
        return [InboxChannel::class => ProcessNotificationOutbox::QUEUE];
    }

    private function queueBroadcast(object $notifiable, ?string $queue = 'broadcasts'): BroadcastMessage
    {
        $message = new BroadcastMessage($this->toDatabase($notifiable));
        if (in_array(InboxChannel::class, $this->via($notifiable), true)) {
            return $message->onConnection('database')->onQueue(ProcessNotificationOutbox::QUEUE);
        }

        return $message->onQueue($queue);
    }
}
