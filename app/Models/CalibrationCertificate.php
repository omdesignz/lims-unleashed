<?php

namespace App\Models;

use Database\Factories\CalibrationCertificateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * A certificate as it was issued. Its content never changes: a correction is a new version
 * that names the one it replaces (ISO/IEC 17025:2017, 7.8.8).
 */
class CalibrationCertificate extends Model
{
    /** @use HasFactory<CalibrationCertificateFactory> */
    use HasFactory;

    public const STATUSES = ['issued' => 'Válido', 'replaced' => 'Substituído', 'voided' => 'Anulado'];

    protected $fillable = [
        'lab_id', 'calibration_job_id', 'replaces_id', 'number', 'version', 'status', 'payload', 'content_hash',
        'verification_code', 'amendment_reason', 'issued_at', 'issued_by_id', 'voided_at', 'void_reason',
    ];

    protected function casts(): array
    {
        return ['payload' => 'array', 'version' => 'integer', 'issued_at' => 'datetime', 'voided_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $certificate): void {
            if ($certificate->isDirty(['payload', 'content_hash', 'number', 'version', 'verification_code', 'calibration_job_id', 'lab_id', 'issued_at'])) {
                throw new LogicException('An issued calibration certificate cannot be rewritten.');
            }
        });
        static::deleting(fn () => throw new LogicException('An issued calibration certificate cannot be deleted.'));
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(CalibrationJob::class, 'calibration_job_id')->withTrashed();
    }

    public function replaces(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaces_id');
    }

    public function lab(): BelongsTo
    {
        return $this->belongsTo(VAPLab::class, 'lab_id');
    }

    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by_id');
    }

    /** @param array<string, mixed> $payload */
    public static function hashOf(array $payload): string
    {
        return hash('sha256', json_encode(self::sorted($payload), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }

    public function isIntact(): bool
    {
        return hash_equals($this->content_hash, self::hashOf($this->payload));
    }

    /** jsonb does not keep the order of keys, so the digest is taken in one fixed order. */
    private static function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            // PostgreSQL returns 2.0 as 2: both must give the same digest.
            return is_float($value) && floor($value) === $value && abs($value) < 1e15 ? (int) $value : $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::sorted(...), $value);
    }
}
