<?php

namespace App\Support\Reports;

use App\Models\Invoice;
use App\Models\User;
use App\Models\VAPProposal;
use App\Support\ProposalPipeline;
use Illuminate\Support\Collection;

final class CommercialReport extends LaboratoryReport
{
    public function __construct(private readonly ProposalPipeline $pipeline) {}

    public function key(): string
    {
        return 'commercial';
    }

    public function title(): string
    {
        return 'Propostas e facturação';
    }

    public function question(): string
    {
        return 'Quanto foi proposto, quanto foi aceite e porque se perderam propostas.';
    }

    public function group(): string
    {
        return 'Comercial';
    }

    public function allows(User $reader): bool
    {
        return $reader->can('view_proposals');
    }

    public function write(ReportSheet $sheet, ReportScope $scope): void
    {
        $period = $scope->period;
        $before = $period->before();
        $stages = $this->pipeline->withStage(VAPProposal::query()->withoutGlobalScopes()->whereNull('proposals.deleted_at')->where('proposals.lab_id', $scope->labId));
        $proposals = VAPProposal::query()->withoutGlobalScopes()->fromSub($stages->toBase(), 'proposals')
            ->where(fn ($query) => $query->whereBetween('created_at', [$before->from, $period->to])->orWhere(fn ($decided) => $decided->whereIn('status', ProposalPipeline::DECIDED)->whereBetween('stage_at', [$before->from, $period->to])))
            ->with(['customer:id,name', 'complianceAgreement:id,proposal_id,rejection_reason'])->get();
        $now = $this->measure($proposals, $period);
        $then = $this->measure($proposals, $before);

        $sheet->figure('Propostas feitas', $now['offered'], 'count', $then['offered']);
        $sheet->figure('Valor proposto', $now['offered_value'], 'currency', $then['offered_value']);
        $sheet->figure('Valor aceite', $now['won_value'], 'currency', $then['won_value'], 'more');
        $sheet->figure('Propostas aceites', $now['rate'], 'percent', $then['rate'], 'more', "{$now['won']} de ".($now['won'] + $now['lost']).' decididas');
        if ($now['rate'] !== null && $then['rate'] !== null && $then['rate'] - $now['rate'] >= 15) {
            $sheet->finding('A parte de propostas aceites desceu de '.ReportValue::text($then['rate'], 'percent').' para '.ReportValue::text($now['rate'], 'percent').'.');
        }

        $steps = array_keys($period->steps());
        $sum = function (Collection $rows, string $date) use ($period, $steps): array {
            $sums = $rows->filter(fn (object $row): bool => $period->holds($row->{$date}))->groupBy(fn (object $row): string => $period->stepOf($row->{$date}))->map(fn (Collection $own): float => (float) $own->sum('total'));

            return array_map(fn (string $step): float => $sums[$step] ?? 0.0, $steps);
        };
        $series = [['name' => 'Proposto', 'data' => $sum($proposals, 'created_at')], ['name' => 'Aceite', 'data' => $sum($proposals->where('status', 'ACCEPTED'), 'stage_at')]];
        if ($scope->reader->can('view_invoices')) {
            $invoices = $this->invoices($scope);
            $sheet->figure('Facturado', (float) $invoices->sum('total'), 'currency', (float) $this->invoices($scope->before())->sum('total'), 'more', $this->counted($invoices->count(), 'factura', 'facturas'));
            $sheet->figure('Por receber dessas facturas', (float) $invoices->sum('amount_due'), 'currency', null, 'less');
            $series[] = ['name' => 'Facturado', 'data' => $sum($invoices, 'date')];
        }
        $sheet->chart('Valores', 'column', array_values($period->steps()), $series, 'currency');

        $sheet->table('Por cliente', ['name' => ['Cliente'], 'offered' => ['Propostas', 'count'], 'offered_value' => ['Valor proposto', 'currency'], 'won' => ['Aceites', 'count'], 'won_value' => ['Valor aceite', 'currency'], 'lost' => ['Recusadas', 'count']],
            $proposals->groupBy(fn (VAPProposal $one): string => $one->customer?->name ?? 'Sem cliente')->map(fn (Collection $own, string $name): array => ['name' => $name, ...$this->measure($own, $period)])
                ->filter(fn (array $row): bool => $row['offered'] + $row['won'] + $row['lost'] > 0)->sortByDesc('offered_value'));
        $sheet->table('Propostas recusadas', ['number' => ['Proposta'], 'customer' => ['Cliente'], 'at' => ['Recusada em', 'date'], 'total' => ['Valor', 'currency'], 'reason' => ['Motivo']],
            $proposals->where('status', 'REJECTED')->filter(fn (VAPProposal $one): bool => $period->holds($one->stage_at))->sortByDesc('stage_at')->map(fn (VAPProposal $one): array => [
                'number' => $one->proposal_number, 'customer' => $one->customer?->name, 'at' => $one->stage_at, 'total' => (float) $one->total, 'reason' => $one->complianceAgreement?->rejection_reason ?? 'Sem motivo registado', 'url' => route('vap-proposals.show', $one->id),
            ]));
    }

    /**
     * @param  Collection<int, VAPProposal>  $proposals
     * @return array{offered: int, offered_value: float, won: int, won_value: float, lost: int, rate: ?float}
     */
    private function measure(Collection $proposals, ReportPeriod $period): array
    {
        $offered = $proposals->filter(fn (VAPProposal $one): bool => $period->holds($one->created_at));
        $decided = $proposals->filter(fn (VAPProposal $one): bool => in_array($one->status, ProposalPipeline::DECIDED, true) && $period->holds($one->stage_at));
        $won = $decided->where('status', 'ACCEPTED');

        return ['offered' => $offered->count(), 'offered_value' => (float) $offered->sum('total'), 'won' => $won->count(), 'won_value' => (float) $won->sum('total'), 'lost' => $decided->count() - $won->count(), 'rate' => $this->share($won->count(), $decided->count())];
    }

    /** @return Collection<int, Invoice> */
    private function invoices(ReportScope $scope): Collection
    {
        return Invoice::query()->where('invoices.lab_id', $scope->labId)->whereBetween('date', $scope->period->dates())->get(['id', 'date', 'total', 'amount_due']);
    }
}
