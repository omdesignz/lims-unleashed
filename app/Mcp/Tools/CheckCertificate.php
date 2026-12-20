<?php

namespace App\Mcp\Tools;

use App\Support\Agents\AgentRequestLog;
use App\Support\Agents\AgentSession;
use App\Support\Agents\RecordCatalogue;
use App\Support\Agents\RecordDigest;
use App\Support\Agents\StaffRoute;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Title('Rever um certificado')]
#[Description('Revê um certificado de análise antes de uma pessoa o assinar: o que falta para cumprir a ISO/IEC 17025, resultados fora do limite ou do que o mesmo produto costuma dar, e se o cliente tem a revisão em vigor.')]
#[IsReadOnly]
#[IsIdempotent]
class CheckCertificate extends AgentTool
{
    public function __construct(AgentSession $session, AgentRequestLog $log, private readonly StaffRoute $door, private readonly RecordDigest $digest, private readonly RecordCatalogue $catalogue)
    {
        parent::__construct($session, $log);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['id' => $schema->string()->description('O id do certificado, como vem em find-records (type certificates).')->required()];
    }

    protected function answer(Request $request): array
    {
        $request->merge(['id' => is_int($request->get('id')) ? (string) $request->get('id') : $request->get('id')]);
        $id = $request->validate(['id' => ['required', 'string', 'regex:/^\d{1,18}$/']], ['id.regex' => 'Use o id que vem em find-records, não o número do certificado.'])['id'];

        $page = $this->door->page($this->session->user(), $this->session->laboratory(), 'qualitycertificates.show', [$id]);
        $certificate = $page['record']['data'] ?? $page['record'];
        $release = $page['release'];
        $results = collect($page['results'] ?? []);
        $delivered = collect($page['deliveries'])->firstWhere('status', 'sent');
        $signed = filled($certificate['validated_at'] ?? null);

        return [
            'certificate' => $certificate['code'],
            'url' => $this->catalogue->url('certificates', $id),
            'state' => match (true) {
                $release['withdrawn'] => 'withdrawn',
                $signed => 'validated',
                filled($release['blocking_reason'] ?? null) => 'blocked',
                default => 'ready_to_sign',
            },
            ...$this->digest->record([
                'blocked_by' => $signed ? null : ($release['blocking_reason'] ?? null),
                'requirements_open' => collect($page['requirements'])->where('state', '!=', 'ok')->map(fn (array $one): array => ['clause' => $one['clause'], 'what' => $one['label'], 'missing' => $one['state'] === 'missing', 'detail' => $one['detail']])->values()->all(),
                'outside_limits' => $results->where('conforms', false)->pluck('parameter')->values()->all(),
                'unusual' => $results->filter(fn (array $result): bool => (bool) ($result['history']['unusual'] ?? false))->pluck('parameter')->values()->all(),
                'results' => $results->all(),
                'results_hidden' => $page['results'] === null ? 'A pessoa que deu este acesso não pode ler resultados.' : null,
            ]),
            'delivery' => match (true) {
                ! $signed => 'Ainda não foi assinado.',
                $delivered === null => 'Assinado mas nunca enviado por e-mail.',
                $delivered['outdated'] => 'O cliente recebeu uma revisão anterior à que está em vigor.',
                default => 'O cliente tem a revisão em vigor.',
            },
            'decision' => 'Assinar ou devolver o certificado é decisão de uma pessoa.',
        ];
    }
}
