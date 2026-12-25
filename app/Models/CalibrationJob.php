<?php

namespace App\Models;

use Database\Factories\CalibrationJobFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/** One instrument going through the laboratory, from reception to the certificate in the customer's hands. */
class CalibrationJob extends Model
{
    /** @use HasFactory<CalibrationJobFactory> */
    use HasFactory, SoftDeletes;

    public const LOG = 'calibration_jobs';

    public const RECEIVED = 'received';

    public const MEASURING = 'measuring';

    public const REVIEW = 'review';

    public const ISSUED = 'issued';

    public const DELIVERED = 'delivered';

    public const CANCELLED = 'cancelled';

    /** The stages of the work, in order. A cancelled job left the line. */
    public const STAGES = [self::RECEIVED, self::MEASURING, self::REVIEW, self::ISSUED, self::DELIVERED];

    public const OPEN = [self::RECEIVED, self::MEASURING, self::REVIEW];

    protected $fillable = [
        'lab_id', 'number', 'calibration_instrument_id', 'customer_id', 'calibration_procedure_id', 'status', 'revision',
        'received_at', 'due_at', 'site', 'site_address', 'customer_reference', 'condition_notes', 'conformity_requested',
        'interval_agreed', 'procedure_snapshot', 'instrument_snapshot', 'environment', 'measurements', 'results',
        'adjusted', 'adjustment_notes', 'remarks', 'deviation_notes', 'calibrated_at', 'technician_id', 'measured_by_id', 'submitted_at',
        'review_notes', 'amendment_reason', 'delivered_at', 'delivered_to', 'cancel_reason', 'created_by_id',
    ];

    protected function casts(): array
    {
        return [
            'received_at' => 'date:Y-m-d', 'due_at' => 'date:Y-m-d', 'calibrated_at' => 'date:Y-m-d',
            'submitted_at' => 'datetime', 'delivered_at' => 'datetime',
            'conformity_requested' => 'boolean', 'interval_agreed' => 'boolean', 'adjusted' => 'boolean',
            'procedure_snapshot' => 'array', 'reference_snapshot' => 'array', 'instrument_snapshot' => 'array', 'environment' => 'array',
            'measurements' => 'array', 'results' => 'array', 'revision' => 'integer',
        ];
    }

    public function instrument(): BelongsTo
    {
        return $this->belongsTo(CalibrationInstrument::class, 'calibration_instrument_id')->withTrashed();
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function procedure(): BelongsTo
    {
        return $this->belongsTo(CalibrationProcedure::class, 'calibration_procedure_id')->withTrashed();
    }

    public function technician(): BelongsTo
    {
        return $this->belongsTo(User::class, 'technician_id');
    }

    public function measuredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'measured_by_id');
    }

    public function standardCertificates(): BelongsToMany
    {
        return $this->belongsToMany(CalibrationStandardCertificate::class, 'calibration_job_standards');
    }

    public function certificates(): HasMany
    {
        return $this->hasMany(CalibrationCertificate::class)->orderByDesc('version');
    }

    public function currentCertificate(): HasOne
    {
        return $this->hasOne(CalibrationCertificate::class)->where('status', 'issued')->latestOfMany('version');
    }

    public function isOverdue(): bool
    {
        return in_array($this->status, self::OPEN, true) && $this->due_at !== null && $this->due_at->isBefore(today());
    }

    /** The measurements may be written until they are handed in for review. */
    public function acceptsMeasurements(): bool
    {
        return in_array($this->status, [self::RECEIVED, self::MEASURING], true);
    }
}
