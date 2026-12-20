<?php

namespace App\Mcp\Tools;

use App\Support\Agents\AgentRequestLog;
use App\Support\Agents\AgentSession;
use App\Support\QualityAgenda;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('quality-agenda')]
#[Title('O que a qualidade tem à espera')]
#[Description('Lista o que o sistema da qualidade tem por fazer, do mais atrasado para o mais distante: auditorias, riscos, objectivos, métodos, incertezas, ensaios de aptidão e não conformidades.')]
#[IsReadOnly]
#[IsIdempotent]
class QualityAgendaItems extends AgentTool
{
    public function __construct(AgentSession $session, AgentRequestLog $log, private readonly QualityAgenda $agenda)
    {
        parent::__construct($session, $log);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['only_late' => $schema->boolean()->description('Só o que já passou da data.')];
    }

    protected function answer(Request $request): array
    {
        $today = today()->toDateString();
        $items = collect($this->agenda->items($this->session->user(), $this->session->labId()))
            ->map(fn (array $item): array => [...$item, 'late' => $item['due'] !== null && $item['due'] < $today])
            ->when($request->boolean('only_late'), fn ($items) => $items->where('late', true))
            ->sortBy(fn (array $item): string => $item['due'] ?? '0000')->values();

        return ['today' => $today, 'total' => $items->count(), 'items' => $items->all()];
    }
}
