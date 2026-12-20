<?php

namespace App\Mcp\Prompts;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Prompt;

#[Name('daily-briefing')]
#[Title('Ponto de situação do dia')]
#[Description('O que precisa de atenção hoje no laboratório, do mais urgente para o menos urgente.')]
class DailyBriefing extends Prompt
{
    public function handle(Request $request): Response
    {
        return Response::text(<<<'TEXT'
        Prepare o ponto de situação de hoje para quem chefia o laboratório.

        1. Chame laboratory-overview e quality-agenda.
        2. Com find-records, veja: amostras fora do prazo (samples, due=overdue), certificados por validar (certificates, state=pending), ordens de calibração em atraso (calibration-jobs, stage=overdue), não conformidades fora do prazo (nonconformities, scope=overdue) e reagentes a acabar ou a expirar (inventory-items, attention=reorder e attention=expiring).
        3. Escreva uma página: primeiro o que não pode passar de hoje, depois o desta semana. Uma linha por assunto, com a referência, o endereço, há quanto tempo espera e quem o tem.
        4. Termine com as decisões que só uma pessoa pode tomar.

        Se uma lista estiver vazia, não fale dela. Se não tiver acesso a alguma, diga qual.
        TEXT);
    }
}
