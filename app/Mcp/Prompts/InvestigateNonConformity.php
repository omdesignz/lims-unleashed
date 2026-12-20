<?php

namespace App\Mcp\Prompts;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

#[Name('investigate-nonconformity')]
#[Title('Investigar uma não conformidade')]
#[Description('Reúne os factos à volta de uma não conformidade e propõe causas prováveis, sem decidir por ninguém.')]
class InvestigateNonConformity extends Prompt
{
    /** @return array<int, Argument> */
    public function arguments(): array
    {
        return [
            new Argument('reference', 'O número da não conformidade, por exemplo NC-2026-031.', required: true),
        ];
    }

    public function handle(Request $request): Response
    {
        $reference = mb_substr(trim((string) $request->get('reference')), 0, 60);

        return Response::text(<<<TEXT
        Investigue a não conformidade {$reference}.

        1. Encontre-a com find-records (type nonconformities) e leia-a com read-record.
        2. Procure o que lhe está ligado: a amostra, o equipamento e as suas tarefas de manutenção, as condições ambientais desse dia, as cartas de controlo do método e não conformidades parecidas no último ano.
        3. Apresente: os factos com a fonte de cada um; o que se repetiu; até três causas prováveis, cada uma com o que a apoia e o que falta verificar; e acções correctivas que atacam a causa e não o sintoma.
        4. Diga se há resultados já emitidos que possam estar afectados.

        Separe o que leu do que supõe. Não altere o registo: a causa e as acções são escritas e fechadas por uma pessoa.
        TEXT);
    }
}
