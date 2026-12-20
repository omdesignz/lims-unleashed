<?php

namespace App\Support\Reports;

use App\Models\CollectionProduct;
use App\Models\Customer;
use App\Models\Product;
use App\Models\QualityCertificate;
use App\Models\User;
use App\Models\VAPSampleEntry;
use App\Services\LaboratoryWorkflowOwnership;
use App\Support\LaboratoryWorkloadSummary;
use App\Support\SampleDeadline;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ActivityReport extends LaboratoryReport
{
    public function __construct(private readonly LaboratoryWorkflowOwnership $ownership, private readonly LaboratoryWorkloadSummary $workload) {}

    public function key(): string
    {
        return 'activity';
    }

    public function title(): string
    {
        return 'Actividade do laboratório';
    }

    public function question(): string
    {
        return 'Quanto entrou, quanto saiu e quanto tempo demorou.';
    }

    public function group(): string
    {
        return 'Laboratório';
    }

    public function allows(User $reader): bool
    {
        return $reader->can('view_samples');
    }

    public function write(ReportSheet $sheet, ReportScope $scope): void
    {
        $period = $scope->period;
        $before = $period->before();
        $entries = $this->entries($scope->labId, $before->from, $period->to);
        $now = $this->measure($entries, $period);
        $then = $this->measure($entries, $before);
        $open = $this->workload->forLaboratory($scope->labId, $scope->reader->id);

        $sheet->figure('Amostras recebidas', $now['received'], 'count', $then['received']);
        $sheet->figure('Boletins emitidos', $now['issued'], 'count', $then['issued'], 'more');
        $sheet->figure('Tempo até ao boletim', $now['days'], 'days', $then['days'], 'less', 'Mediana, da recepção à validação');
        $sheet->figure('Emitidos no prazo', $now['on_time'], 'percent', $then['on_time'], 'more', $now['due'] ? "{$now['kept']} de {$now['due']} com prazo" : 'Nenhum com prazo', $now['on_time'] !== null && $now['on_time'] < 90);
        $sheet->figure('Por emitir hoje', $open['open'], 'count', null, null, $open['overdue'] ? $this->counted($open['overdue'], 'já fora do prazo', 'já fora do prazo') : 'Nenhuma fora do prazo', $open['overdue'] > 0);

        if ($open['overdue'] > 0) {
            $sheet->finding($this->counted($open['overdue'], 'amostra passou', 'amostras passaram').' o prazo e ainda não '.($open['overdue'] === 1 ? 'tem' : 'têm').' boletim.', 'bad');
        }
        if ($now['days'] !== null && $then['days'] !== null && max(1, $then['days'] * 0.2) <= $now['days'] - $then['days']) {
            $sheet->finding('O tempo até ao boletim subiu de '.ReportValue::text($then['days'], 'days').' para '.ReportValue::text($now['days'], 'days').'.');
        }
        if ($now['on_time'] !== null && $now['on_time'] < 90) {
            $late = $now['due'] - $now['kept'];
            $sheet->finding($this->counted($late, 'boletim saiu', 'boletins saíram').' depois do prazo combinado.');
        }

        $steps = array_values($period->steps());
        $sheet->chart('Amostras recebidas e boletins emitidos', 'column', $steps, [
            ['name' => 'Recebidas', 'data' => $this->perStep($period, $entries, 'received_at')],
            ['name' => 'Emitidos', 'data' => $this->perStep($period, $entries, 'issued_at')],
        ]);
        $issued = $entries->filter(fn (object $entry): bool => $entry->days !== null && $period->holds($entry->issued_at))->groupBy(fn (object $entry): string => $period->stepOf($entry->issued_at));
        $sheet->chart('Dias até ao boletim', 'line', $steps, [['name' => 'Mediana', 'data' => array_map(fn (string $step): ?float => $this->median(($issued[$step] ?? collect())->pluck('days')), array_keys($period->steps()))]], 'days');

        foreach (['customer' => ['Por cliente', 'Cliente'], 'product' => ['Por produto', 'Produto']] as $by => [$title, $column]) {
            $sheet->table($title, ['name' => [$column], 'received' => ['Recebidas', 'count'], 'issued' => ['Emitidos', 'count'], 'days' => ['Até ao boletim', 'days'], 'late' => ['Fora do prazo', 'count']],
                $entries->groupBy($by)->map(function (Collection $own, string $name) use ($period): array {
                    $measured = $this->measure($own, $period);

                    return ['name' => $name, 'received' => $measured['received'], 'issued' => $measured['issued'], 'days' => $measured['days'], 'late' => $measured['due'] - $measured['kept']];
                })->filter(fn (array $row): bool => $row['received'] + $row['issued'] > 0)->sortByDesc('received'));
        }
    }

    /** @return Collection<int, object> What came in or went out between two moments. */
    private function entries(int $labId, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $owned = fn () => $this->ownership->collectionProductsForLaboratory($labId)->select('collection_product.id');
        $entries = VAPSampleEntry::query()->where('lab_id', $labId)->where('status', '!=', 'CANCELADO')
            ->select(['id', 'customer_id', 'received_at'])->selectRaw(SampleDeadline::DUE.' as due')
            ->selectSub(CollectionProduct::query()->select('product_id')->whereColumn('id', 'sample_entries.collection_product_id')->limit(1), 'product_id')
            ->selectSub(QualityCertificate::query()->selectRaw('min(validated_at)')->whereColumn('collection_id', 'sample_entries.collection_product_id')->whereIn('collection_id', $owned()), 'issued_at');
        $rows = DB::query()->fromSub($entries->toBase(), 'entries')
            ->where(fn ($query) => $query->whereBetween('received_at', [$from, $to])->orWhereBetween('issued_at', [$from, $to]))->get();
        $customers = Customer::query()->withTrashed()->whereIn('id', $rows->pluck('customer_id')->filter()->unique())->pluck('name', 'id');
        $products = Product::query()->withTrashed()->whereIn('id', $rows->pluck('product_id')->filter()->unique())->pluck('name', 'id');

        return $rows->each(function (object $row) use ($customers, $products): void {
            $row->customer = $customers[$row->customer_id] ?? 'Sem cliente';
            $row->product = $products[$row->product_id] ?? 'Sem produto';
            $row->days = $row->received_at && $row->issued_at && $row->issued_at >= $row->received_at
                ? CarbonImmutable::parse($row->received_at)->diffInHours(CarbonImmutable::parse($row->issued_at)) / 24 : null;
        });
    }

    /**
     * @param  Collection<int, object>  $entries
     * @return array{received: int, issued: int, days: ?float, due: int, kept: int, on_time: ?float}
     */
    private function measure(Collection $entries, ReportPeriod $period): array
    {
        $issued = $entries->filter(fn (object $entry): bool => $period->holds($entry->issued_at));
        $due = $issued->whereNotNull('due');
        $kept = $due->filter(fn (object $entry): bool => substr($entry->issued_at, 0, 10) <= $entry->due)->count();

        return [
            'received' => $entries->filter(fn (object $entry): bool => $period->holds($entry->received_at))->count(),
            'issued' => $issued->count(), 'days' => $this->median($issued->pluck('days')),
            'due' => $due->count(), 'kept' => $kept, 'on_time' => $this->share($kept, $due->count()),
        ];
    }
}
