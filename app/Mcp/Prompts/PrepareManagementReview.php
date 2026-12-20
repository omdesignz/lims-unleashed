<?php

namespace App\Mcp\Prompts;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

#[Name('prepare-management-review')]
#[Title('Preparar a revisão pela gestão')]
#[Description('Reúne as entradas que a norma pede para a revisão pela gestão e escreve a proposta de acta.')]
class PrepareManagementReview extends Prompt
{
    /** @return array<int, Argument> */
    public function arguments(): array
    {
        return [
            new Argument('review', 'A referência da revisão, por exemplo MR-2026-000012. Sem ela, usa-se a próxima planeada.', required: false),
        ];
    }

    public function handle(Request $request): Response
    {
        $review = mb_substr(trim((string) $request->get('review')), 0, 60);
        $which = $review === '' ? 'a próxima revisão por fazer' : "a revisão {$review}";

        return Response::text(<<<TEXT
        Prepare {$which}, segundo o ponto 8.9 da ISO/IEC 17025.

        1. Encontre-a com find-records (type management-reviews) e leia-a com read-record: as entradas do período já vêm reunidas.
        2. Complete com os objectivos (objectives), as auditorias (audits), os riscos (risks), as reclamações (complaints) e os ensaios de aptidão (proficiency-tests).
        3. Escreva, por cada entrada da norma, uma linha com o número do período, a comparação com o anterior e o que isso quer dizer.
        4. Proponha as decisões a tomar, cada uma com responsável sugerido e prazo. Marque-as como propostas.

        Indique as entradas para as quais a aplicação não tem dados.
        TEXT);
    }
}
