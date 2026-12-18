<?php

namespace App\Actions;

use App\Models\VAPSampleEntry;
use App\Support\SampleDeadline;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

class ListLaboratorySamples
{
    /**
     * @param  array{search?: ?string, status?: ?string, due?: ?string, page?: int|string, per_page?: int|string}  $filters
     * @return array{counts: array<string, int>, overdue: int, samples: LengthAwarePaginator<int, VAPSampleEntry>}
     */
    public function execute(int $labId, array $filters, bool $workbench = false): array
    {
        $samples = VAPSampleEntry::query()->where('lab_id', $labId);
        $totals = SampleDeadline::totals(clone $samples);

        if (filled($filters['search'] ?? null)) {
            $pattern = '%'.addcslashes($filters['search'], '%_\\').'%';
            $samples->where(fn (Builder $query) => $query->whereLike('name', $pattern)->orWhereLike('code', $pattern));
        }
        if (isset($filters['status'])) {
            $samples->where('status', $filters['status']);
        }
        if (($filters['due'] ?? null) === 'overdue') {
            SampleDeadline::pastDue($samples->whereIn('status', SampleDeadline::OPEN_STATUSES));
        }
        if (! $workbench) {
            $samples->with('customer:id,name');
        }

        return $totals + [
            'samples' => SampleDeadline::order($samples)
                ->paginate($workbench ? 20 : (int) ($filters['per_page'] ?? 25), [
                    'id', 'name', 'code', 'sample_type', 'status', 'customer_id', 'received_at', 'retention_due_at', 'client_submitted_info',
                ])->withQueryString(),
        ];
    }
}
