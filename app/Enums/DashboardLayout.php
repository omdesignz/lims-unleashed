<?php

namespace App\Enums;

/**
 * The dashboards whose blocks a person can rearrange, and the blocks each one
 * may hold. A saved layout only ever lists keys from here.
 */
enum DashboardLayout: string
{
    case TODAY = 'today';
    case MAINTENANCE = 'maintenance';
    case NOTIFICATION_ANALYTICS = 'notification-analytics';

    /**
     * @return list<string>
     */
    public function blocks(): array
    {
        return match ($this) {
            self::TODAY => ['flow', 'queue', 'stock'],
            self::MAINTENANCE => ['tasks', 'status-chart', 'quick-actions', 'cost'],
            self::NOTIFICATION_ANALYTICS => ['reading', 'trend', 'types', 'recipients'],
        };
    }
}
