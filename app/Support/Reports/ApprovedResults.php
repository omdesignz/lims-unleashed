<?php

namespace App\Support\Reports;

use App\Models\Result;
use App\Services\LaboratoryWorkflowOwnership;
use App\Support\ReportDecisionRule;

/** The results approved in a period, each with its customer, its product and whether it keeps to its limits. */
final class ApprovedResults
{
    public function __construct(private readonly LaboratoryWorkflowOwnership $ownership) {}

    /** @return iterable<object> One by one: a year of results does not fit in memory. */
    public function in(ReportScope $scope): iterable
    {
        // "is true" keeps this a list worked out once; as a plain "in" it may be joined again for every result.
        $codes = $this->ownership->labCodesForLaboratory($scope->labId)->select('lab_codes.id');
        $rows = Result::query()
            ->join('samples as rs', fn ($join) => $join->on('rs.id', '=', 'results.sample_id')->whereNull('rs.deleted_at'))
            ->join('lab_codes as rc', 'rc.id', '=', 'rs.cl_id')
            ->join('collection_product as cp', 'cp.id', '=', 'rc.collection_id')
            ->leftJoin('sample_entries as se', fn ($join) => $join->on('se.collection_product_id', '=', 'cp.id')->whereNull('se.deleted_at'))
            ->leftJoin('products as pr', 'pr.id', '=', 'cp.product_id')
            ->leftJoin('customers as cu', 'cu.id', '=', 'cp.customer_id')
            ->leftJoin('parameters as pa', 'pa.id', '=', 'results.parameter_id')
            ->whereRaw("(rc.id in ({$codes->toSql()})) is true", $codes->getBindings())
            ->whereNotNull('results.approved_value')->whereBetween('results.approved_date', $scope->period->moments())
            ->when($scope->customerId, fn ($query, int $customer) => $query->where('cp.customer_id', $customer))
            ->orderBy('results.approved_date')->orderBy('results.id')
            ->toBase()->select([
                'results.id', 'results.approved_date as at', 'results.approved_value as value', 'results.min_ref_value as minimum', 'results.max_ref_value as maximum',
                'results.unit_label as unit', 'results.uncertainty_value as uncertainty', 'results.uncertainty_coverage_factor as coverage_factor',
                'rc.code', 'cp.customer_id', 'cu.name as customer', 'cp.product_id', 'pr.name as product', 'se.id as entry_id',
            ])->selectRaw("coalesce(results.parameter_label, pa.name, '') as parameter, se.client_submitted_info->>'decision_rule' as rule");

        foreach ($rows->cursor() as $row) {
            $row->conforms = ReportDecisionRule::assess((array) $row, ReportDecisionRule::resolve($row->rule));
            yield $row;
        }
    }

    public static function limit(object $row): string
    {
        return match (true) {
            filled($row->minimum) && filled($row->maximum) => "{$row->minimum} a {$row->maximum}",
            filled($row->maximum) => "≤ {$row->maximum}",
            filled($row->minimum) => "≥ {$row->minimum}",
            default => '',
        };
    }
}
