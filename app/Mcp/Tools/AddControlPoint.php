<?php

namespace App\Mcp\Tools;

use App\Models\ControlChart;
use App\Models\ControlChartPoint;
use App\Support\ControlChartDocument;
use App\Support\ControlChartEvaluation;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('add-control-point')]
#[Title('Registar ponto numa carta de controlo')]
#[Description('Acrescenta o resultado de um controlo interno a uma carta e diz se ela ficou fora de controlo. Nunca estime um valor: registe só o que foi medido. Numa carta de amplitudes indique as duas réplicas em vez do valor.')]
#[IsDestructive(false)]
class AddControlPoint extends WritingTool
{
    protected function permission(): string
    {
        return 'edit_'.ControlChart::MENU_NAME;
    }

    protected function fields(JsonSchema $schema): array
    {
        return [
            'chart_id' => $schema->integer()->description('A carta, de find-records com type control-charts.')->required(),
            'measured_at' => $schema->string()->description('Quando foi medido, AAAA-MM-DD ou AAAA-MM-DD HH:MM.')->required(),
            'value' => $schema->number()->description('O valor medido, na unidade da carta.'),
            'replicate_a' => $schema->number()->description('Primeira réplica, só em cartas de amplitudes.'),
            'replicate_b' => $schema->number()->description('Segunda réplica, só em cartas de amplitudes.'),
            'run_reference' => $schema->string()->description('A corrida ou lote analítico.'),
            'notes' => $schema->string()->description('Notas.'),
        ];
    }

    protected function write(Request $request): Model
    {
        $this->required($request, ['chart_id', 'measured_at']);

        return $this->submit('control-charts.points.store', ControlChartPoint::class,
            $request->all(['measured_at', 'value', 'replicate_a', 'replicate_b', 'run_reference', 'notes']), ['chart' => $request->integer('chart_id')]);
    }

    /** @param  ControlChartPoint  $record */
    protected function result(Model $record): array
    {
        $chart = ControlChart::query()->with('points')->findOrFail($record->control_chart_id);
        $point = collect((new ControlChartDocument($chart))->signals())->firstWhere('id', $record->id);
        $out = ($point['state'] ?? null) === ControlChartEvaluation::OUT_OF_CONTROL;

        return [
            'reference' => $chart->name,
            'message' => $out ? 'Ponto registado. A carta ficou fora de controlo: uma pessoa tem de registar a acção tomada antes de libertar resultados.' : 'Ponto registado.',
            'url' => route('control-charts.show', $chart),
            'state' => $point['state'] ?? null,
        ];
    }
}
