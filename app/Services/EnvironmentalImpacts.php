<?php

namespace App\Services;

use App\Models\EnvironmentalDeviation;
use App\Models\User;
use App\Models\VAPNonConformity;
use App\Models\VAPSampleEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class EnvironmentalImpacts
{
    /** @return Builder<VAPSampleEntry> */
    public function lots(int $lab): Builder
    {
        return VAPSampleEntry::query()->where('lab_id', $lab)->internalRawMaterialQualityControl()
            ->where('status', '!=', 'CANCELADO')
            ->where(fn (Builder $q) => $q->whereNull('retention_status')->orWhere('retention_status', '!=', 'discarded'));
    }

    /** @return list<array<string,mixed>> */
    public function choices(User $actor, int $lab, string $kind, ?string $search): array
    {
        $term = '%'.addcslashes(trim((string) $search), '\\%_').'%';
        if ($kind === 'case') {
            abort_unless($actor->can('view_occurrences') && $actor->can('edit_occurrences'), 403);

            return VAPNonConformity::where('lab_id', $lab)->open()->whereNull('verified_at')
                ->whereAny(['nc_number', 'title'], 'ilike', $term)->latest('reported_at')->latest('id')->limit(30)
                ->get(['id', 'nc_number', 'title', 'workflow_revision'])->map(fn (VAPNonConformity $case): array => [
                    'id' => $case->id, 'label' => $case->nc_number.' · '.$case->title, 'revision' => $case->workflow_revision,
                ])->all();
        }
        $this->authorizeLots($actor);

        return $this->lots($lab)->whereAny(['name', 'code', 'client_submitted_info->lot'], 'ilike', $term)
            ->orderByRaw('received_at desc nulls last')->latest('id')->limit(30)
            ->get(['id', 'code', 'name', 'received_at', 'client_submitted_info->lot as lot'])->map(fn (VAPSampleEntry $entry): array => [
                'id' => $entry->id, 'label' => $entry->code.' · '.$entry->name.(filled($entry->lot) ? ' · Lote '.$entry->lot : ''),
                'received_at' => $entry->received_at?->format('d/m/Y H:i'),
            ])->all();
    }

    public function authorizeLots(User $actor): void
    {
        abort_unless($actor->can('view_samples') && $actor->can('edit_samples'), 403);
    }

    /** @param list<int|string> $ids */
    public function flag(EnvironmentalDeviation $deviation, User $actor, array $ids, string $reason): void
    {
        $this->authorizeLots($actor);
        $lots = $this->lots($deviation->lab_id)->whereKey($ids)->orderBy('id')->lockForUpdate()->get(['id']);
        if ($lots->count() !== count($ids)) {
            throw ValidationException::withMessages(['lot_ids' => 'Escolha apenas lotes activos do CQ interno deste laboratório.']);
        }
        if (DB::table('environmental_impacts')->where('deviation_id', $deviation->id)
            ->whereNull('excluded_at')->whereIn('sample_entry_id', $ids)->exists()) {
            throw ValidationException::withMessages(['lot_ids' => 'Um dos lotes já está sinalizado neste desvio.']);
        }

        DB::table('environmental_impacts')->insert($lots->map(fn (VAPSampleEntry $entry): array => [
            'lab_id' => $deviation->lab_id, 'deviation_id' => $deviation->id, 'sample_entry_id' => $entry->id,
            'created_by_id' => $actor->id, 'reason' => $reason, 'created_at' => now(), 'updated_at' => now(),
        ])->all());
        self::markForReview($deviation->lab_id, $lots->modelKeys());
    }

    public function exclude(EnvironmentalDeviation $deviation, User $actor, int $impact, string $reason): void
    {
        $this->authorizeLots($actor);
        $link = DB::table('environmental_impacts')->where('lab_id', $deviation->lab_id)
            ->where('deviation_id', $deviation->id)->whereNull('excluded_at')->lockForUpdate()->find($impact);
        if (! $link) {
            throw ValidationException::withMessages(['impact_id' => 'Esta sinalização já não está activa.']);
        }
        VAPSampleEntry::query()->where('lab_id', $deviation->lab_id)->internalRawMaterialQualityControl()
            ->lockForUpdate()->findOrFail($link->sample_entry_id);
        DB::table('environmental_impacts')->where('id', $link->id)->update([
            'excluded_at' => now(), 'excluded_by_id' => $actor->id, 'exclusion' => $reason, 'updated_at' => now(),
        ]);
    }

    /** @param list<int> $ids */
    public static function markForReview(int $lab, array $ids): void
    {
        if ($ids) {
            VAPSampleEntry::where('lab_id', $lab)->internalRawMaterialQualityControl()->whereKey($ids)
                ->whereNull('qc_recheck_required_at')->whereIn('client_submitted_info->qc_release->decision', ['released', 'trend_recorded'])
                ->toBase()->update(['qc_recheck_required_at' => now()]);
        }
    }

    private static function linkedDeviations(): Query
    {
        return DB::table('environmental_impacts as i')
            ->join('environmental_deviations as d', fn (JoinClause $join) => $join->on('d.id', 'i.deviation_id')->on('d.lab_id', 'i.lab_id'))
            ->join('environmental_conditions as c', fn (JoinClause $join) => $join->on('c.id', 'd.condition_id')->on('c.lab_id', 'i.lab_id'))
            ->leftJoin('v_non_conformities as nc', fn (JoinClause $join) => $join->on('nc.id', 'd.non_conformity_id')->on('nc.lab_id', 'i.lab_id'));
    }

    /** Correlated to sample_entries so a lot only appears once even with several incidents. */
    public static function pendingForQueue(): Query
    {
        return self::linkedDeviations()->whereColumn('i.lab_id', 'sample_entries.lab_id')
            ->whereColumn('i.sample_entry_id', 'sample_entries.id')->whereNull('i.excluded_at')
            ->where(fn (Query $q) => $q->whereNull('d.verified_at')
                ->orWhere(fn (Query $case) => $case->whereNotNull('d.non_conformity_id')->whereNull('nc.verified_at')));
    }

    /** @return Collection<int,object> */
    public static function forLot(VAPSampleEntry $lot): Collection
    {
        return self::linkedDeviations()->where('i.lab_id', $lot->lab_id)->where('i.sample_entry_id', $lot->id)->orderBy('i.id')
            ->selectRaw('jsonb_array_length(d.events) as event_count')
            ->addSelect(['i.id', 'i.excluded_at', 'i.deviation_id', 'd.condition_id', 'd.state', 'd.verified_at', 'd.non_conformity_id',
                'nc.verified_at as case_verified_at', 'c.area', 'c.location', 'c.recorded_at'])->get();
    }

    public static function pending(object $link): bool
    {
        return ! $link->excluded_at && (! $link->verified_at || ($link->non_conformity_id && ! $link->case_verified_at));
    }

    /** @param Collection<int,object> $links
     * @return list<array<string,mixed>> */
    public static function reviewLinks(Collection $links): array
    {
        return $links->map(fn (object $link): array => [
            'id' => $link->id, 'reference' => 'AMB-'.$link->condition_id, 'area' => $link->area, 'location' => $link->location, 'at' => $link->recorded_at,
            'pending' => self::pending($link),
            'label' => match (true) {
                (bool) $link->excluded_at => 'Impacto excluído',
                $link->verified_at && self::pending($link) => 'Eficácia por confirmar',
                default => EnvironmentalDeviation::STATES[$link->state],
            },
            'url' => route('environmental-conditions.deviations.show', $link->condition_id),
        ])->all();
    }

    /** @return list<array<string,mixed>> */
    public function linkedLots(EnvironmentalDeviation $deviation): array
    {
        $links = DB::table('environmental_impacts')->where('lab_id', $deviation->lab_id)
            ->where('deviation_id', $deviation->id)->latest('id')->get();
        $lots = VAPSampleEntry::withTrashed()->where('lab_id', $deviation->lab_id)->internalRawMaterialQualityControl()
            ->whereKey($links->pluck('sample_entry_id'))->get(['id', 'name', 'code', 'received_at', 'client_submitted_info', 'qc_recheck_required_at', 'deleted_at'])->keyBy('id');

        return $links->map(function (object $link) use ($lots): ?array {
            $entry = $lots->get($link->sample_entry_id);

            return $entry ? [
                'id' => $link->id, 'lot_id' => $entry->id, 'code' => $entry->code, 'name' => $entry->name,
                'lot' => data_get($entry->client_submitted_info, 'lot'), 'decision' => $entry->qualityControlDecision() ?? 'pending',
                'received_at' => $entry->received_at, 'reason' => $link->reason, 'exclusion' => $link->exclusion, 'excluded_at' => $link->excluded_at,
                'archived' => $entry->trashed(),
                'url' => $entry->trashed() ? null : route('vap_samples.internal_qc', ['stage' => 'all', 'sample' => $entry->id]),
            ] : null;
        })->filter()->values()->all();
    }

    public static function flagAgain(int $lab, ?int $deviation = null, ?int $case = null): void
    {
        if (! $deviation && ! $case) {
            return;
        }
        $sources = EnvironmentalDeviation::where('lab_id', $lab)->when($deviation, fn (Builder $q) => $q->whereKey($deviation))
            ->when($case, fn (Builder $q) => $q->where('non_conformity_id', $case));
        $ids = DB::table('environmental_impacts')->where('lab_id', $lab)->whereNull('excluded_at')
            ->whereIn('deviation_id', $sources->select('id'))->pluck('sample_entry_id')->all();
        self::markForReview($lab, $ids);
    }

    public static function hasCase(int $lab, int $id, bool $pendingOnly = false): bool
    {
        return EnvironmentalDeviation::where('lab_id', $lab)->where('non_conformity_id', $id)
            ->when($pendingOnly, fn (Builder $q) => $q->whereNull('verified_at'))->exists();
    }

    public static function ensureRecovered(int $lab, int $id): void
    {
        if (self::hasCase($lab, $id, true)) {
            throw ValidationException::withMessages(['transition' => 'Confirme a recuperação dos pontos ambientais antes de verificar a eficácia.']);
        }
    }

    /** @return array{blocked:bool,readings:list<array<string,mixed>>}|null */
    public function forCase(User $actor, VAPNonConformity $case): ?array
    {
        $deviations = EnvironmentalDeviation::where('lab_id', $case->lab_id)->where('non_conformity_id', $case->id)
            ->with('condition')->latest('id')->get();
        if ($deviations->isEmpty()) {
            return null;
        }

        return [
            'blocked' => $deviations->whereNull('verified_at')->isNotEmpty(),
            'readings' => $actor->can('view_temperatures') ? $deviations->map(function (EnvironmentalDeviation $deviation): ?array {
                $reading = $deviation->condition;

                return $reading && $reading->lab_id === $deviation->lab_id ? [
                    'id' => $reading->id, 'reference' => $deviation->reference(), 'area' => $reading->area, 'location' => $reading->location, 'at' => $reading->recorded_at,
                    'pending' => ! $deviation->verified_at, 'label' => EnvironmentalDeviation::STATES[$deviation->state],
                    'url' => route('environmental-conditions.deviations.show', $reading),
                ] : null;
            })->filter()->values()->all() : [],
        ];
    }
}
