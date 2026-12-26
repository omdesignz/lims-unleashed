<?php

namespace App\Enums;

enum MaintenanceTaskPeriodicityUnit: string
{
    case HOURS = 'hours';
    case DAYS = 'days';
    case WEEKS = 'weeks';
    case MONTHS = 'months';
    case YEARS = 'years';

    public function label(): string
    {
        return match ($this) {
            self::HOURS => trans('lims.general.labels.maintenance_tasks.periodicity_unit_options.hours'),
            self::DAYS => trans('lims.general.labels.maintenance_tasks.periodicity_unit_options.days'),
            self::WEEKS => trans('lims.general.labels.maintenance_tasks.periodicity_unit_options.weeks'),
            self::MONTHS => trans('lims.general.labels.maintenance_tasks.periodicity_unit_options.months'),
            self::YEARS => trans('lims.general.labels.maintenance_tasks.periodicity_unit_options.years'),
        };
    }
}
