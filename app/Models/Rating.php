<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use LogicException;
use Spatie\QueryBuilder\AllowedFilter;

class Rating extends Model
{
    use HasFactory, SoftDeletes;

    public const MENU_NAME = 'ratings';

    public const SATISFIED = 'score_count > 0 and score_total >= 4 * score_count and lowest_score > 2';

    public const PENDING = ['open', 'active', 'waiting', 'accepted', 'escalated'];

    public const STAGES = [
        'logged' => 'Registada', 'open' => 'Por atribuir', 'active' => 'Em análise',
        'waiting' => 'Aguarda cliente', 'accepted' => 'Cliente confirmou',
        'escalated' => 'Com reclamação', 'closed' => 'Encerrada',
    ];

    protected $attributes = ['workflow_revision' => 0, 'reply_requested' => false, 'follow_up_status' => 'logged'];

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'lab_id',
        'rating_request_id',
        'user_id',
        'rateable_id',
        'rateable_type',
        'rater_id',
        'rater_type',
        'channel',
        'criteria',
        'review',
        'metadata', 'reply_requested',
    ];

    protected $table = 'ratings';

    protected $dates = ['created_at', 'updated_at'];

    protected $casts = [
        'criteria' => 'array',
        'metadata' => 'array',
        'reply_requested' => 'boolean', 'score_total' => 'integer', 'score_count' => 'integer', 'lowest_score' => 'integer',
        'follow_up_events' => 'array', 'workflow_revision' => 'integer',
        'due_on' => 'date:Y-m-d', 'closed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $rating): void {
            $scores = $rating->scores();
            $rating->score_total = array_sum($scores);
            $rating->score_count = count($scores);
            $rating->lowest_score = $scores ? min($scores) : null;
            if ($rating->channel === 'portal' && ($rating->isLow() || $rating->reply_requested)) {
                $rating->follow_up_status = 'open';
                $rating->due_on = ($rating->created_at ?? today())->copy()->addDays(7);
            }
        });
        static::updating(function (self $rating): void {
            if ($rating->isDirty(['lab_id', 'rating_request_id', 'user_id', 'rateable_type', 'rateable_id', 'rater_type', 'rater_id', 'channel', 'criteria', 'review', 'metadata', 'reply_requested', 'score_total', 'score_count', 'lowest_score', 'created_at'])) {
                throw new LogicException('Submitted survey identity and evidence cannot be changed.');
            }
        });
    }

    /** @return array<int|string, int> */
    public function scores(): array
    {
        return array_filter((array) $this->criteria, fn (mixed $score): bool => is_int($score) && $score >= 1 && $score <= 5);
    }

    /** @return list<array{id:int|string,name:string,score:int}> */
    public function breakdown(): array
    {
        $names = collect($this->metadata['criteria_snapshot'] ?? [])->pluck('name', 'id');

        return collect($this->scores())->map(fn (int $score, int|string $key): array => [
            'id' => $key, 'score' => $score, 'name' => $names->get($key) ?: (is_numeric($key) ? 'Critério #'.$key : $key),
        ])->values()->all();
    }

    public function isLow(): bool
    {
        return $this->lowest_score !== null && $this->lowest_score <= 2;
    }

    public function average(): ?float
    {
        return $this->score_count ? round($this->score_total / $this->score_count, 2) : null;
    }

    public function reference(): string
    {
        return 'SAT-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT);
    }

    public function publicStatus(): string
    {
        return $this->follow_up_status === 'open' ? 'active' : $this->follow_up_status;
    }

    public function revision(bool $public = false): string
    {
        $last = $public ? collect($this->follow_up_events)->last(fn (array $event): bool => $event['shared']) : null;

        return hash('sha256', implode('|', [$this->id, $this->lab_id, $public ? $this->publicStatus() : $this->follow_up_status,
            $public ? ($last['revision'] ?? 0) : $this->workflow_revision]));
    }

    /** @param array<string,mixed> $context */
    public function record(User|Warehouse $actor, string $operation, array $context = []): void
    {
        $this->workflow_revision++;
        $this->follow_up_events = [...($this->follow_up_events ?? []), [
            'operation' => $operation, 'at' => now()->toIso8601String(), 'revision' => $this->workflow_revision,
            'by' => $actor->name, 'actor_id' => $actor->id, 'customer' => $actor instanceof Warehouse,
            'from' => $this->getOriginal('follow_up_status'), 'to' => $this->follow_up_status,
            'due_on' => $this->due_on?->toDateString(),
            'shared' => in_array($operation, ['reply', 'accept', 'request', 'complaint', 'link', 'close', 'reopen'], true),
            ...$context,
        ]];
        abort_unless($this->save(), 409);
        activity()->causedBy($actor)->performedOn($this)->withProperties([
            'reference' => $this->reference(), 'operation' => $operation, 'revision' => $this->workflow_revision,
            'status' => $this->follow_up_status,
        ])->log('Actualizou o seguimento de uma avaliação');
    }

    public function scopeCustomers(Builder $query, int $lab): Builder
    {
        return $query->where('lab_id', $lab)->where('channel', 'portal');
    }

    public function invitation(): BelongsTo
    {
        return $this->belongsTo(RatingRequest::class, 'rating_request_id');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function complaint(): BelongsTo
    {
        return $this->belongsTo(Complaint::class);
    }

    public function lab(): BelongsTo
    {
        return $this->belongsTo(VAPLab::class, 'lab_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function rateable(): MorphTo
    {
        return $this->morphTo();
    }

    public function rater(): MorphTo
    {
        return $this->morphTo();
    }

    public static function getAllowedFilters(): array
    {
        return [
            AllowedFilter::exact('user_id'),
            AllowedFilter::exact('rateable_type'),
            AllowedFilter::exact('rateable_id'),
            AllowedFilter::exact('rater_type'),
            AllowedFilter::exact('rater_id'),
            AllowedFilter::exact('channel'),
            AllowedFilter::partial('created_at'),
            AllowedFilter::trashed(),
        ];
    }

    public static function getAllowedSorts(): array
    {
        return [
            'id',
            'rateable_type',
            'created_at',
        ];
    }

    public static function getColumns(): array
    {
        return [
            [
                'name' => trans('gestlab.rating.labels.user'),
                'value' => 'user.name',
                'filterable' => true,
                'type' => 'string',
                'format' => '',
                'filter' => '',
            ],
            [
                'name' => trans('gestlab.rating.labels.rateable_type'),
                'value' => 'rateable_type',
                'filterable' => true,
                'type' => 'string',
                'format' => '',
                'filter' => '',
            ],
            [
                'name' => trans('gestlab.rating.labels.rateable_id'),
                'value' => 'rateable_id',
                'filterable' => true,
                'type' => 'string',
                'format' => '',
                'filter' => '',
            ],
            [
                'name' => trans('gestlab.rating.labels.review'),
                'value' => 'review',
                'filterable' => false,
                'type' => 'string',
                'format' => '',
                'filter' => '',
            ],
            [
                'name' => trans('gestlab.rating.labels.channel'),
                'value' => 'channel',
                'filterable' => true,
                'type' => 'string',
                'format' => '',
                'filter' => '',
            ],
            [
                'name' => trans('gestlab.general.labels.created_at'),
                'value' => 'created_at',
                'filterable' => true,
                'type' => 'date',
                'format' => '',
                'filter' => '',
            ],
            [
                'name' => trans('gestlab.actions.edit'),
                'value' => 'actions',
                'filterable' => false,
                'type' => 'actions',
                'format' => '',
                'filter' => '',
            ],
        ];
    }

    public static function getTrashedOptions(): array
    {
        return [
            ['value' => 'only', 'text' => trans('gestlab.general.labels.trashed_only')],
            ['value' => 'with', 'text' => trans('gestlab.general.labels.trashed_with')],
        ];
    }
}
