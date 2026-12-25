<?php

namespace App\Services;

use App\Actions\ConsumeInventoryReagent;
use App\Models\ReagentConsumption;
use App\Models\User;
use App\Models\VAPSampleEntry;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ReagentQualityControl
{
    public function __construct(
        private readonly LaboratoryWorkflowMutationAccess $access,
        private readonly ReagentRegister $register,
    ) {}

    public static function canRecord(User $actor): bool
    {
        return ! session()->has('impersonate') && ReagentRegister::readable($actor)
            && $actor->can('view_samples') && $actor->can('edit_samples') && $actor->can('add_reagent_consumption');
    }

    /** Load the review revision only for the chosen record.
     * @return list<array<string,mixed>> */
    public function choices(int $lab, string $search, ?int $entry): array
    {
        $records = VAPSampleEntry::where('lab_id', $lab)->internalRawMaterialQualityControl()
            ->where(fn (EloquentBuilder $q) => $q->whereNull('status')->orWhere('status', '!=', 'CANCELADO'))
            ->where(fn (EloquentBuilder $q) => $q->whereNull('retention_status')->orWhere('retention_status', '!=', 'discarded'));
        if ($entry) {
            $chosen = $records->findOrFail($entry);
            $gate = app(InternalQualityControlReview::class)->inspect($chosen)['gate'];
            $uses = ReagentConsumption::forLaboratory($lab)->where('sample_entry_id', $entry)->unreversed()
                ->get(['batch_id', 'date', 'quantity_used'])
                ->map(fn (ReagentConsumption $use): array => [
                    'batch' => $use->batch_id, 'date' => $use->date->toDateString(), 'quantity' => $use->quantity_used,
                ]);

            return [[
                ...$chosen->only('id', 'name', 'code'), 'received' => $chosen->received_at?->toDateString(),
                'revision' => $gate['revision'], 'decided' => filled($gate['current_decision']), 'uses' => $uses->all(),
            ]];
        }

        $pattern = '%'.addcslashes(trim($search), '%_\\').'%';

        return $records->when(trim($search) !== '', fn (EloquentBuilder $q) => $q->where(fn (EloquentBuilder $match) => $match
            ->whereLike('code', $pattern)->orWhereLike('name', $pattern)->orWhereLike('client_submitted_info->lot', $pattern)
            ->orWhereLike('client_submitted_info->batch', $pattern)))
            ->orderByDesc('received_at')->orderByDesc('id')->limit(30)->get(['id', 'code', 'name', 'received_at'])
            ->map(fn (VAPSampleEntry $row): array => [...$row->only('id', 'name', 'code'), 'received' => $row->received_at?->toDateString()])
            ->all();
    }

    /** @param array<string,mixed> $values */
    public function record(int $lab, int $user, int $id, array $values): void
    {
        DB::transaction(function () use ($lab, $user, $id, $values): void {
            $actor = $this->access->operator($user, $lab, 'edit_samples');
            abort_unless(self::canRecord($actor), 403);
            $entry = $this->entry($lab, $id);
            $gate = app(InternalQualityControlReview::class)->inspect($entry)['gate'];
            if (! hash_equals($gate['revision'], $values['revision'])) {
                throw ValidationException::withMessages(['revision' => 'A ficha de CQ mudou. Reveja os consumos registados antes de continuar.']);
            }
            if ($entry->received_at && $entry->received_at->toDateString() > $values['used_on']) {
                throw ValidationException::withMessages(['used_on' => 'A data não pode preceder a recepção da amostra de CQ.']);
            }
            $lot = $this->register->sources($lab, $actor, true)->lockForUpdate()->find($values['batch_id']);
            if (! $lot || ($problem = ReagentRegister::unavailable($lot, $values['used_on']))) {
                throw ValidationException::withMessages(['batch_id' => $lot ? $problem : 'Escolha um lote de reagente ou de material de referência deste laboratório.']);
            }
            app(ConsumeInventoryReagent::class)->execute($lab, $actor, $lot->inventory->item, [
                'warehouse_id' => $lot->inventory->warehouse_id, 'batch_id' => $lot->id, 'date' => $values['used_on'],
                'material_certificate_id' => $values['material_certificate_id'] ?? null,
                'quantity_used' => $values['quantity'], 'equipment_id' => $values['equipment_id'] ?? null,
                'used_by' => $actor->name, 'usage_type' => 'internal_qc', 'remarks' => $values['purpose'],
            ], $entry);
            self::recheck($lab, [$id]);
            abort_unless(self::canRecord($this->access->operator($user, $lab, 'edit_samples')), 403);
        });
    }

    private function entry(int $lab, int $id): VAPSampleEntry
    {
        $entry = VAPSampleEntry::where('lab_id', $lab)->internalRawMaterialQualityControl()->lockForUpdate()->findOrFail($id);
        if ($entry->status === 'CANCELADO' || $entry->retention_status === 'discarded') {
            throw ValidationException::withMessages(['revision' => 'A amostra está inactiva. A ficha de CQ já não admite alterações.']);
        }

        return $entry;
    }

    public function reversing(int $lab, int $user, int $entry): void
    {
        $actor = $this->access->operator($user, $lab, 'edit_samples');
        abort_unless(ReagentRegister::readable($actor) && $actor->can('view_samples'), 403);
        $this->entry($lab, $entry);
        self::recheck($lab, [$entry]);
    }

    /** @param list<int> $roots */
    public static function markBatches(int $lab, array $roots, ?string $after = null): void
    {
        $entries = ReagentTraceability::uses($lab, $roots)->when($after, fn ($uses) => $uses->where('date', '>', $after))
            ->whereNotNull('sample_entry_id')->distinct()->pluck('sample_entry_id');
        self::recheck($lab, $entries->all());
    }

    /** @param list<int> $entries */
    private static function recheck(int $lab, array $entries): void
    {
        if ($entries) {
            VAPSampleEntry::where('lab_id', $lab)->internalRawMaterialQualityControl()->whereKey($entries)
                ->whereNull('qc_recheck_required_at')->whereIn('client_submitted_info->qc_release->decision', ['released', 'trend_recorded'])
                ->toBase()->update(['qc_recheck_required_at' => now()]);
        }
    }

    private static function pending(): Builder
    {
        return DB::table('reagent_consumption as rc')
            ->join('i_inventory_batches as b', fn (JoinClause $join) => $join->on('b.id', 'rc.batch_id')->on('b.lab_id', 'rc.lab_id'))
            ->whereNotNull('rc.sample_entry_id')
            ->whereNotExists(fn (Builder $q) => $q->from('reagent_consumption_reversals as rr')->whereColumn('rr.consumption_id', 'rc.id'))
            ->whereExists(ReagentTraceability::pendingOrigins(includeCurrent: true));
    }

    public static function pendingForQueue(): Builder
    {
        return self::pending()->whereColumn('rc.sample_entry_id', 'sample_entries.id')->whereColumn('rc.lab_id', 'sample_entries.lab_id');
    }

    /** @return Collection<int,array<string,mixed>> */
    public static function forEntry(VAPSampleEntry $entry): Collection
    {
        $uses = ReagentConsumption::forLaboratory($entry->lab_id)->where('sample_entry_id', $entry->id)->orderBy('id')
            ->with(['batch', 'materialCertificate:id,lab_id,number,producer,version,decision,kind', 'reversal', 'item' => fn ($q) => $q->withTrashed()->with(['unit' => fn ($unit) => $unit->withTrashed()])])->get();
        if ($uses->isEmpty()) {
            return collect();
        }
        $pending = self::pending()->where('rc.sample_entry_id', $entry->id)->where('rc.lab_id', $entry->lab_id)->pluck('rc.id');

        return $uses->map(function (ReagentConsumption $use) use ($pending): array {
            $events = collect($use->batch->quality_log)->slice($use->batch_event_count)->whereIn('action', ['report', 'reopened', 'impact', 'hold', 'release', 'material_withdrawn']);
            $reversed = (bool) $use->reversal;
            $impact = ! $reversed && ($events->contains(fn (array $row): bool => $row['action'] !== 'release')
                || ($use->batch->opened_on && $use->batch->expiry_date->lt($use->date)));

            return [
                'id' => $use->id, 'batch' => $use->batch_id, 'number' => $use->batch->batch_number,
                'certificate' => $use->materialCertificate ? [...$use->materialCertificate->identity($use->batch_id), 'withdrawn' => $use->materialCertificate->decision === 'withdrawn'] : null,
                'expiry' => $use->expiry_at_use, 'date' => $use->date->toDateString(), 'name' => $use->reagent_name, 'quantity' => $use->quantity_used,
                'unit' => $use->item?->unit?->code, 'operator' => $use->used_by, 'purpose' => $use->remarks,
                'reversed' => $reversed, 'pending' => $pending->contains($use->id), 'impact' => $impact,
                'signature' => [$use->id, $use->batch_id, $use->equipment_id, $use->quantity_used, $use->date->toDateString(),
                    $use->remarks, $use->expiry_at_use, $use->reversal?->id, $pending->contains($use->id), $impact, $reversed ? 0 : $events->count(),
                    ...($use->material_certificate_id ? [$use->material_certificate_id, $reversed ? null : $use->materialCertificate->decision] : [])],
            ];
        });
    }

    /** @param Collection<int,array<string,mixed>> $uses
     * @return array<string,mixed> */
    public static function panel(VAPSampleEntry $entry, User $viewer, Collection $uses, bool $active): array
    {
        $allowed = $active && self::canRecord($viewer);

        return [
            'can_record' => $allowed, 'lab' => $entry->lab_id, 'today' => today()->toDateString(),
            'received' => $entry->received_at?->toDateString(),
            'equipment' => $allowed ? InventoryUsage::equipment($entry->lab_id, $viewer) : [],
            'pendingSources' => ReagentTraceability::pendingSources($entry->lab_id, $uses->where('pending', true)->pluck('batch')->unique()->values()->all(), $viewer),
            'uses' => $uses->map(fn (array $row): array => collect($row)->except('signature')->all())->all(),
        ];
    }
}
