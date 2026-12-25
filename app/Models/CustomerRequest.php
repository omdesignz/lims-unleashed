<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\AsCollection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use LogicException;

class CustomerRequest extends Model
{
    use HasFactory, SoftDeletes;

    public const MENU_NAME = 'customer_requests';

    public const PORTAL_SERVICES = [
        [
            'type' => 'analysis_request', 'label' => 'Análises', 'icon' => 'beaker',
            'title' => 'Solicitar análise', 'description' => 'Indique o que pretende analisar e a data prevista.',
        ],
        [
            'type' => 'collection_request', 'label' => 'Colheita', 'icon' => 'truck',
            'title' => 'Solicitar colheita', 'description' => 'Indique o local e a data pretendida para a recolha.',
        ],
        [
            'type' => 'certificate_support', 'label' => 'Certificados', 'icon' => 'certificate',
            'title' => 'Apoio a certificados', 'description' => 'Peça uma revisão, segunda via ou esclarecimento.',
        ],
        [
            'type' => 'document_request', 'label' => 'Documentos', 'icon' => 'document',
            'title' => 'Pedir documentos', 'description' => 'Solicite guias, comprovativos ou outros documentos.',
        ],
        [
            'type' => 'billing_support', 'label' => 'Facturação', 'icon' => 'currency',
            'title' => 'Apoio de facturação', 'description' => 'Esclareça dúvidas sobre facturas, pagamentos ou notas de crédito.',
        ],
        [
            'type' => 'complaint', 'label' => 'Reclamação', 'icon' => 'shield',
            'title' => 'Registar reclamação', 'description' => 'Descreva o sucedido e acompanhe a resposta do laboratório.',
        ],
        [
            'type' => 'general_support', 'label' => 'Suporte geral', 'icon' => 'support',
            'title' => 'Suporte geral', 'description' => 'Envie uma questão à equipa do laboratório.',
        ],
    ];

    public const PORTAL_STATUS_SQL = "COALESCE(NULLIF(status, ''), CASE WHEN answered THEN 'completed' ELSE 'pending' END)";

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'lab_id',
        'reference',
        'title',
        'request_type',
        'status',
        'priority',
        'preferred_date',
        'submitted_at',
        'resolved_at',
        'description',
        'contact',
        'email',
        'category_id',
        'customer_id',
        'answered',
        'warehouse_id',
        'extra_data',
    ];

    protected $table = 'customer_requests';

    protected static function booted(): void
    {
        static::updating(function (self $record): void {
            if ($record->isDirty(['lab_id', 'customer_id', 'warehouse_id'])) {
                throw new LogicException('Service request laboratory and recipient identity cannot be changed.');
            }
        });
    }

    public function scopeForLaboratory(Builder $query, int $labId): Builder
    {
        return $query->where('lab_id', $labId)->whereHas('lab');
    }

    public function scopeForPortal(Builder $query, Warehouse $site): Builder
    {
        return $query->where('warehouse_id', $site->id)->where('customer_id', $site->customer_id);
    }

    /** @return Builder<self> */
    public function scopeComplaintOrigins(Builder $query, Warehouse $site): Builder
    {
        return $query->forPortal($site)->contactable()->where('request_type', '!=', 'complaint');
    }

    public function complaint(): HasOne
    {
        return $this->hasOne(Complaint::class, 'related_request_id')->where('from_portal', true);
    }

    public function isComplaint(): bool
    {
        return $this->request_type === 'complaint';
    }

    public function messages(): HasMany
    {
        return $this->hasMany(CustomerRequestMessage::class);
    }

    public function scopeContactable(Builder $query): Builder
    {
        return $query->whereHas('lab')->whereHas('customer')
            ->whereHas('warehouse', fn (Builder $site): Builder => $site->whereColumn('warehouses.customer_id', 'customer_requests.customer_id')
                ->whereNotNull('email_verified_at'));
    }

    public function scopeMatchingRequest(Builder $query, ?string $search): Builder
    {
        if (blank($search)) {
            return $query;
        }

        $pattern = '%'.addcslashes(trim($search), '%_\\').'%';

        return $query->where(fn (Builder $matches): Builder => $matches
            ->whereLike('description', $pattern)->orWhereLike('reference', $pattern)->orWhereLike('title', $pattern)
            ->orWhereHas('complaint', fn (Builder $items) => $items->whereLike('reference', $pattern)
                ->whereColumn('complaints.lab_id', 'customer_requests.lab_id')->whereColumn('complaints.warehouse_id', 'customer_requests.warehouse_id')
                ->whereColumn('complaints.customer_id', 'customer_requests.customer_id'))
            ->orWhereLike('extra_data->product_name', $pattern)->orWhereLike('extra_data->lot', $pattern)
            ->orWhereLike('extra_data->sample_name', $pattern)->orWhereLike('extra_data->samples', $pattern)
            ->orWhereHas('customer', fn (Builder $customer): Builder => $customer->whereLike('name', $pattern))
            ->orWhereHas('warehouse', fn (Builder $site): Builder => $site->whereLike('name', $pattern)));
    }

    /** Apply before pagination so completed deliveries never displace outstanding requests. */
    public function scopeAwaitingIntake(Builder $query, ?string $stage = null): Builder
    {
        return $query->where('request_type', 'analysis_request')
            ->whereRaw(self::PORTAL_STATUS_SQL." IN ('pending', 'in_progress')")
            ->when(in_array($stage, ['review', 'correction'], true), fn (Builder $query): Builder => $query
                ->whereNull('extra_data->intake_approval->approved_at')
                ->whereNull('extra_data->correction_request->message_id', not: $stage === 'correction'))
            ->when($stage === 'receipt', fn (Builder $receipt): Builder => $receipt->whereNotNull('extra_data->intake_approval->approved_at'))
            ->whereRaw(<<<'SQL'
                CASE WHEN jsonb_typeof(extra_data::jsonb -> 'samples') = 'array'
                    AND extra_data::jsonb -> 'samples' <> '[]'::jsonb
                THEN jsonb_array_length(extra_data::jsonb -> 'samples') >
                    CASE WHEN jsonb_typeof(extra_data::jsonb -> 'validated_batch_indexes') = 'array'
                        THEN jsonb_array_length(extra_data::jsonb -> 'validated_batch_indexes') ELSE 0 END
                ELSE extra_data ->> 'validated_sample_entry_id' IS NULL
                    AND coalesce(extra_data ->> 'validated_sample_entry_ids', '[]') = '[]'
                END
                SQL);
    }

    public function scopeAwaitingComplaintReply(Builder $query): Builder
    {
        return $query->where('request_type', 'complaint')->contactable()->whereHas('complaint', fn (Builder $item): Builder => $item
            ->whereColumn('complaints.lab_id', 'customer_requests.lab_id')
            ->whereColumn('complaints.customer_id', 'customer_requests.customer_id')
            ->whereColumn('complaints.warehouse_id', 'customer_requests.warehouse_id')
            ->where(fn (Builder $pending): Builder => $pending
                ->where(fn (Builder $asked): Builder => $asked->where('status', 'in_review')->whereNotNull('awaiting_customer_since'))
                ->orWhere(fn (Builder $answered): Builder => $answered->where('status', 'resolved')->whereNull('feedback'))));
    }

    public function scopeWithUnreadMessages(Builder $query, bool $portal): Builder
    {
        return $query->contactable()->whereHas('messages', fn (Builder $messages): Builder => $messages->unreadFor($portal));
    }

    public function scopeWithInbox(Builder $query, bool $portal): Builder
    {
        return $query->with('complaint:id,related_request_id,lab_id,customer_id,warehouse_id,reference,status,feedback,awaiting_customer_since,response_due_on,follow_up_on')->withCount([
            'messages as unread_messages' => fn (Builder $messages): Builder => $messages->unreadFor($portal),
        ])->withMax('messages as last_message_at', 'created_at');
    }

    /** @return array<string, mixed> Only customer-facing fields, without internal intake metadata. */
    public function serviceDetails(): array
    {
        $data = collect($this->extra_data);
        $details = $data->only([
            'sample_name', 'product_name', 'matrix', 'lot', 'quantity', 'packaging', 'sample_count',
            'document_type', 'document_reference', 'invoice_reference', 'certificate_reference',
            'collection_location', 'collection_address', 'preferred_time_window', 'collection_required',
        ])->filter(fn (mixed $value): bool => is_scalar($value))->all();
        if ($data->has('items')) {
            $details['item_count'] = count($this->submittedRows('items'));
        }
        if ($data->has('requested_profiles')) {
            $details['requested_profiles'] = collect($data->get('requested_profiles'))
                ->filter(fn (mixed $id): bool => is_numeric($id))->values()->all();
        }

        return $details;
    }

    /** @return list<array<string, scalar>> */
    public function submittedRows(string $key): array
    {
        $fields = match ($key) {
            'items' => ['name', 'lot', 'quantity'],
            'samples' => ['sample_name', 'product_name', 'matrix', 'lot', 'packaging', 'quantity', 'notes'],
        };

        return collect($this->extra_data[$key] ?? [])->filter(fn (mixed $row): bool => is_array($row))
            ->map(fn (array $row): array => collect($row)->only($fields)->filter(fn (mixed $value): bool => is_scalar($value))->all())
            ->filter()->values()->all();
    }

    /** @return array<string, mixed> Exclude all information specific to a delivery. */
    public function reusableAnalysisDetails(): array
    {
        $productFields = ['product_id', 'product_name', 'matrix_id', 'matrix'];
        $details = collect($this->extra_data)->only([...$productFields, 'requested_profiles', 'packaging_id', 'packaging']);
        $approved = data_get($this->extra_data, 'intake_approval.scope');
        if ($approved) {
            $details = $details->merge(collect($approved)->only($productFields));
            $details->put('requested_profiles', array_column($approved['profiles'], 'id'));
        }

        return $details->all();
    }

    /** Only portal submissions with no approved or received samples can be corrected by their owner. */
    public function canReviseAnalysis(): bool
    {
        return $this->request_type === 'analysis_request' && ($this->extra_data['requires_review'] ?? false)
            && in_array($this->portal_status, ['pending', 'in_progress'], true)
            && ! isset($this->extra_data['intake_approval'])
            && ! filled($this->extra_data['validated_sample_entry_ids'] ?? null)
            && ! isset($this->extra_data['validated_sample_entry_id'])
            && ! filled($this->extra_data['validated_batch_indexes'] ?? null);
    }

    /** @return array{row:?int,body:string}|null */
    public function pendingCorrection(): ?array
    {
        $feedback = $this->extra_data['correction_request'] ?? null;
        if (! $feedback || ! $this->canReviseAnalysis()) {
            return null;
        }

        return ['row' => $feedback['row'] ?? null, 'body' => $feedback['body']];
    }

    /** @return array<string, mixed> */
    public function analysisSubmission(): array
    {
        return [
            ...$this->only(['title', 'description', 'priority', 'category_id', 'contact', 'email']),
            'preferred_date' => $this->preferred_date?->format('Y-m-d'),
            'details' => collect($this->extra_data)->except([
                'submission_history', 'intake_approval', 'approval_history', 'validated_sample_entry_id', 'validated_sample_entry_ids',
                'validated_batch_indexes', 'validated_sample_code', 'validated_by_id', 'validated_by_name', 'validated_at',
            ])->all(),
        ];
    }

    public function analysisVersion(): int
    {
        return count($this->extra_data['submission_history'] ?? []) + 1;
    }

    public function analysisRevision(): string
    {
        return hash('sha256', json_encode([$this->id, $this->analysisVersion(), $this->analysisSubmission()], JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    public function correctionDraft(): array
    {
        $details = collect($this->extra_data)->only([
            'product_id', 'product_name', 'matrix_id', 'matrix', 'packaging_id', 'packaging', 'requested_profiles',
            'lot', 'sample_name', 'quantity', 'collection_required', 'notes',
        ])->all();
        $details['samples'] = collect($this->extra_data['samples'] ?? [])
            ->map(fn (array $row): array => collect($row)->only(['sample_name', 'lot', 'quantity', 'packaging', 'packaging_id', 'notes'])
                ->filter(fn (mixed $value): bool => is_scalar($value))->all())->values()->all();

        return [
            'id' => $this->id, 'reference' => $this->reference, 'revision' => $this->analysisRevision(),
            'lab_name' => $this->lab->name, 'details' => $details, 'feedback' => $this->pendingCorrection(),
            'preferred_date' => $this->preferred_date?->isPast() && ! $this->preferred_date->isToday()
                ? null : $this->preferred_date?->format('Y-m-d'),
            ...$this->only(['title', 'priority', 'category_id', 'email', 'contact']),
        ];
    }

    public function requiresIntakeReview(): bool
    {
        return isset($this->extra_data['submitted_scope']) || isset($this->extra_data['intake_approval'])
            || ($this->extra_data['requires_review'] ?? false);
    }

    /** @return list<array<string, mixed>> */
    public function intakeRows(): array
    {
        $details = collect($this->extra_data);
        $fields = ['sample_name', 'product_name', 'product_id', 'matrix', 'matrix_id', 'lot', 'packaging', 'packaging_id', 'quantity', 'notes'];
        $defaults = $details->only($fields)->all();
        $rows = collect($details->get('samples'))->filter(fn (mixed $row): bool => is_array($row));
        if ($rows->isEmpty()) {
            return [[
                ...$defaults,
                'batch_index' => null,
                'received' => $details->get('validated_sample_entry_id') || filled($details->get('validated_sample_entry_ids')),
            ]];
        }

        $used = collect($details->get('validated_batch_indexes'))->map(fn (mixed $index): int => (int) $index);

        return $rows->map(function (array $row, int $position) use ($defaults, $fields, $used): array {
            $index = (int) ($row['batch_index'] ?? $position);
            $values = collect($row)->only($fields)->filter(fn (mixed $value): bool => filled($value))->all();
            if (isset($values['packaging']) && ! isset($values['packaging_id']) && $values['packaging'] !== ($defaults['packaging'] ?? null)) {
                $values['packaging_id'] = null;
            }

            return [
                ...array_replace($defaults, $values),
                'batch_index' => $index,
                'received' => $used->containsStrict($index),
            ];
        })->values()->all();
    }

    /** @return array{approved_at:?string,awaiting_correction:bool,total:int,received:int,can_complete:bool,can_cancel:bool}|null */
    public function intakeProgress(): ?array
    {
        if ($this->request_type !== 'analysis_request') {
            return null;
        }
        $rows = collect($this->intakeRows());
        $received = $rows->where('received', true)->count();

        return [
            'approved_at' => data_get($this->extra_data, 'intake_approval.approved_at'),
            'awaiting_correction' => $this->pendingCorrection() !== null,
            'total' => $rows->count(),
            'received' => $received,
            'can_complete' => $received > 0 || ! $this->requiresIntakeReview(),
            'can_cancel' => $received === 0,
        ];
    }

    public function lab(): BelongsTo
    {
        return $this->belongsTo(VAPLab::class, 'lab_id');
    }

    protected $dates = ['created_at', 'updated_at', 'deleted_at'];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'answered' => 'boolean',
        'submitted_at' => 'datetime',
        'resolved_at' => 'datetime',
        'preferred_date' => 'date',
        'extra_data' => AsCollection::class,
    ];

    /**
     * Customer Request Category
     *
     * @return Relationship
     */
    public function category()
    {
        return $this->belongsTo(CustomerRequestCategory::class, 'category_id');
    }

    /**
     * Customer
     *
     * @return Relationship
     */
    public function customer()
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    /**
     * Warehouse
     *
     * @return Relationship
     */
    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    public function getPortalStatusAttribute(): string
    {
        if ($this->status) {
            return $this->status;
        }

        return $this->answered ? 'completed' : 'pending';
    }
}
