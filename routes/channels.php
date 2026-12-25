<?php

use App\Models\InventoryOrder;
use App\Models\User;
use App\Support\InventoryBroadcast;
use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| Broadcast Channels
|--------------------------------------------------------------------------
|
| Here you may register all of the event broadcasting channels that your
| application supports. The given channel authorization callbacks are
| used to check if an authenticated user can listen to the channel.
|
*/

Broadcast::channel('users.{id}', function (User $user, string $id): bool {
    return $user->is_active && $user->hasVerifiedEmail() && (string) $user->getKey() === $id;
});

Broadcast::channel('orders.{orderId}', function (User $user, string $orderId): bool {
    if (! preg_match('/^[1-9]\d{0,17}$/D', $orderId)) {
        return false;
    }
    $labId = InventoryOrder::whereKey($orderId)->where('user_id', $user->id)->value('lab_id');

    return $labId && InventoryBroadcast::permitted($labId, $user->id, 'view_iorders');
});

Broadcast::channel('inventory.{labId}', function (User $user, string $labId): bool {
    return preg_match('/^[1-9]\d{0,17}$/D', $labId) && InventoryBroadcast::permitted((int) $labId, $user->id, 'view_inventory');
});
