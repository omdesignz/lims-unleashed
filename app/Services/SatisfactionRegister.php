<?php

namespace App\Services;

use App\Models\Complaint;
use App\Models\CustomerRequest;
use App\Models\QualityObjective;
use App\Models\Rating;
use App\Models\RatingRequest;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\ComplaintQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

final class SatisfactionRegister
{
    public const INDICATORS = ['customer_satisfaction', 'low_ratings'];

    public function __construct(
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly RatingLaboratoryAccess $access,
        private readonly ComplaintConnections $complaints,
    ) {}

    public function uninvitedRequests(int $lab, ?string $search): Builder
    {
        return CustomerRequest::query()->forLaboratory($lab)->contactable()->where('request_type', '!=', 'complaint')
            ->whereRaw(CustomerRequest::PORTAL_STATUS_SQL." = 'completed'")
            ->whereNotIn('id', RatingRequest::withTrashed()->where('lab_id', $lab)->where('channel', 'portal')
                ->where('rateable_type', 'customer_request')->select('rateable_id'))
            ->matchingRequest($search)->with('warehouse:id,name', 'customer:id,name')
            ->orderByRaw('coalesce(resolved_at, updated_at, created_at) desc')->latest('id');
    }

    public function team(int $lab): Collection
    {
        return $this->ownership->eligibleUsers($lab)->with(['roles.permissions', 'permissions'])->orderBy('name')->get()
            ->filter(fn (User $user): bool => $user->can('view_ratings') && $user->can('edit_ratings'))
            ->map(fn (User $user): array => $user->only(['id', 'name']))->values();
    }

    /** @param array<string,mixed> $filters */
    public function filtered(int $lab, array $filters): Builder
    {
        $search = trim($filters['search'] ?? '');
        $pattern = '%'.addcslashes($search, '%_\\').'%';
        $query = Rating::query()->where('lab_id', $lab)
            ->when($filters['start_date'] ?? null, fn (Builder $query, string $date) => $query->whereBetween('created_at', [$date, $filters['end_date'].' 23:59:59']))
            ->when($filters['type'] ?? null, fn (Builder $query, string $type) => $query->where('rateable_type', $type))
            ->when($filters['criterion'] ?? null, fn (Builder $query, mixed $key) => $query->whereRaw("criteria ->> ? in ('1', '2')", [(string) $key]))
            ->when(isset($filters['criterion'], $filters['criterion_label']), fn (Builder $query) => $query
                ->whereRaw("coalesce((select part->>'name' from jsonb_array_elements(
                    case when jsonb_typeof(metadata::jsonb->'criteria_snapshot') = 'array' then metadata::jsonb->'criteria_snapshot' else '[]'::jsonb end
                ) as part where part->>'id' = ? limit 1), ?) = ?", [
                    (string) $filters['criterion'], 'Critério #'.$filters['criterion'], $filters['criterion_label'],
                ]))
            ->when($search !== '', fn (Builder $query) => $query->where(function (Builder $q) use ($pattern, $search): void {
                $q->whereLike('review', $pattern)
                    ->orWhereHas('owner', fn (Builder $members) => $members->whereLike('name', $pattern))
                    ->orWhereHas('invitation', fn (Builder $items) => $items->where('channel', 'portal')
                        ->whereHasMorph('rater', [Warehouse::class], fn (Builder $site) => $site->whereNotNull('email_verified_at')
                            ->whereColumn('warehouses.customer_id', 'rating_requests.recipient_customer_id')
                            ->whereHas('customer')
                            ->where(fn (Builder $names) => $names->whereLike('name', $pattern)
                                ->orWhereHas('customer', fn (Builder $customers) => $customers->whereLike('name', $pattern)))));
                if (preg_match('/^(?:SAT-|#)?0*(\d{1,15})$/i', $search, $id)) {
                    $q->orWhereKey((int) $id[1]);
                }
            }));

        return $query->where('channel', ($filters['scope'] ?? '') === 'internal' ? 'internal' : 'portal');
    }

    /** @param list<int> $recheck */
    public function queue(Builder $query, string $scope, int $user, array $recheck): Builder
    {
        $active = fn (Builder $query) => $query->whereIn('follow_up_status', Rating::PENDING)->orWhereIntegerInRaw('id', $recheck);

        return match ($scope) {
            'pending' => $query->where($active),
            'mine' => $query->where($active)->where('owner_id', $user),
            'open' => $query->where($active)->whereNull('owner_id'),
            'overdue' => $query->whereIn('follow_up_status', Rating::PENDING)->where('due_on', '<', today()->toDateString()),
            'low' => $query->where('lowest_score', '<=', 2),
            'low_pending' => $query->where('lowest_score', '<=', 2)->where($active),
            'low_overdue' => $query->where('lowest_score', '<=', 2)->where('due_on', '<', today()->toDateString()),
            'low_closed' => $query->where('lowest_score', '<=', 2)->where('follow_up_status', 'closed')->whereIntegerNotInRaw('id', $recheck),
            'requested' => $query->where('reply_requested', true),
            'linked' => $query->whereNotNull('complaint_id'),
            'unsatisfied' => $query->where('score_count', '>', 0)->whereRaw('not ('.Rating::SATISFIED.')'),
            'waiting', 'accepted', 'escalated' => $query->where('follow_up_status', $scope),
            'closed' => $query->where('follow_up_status', 'closed')->whereIntegerNotInRaw('id', $recheck),
            'recheck' => $query->whereIntegerInRaw('id', $recheck),
            default => $query,
        };
    }

    /** @return list<int> */
    public function recheck(int $lab): array
    {
        $closed = Rating::query()->customers($lab)->where('follow_up_status', 'closed')->whereNotNull('complaint_id')
            ->get(['id', 'complaint_id', 'checked_complaint']);
        $checks = $this->complaints->checks($lab, $closed->pluck('complaint_id')->all());

        return $closed->filter(fn (Rating $row): bool => ! self::checked($row, $checks[$row->complaint_id] ?? null))->modelKeys();
    }

    /** @param array<string,mixed>|null $check */
    private static function checked(Rating $row, ?array $check): bool
    {
        return ! $row->complaint_id || (($check['ready'] ?? false) && $row->checked_complaint === $check['revision']);
    }

    /** @return array{ready:bool,revision:?string,outdated:bool} */
    public function dependency(Rating $record): array
    {
        $check = $record->complaint_id ? $this->complaints->checks($record->lab_id, [$record->complaint_id])[$record->complaint_id] ?? null : null;

        return [
            'ready' => ! $record->complaint_id || ($check['ready'] ?? false), 'revision' => $check['revision'] ?? null,
            'outdated' => $record->follow_up_status === 'closed' && ! self::checked($record, $check),
        ];
    }

    /** @param list<int>|null $ids
     * @return Collection<int,array<string,mixed>>
     */
    public function sources(int $lab, ?array $ids = null): Collection
    {
        $query = Rating::query()->customers($lab)->with('owner:id,name');
        if ($ids !== null) {
            $query->whereKey($ids);
        } else {
            $query->where(fn (Builder $q) => $q->whereIn('follow_up_status', Rating::PENDING)
                ->orWhere(fn (Builder $q) => $q->where('follow_up_status', 'closed')->whereNotNull('complaint_id')));
        }
        $records = $query->orderBy('due_on')->orderBy('id')->get([
            'id', 'lab_id', 'rateable_type', 'rateable_id', 'follow_up_status', 'owner_id', 'due_on', 'lowest_score',
            'score_total', 'score_count', 'workflow_revision', 'complaint_id', 'checked_complaint',
        ]);
        $checks = $this->complaints->checks($lab, $records->pluck('complaint_id')->filter()->all());

        return $records->map(function (Rating $record) use ($checks): array {
            $check = $checks[$record->complaint_id] ?? null;
            $outdated = $record->follow_up_status === 'closed' && ! self::checked($record, $check);

            return [
                'id' => $record->id, 'reference' => $record->reference(),
                'title' => self::subject($record).' · '.number_format((float) $record->average(), 2, ',', '').'/5'
                    .($record->isLow() ? ' · Mínimo '.$record->lowest_score.'/5' : ''),
                'owner' => $record->owner?->name, 'deadline' => $record->due_on?->toDateString(),
                'late' => $record->due_on?->isBefore(today()) ?? false, 'low' => $record->isLow(), 'outdated' => $outdated,
                'status' => $record->follow_up_status, 'state' => $outdated ? 'Rever encerramento' : Rating::STAGES[$record->follow_up_status],
                'ready' => in_array($record->follow_up_status, ['logged', 'closed'], true) && ! $outdated,
                'revision' => hash('sha256', $record->revision().($check['revision'] ?? '')),
                'url' => route('ratings.show', $record),
            ];
        })->reject(fn (array $row): bool => $ids === null && $row['ready'])->sortByDesc('outdated')->values();
    }

    public static function subject(Rating|RatingRequest $item): string
    {
        $subject = match ($item->rateable_type) {
            'service' => 'Serviço geral', 'sample_entry' => 'Entrada de amostra', 'proposal' => 'Proposta',
            'customer_request' => 'Pedido de serviço', 'order' => 'Encomenda', 'maintenance_task' => 'Manutenção',
            'paid_service' => 'Serviço pago', default => 'Serviço',
        };

        $invitation = $item instanceof RatingRequest ? $item : ($item->relationLoaded('invitation') ? $item->invitation : null);
        $reference = $invitation?->getAttribute($item->rateable_type.'_reference');

        return $reference ? $subject.' · '.$reference : $subject.($item->rateable_id ? ' #'.$item->rateable_id : '');
    }

    /** @return list<array<string,mixed>> */
    public function objectives(User $reader, int $lab, ?Rating $record = null): array
    {
        if (! $reader->canAny(QualityObjective::READ)) {
            return [];
        }

        return QualityObjective::query()->where('lab_id', $lab)->whereIn('source', self::INDICATORS)
            ->when($record, fn (Builder $query) => $query->where('starts_on', '<=', $record->created_at->toDateString())
                ->where(fn (Builder $q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $record->created_at->toDateString())),
                fn (Builder $query) => $query->where('status', 'active'))
            ->orderByDesc('id')->get()->map(fn (QualityObjective $item): array => [
                ...$item->only(['id', 'title', 'source', 'direction', 'target', 'unit', 'frequency']),
                'reference' => $item->reference(), 'url' => $item->url($record
                    ? collect($item->periods())->first(fn (array $period): bool => $record->created_at->copy()->startOfDay()->between($period['from'], $period['end']))['start']?->toDateString()
                    : null),
            ])->all();
    }

    public function matches(Rating $rating): Builder
    {
        return Complaint::query()->where('lab_id', $rating->lab_id)->where('from_portal', true)
            ->where('customer_id', $rating->invitation->recipient_customer_id)->where('warehouse_id', $rating->rater_id)
            ->whereIn('related_request_id', CustomerRequest::query()->contactable()->where('request_type', 'complaint')
                ->where('lab_id', $rating->lab_id)->where('customer_id', $rating->invitation->recipient_customer_id)
                ->where('warehouse_id', $rating->rater_id)->select('id'));
    }

    public function candidates(Rating $rating): Builder
    {
        return $this->matches($rating)
            ->when($rating->rateable_type === 'customer_request', fn (Builder $query) => $query
                ->where(fn (Builder $q) => $q->whereNull('subject_request_id')->orWhere('subject_request_id', $rating->rateable_id)))
            ->whereNotIn('id', Rating::withTrashed()->whereNotNull('complaint_id')->select('complaint_id'));
    }

    /** @return array<string,mixed>|null */
    public function complaint(Rating $rating, bool $public): ?array
    {
        if (! $rating->invitation || ! $rating->complaint_id || ! ($case = $this->matches($rating)->find($rating->complaint_id))) {
            return null;
        }

        return [
            'reference' => $case->reference(), 'title' => $case->title, 'status' => $case->status,
            'url' => $public ? route('portal.requests.conversation', $case->related_request_id) : route('complaints.show', $case),
            ...($public ? [] : ['stage' => ComplaintQuery::stage($case)]),
        ];
    }

    /** @return list<array{title:string,reference:string,url:string}> */
    private function openComplaintsForService(Rating $record): array
    {
        if ($record->rateable_type !== 'customer_request' || $record->complaint_id) {
            return [];
        }

        return $this->matches($record)->where('subject_request_id', $record->rateable_id)
            ->where('status', '!=', 'closed')->latest('id')->limit(3)
            ->get(['id', 'title', 'reference', 'related_request_id'])->map(fn (Complaint $case): array => [
                'title' => $case->title, 'reference' => $case->reference(),
                'url' => route('portal.requests.conversation', $case->related_request_id),
            ])->all();
    }

    /** @return array<string,mixed>|null */
    public function forComplaint(Complaint $case, bool $public): ?array
    {
        $row = Rating::query()->customers($case->lab_id)->where('complaint_id', $case->id)->where('rater_id', $case->warehouse_id)
            ->whereHas('invitation', fn (Builder $q) => $q->where('recipient_customer_id', $case->customer_id))->first();

        if ($public && $row && ! $this->access->contact($row)) {
            return null;
        }

        return $row ? [
            'reference' => $row->reference(), 'average' => $row->average(),
            'url' => route($public ? 'portal.ratings.show' : 'ratings.show', $row),
        ] : null;
    }

    /** @return array<string,mixed> */
    public function publicCard(Rating $record, bool $detail = false): array
    {
        $stage = $record->publicStatus();
        if ($stage === 'closed' && $record->complaint_id && $record->complaint?->status !== 'closed') {
            $stage = 'escalated';
        }

        return [
            'id' => $record->id, 'reference' => $record->reference(), 'laboratory' => $record->lab->name,
            'subject' => self::subject($record), 'created_at' => $record->created_at, 'average' => $record->average(),
            'status' => $stage, 'reply_requested' => $record->reply_requested,
            'url' => route('portal.ratings.show', $record),
            ...($detail ? [
                'revision' => $record->revision(true), 'criteria' => $record->breakdown(), 'review' => $record->review,
                'events' => collect($record->follow_up_events)->where('shared', true)->map(fn (array $event): array => [
                    ...Arr::only($event, ['operation', 'at', 'customer']), 'message' => $event['message'] ?? null,
                ])->values(),
                'linked' => (bool) $record->complaint_id, 'complaint' => $this->complaint($record, true),
                'existing_complaints' => $this->openComplaintsForService($record),
                'follow_up_on' => $stage === 'waiting' ? $record->due_on?->toDateString() : null,
                'request_url' => $record->rateable_type === 'customer_request' ? route('portal.requests.conversation', $record->rateable_id) : null,
            ] : []),
        ];
    }

    /** @return array<string,mixed>|null */
    public function conversation(CustomerRequest $ticket, bool $portal, ?User $reader): ?array
    {
        if ($ticket->portal_status !== 'completed' || $ticket->isComplaint() || (! $portal && ! $reader?->can('view_ratings'))) {
            return null;
        }
        $query = RatingRequest::query()->where('lab_id', $ticket->lab_id)->where('channel', 'portal')
            ->where('rateable_type', 'customer_request')->where('rateable_id', $ticket->id)
            ->where('rater_type', (new Warehouse)->getMorphClass())->where('rater_id', $ticket->warehouse_id)
            ->where('recipient_customer_id', $ticket->customer_id);
        $response = $query->clone()->where('status', 'completed')->first()?->response;
        if ($response) {
            return ['state' => 'completed', 'url' => route($portal ? 'portal.ratings.show' : 'ratings.show', $response)];
        }
        $invitation = $query->where('status', 'pending')->where('expires_at', '>', now())->first();
        if ($invitation) {
            return ['state' => 'pending', 'url' => $portal ? route('portal.rating.create', $invitation->invitation) : route('ratings.index', ['tab' => 'invitations'])];
        }

        return ! $portal && $reader->can('add_ratings') ? ['state' => 'invite'] : null;
    }
}
