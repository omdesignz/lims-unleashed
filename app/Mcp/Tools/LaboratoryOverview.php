<?php

namespace App\Mcp\Tools;

use App\Support\Agents\AgentRequestLog;
use App\Support\Agents\AgentSession;
use App\Support\Agents\RecordCatalogue;
use App\Support\LaboratoryWorkloadSummary;
use App\Support\QualityAgenda;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Title('Situação do laboratório')]
#[Description('Comece por aqui. Diz em que laboratório está, em nome de quem, o que pode fazer, o trabalho em curso, o que o sistema da qualidade tem à espera e que registos pode procurar com find-records.')]
#[IsReadOnly]
#[IsIdempotent]
class LaboratoryOverview extends AgentTool
{
    public function __construct(AgentSession $session, AgentRequestLog $log, private readonly LaboratoryWorkloadSummary $workload, private readonly QualityAgenda $agenda)
    {
        parent::__construct($session, $log);
    }

    protected function answer(Request $request): array
    {
        $user = $this->session->user();
        $laboratory = $this->session->laboratory();
        $waiting = collect($this->agenda->items($user, $laboratory->id));

        return array_filter([
            'laboratory' => ['id' => $laboratory->id, 'name' => $laboratory->name, 'code' => $laboratory->code],
            'acting_for' => $user->name,
            'today' => today()->toDateString(),
            'timezone' => config('app.timezone'),
            'access' => $this->session->canWrite() ? 'Pode ler e registar.' : 'Só pode ler.',
            'limits' => 'Aprovar, validar, assinar, emitir, enviar a clientes e apagar são sempre feitos por uma pessoa, na aplicação.',
            'workload' => $user->can('view_samples') ? $this->workload->forLaboratory($laboratory->id, $user->id) : null,
            'quality_agenda' => [
                'waiting' => $waiting->count(),
                'late' => $waiting->filter(fn (array $item): bool => $item['due'] !== null && $item['due'] < today()->toDateString())->count(),
            ],
            'registers' => RecordCatalogue::describe(),
        ], fn (mixed $value): bool => $value !== null);
    }
}
