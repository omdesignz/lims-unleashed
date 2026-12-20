<?php

namespace App\Mcp\Tools;

use App\Support\Agents\AgentRequestLog;
use App\Support\Agents\AgentSession;
use App\Support\Agents\RecordCatalogue;
use App\Support\Agents\StaffRoute;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Title('Obter o PDF de um registo')]
#[Description('Dá um endereço para descarregar o PDF de um certificado, proposta, não conformidade ou outro registo com documento. O endereço abre sem sessão e deixa de servir ao fim de dez minutos: não o publique nem o envie a terceiros.')]
#[IsReadOnly]
class DocumentLink extends AgentTool
{
    public const MINUTES = 10;

    public function __construct(AgentSession $session, AgentRequestLog $log, private readonly StaffRoute $door)
    {
        parent::__construct($session, $log);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'type' => $schema->string()->enum(RecordCatalogue::printable())->description('O registo a que pertence.')->required(),
            'id' => $schema->string()->description('O id do registo, como vem em find-records.')->required(),
        ];
    }

    protected function answer(Request $request): array
    {
        $request->merge(['id' => is_int($request->get('id')) ? (string) $request->get('id') : $request->get('id')]);
        $asked = $request->validate([
            'type' => ['required', Rule::in(RecordCatalogue::printable())],
            'id' => ['required', 'string', 'regex:/^\d{1,18}$/'],
        ], ['type.in' => 'Este registo não tem documento. Têm: '.implode(', ', RecordCatalogue::printable()).'.', 'id.regex' => 'Use o id que vem em find-records, não a referência.']);

        // The document is prepared once here, so that a refusal is told now and not when the address is opened.
        [$route, $parameters] = RecordCatalogue::document($asked['type'], $asked['id']);
        $file = $this->door->file($this->session->user(), $this->session->laboratory(), $route, $parameters);
        abort_unless(str_starts_with((string) $file->headers->get('Content-Type'), 'application/pdf'), 409, 'Este registo não tem um PDF para entregar.');

        return [
            'url' => URL::temporarySignedRoute('agents.document', now()->addMinutes(self::MINUTES), [...$asked, 'access' => $this->session->token()->id]),
            'expires_in_minutes' => self::MINUTES,
            'content_type' => 'application/pdf',
        ];
    }
}
