<?php

namespace App\Services;

use App\Models\VAPSampleEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class InternalQualityControlQueue
{
    public const DISCIPLINES = ['microbiology', 'chemistry', 'microbiology_and_chemistry'];

    public const REVIEW = [...InternalQualityControlReview::HOLDS, 'review_due'];

    private const DECISION = "case when qc_recheck_required_at is not null and client_submitted_info->'qc_release'->>'decision' in ('released', 'trend_recorded') then 'review_due' else coalesce(nullif(client_submitted_info->'qc_release'->>'decision', ''), 'pending') end";

    private const ACTIVE = "status <> 'CANCELADO' and coalesce(retention_status, '') <> 'discarded'";

    /**
     * @param  Builder<VAPSampleEntry>  $samples
     * @return Builder<VAPSampleEntry>
     */
    public function filter(Builder $samples, string $stage): Builder
    {
        $samples->internalRawMaterialQualityControl();

        return match ($stage) {
            'all' => $samples,
            'open' => $samples->whereRaw(self::ACTIVE)->whereIn(DB::raw(self::DECISION), ['pending', ...self::REVIEW]),
            'pending' => $samples->whereRaw(self::ACTIVE)->whereRaw(self::DECISION." = 'pending'"),
            'held' => $samples->whereRaw(self::ACTIVE)->whereIn(DB::raw(self::DECISION), self::REVIEW),
            'closed' => $samples->where(fn (Builder $query) => $query->whereRaw('not ('.self::ACTIVE.')')
                ->orWhereNotIn(DB::raw(self::DECISION), ['pending', ...self::REVIEW])),
            default => $samples->whereRaw(self::DECISION.' = ?', [$stage]),
        };
    }

    /**
     * Group once for the queue and the report, including older entries with an empty decision.
     *
     * @param  Builder<VAPSampleEntry>  $samples
     * @return array<string, mixed>
     */
    public function totals(Builder $samples): array
    {
        $groups = (clone $samples)->internalRawMaterialQualityControl()->reorder()->toBase()
            ->selectRaw(self::DECISION.' as disposition, '.self::ACTIVE.' as active')
            ->selectRaw(<<<'SQL'
                client_submitted_info->>'analysis_discipline' as discipline,
                count(*) as total,
                count(*) filter (where status = 'EN_PROGRESO') as in_progress,
                count(*) filter (where status = 'COMPLETADO') as completed,
                count(*) filter (where collection_product_id is not null) as linked,
                count(*) filter (where client_submitted_info->>'qc_decision' = 'hold_until_release') as on_hold
            SQL)
            ->groupBy('disposition', 'active', 'discipline')->get();

        $decisions = array_fill_keys(['pending', 'review_due', ...array_keys(InternalQualityControlReview::DECISIONS)], 0);
        $disciplines = array_fill_keys(self::DISCIPLINES, 0);
        $held = $waiting = 0;
        foreach ($groups as $group) {
            if (isset($decisions[$group->disposition]) && ($group->disposition !== 'pending' || $group->active)) {
                $decisions[$group->disposition] += $group->total;
            }
            if (isset($disciplines[$group->discipline])) {
                $disciplines[$group->discipline] += $group->total;
            }
            if ($group->active && in_array($group->disposition, self::REVIEW, true)) {
                $held += $group->total;
            }
            if ($group->active && $group->disposition === 'pending') {
                $waiting += $group->on_hold;
            }
        }

        $open = $held + $decisions['pending'];

        return [
            'total' => $groups->sum('total'),
            'in_progress' => $groups->sum('in_progress'),
            'completed' => $groups->sum('completed'),
            'waiting_release' => $waiting,
            'pending_release_decision' => $decisions['pending'],
            'linked_to_normal_flow' => $groups->sum('linked'),
            'by_discipline' => $disciplines,
            'by_release_decision' => $decisions,
            'open' => $open,
            'held' => $held,
            'closed' => $groups->sum('total') - $open,
            ...$decisions,
        ];
    }
}
