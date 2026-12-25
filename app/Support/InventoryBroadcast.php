<?php

namespace App\Support;

use App\Models\InventoryOrder;
use App\Services\LaboratoryWorkflowOwnership;
use Illuminate\Broadcasting\PrivateChannel;

final class InventoryBroadcast
{
    public static function permitted(int $labId, int $userId, string $permission): bool
    {
        if ($labId < 1 || $userId < 1) {
            return false;
        }

        return app(LaboratoryWorkflowOwnership::class)->eligibleUsers($labId)->find($userId)?->can($permission) ?? false;
    }

    /** @return list<PrivateChannel> */
    public static function orderChannels(InventoryOrder $order, ?int $recipient): array
    {
        $channels = [];
        $canReceive = $recipient && self::permitted((int) $order->lab_id, $recipient, 'view_iorders');
        if ($canReceive) {
            $channels[] = new PrivateChannel('users.'.$recipient);
        }
        $canViewOrder = $recipient === $order->user_id ? $canReceive
            : self::permitted((int) $order->lab_id, (int) $order->user_id, 'view_iorders');
        if ($canViewOrder) {
            $channels[] = new PrivateChannel('orders.'.$order->id);
        }

        return $channels;
    }
}
