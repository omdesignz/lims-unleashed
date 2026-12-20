<?php

namespace App\Mcp\Tools;

use App\Support\Agents\AgentRequestLog;
use App\Support\Agents\AgentSession;
use App\Support\Agents\RecordCatalogue;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Title('Procurar registos')]
#[Description('Procura num dos registos do laboratório: amostras, certificados, não conformidades, riscos, inventário, propostas e outros. Os filtros de cada um vêm em laboratory-overview. Devolve uma página de cada vez, com o total.')]
#[IsReadOnly]
#[IsIdempotent]
class FindRecords extends AgentTool
{
    public function __construct(AgentSession $session, AgentRequestLog $log, private readonly RecordCatalogue $catalogue)
    {
        parent::__construct($session, $log);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'type' => $schema->string()->enum(RecordCatalogue::types())->description('O registo onde procurar.')->required(),
            'search' => $schema->string()->description('Texto a procurar: código, nome, cliente, título.'),
            'filters' => $schema->object()->description('Filtros do registo, por exemplo {"status": "opened"}.'),
            'from' => $schema->string()->description('Data inicial, AAAA-MM-DD, nos registos que se procuram por datas.'),
            'to' => $schema->string()->description('Data final, AAAA-MM-DD.'),
            'page' => $schema->integer()->min(1)->description('A página, a partir de 1.'),
        ];
    }

    protected function answer(Request $request): array
    {
        $asked = $request->validate([
            'type' => ['required', Rule::in(RecordCatalogue::types())],
            'search' => ['nullable', 'string', 'max:100'],
            'filters' => ['nullable', 'array', 'max:8'],
            'filters.*' => ['nullable', 'max:100', fn (string $attribute, mixed $value, callable $fail) => is_scalar($value) || $value === null ?: $fail('Cada filtro é um valor simples.')],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ], ['type.in' => 'Não existe esse registo. Existem: '.implode(', ', RecordCatalogue::types()).'.']);

        return [
            'type' => $asked['type'],
            'label' => RecordCatalogue::label($asked['type']),
            ...$this->catalogue->find($this->session->user(), $this->session->laboratory(), $asked['type'], $asked),
        ];
    }
}
