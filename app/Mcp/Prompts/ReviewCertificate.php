<?php

namespace App\Mcp\Prompts;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

#[Name('review-certificate')]
#[Title('Rever um certificado antes de assinar')]
#[Description('Lê um certificado como um segundo par de olhos e diz a quem assina o que merece atenção.')]
class ReviewCertificate extends Prompt
{
    /** @return array<int, Argument> */
    public function arguments(): array
    {
        return [new Argument('reference', 'O número do certificado ou o código laboratorial.', required: true)];
    }

    public function handle(Request $request): Response
    {
        $reference = mb_substr(trim((string) $request->get('reference')), 0, 60);

        return Response::text(<<<TEXT
        Reveja o certificado {$reference} para quem o vai assinar.

        1. Encontre-o com find-records (type certificates) e reveja-o com check-certificate.
        2. Para cada resultado fora do limite ou fora do habitual, procure uma explicação no que está registado: cartas de controlo do método, condições ambientais desses dias, equipamento com calibração vencida e não conformidades abertas.
        3. Responda nesta ordem: pode ser assinado ou não e porquê; o que falta, com a cláusula; os resultados a confirmar, cada um com o valor, o habitual e o que encontrou; o que fica por esclarecer.

        Um resultado fora do habitual pode estar certo: diga o que o apoia e o que o põe em dúvida, sem concluir que é erro. Não assine, não altere resultados e não envie nada ao cliente.
        TEXT);
    }
}
