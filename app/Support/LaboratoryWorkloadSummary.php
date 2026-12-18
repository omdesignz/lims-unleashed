<?php

namespace App\Support;

use App\Models\CollectionProduct;
use App\Models\QualityCertificate;
use App\Models\VAPSampleEntry;
use App\Services\LaboratoryWorkflowOwnership;
use Carbon\CarbonImmutable;

class LaboratoryWorkloadSummary
{
    public function __construct(private readonly LaboratoryWorkflowOwnership $ownership) {}

    /** @return array<string, mixed> */
    public function forLaboratory(int $labId, int $userId): array
    {
        $ownedProducts = $this->ownership->collectionProductsForLaboratory($labId)->select('collection_product.id');
        $totals = ['total' => 0, 'open' => 0, 'issued' => 0, 'overdue' => 0, 'without_due_date' => 0,
            'unassigned' => 0, 'assigned_to_me' => 0, 'turnaround_count' => 0,
            'origins' => ['proposal' => 0, 'direct' => 0, 'internal' => 0]];
        $turnaroundHours = 0;
        $now = CarbonImmutable::now();

        VAPSampleEntry::query()->where('lab_id', $labId)->where('status', '!=', 'CANCELADO')
            ->select(['id', 'proposal_id', 'received_at', 'client_submitted_info'])
            ->selectSub(CollectionProduct::query()->select('owner_id')->whereColumn('id', 'sample_entries.collection_product_id')
                ->whereIn('id', clone $ownedProducts)->limit(1), 'work_owner_id')
            ->selectSub(QualityCertificate::query()->selectRaw('min(validated_at)')->whereColumn('collection_id', 'sample_entries.collection_product_id')
                ->whereIn('collection_id', clone $ownedProducts), 'report_issued_at')
            ->chunkById(250, function ($entries) use (&$totals, &$turnaroundHours, $userId, $now): void {
                foreach ($entries as $entry) {
                    $totals['total']++;
                    $origin = $entry->proposal_id ? 'proposal' : (data_get($entry->client_submitted_info, 'request_origin') === 'internal' ? 'internal' : 'direct');
                    $totals['origins'][$origin]++;
                    if ($entry->report_issued_at) {
                        $totals['issued']++;
                        $issued = CarbonImmutable::parse($entry->report_issued_at);
                        if ($entry->received_at && $issued->betweenIncluded($now->subDays(30), $now) && $issued->greaterThanOrEqualTo($entry->received_at)) {
                            $turnaroundHours += $entry->received_at->diffInHours($issued);
                            $totals['turnaround_count']++;
                        }

                        continue;
                    }
                    $totals['open']++;
                    $totals['unassigned'] += $entry->work_owner_id === null ? 1 : 0;
                    $totals['assigned_to_me'] += (int) $entry->work_owner_id === $userId ? 1 : 0;
                    $due = SampleDeadline::date($entry);
                    if ($due === null) {
                        $totals['without_due_date']++;
                    } elseif ($due < $now->toDateString()) {
                        $totals['overdue']++;
                    }
                }
            });

        return [...$totals, 'average_turnaround_days' => $totals['turnaround_count'] ? round($turnaroundHours / 24 / $totals['turnaround_count'], 1) : null];
    }
}
