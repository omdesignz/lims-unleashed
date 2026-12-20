<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\CalibrationStandardCertificateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * One calibration of a standard by a higher laboratory: the link that makes a result
 * traceable. A certificate that a job relied on is never changed; a new one is added.
 */
class CalibrationStandardCertificate extends Model
{
    /** @use HasFactory<CalibrationStandardCertificateFactory> */
    use HasFactory;

    protected $fillable = [
        'calibration_standard_id', 'number', 'issuer', 'accreditation', 'calibrated_at', 'due_at', 'coverage_factor',
        'drift', 'values', 'notes', 'created_by_id',
    ];

    protected function casts(): array
    {
        return [
            'calibrated_at' => 'date:Y-m-d', 'due_at' => 'date:Y-m-d', 'coverage_factor' => 'float', 'drift' => 'float', 'values' => 'array',
        ];
    }

    public function standard(): BelongsTo
    {
        return $this->belongsTo(CalibrationStandard::class, 'calibration_standard_id')->withTrashed();
    }

    public function jobs(): BelongsToMany
    {
        return $this->belongsToMany(CalibrationJob::class, 'calibration_job_standards');
    }

    public function covers(CarbonInterface $day): bool
    {
        return $this->calibrated_at->startOfDay()->lte($day) && $this->due_at->endOfDay()->gte($day);
    }
}
