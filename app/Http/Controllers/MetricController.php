<?php

namespace App\Http\Controllers;

use App\Http\Requests\LaboratoryMetricsRequest;
use App\Models\Invoice;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class MetricController extends Controller
{
    public function index(LaboratoryMetricsRequest $request, SampleLaboratoryAccess $access, LaboratoryWorkflowOwnership $ownership): Response
    {
        $labId = $access->activeLabId();
        $operator = $request->user();
        abort_unless($ownership->eligibleUsers($labId)->whereKey($operator->id)->exists(), 403);

        $start = $request->validated('date.start');
        $end = $request->validated('date.end');
        $samples = $access->samples()
            ->when($start, fn (Builder $query) => $query->where('sample_entries.received_at', '>=', $start))
            ->when($end, fn (Builder $query) => $query->where('sample_entries.received_at', '<', $request->date('date.end')->addDay()->startOfDay()))
            ->leftJoinSub(
                $ownership->collectionProductsForLaboratory($labId)->select('id', 'analysis_start_date', 'analysis_end_date'),
                'origin', 'origin.id', '=', 'sample_entries.collection_product_id',
            )
            ->select(['sample_entries.status', 'sample_entries.received_at'])
            ->selectRaw(<<<'SQL'
                CASE
                    WHEN sample_entries.analysis_start_date IS NULL AND sample_entries.analysis_end_date IS NULL
                        THEN (origin.analysis_end_date - origin.analysis_start_date) * 86400.0
                    ELSE EXTRACT(EPOCH FROM (sample_entries.analysis_end_date - sample_entries.analysis_start_date))
                END AS duration
                SQL);

        $months = DB::query()->fromSub($samples, 'records')
            ->selectRaw(<<<'SQL'
                DATE_TRUNC('month', received_at)::date AS month,
                COUNT(*) AS total,
                COUNT(*) FILTER (WHERE status = 'COMPLETADO') AS completed,
                COUNT(*) FILTER (WHERE status = 'CANCELADO') AS cancelled,
                COUNT(*) FILTER (WHERE duration >= 0 AND status = 'COMPLETADO') AS timed,
                SUM(duration) FILTER (WHERE duration >= 0 AND status = 'COMPLETADO') AS seconds
                SQL)
            ->groupBy('month')->orderByDesc('month')->get();

        $total = $months->sum('total');
        $completed = $months->sum('completed');
        $timed = $months->sum('timed');
        $duration = null;
        if ($timed) {
            $seconds = (int) round($months->sum('seconds') / $timed);
            $days = intdiv($seconds, 86400);
            $hours = intdiv($seconds % 86400, 3600);
            $minutes = intdiv($seconds % 3600, 60);
            $duration = implode(' ', array_filter([
                $days ? $days.($days === 1 ? ' dia' : ' dias') : null,
                $hours ? $hours.' h' : null,
                $minutes ? $minutes.' min' : null,
                $seconds % 60 || ! $seconds ? ($seconds % 60).' s' : null,
            ]));
        }

        return Inertia::render('Metrics/Index', [
            'total_records' => $total,
            'total_finalized_records' => $completed,
            'total_to_be_finalized_records' => $total - $completed - $months->sum('cancelled'),
            'average_response_time' => $duration,
            'measured_records' => $timed,
            'months' => $months->whereNotNull('month')->take(12)->map(fn (object $row): array => [
                'month' => $row->month, 'total' => $row->total, 'completed' => $row->completed, 'cancelled' => $row->cancelled,
            ])->values(),
            ...($operator->can('view_invoices') ? ['total_invoice_amount' => (string) Invoice::where('lab_id', $labId)
                ->paymentStatus('paid')
                ->when($start, fn (Builder $query) => $query->where('date', '>=', $start))
                ->when($end, fn (Builder $query) => $query->where('date', '<=', $end))
                ->sum('total')] : []),
            'query' => ['date' => $request->validated('date')],
        ]);
    }
}
