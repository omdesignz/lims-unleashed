<?php

namespace App\Support\Reports;

use App\Models\QualityCertificate;
use App\Models\User;
use App\Models\VAPSampleEntry;
use App\Services\LaboratoryWorkflowOwnership;

/** What a customer asks for at the end of the year: everything that was tested for them, on a few pages. */
final class CustomerReport extends LaboratoryReport
{
    /** More lines than this in one chart cannot be told apart. */
    private const DRAWN = 30;

    public function __construct(private readonly ApprovedResults $results, private readonly LaboratoryWorkflowOwnership $ownership) {}

    public function key(): string
    {
        return 'customer';
    }

    public function title(): string
    {
        return 'Resumo de um cliente';
    }

    public function question(): string
    {
        return 'Tudo o que foi ensaiado para um cliente e como evoluíram os seus resultados.';
    }

    public function group(): string
    {
        return 'Laboratório';
    }

    public function allows(User $reader): bool
    {
        return $reader->can('view_results') && $reader->can('view_customers');
    }

    public function needsCustomer(): bool
    {
        return true;
    }

    public function write(ReportSheet $sheet, ReportScope $scope): void
    {
        $period = $scope->period;
        $inside = $outside = array_fill_keys(array_keys($period->steps()), 0);
        $lines = [];
        $failed = [];
        $total = 0;
        foreach ($this->results->in($scope) as $row) {
            $total++;
            $key = implode('|', [$row->product_id, $row->parameter, $row->unit]);
            $lines[$key] ??= ['product' => $row->product ?: 'Não indicado', 'parameter' => $row->parameter, 'unit' => $row->unit, 'limits' => [], 'tests' => 0, 'outside' => 0, 'trend' => [], 'last' => null];
            $lines[$key]['tests']++;
            $lines[$key]['limits'][ApprovedResults::limit($row)] = true;
            $lines[$key]['last'] = $row->value;
            if (is_numeric($number = str_replace(',', '.', trim((string) $row->value)))) {
                $lines[$key]['trend'][] = (float) $number;
            }
            if ($row->conforms === null) {
                continue;
            }
            $row->conforms ? $inside[$period->stepOf($row->at)]++ : $outside[$period->stepOf($row->at)]++;
            if (! $row->conforms) {
                $lines[$key]['outside']++;
                $failed[] = ['code' => $row->code, 'at' => $row->at, 'product' => $row->product, 'parameter' => $row->parameter, 'value' => trim("{$row->value} {$row->unit}"), 'limit' => ApprovedResults::limit($row), 'url' => $row->entry_id ? route('vap_samples.show', $row->entry_id) : null];
            }
        }
        $judged = array_sum($inside) + array_sum($outside);
        $before = $scope->before();

        $sheet->figure('Amostras recebidas', $this->received($scope), 'count', $this->received($before));
        $sheet->figure('Boletins emitidos', $this->issued($scope), 'count', $this->issued($before));
        $sheet->figure('Resultados', $total, 'count', null, null, $judged ? $this->counted($judged, 'comparado com limite', 'comparados com limites') : 'Nenhum com limite');
        $sheet->figure('Fora dos limites', count($failed), 'count', null, 'less', '', count($failed) > 0);
        $sheet->figure('Conformes', $this->share($judged - count($failed), $judged), 'percent', null, 'more', 'Dos que têm limite');

        foreach (collect($lines)->where('outside', '>', 1)->sortByDesc('outside')->take(3) as $line) {
            $sheet->finding("{$line['parameter']} em {$line['product']}: {$line['outside']} de {$line['tests']} resultados fora do limite.", 'bad');
        }

        $sheet->chart('Resultados comparados com limites', 'column', array_values($period->steps()), [
            ['name' => 'Dentro dos limites', 'data' => array_values($inside), 'tone' => 'neutral'],
            ['name' => 'Fora dos limites', 'data' => array_values($outside), 'tone' => 'bad'],
        ], 'count', true);
        $sheet->table('Evolução por parâmetro', ['parameter' => ['Parâmetro'], 'product' => ['Produto'], 'tests' => ['Resultados', 'count'], 'lowest' => ['Mínimo', 'decimal'], 'middle' => ['Mediana', 'decimal'], 'highest' => ['Máximo', 'decimal'], 'unit' => ['Unidade'], 'limit' => ['Limite'], 'outside' => ['Fora', 'count'], 'last' => ['Último'], 'trend' => ['Evolução', 'trend']],
            collect($lines)->map(fn (array $line): array => [
                ...$line, 'limits' => null, 'limit' => count($line['limits']) === 1 ? array_key_first($line['limits']) : 'Mais de um',
                'lowest' => $line['trend'] ? min($line['trend']) : null, 'highest' => $line['trend'] ? max($line['trend']) : null, 'middle' => $line['trend'] ? round((float) collect($line['trend'])->median(), 4) : null,
                'trend' => count($line['trend']) > 1 ? array_slice($line['trend'], -self::DRAWN) : null,
            ])->sortBy([['parameter', 'asc'], ['product', 'asc']]), 'Resultados como "<1" contam, mas não entram no mínimo, na mediana nem no máximo.');
        $sheet->table('Resultados fora dos limites', ['code' => ['Código'], 'at' => ['Aprovado em', 'date'], 'product' => ['Produto'], 'parameter' => ['Parâmetro'], 'value' => ['Resultado'], 'limit' => ['Limite']], array_reverse($failed));
    }

    private function received(ReportScope $scope): int
    {
        return VAPSampleEntry::query()->where('lab_id', $scope->labId)->where('status', '!=', 'CANCELADO')->where('customer_id', $scope->customerId)->whereBetween('received_at', $scope->period->moments())->count();
    }

    private function issued(ReportScope $scope): int
    {
        return QualityCertificate::query()->released()->whereIn('collection_id', $this->ownership->collectionProductsForLaboratory($scope->labId)->select('collection_product.id'))
            ->where('customer_id', $scope->customerId)->whereBetween('validated_at', $scope->period->moments())->count();
    }
}
