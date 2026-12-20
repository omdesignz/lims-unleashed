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

#[Title('Ler um registo')]
#[Description('Lê um registo completo, com o que lhe está ligado: resultados, acções, pontos, linhas. O id vem de find-records.')]
#[IsReadOnly]
#[IsIdempotent]
class ReadRecord extends AgentTool
{
    public function __construct(AgentSession $session, AgentRequestLog $log, private readonly RecordCatalogue $catalogue)
    {
        parent::__construct($session, $log);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'type' => $schema->string()->enum(RecordCatalogue::readable())->description('O registo a que pertence.')->required(),
            'id' => $schema->string()->description('O id do registo, como vem em find-records.')->required(),
        ];
    }

    protected function answer(Request $request): array
    {
        $request->merge(['id' => is_int($request->get('id')) ? (string) $request->get('id') : $request->get('id')]);
        $asked = $request->validate([
            'type' => ['required', Rule::in(RecordCatalogue::readable())],
            'id' => ['required', 'string', 'regex:/^(\d{1,18}|[0-9a-f-]{36})$/i'],
        ], ['type.in' => 'Este registo não tem uma página própria. Têm: '.implode(', ', RecordCatalogue::readable()).'.', 'id.regex' => 'Use o id que vem em find-records, não a referência.']);

        return ['type' => $asked['type'], 'id' => $asked['id'], ...$this->catalogue->read($this->session->user(), $this->session->laboratory(), $asked['type'], $asked['id'])];
    }
}
