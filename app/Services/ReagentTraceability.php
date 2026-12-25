<?php

namespace App\Services;

use App\Models\CalibrationStandardCertificate;
use App\Models\CalibrationTraceIssue;
use App\Models\InventoryBatch;
use App\Models\ReagentConsumption;
use App\Models\User;
use App\Models\VAPSampleEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ReagentTraceability
{
    /** @param list<int> $roots
     * @return Builder<ReagentConsumption> */
    public static function uses(int $lab, array $roots): Builder
    {
        $parts = InventoryBatch::where('lab_id', $lab)
            ->where(fn (Builder $q) => $q->whereKey($roots)->orWhereIn('root_batch_id', $roots));

        return ReagentConsumption::forLaboratory($lab)->unreversed()->whereIn('batch_id', $parts->select('id'));
    }

    /**
     * Follow input movements through transfers and subsequent preparations.
     * Each original lot is visited once, even if several portions were used.
     *
     * @param  list<int>  $roots
     * @return list<int>
     */
    public static function affected(int $lab, array $roots): array
    {
        $seen = array_fill_keys($roots, true);
        $next = $roots;
        while ($next) {
            $outputs = self::uses($lab, $next)->whereNotNull('preparation_batch_id')
                ->distinct()->orderBy('preparation_batch_id')->pluck('preparation_batch_id')->all();
            $next = array_values(array_diff($outputs, array_keys($seen)));
            $seen += array_fill_keys($next, true);
        }

        return array_keys($seen);
    }

    /** @param list<int> $roots
     * @return Collection<int,array<string,mixed>> */
    public static function cards(int $lab, array $roots): Collection
    {
        if (! $roots) {
            return collect();
        }

        return InventoryBatch::where('lab_id', $lab)->whereKey($roots)->whereNotNull('preparation_request_id')
            ->orderByDesc('id')->get()->map(fn (InventoryBatch $lot): array => [
                'id' => $lot->id, 'name' => $lot->preparation['item'], 'code' => $lot->batch_number,
                'used_on' => $lot->received_date->toDateString(), 'purpose' => $lot->preparation['reference'],
                'url' => route('vap-inventory.lots.show', $lot->id),
            ]);
    }

    /** @param list<int> $ids
     * @return Collection<int,array<string,mixed>> */
    public static function referenceUses(int $lab, array $ids, User $actor): Collection
    {
        if (! $ids || ! ReagentRegister::readable($actor)) {
            return collect();
        }
        $uses = DB::table('calibration_trace_uses')->where('lab_id', $lab)->whereIn('reference_id', $ids)
            ->whereNotNull('batch_id')->get(['reference_id', 'batch_id']);
        $cards = self::cards($lab, $uses->pluck('batch_id')->all())->keyBy('id');

        return $uses->filter(fn (object $row): bool => $cards->has($row->batch_id))
            ->map(fn (object $row): array => [...$cards[$row->batch_id], 'reference_id' => $row->reference_id])->values();
    }

    /** @return Collection<int,array<string,mixed>> */
    public static function certificates(InventoryBatch $root): Collection
    {
        $records = collect($root->preparation['certificates'] ?? []);
        if ($records->isEmpty()) {
            return collect();
        }
        $blocked = CalibrationTraceability::blocked($root->lab_id);
        $versions = CalibrationStandardCertificate::whereHas('standard', fn (Builder $q) => $q->where('lab_id', $root->lab_id))
            ->whereKey($records->pluck('id'))->get()->keyBy('id');

        return $records->filter(fn (array $ref): bool => $versions->has($ref['id']))->map(fn (array $ref): array => [
            'id' => $ref['id'], 'code' => $ref['code'], 'number' => $ref['number'],
            'url' => CalibrationTraceUsage::url($versions[$ref['id']]), 'blocked' => in_array($ref['id'], $blocked, true),
            'chain' => collect($ref['chain'])->pluck('number')->filter(fn (?string $value): bool => filled($value) && $value !== $ref['number'])->values()->all(),
        ])->values();
    }

    /** @param list<int> $roots */
    public static function quarantine(int $lab, array $roots, ?User $actor, string $reason): void
    {
        if (! $roots) {
            return;
        }
        $parts = InventoryBatch::where('lab_id', $lab)
            ->where(fn (Builder $q) => $q->whereKey($roots)->orWhereIn('root_batch_id', $roots))
            ->where('release_state', '!=', 'withdrawn')->orderBy('id')->lockForUpdate()->get();
        foreach ($parts as $part) {
            $part->release_state = 'held';
            $part->recordDecision($actor, 'impact', $reason);
            abort_unless($part->save(), 409);
        }
        ReagentQualityControl::markBatches($lab, $roots);
    }

    public static function flagSource(InventoryBatch $batch, ?User $actor, ?string $after = null): void
    {
        $root = $batch->originId();
        $lab = $batch->lab_id;
        ReagentQualityControl::markBatches($lab, [$root], $after);
        $direct = self::uses($lab, [$root])->whereNotNull('preparation_batch_id')
            ->when($after, fn (Builder $q) => $q->where('date', '>', $after))->distinct()->pluck('preparation_batch_id');
        $related = self::affected($lab, $direct->all());
        self::quarantine($lab, $related, $actor, 'Rever a preparação por alteração do lote de origem #'.$root.'.');
    }

    /**
     * A use records a calendar date, so include the full day of the next accepted calibration.
     *
     * @param  array<string,?string>  $windows
     * @return array{reagents:list<int>,lots:list<int>}
     */
    public static function equipmentExposure(int $lab, int $equipment, array $windows): array
    {
        $uses = ReagentConsumption::forLaboratory($lab)->unreversed()->where('equipment_id', $equipment)
            ->where(fn (Builder $q) => $q->whereNotNull('preparation_batch_id')->orWhereNotNull('sample_entry_id'))
            ->where(function (Builder $query) use ($windows): void {
                foreach ($windows as $start => $end) {
                    $query->orWhere(fn (Builder $period) => $period->where('date', '>=', $start)
                        ->when($end, fn (Builder $q, string $next) => $q->where('date', '<=', $next)));
                }
            })->get(['preparation_batch_id', 'sample_entry_id']);
        $roots = self::affected($lab, $uses->pluck('preparation_batch_id')->filter()->unique()->values()->all());
        $entries = $uses->pluck('sample_entry_id')->filter();
        if ($roots) {
            $entries = $entries->merge(self::uses($lab, $roots)->whereNotNull('sample_entry_id')->pluck('sample_entry_id'));
        }

        return [
            'reagents' => $roots,
            'lots' => $entries->isEmpty() ? [] : VAPSampleEntry::where('lab_id', $lab)->internalRawMaterialQualityControl()
                ->whereKey($entries->unique()->values())->pluck('id')->all(),
        ];
    }

    public static function flagIssue(CalibrationTraceIssue $issue, User $actor): void
    {
        $roots = [...($issue->affected['reagents'] ?? []), ...($issue->affected['materials'] ?? [])];
        if ($roots) {
            self::quarantine($issue->lab_id, self::affected($issue->lab_id, $roots), $actor, 'Rever a rastreabilidade do lote · '.$issue->reference());
        }
    }

    /** @return Builder<CalibrationTraceIssue> */
    private static function investigations(InventoryBatch $root): Builder
    {
        return CalibrationTraceIssue::where('lab_id', $root->lab_id)->whereJsonContains($root->is_reference_material ? 'affected->materials' : 'affected->reagents', $root->id);
    }

    /** @return Collection<int,array<string,mixed>> */
    public static function incidents(InventoryBatch $root): Collection
    {
        return self::investigations($root)->with('certificate.standard')->latest('id')->get()
            ->filter(fn (CalibrationTraceIssue $issue): bool => $issue->certificate?->standard?->lab_id === $root->lab_id)
            ->map(fn (CalibrationTraceIssue $issue): array => [
                'id' => $issue->id, 'reference' => $issue->reference(), 'number' => $issue->certificate->number,
                'status' => $issue->verified_at && $issue->disposition === 'withdraw' ? 'Certificado retirado' : CalibrationTraceIssue::STATES[$issue->state],
                'url' => CalibrationTraceUsage::url($issue->certificate),
            ])->values();
    }

    /**
     * Correlated with the batch aliased as b. An empty intermediate lot can still
     * lead to a live quarantine or an open investigation further up the chain.
     * UNION also visits a shared source just once.
     */
    public static function pendingOrigins(bool $includeCurrent): QueryBuilder
    {
        return DB::query()->fromRaw('(
            WITH RECURSIVE lineage(id) AS (
                SELECT COALESCE(b.root_batch_id, b.id)
                UNION
                SELECT COALESCE(source.root_batch_id, source.id)
                FROM lineage
                JOIN reagent_consumption input ON input.preparation_batch_id = lineage.id AND input.lab_id = b.lab_id
                JOIN i_inventory_batches source ON source.id = input.batch_id AND source.lab_id = input.lab_id
                WHERE NOT EXISTS (SELECT 1 FROM reagent_consumption_reversals r WHERE r.consumption_id = input.id)
            )
            SELECT id FROM lineage
        ) AS origin')->select('origin.id')
            ->unless($includeCurrent, fn (QueryBuilder $query) => $query->whereRaw('origin.id <> COALESCE(b.root_batch_id, b.id)'))
            ->where(fn (QueryBuilder $pending) => $pending
                ->whereExists(fn (QueryBuilder $parts) => $parts->from('i_inventory_batches as part')
                    ->whereColumn('part.lab_id', 'b.lab_id')->where('part.release_state', 'held')
                    ->where(fn (QueryBuilder $family) => $family->whereColumn('part.id', 'origin.id')->orWhereColumn('part.root_batch_id', 'origin.id'))
                    ->where(fn (QueryBuilder $stock) => $stock->where('part.qty_remaining', '>', 0)
                        ->orWhereExists(fn (QueryBuilder $transit) => $transit->from('i_transfers as t')
                            ->whereColumn('t.lab_id', 'part.lab_id')->whereColumn('t.batch_id', 'part.id')
                            ->whereNull('t.received_date')->whereNull('t.deleted_at'))))
                ->orWhereExists(fn (QueryBuilder $cases) => $cases->from('inventory_batch_cases as link')
                    ->join('v_non_conformities as nc', 'nc.id', '=', 'link.non_conformity_id')
                    ->whereColumn('link.lab_id', 'b.lab_id')->whereColumn('nc.lab_id', 'link.lab_id')
                    ->whereColumn('link.batch_id', 'origin.id')->where('nc.status', '!=', 'closed')));
    }

    /** @param list<int> $batches
     * @return list<array{id:int,number:string,item:string}> */
    public static function pendingSources(int $lab, array $batches, User $viewer): array
    {
        if (! $batches || ! ReagentRegister::readable($viewer)) {
            return [];
        }

        $ids = DB::table('i_inventory_batches as b')->where('b.lab_id', $lab)->whereIn('b.id', $batches)
            ->joinLateral(self::pendingOrigins(includeCurrent: false), 'pending')->select('pending.id');

        return app(InventoryLotRegister::class)->visible($lab, $viewer)
            ->whereIn('i_inventory_batches.id', $ids)
            ->join('inventory as position', 'position.id', '=', 'i_inventory_batches.inventory_id')
            ->join('i_items as product', 'product.id', '=', 'position.item_id')
            ->where('position.lab_id', $lab)->where('product.lab_id', $lab)->orderBy('i_inventory_batches.id')
            ->toBase()->get(['i_inventory_batches.id', 'batch_number as number', 'product.name as item'])
            ->map(fn (object $source): array => (array) $source)->all();
    }

    public static function releaseBlock(InventoryBatch $root, User $actor): ?string
    {
        if (! $root->preparation || ! in_array($root->release_state, ['held', 'withdrawn'], true)) {
            return null;
        }
        $lab = $root->lab_id;
        if (DB::table('i_inventory_batches as b')->where('b.lab_id', $lab)->where('b.id', $root->id)
            ->whereExists(self::pendingOrigins(includeCurrent: false))->exists()) {
            return 'Conclua a avaliação dos lotes de origem antes de libertar a preparação.';
        }
        if (self::investigations($root)->whereNotNull('verified_at')->where('disposition', 'withdraw')->exists()) {
            return 'Uma referência de calibração que afecta esta preparação foi retirada. O lote não pode ser libertado.';
        }
        if (self::investigations($root)->where(fn (Builder $q) => $q->whereNull('verified_at')
            ->orWhere(fn (Builder $case) => $case->whereNotNull('non_conformity_id')->whereDoesntHave('nonConformity',
                fn (Builder $nc) => $nc->whereNotNull('verified_at'))))->exists()) {
            return 'Conclua a investigação de rastreabilidade e a verificação de eficácia antes de libertar o lote.';
        }
        $certificates = array_column($root->preparation['certificates'], 'id');
        if ($certificates && array_intersect($certificates, CalibrationTraceability::blocked($lab))) {
            return 'A cadeia de referência está suspensa ou foi retirada. Mantenha o lote em quarentena.';
        }
        if ($root->prepared_by_id === $actor->id && app(LaboratoryWorkflowOwnership::class)->eligibleUsers($lab)->whereKeyNot($actor->id)
            ->with(['roles', 'permissions'])->get()->contains(fn (User $other): bool => ReagentRegister::readable($other) && $other->can('edit_inventory'))) {
            return 'A libertação deste lote requer a revisão de outro responsável pelo inventário.';
        }

        return null;
    }
}
