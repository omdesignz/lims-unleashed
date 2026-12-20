<?php

namespace App\Support;

use App\Models\VAPSampleEntry;
use Illuminate\Database\Eloquent\Builder;

/**
 * The delivery commitment of a sample entry: the date agreed with the client at
 * intake (`report_due_on`) and whether the work was marked urgent. Work queues
 * order open samples by this commitment, so what is due first is on top.
 */
class SampleDeadline
{
    public const OPEN_STATUSES = ['POR_INICIAR', 'EN_PROGRESO', 'EN_PAUSA'];

    public const STATUSES = [...self::OPEN_STATUSES, 'COMPLETADO', 'CANCELADO'];

    public const PRIORITIES = ['normal', 'urgent'];

    /** Ignore invalid dates from older imports just as date_format does for new entries. */
    public const DUE = <<<'SQL'
        CASE WHEN client_submitted_info->>'report_due_on' ~ '^[0-9]{4}-[0-9]{2}-[0-9]{2}$'
             AND pg_input_is_valid(client_submitted_info->>'report_due_on', 'date')
             THEN client_submitted_info->>'report_due_on' END
        SQL;

    public static function date(VAPSampleEntry $entry): ?string
    {
        $due = data_get($entry->client_submitted_info, 'report_due_on');
        if (! is_string($due) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $due, $parts)) {
            return null;
        }

        return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) ? $due : null;
    }

    /**
     * @param  Builder<VAPSampleEntry>  $query
     * @return array{counts: array<string, int>, overdue: int}
     */
    public static function totals(Builder $query): array
    {
        $counts = array_fill_keys(self::STATUSES, 0);
        $overdue = 0;
        $rows = $query->selectRaw('status, count(*) as total, count(*) filter (where '.self::DUE.' < ?) as late', [today()->toDateString()])
            ->groupBy('status')->toBase()->get();
        foreach ($rows as $row) {
            if (isset($counts[$row->status])) {
                $counts[$row->status] = (int) $row->total;
            }
            if (in_array($row->status, self::OPEN_STATUSES, true)) {
                $overdue += (int) $row->late;
            }
        }

        return ['counts' => $counts, 'overdue' => $overdue];
    }

    /**
     * Commitments that fell in a period, and how many of them were kept.
     *
     * @param  Builder<VAPSampleEntry>  $query
     * @return array{int, int}
     */
    public static function kept(Builder $query, string $from, string $to): array
    {
        $row = $query->where('status', '!=', 'CANCELADO')->whereRaw(self::DUE.' between ? and ?', [$from, $to])
            ->selectRaw('count(*) as total, count(*) filter (where to_char(analysis_end_date, \'YYYY-MM-DD\') <= '.self::DUE.') as met')->toBase()->first();

        return [(int) $row->total, (int) $row->met];
    }

    /**
     * A work queue filters by open status, while the issuance workflow tracks
     * all unissued reports, including those whose analysis is complete.
     *
     * @param  Builder<VAPSampleEntry>  $query
     * @return Builder<VAPSampleEntry>
     */
    public static function pastDue(Builder $query): Builder
    {
        return $query->whereRaw(self::DUE.' < ?', [today()->toDateString()]);
    }

    /**
     * Open work first; within it urgent samples, then the earliest agreed date,
     * then samples without a date in order of reception.
     *
     * @param  Builder<VAPSampleEntry>  $query
     * @return Builder<VAPSampleEntry>
     */
    public static function order(Builder $query): Builder
    {
        $open = "status IN ('".implode("','", self::OPEN_STATUSES)."')";

        return $query
            ->orderByRaw("CASE WHEN {$open} THEN 0 ELSE 1 END")
            ->orderByRaw("CASE WHEN {$open} AND client_submitted_info->>'priority' = 'urgent' THEN 0 ELSE 1 END")
            ->orderByRaw("CASE WHEN {$open} THEN ".self::DUE.' END ASC NULLS LAST')
            ->orderByRaw("CASE WHEN {$open} THEN received_at END ASC NULLS LAST")
            ->orderByDesc('id');
    }

    /**
     * @return array{report_due_on: string|null, urgent: bool, overdue: bool}
     */
    public static function describe(VAPSampleEntry $entry): array
    {
        $due = self::date($entry);
        $open = in_array($entry->status, self::OPEN_STATUSES, true);

        return [
            'report_due_on' => $due,
            'urgent' => data_get($entry->client_submitted_info, 'priority') === 'urgent',
            'overdue' => $open && $due !== null && $due < today()->toDateString(),
        ];
    }
}
