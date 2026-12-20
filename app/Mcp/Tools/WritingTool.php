<?php

namespace App\Mcp\Tools;

use App\Models\AgentRequest;
use App\Models\User;
use App\Support\Agents\AgentRequestLog;
use App\Support\Agents\AgentSession;
use App\Support\Agents\StaffRoute;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;

/**
 * Records something in the laboratory as the person who gave the access. The form and its rules are the ones
 * people use. Approving, validating, signing, issuing and deleting are left to people.
 */
abstract class WritingTool extends AgentTool
{
    /** Agents try again when an answer is slow. For this long, the same request is the same record. */
    private const SAME_REQUEST_MINUTES = 10;

    public function __construct(AgentSession $session, private readonly AgentRequestLog $requests, protected readonly StaffRoute $door)
    {
        parent::__construct($session, $requests);
    }

    abstract protected function permission(): string;

    abstract protected function write(Request $request): Model;

    /**
     * @return array<string, mixed> At least the reference, a message and the address.
     */
    abstract protected function result(Model $record): array;

    /** @return array<string, mixed> The fields of the form. */
    abstract protected function fields(JsonSchema $schema): array;

    public function shouldRegister(): bool
    {
        return parent::shouldRegister() && $this->session->canWrite() && $this->user()->can($this->permission());
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->fields($schema),
            'repeat' => $schema->boolean()->description('Só para registar de novo algo exactamente igual ao que foi registado nos últimos '.self::SAME_REQUEST_MINUTES.' minutos.'),
        ];
    }

    protected function answer(Request $request): array
    {
        $asked = $this->session->request();

        return Cache::lock("agent-write:{$asked->token_id}:{$asked->fingerprint}", 60)->block(15, function () use ($asked, $request): array {
            if (! $request->boolean('repeat') && ($earlier = $this->earlier($asked))) {
                $this->requests->wrote($asked, $earlier, $this->result($earlier)['reference']);

                return [...$this->tell($earlier), 'already_recorded' => true, 'message' => 'Este pedido já tinha sido registado. Nada foi repetido.'];
            }

            $record = $this->write($request);
            $this->requests->wrote($asked, $record, $this->result($record)['reference']);

            return $this->tell($record);
        });
    }

    protected function user(): User
    {
        return $this->session->user();
    }

    /**
     * Sends the form, leaving out what was not filled in.
     *
     * @template TRecord of Model
     *
     * @param  class-string<TRecord>  $creates
     * @param  array<string, mixed>  $fields
     * @param  array<string, mixed>  $parameters
     * @return TRecord
     */
    protected function submit(string $route, string $creates, array $fields, array $parameters = []): Model
    {
        return $this->door->submit($this->user(), $this->session->laboratory(), $route, $creates,
            array_filter($fields, fn (mixed $value): bool => $value !== null && $value !== '') + ['context_lab_id' => $this->session->labId()], $parameters);
    }

    /** @param  list<string>  $fields */
    protected function required(Request $request, array $fields): void
    {
        $missing = array_filter($fields, fn (string $field): bool => blank($request->get($field)));
        if ($missing !== []) {
            throw ValidationException::withMessages(array_fill_keys($missing, 'Falta indicar.'));
        }
    }

    /** @return array<string, mixed> */
    private function tell(Model $record): array
    {
        return array_filter(['id' => $record->getKey(), ...$this->result($record)], fn (mixed $value): bool => $value !== null);
    }

    private function earlier(AgentRequest $asked): ?Model
    {
        return AgentRequest::query()->where('token_id', $asked->token_id)->where('fingerprint', $asked->fingerprint)
            ->where('outcome', AgentRequest::DONE)->whereNotNull('record_id')->whereKeyNot($asked->id)
            ->where('created_at', '>=', now()->subMinutes(self::SAME_REQUEST_MINUTES))->latest('id')->first()?->record();
    }
}
