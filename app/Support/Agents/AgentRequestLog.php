<?php

namespace App\Support\Agents;

use App\Models\AgentRequest;
use Illuminate\Database\Eloquent\Model;

/** Keeps what agents asked for, what they were answered and which record came out of it. */
class AgentRequestLog
{
    private const LONGEST_VALUE = 500;

    private float $startedAt = 0;

    public function __construct(private readonly AgentSession $session) {}

    /** @param  array<string, mixed>  $arguments */
    public function start(string $tool, bool $writes, array $arguments): AgentRequest
    {
        $this->startedAt = microtime(true);
        $token = $this->session->token();
        $entry = AgentRequest::query()->create([
            'lab_id' => $this->session->labId(),
            'user_id' => $this->session->user()->id,
            'token_id' => $token->id,
            'agent' => $token->name,
            'tool' => $tool,
            'writes' => $writes,
            'arguments' => $this->shorten($arguments),
            'fingerprint' => self::fingerprint($tool, $arguments),
            'outcome' => AgentRequest::RUNNING,
            'ip' => request()->ip(),
        ]);
        $this->session->follow($entry);

        return $entry;
    }

    public function finish(AgentRequest $entry, string $outcome, ?string $message = null): void
    {
        $entry->update([
            'outcome' => $outcome,
            'message' => $message === null ? null : mb_strimwidth($message, 0, 1000, '…'),
            'duration_ms' => (int) round((microtime(true) - $this->startedAt) * 1000),
        ]);
        $this->session->follow(null);
    }

    public function wrote(AgentRequest $entry, Model $record, string $reference): void
    {
        $entry->fill(['record_type' => $record::class, 'record_id' => $record->getKey(), 'reference' => $reference])->save();
    }

    /** @param  array<string, mixed>  $arguments */
    public static function fingerprint(string $tool, array $arguments): string
    {
        unset($arguments['repeat']);
        ksort($arguments);

        return hash('sha256', $tool.'|'.json_encode($arguments));
    }

    /** @param  array<string, mixed>  $values */
    private function shorten(array $values): array
    {
        return array_map(fn (mixed $value): mixed => match (true) {
            is_string($value) => mb_strimwidth($value, 0, self::LONGEST_VALUE, '…'),
            is_array($value) => $this->shorten($value),
            default => $value,
        }, $values);
    }
}
