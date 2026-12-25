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

        1. Use find-records (type management-reviews, search para a referência) e read-record. Respeite o período. Quando inputs_frozen estiver activo, indique a data de recolha e distinga esses dados do seguimento actual.
        2. Consulte o CQ interno, as constatações, as não conformidades e as acções correctivas. Assinale atrasos, verificações pendentes e falhas de eficácia sem contar uma origem ligada como um segundo desvio. Complete com os objectivos (objectives), as auditorias (audits), os riscos (risks), as reclamações (complaints) e os ensaios de aptidão (proficiency-tests).
        3. Quando a entrada satisfaction estiver disponível, compare a satisfação e as avaliações com pontuação baixa com o período anterior. Apresente a taxa de resposta com o número de convites, as metas do período e o seguimento em atraso. Se não houver respostas, escreva "sem dados". Use os totais agregados e omita dados pessoais e comentários dos clientes.
        4. Escreva, por cada entrada da norma, o valor do período e, quando existir, o valor da revisão anterior. Separe as pendências de outros períodos.
        5. Identifique decisões anteriores ainda abertas. Cite os registos de origem e preserve as referências existentes.
        6. Para cada proposta nova, sugira responsável, prazo de execução, critério de eficácia e data de verificação. Identifique-a como proposta e deixe a aprovação à direcção.

        Indique as entradas para as quais a aplicação não tem dados.
        TEXT);
    }
}
