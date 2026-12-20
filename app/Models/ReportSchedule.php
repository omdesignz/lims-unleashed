<?php

namespace App\Models;

use App\Support\Reports\ReportPeriod;
use Carbon\CarbonImmutable;
use Database\Factories\ReportScheduleFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A report that arrives by e-mail when each period ends.
 *
 * @property list<int> $recipient_ids
 * @property CarbonImmutable $next_run_on
 */
class ReportSchedule extends Model
{
    /** @use HasFactory<ReportScheduleFactory> */
    use HasFactory;

    /** frequency => [label, the period each delivery covers] */
    public const FREQUENCIES = [
        'weekly' => ['Todas as segundas-feiras', 'last_week'],
        'monthly' => ['No dia 1 de cada mês', 'last_month'],
        'quarterly' => ['No início de cada trimestre', 'last_quarter'],
    ];

    /** @var list<string> */
    protected $fillable = ['lab_id', 'created_by_id', 'report', 'customer_id', 'frequency', 'recipient_ids', 'next_run_on', 'last_sent_at', 'last_problem'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['recipient_ids' => 'array', 'next_run_on' => 'immutable_date', 'last_sent_at' => 'datetime'];
    }

    /** The first day after `$after` on which this frequency has a whole period to report. */
    public static function nextRun(string $frequency, ?CarbonImmutable $after = null): CarbonImmutable
    {
        $after = ($after ?? CarbonImmutable::today())->startOfDay();

        return match ($frequency) {
            'weekly' => $after->startOfWeek()->addWeek(),
            'quarterly' => $after->startOfQuarter()->addQuarter(),
            default => $after->startOfMonth()->addMonth(),
        };
    }

    /** What the delivery due on `next_run_on` covers, even if it goes out late. */
    public function period(): ReportPeriod
    {
        return ReportPeriod::preset(self::FREQUENCIES[$this->frequency][1], $this->next_run_on);
    }

    /**
     * Those a person set up or receives.
     *
     * @param  Builder<ReportSchedule>  $query
     * @return Builder<ReportSchedule>
     */
    public function scopeConcerning(Builder $query, User $user, int $labId): Builder
    {
        return $query->where('lab_id', $labId)->where(fn (Builder $own): Builder => $own->where('created_by_id', $user->id)->orWhereJsonContains('recipient_ids', $user->id));
    }

    public function laboratory(): BelongsTo
    {
        return $this->belongsTo(VAPLab::class, 'lab_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id')->withTrashed();
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }
}
