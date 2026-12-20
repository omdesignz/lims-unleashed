<?php

namespace App\Mcp\Tools;

use App\Metrics\ChartDatasets;
use App\Support\Agents\AgentRequestLog;
use App\Support\Agents\AgentSession;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Title('Contar e somar')]
#[Description('Conta, soma ou faz a média dos registos do laboratório, agrupados por estado, mês, cliente ou outra dimensão. Sem dataset, devolve o que se pode medir e por que dimensões. Use-a para números: é exacta, ao contrário de contar páginas de find-records.')]
#[IsReadOnly]
#[IsIdempotent]
class QueryMetrics extends AgentTool
{
    public function __construct(AgentSession $session, AgentRequestLog $log, private readonly ChartDatasets $datasets)
    {
        parent::__construct($session, $log);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'dataset' => $schema->string()->description('O que medir. Sem ele, vem a lista do que existe.'),
            'measure' => $schema->string()->description('A medida, por exemplo count. Por omissão, count.'),
            'dimension' => $schema->string()->description('Por que se agrupa, por exemplo status ou month. Por omissão, month.'),
            'split' => $schema->string()->description('Uma segunda dimensão, para separar em séries.'),
            'period' => $schema->string()->enum(['30d', '90d', '12m', 'all'])->description('O período. Por omissão, 12 meses.'),
        ];
    }

    protected function answer(Request $request): array
    {
        $available = $this->datasets->available($this->session->user());
        if (blank($request->get('dataset'))) {
            return ['available' => $available];
        }

        $asked = $request->validate([
            'dataset' => ['required', 'string', 'max:60'],
            'measure' => ['nullable', 'string', 'max:60'],
            'dimension' => ['nullable', 'string', 'max:60'],
            'split' => ['nullable', 'string', 'max:60'],
            'period' => ['nullable', 'in:30d,90d,12m,all'],
        ]);
        $definition = ['measure' => 'count', 'dimension' => 'month', 'split' => null, 'period' => '12m', ...array_filter($asked, filled(...))];
        $definition['kind'] = in_array($definition['dimension'], ['day', 'week', 'month'], true) ? 'line' : 'column';
        $problems = $this->datasets->problems($this->session->user(), $definition);
        if ($problems !== []) {
            throw ValidationException::withMessages([...$problems, 'available' => 'Chame query-metrics sem dataset para ver as combinações possíveis.']);
        }

        return ['asked' => array_diff_key($definition, ['kind' => true]), 'result' => $this->datasets->run($this->session->user(), $this->session->labId(), $definition)];
    }
}
