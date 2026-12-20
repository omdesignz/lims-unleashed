<?php

namespace App\Support\Reports;

use App\Models\User;

final class ConformityReport extends LaboratoryReport
{
    public function __construct(private readonly ApprovedResults $results) {}

    public function key(): string
    {
        return 'conformity';
    }

    public function title(): string
    {
        return 'Resultados e conformidade';
    }

    public function question(): string
    {
        return 'Que resultados ficaram fora dos limites, em que produtos e parâmetros.';
    }

    public function group(): string
    {
        return 'Laboratório';
    }

    public function allows(User $reader): bool
    {
        return $reader->can('view_results');
    }

    public function write(ReportSheet $sheet, ReportScope $scope): void
    {
        $period = $scope->period;
        $inside = $outside = array_fill_keys(array_keys($period->steps()), 0);
        $groups = ['parameter' => [], 'product' => [], 'customer' => []];
        $failed = [];
        $total = 0;
        foreach ($this->results->in($scope) as $row) {
            $total++;
            foreach ($groups as $by => $own) {
                $name = $row->{$by} ?: 'Não indicado';
                $groups[$by][$name] ??= ['name' => $name, 'tests' => 0, 'judged' => 0, 'outside' => 0];
                $groups[$by][$name]['tests']++;
                $groups[$by][$name]['judged'] += $row->conforms === null ? 0 : 1;
                $groups[$by][$name]['outside'] += $row->conforms === false ? 1 : 0;
            }
            if ($row->conforms === null) {
                continue;
            }
            $row->conforms ? $inside[$period->stepOf($row->at)]++ : $outside[$period->stepOf($row->at)]++;
            if (! $row->conforms) {
                $failed[] = ['code' => $row->code, 'at' => $row->at, 'customer' => $row->customer, 'product' => $row->product, 'parameter' => $row->parameter,
                    'value' => trim("{$row->value} {$row->unit}"), 'limit' => ApprovedResults::limit($row), 'url' => $row->entry_id ? route('vap_samples.show', $row->entry_id) : null];
            }
        }
        $judged = array_sum($inside) + array_sum($outside);
        [$thenTotal, $thenJudged, $thenOutside] = $this->count($scope->before());

        $sheet->figure('Resultados aprovados', $total, 'count', $thenTotal);
        $sheet->figure('Comparados com limites', $judged, 'count', $thenJudged);
        $sheet->figure('Fora dos limites', count($failed), 'count', $thenOutside, 'less', '', count($failed) > 0);
        $sheet->figure('Conformes', $this->share($judged - count($failed), $judged), 'percent', $this->share($thenJudged - $thenOutside, $thenJudged), 'more', 'Dos que têm limite');

        $worst = collect($groups['parameter'])->where('judged', '>=', 5)->sortByDesc(fn (array $row): float => $row['outside'] / $row['judged'])->first();
        if ($worst && $worst['outside'] >= 2) {
            $sheet->finding("{$worst['name']} é o parâmetro que mais sai dos limites: {$worst['outside']} em {$worst['judged']} resultados.");
        }
        $source = collect($groups['customer'])->sortByDesc('outside')->first();
        if ($source && count($failed) >= 4 && $source['outside'] >= count($failed) / 2) {
            $sheet->finding("{$source['name']} tem {$source['outside']} dos ".count($failed).' resultados fora dos limites.');
        }

        $sheet->chart('Resultados comparados com limites', 'column', array_values($period->steps()), [
            ['name' => 'Dentro dos limites', 'data' => array_values($inside), 'tone' => 'neutral'],
            ['name' => 'Fora dos limites', 'data' => array_values($outside), 'tone' => 'bad'],
        ], 'count', true);

        $columns = fn (string $name): array => ['name' => [$name], 'tests' => ['Resultados', 'count'], 'judged' => ['Com limite', 'count'], 'outside' => ['Fora', 'count'], 'share' => ['Proporção fora', 'percent']];
        foreach (['parameter' => ['Por parâmetro', 'Parâmetro'], 'product' => ['Por produto', 'Produto'], 'customer' => ['Por cliente', 'Cliente']] as $by => [$title, $name]) {
            $sheet->table($title, $columns($name), collect($groups[$by])->map(fn (array $row): array => [...$row, 'share' => $this->share($row['outside'], $row['judged'])])
                ->sortBy([['outside', 'desc'], ['tests', 'desc'], ['name', 'asc']]));
        }
        $sheet->table('Resultados fora dos limites', ['code' => ['Código'], 'at' => ['Aprovado em', 'date'], 'customer' => ['Cliente'], 'product' => ['Produto'], 'parameter' => ['Parâmetro'], 'value' => ['Resultado'], 'limit' => ['Limite']],
            array_reverse($failed), 'Avaliados com a regra de decisão combinada para cada amostra.');
    }

    /** @return array{int, int, int} */
    private function count(ReportScope $scope): array
    {
        $counts = [0, 0, 0];
        foreach ($this->results->in($scope) as $row) {
            $counts[0]++;
            $counts[1] += $row->conforms === null ? 0 : 1;
            $counts[2] += $row->conforms === false ? 1 : 0;
        }

        return $counts;
    }
}
