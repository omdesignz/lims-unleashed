<?php

namespace App\Mcp\Prompts;

use App\Support\Reports\ReportPeriod;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

#[Name('period-report')]
#[Title('Escrever o relatório do período')]
#[Description('Lê os relatórios de um período e escreve uma página para a direcção: o que mudou, porquê e o que decidir.')]
class PeriodReport extends Prompt
{
    /** @return array<int, Argument> */
    public function arguments(): array
    {
        return [
            new Argument('period', 'O período: '.implode(', ', array_keys(ReportPeriod::PRESETS)).'. Sem ele, o mês passado.', required: false),
        ];
    }

    public function handle(Request $request): Response
    {
        $period = (string) $request->get('period');
        $period = isset(ReportPeriod::PRESETS[$period]) ? $period : 'last_month';

        return Response::text(<<<TEXT
        Escreva o relatório do laboratório para o período {$period}, para quem o dirige.

        1. Chame run-report sem report para ver os relatórios a que tem acesso. Leia depois cada um com period {$period}, excepto o de cliente.
        2. Comece pelos três factos que mais importam, cada um com o número e a comparação com o período anterior.
        3. Junte o que se explica entre relatórios, por exemplo mais atrasos e mais equipamento parado. Diga que é uma leitura sua quando os registos não o provam.
        4. Veja com read-record os casos que merecem nome: a não conformidade mais grave, o resultado mais afastado do limite.
        5. Termine com as decisões a tomar, cada uma com a razão e um responsável sugerido.

        Uma página. Use os números como vêm, com o endereço de cada relatório. Não some nem estime o que o relatório não traz.
        TEXT);
    }
}
