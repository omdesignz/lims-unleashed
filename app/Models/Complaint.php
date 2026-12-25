<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use LogicException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class Complaint extends Model implements HasMedia
{
    use HasFactory, InteractsWithMedia, SoftDeletes;

    public const CATEGORIES = [
        'delay' => 'Prazos', 'results' => 'Resultados', 'report' => 'Relatório ou certificado',
        'service' => 'Atendimento ou recolha', 'billing' => 'Facturação', 'other' => 'Outro assunto',
    ];

    public const OUTCOMES = [
        'upheld' => 'Procedente', 'partly' => 'Parcialmente procedente',
        'not_upheld' => 'Não procedente', 'outside' => 'Fora do âmbito do laboratório',
    ];

    protected $attributes = ['from_portal' => false, 'workflow_revision' => 0, 'reopen_count' => 0, 'category' => 'other'];

    protected $fillable = [
        'lab_id',
        'reference',
        'title',
        'description',
        'status',
        'severity',
        'confidentiality_level',
        'reported_by_name',
        'reported_by_email',
        'customer_id',
        'warehouse_id',
        'assigned_to_id',
        'related_request_id',
        'received_at',
        'acknowledged_at',
        'resolved_at',
        'root_cause',
        'corrective_action',
        'follow_up_notes',
        'category', 'subject_reference', 'expected_outcome', 'subject_request_id',
    ];

    protected $casts = [
        'lab_id' => 'integer',
        'received_at' => 'datetime',
        'acknowledged_at' => 'datetime',
        'resolved_at' => 'datetime',
        'from_portal' => 'boolean', 'workflow_revision' => 'integer', 'events' => 'array',
        'response_due_on' => 'date:Y-m-d', 'awaiting_customer_since' => 'datetime',
        'proposed_at' => 'datetime', 'follow_up_on' => 'date:Y-m-d', 'last_follow_up_at' => 'datetime',
        'feedback_at' => 'datetime', 'closed_at' => 'datetime', 'reopen_count' => 'integer',
    ];

    protected static function booted(): void
    {
        static::updating(function (self $complaint): void {
            if ($complaint->isDirty('lab_id')) {
                throw new LogicException('A complaint cannot change its owning laboratory.');
            }
            if ($complaint->isDirty(['from_portal', 'related_request_id', 'customer_id', 'warehouse_id'])) {
                throw new LogicException('A complaint cannot change its origin or recipient.');
            }
        });
    }

    /** Changes with every save, so two people cannot overwrite each other unnoticed. */
    public function revision(): string
    {
        return hash('sha256', json_encode($this->only(['id', 'workflow_revision', 'status', 'assigned_to_id', 'root_cause', 'corrective_action', 'follow_up_notes', 'updated_at'])));
    }

    public function reference(): string
    {
        return $this->reference ?: 'CMP-'.$this->id;
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('attachments')->useDisk('local');
    }

    /** @return Builder<self> */
    public function scopeForTicket(Builder $query, CustomerRequest $ticket): Builder
    {
        return $query->where('from_portal', true)->where('related_request_id', $ticket->id)
            ->where('lab_id', $ticket->lab_id)->where('customer_id', $ticket->customer_id)
            ->where('warehouse_id', $ticket->warehouse_id);
    }

    public function inApproval(): bool
    {
        return $this->status === 'in_review' && $this->proposed_at !== null;
    }

    /** @return list<int> Authors of drafts and proposals in this investigation. */
    public function authors(): array
    {
        return collect($this->events)->reverse()
            ->takeUntil(fn (array $event): bool => in_array($event['operation'], ['reopen', 'dispute'], true))
            ->whereIn('operation', ['draft', 'propose'])->pluck('actor_id')->unique()->values()->all();
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }

    public function proposer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'proposed_by_id');
    }

    /** A public revision changes only when the conversation changes. */
    public function conversationRevision(): string
    {
        $latest = collect($this->events)->last(fn (array $event): bool => isset($event['message_id']));

        return hash('sha256', $this->id.'|'.$this->status.'|'.($latest['message_id'] ?? 0));
    }

    /** @return Collection<int,array<string,mixed>> */
    public function manifest(bool $sharedOnly = false): Collection
    {
        return collect($this->events)->filter(fn (array $event): bool => ! $sharedOnly || ($event['share_files'] ?? false))
            ->flatMap(fn (array $event): array => $event['files'] ?? []);
    }

    /** @param array<string,mixed> $context */
    public function record(User|Warehouse $actor, string $operation, array $context = []): void
    {
        $from = $this->getOriginal('status');
        if ($this->isDirty('assigned_to_id') || $operation === 'received') {
            $context['owner'] = $this->assignedTo()->value('name');
        }
        if ($operation === 'propose') {
            $context['reviewer'] = $this->reviewer()->value('name');
        }
        $this->workflow_revision++;
        $this->events = [...($this->events ?? []), [
            'operation' => $operation, 'revision' => $this->workflow_revision,
            'at' => now()->toIso8601String(), 'from' => $from, 'to' => $this->status,
            'actor_id' => $actor->id, 'by' => $actor->name ?: 'Cliente', 'customer' => $actor instanceof Warehouse,
            'changes' => collect($this->getDirty())->except(['events', 'workflow_revision', 'checked_sources'])->all(),
            ...$context,
        ]];
        abort_unless($this->save(), 409);
        activity()->causedBy($actor)->performedOn($this)->withProperties([
            'complaint_reference' => $this->reference(), 'from' => $from, 'status' => $this->status,
            'operation' => $operation, 'revision' => $this->workflow_revision,
            'owner' => $context['owner'] ?? null,
        ])->log($operation === 'received' ? 'Registou uma reclamação ISO 17025' : 'Actualizou uma reclamação ISO 17025');
    }

    public function lab(): BelongsTo
    {
        return $this->belongsTo(VAPLab::class, 'lab_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to_id');
    }

    public function subjectRequest(): BelongsTo
    {
        return $this->belongsTo(CustomerRequest::class, 'subject_request_id');
    }

    public function relatedRequest(): BelongsTo
    {
        return $this->belongsTo(CustomerRequest::class, 'related_request_id');
    }
}
