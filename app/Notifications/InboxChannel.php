<?php

namespace App\Notifications;

use App\Models\User;
use App\Support\LiveNotificationWindow;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;

final class InboxChannel
{
    public const CHANNELS = ['database', 'broadcast', LaboratoryBroadcastChannel::class];

    public function __construct(private readonly ChannelManager $notifications) {}

    public function send(object $notifiable, Notification $notification): void
    {
        $channels = array_intersect(self::CHANNELS, $notification->deliveryChannels($notifiable));
        DB::transaction(function () use ($notifiable, $notification, $channels): void {
            // Two workers can claim separate copies of the same UUID before either insert exists.
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['notification:'.$notification->id]);
            $delivered = in_array('database', $channels, true)
                ? $notifiable->notifications()->whereKey($notification->id)->exists()
                : $notifiable instanceof User && app(LiveNotificationWindow::class)->hasTemporary($notifiable, $notification->id);

            if ($delivered) {
                return;
            }

            $this->notifications->sendNow($notifiable, $notification, $channels);
        });
    }
}
