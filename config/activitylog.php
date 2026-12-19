<?php

use App\Models\ISOActivityLog;
use Spatie\Activitylog\Actions\CleanActivityLogAction;
use Spatie\Activitylog\Actions\LogActivityAction;

return [

    /*
     * If set to false, no activities will be saved to the database.
     * ACTIVITY_LOGGER_ENABLED is the name Activitylog 4 read; it still works.
     */
    'enabled' => env('ACTIVITYLOG_ENABLED', env('ACTIVITY_LOGGER_ENABLED', true)),

    /*
     * When the clean command is executed, all recording activities older than
     * the number of days specified here will be deleted.
     */
    'clean_after_days' => 365,

    /*
     * If no log name is passed to the activity() helper
     * we use this default log name.
     */
    'default_log_name' => 'default',

    /*
     * You can specify an auth driver here that gets user models.
     * If this is null we'll use the current Laravel auth driver.
     */
    'default_auth_driver' => null,

    /*
     * If set to true, the subject relationship on activities
     * will include soft deleted models.
     */
    'include_soft_deleted_subjects' => true,

    /*
     * This model will be used to log activity. It keeps the activity_log table.
     * It should implement the Spatie\Activitylog\Contracts\Activity interface
     * and extend Illuminate\Database\Eloquent\Model.
     */
    'activity_model' => ISOActivityLog::class,

    /*
     * These attributes will be excluded from logging for all models.
     * Model-specific exclusions via logExcept() are merged with these.
     */
    'default_except_attributes' => [],

    /*
     * When enabled, activities are buffered in memory and inserted in a
     * single bulk query after the response has been sent to the client.
     * Several actions read their audit entry back to prove it was stored,
     * so this stays off.
     */
    'buffer' => [
        'enabled' => env('ACTIVITYLOG_BUFFER_ENABLED', false),
    ],

    /*
     * These action classes can be overridden to customize how activities
     * are logged and cleaned. Your custom classes must extend the originals.
     */
    'actions' => [
        'log_activity' => LogActivityAction::class,
        'clean_log' => CleanActivityLogAction::class,
    ],

    /*
     * This is the custom configuration for ISO 17025 related activity logging.
     * It includes retention period, required fields, and snapshot relations.
     */

    'iso_17025' => [
        'retention_period' => env('AUDIT_RETENTION_YEARS', 10) * 365, // days
        'required_fields' => [
            'user_id',
            'change_reason',
            'approval_status',
            'related_entities',
        ],
        'snapshot_relations' => [
            'quality_certificates' => ['collection', 'results', 'customer', 'product', 'warehouse'],
            'collection_product' => ['results', 'product', 'customer', 'warehouse'],
            'results' => ['parameter', 'unit', 'standard'],
        ],
    ],
];
