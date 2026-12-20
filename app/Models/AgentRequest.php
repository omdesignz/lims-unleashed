<?php

namespace App\Models;

use Database\Factories\AgentRequestFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/** One thing an agent asked for, and what came of it. */
class AgentRequest extends Model
{
    /** @use HasFactory<AgentRequestFactory> */
    use HasFactory, MassPrunable;

    public const RUNNING = 'running';

    public const DONE = 'done';

    public const REFUSED = 'refused';

    public const FAILED = 'failed';

    public const OUTCOMES = [self::RUNNING => 'Em curso', self::DONE => 'Concluído', self::REFUSED => 'Recusado', self::FAILED => 'Falhou'];

    /** How long a reading is kept. What an agent wrote is kept with the record it wrote. */
    public const READINGS_KEPT_DAYS = 180;

    protected $fillable = [
        'lab_id', 'user_id', 'token_id', 'agent', 'tool', 'writes', 'arguments', 'fingerprint',
        'outcome', 'message', 'record_type', 'record_id', 'reference', 'ip', 'duration_ms',
    ];

    protected function casts(): array
    {
        return ['arguments' => 'array', 'writes' => 'boolean'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The record it made, while it is still in use. */
    public function record(): ?Model
    {
        return is_string($this->record_type) && is_subclass_of($this->record_type, Model::class)
            ? $this->record_type::query()->find($this->record_id)
            : null;
    }

    /** The agent a record came from, when it did not come from a person at the screen. */
    public static function agentOf(Model $record): ?string
    {
        return self::query()->where('record_type', $record::class)->where('record_id', $record->getKey())
            ->where('writes', true)->oldest('id')->value('agent');
    }

    /**
     * The agents behind entries of the history, by entry.
     *
     * @param  array<int, int>  $activityIds
     * @return Collection<int, string>
     */
    public static function agentsBehind(array $activityIds): Collection
    {
        return self::query()->join('agent_request_activities as link', 'link.agent_request_id', '=', 'agent_requests.id')->whereIn('link.activity_id', $activityIds)->pluck('agent', 'link.activity_id');
    }

    /** @return Builder<self> */
    public function prunable(): Builder
    {
        return self::query()->where('writes', false)->where('created_at', '<', now()->subDays(self::READINGS_KEPT_DAYS));
    }
}
