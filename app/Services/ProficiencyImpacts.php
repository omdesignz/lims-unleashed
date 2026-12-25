<?php

namespace App\Services;

use App\Models\ProficiencyFinding;
use App\Models\User;
use App\Models\VAPNonConformity;
use App\Models\VAPSampleEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Internal quality control lots that a proficiency result puts in question. */
final class ProficiencyImpacts
{
    public function __construct(private readonly EnvironmentalImpacts $lots) {}

    /** @param list<int|string> $ids */
    public function flag(ProficiencyFinding $finding, User $actor, array $ids, string $reason): void
    {
        $this->lots->authorizeLots($actor);
        $lots = $this->lots->lots($finding->lab_id)->whereKey($ids)->orderBy('id')->lockForUpdate()->get(['id']);
        if ($lots->count() !== count($ids)) {
            throw ValidationException::withMessages(['lot_ids' => 'Escolha apenas lotes activos do CQ interno deste laboratório.']);
        }
        if (DB::table('proficiency_impacts')->where('finding_id', $finding->id)->whereNull('excluded_at')->whereIn('sample_entry_id', $ids)->exists()) {
            throw ValidationException::withMessages(['lot_ids' => 'Um dos lotes já está sinalizado neste resultado.']);
        }

        DB::table('proficiency_impacts')->insert($lots->map(fn (VAPSampleEntry $entry): array => [
            'lab_id' => $finding->lab_id, 'finding_id' => $finding->id, 'sample_entry_id' => $entry->id,
            'created_by_id' => $actor->id, 'reason' => $reason, 'created_at' => now(), 'updated_at' => now(),
        ])->all());
        EnvironmentalImpacts::markForReview($finding->lab_id, $lots->modelKeys());
    }

    public function exclude(ProficiencyFinding $finding, User $actor, int $impact, string $reason): void
    {
        $this->lots->authorizeLots($actor);
        $link = DB::table('proficiency_impacts')->where('lab_id', $finding->lab_id)->where('finding_id', $finding->id)
            ->whereNull('excluded_at')->lockForUpdate()->find($impact);
        if (! $link) {
            throw ValidationException::withMessages(['impact_id' => 'Esta sinalização já não está activa.']);
        }
        VAPSampleEntry::query()->where('lab_id', $finding->lab_id)->internalRawMaterialQualityControl()->lockForUpdate()->findOrFail($link->sample_entry_id);
        DB::table('proficiency_impacts')->where('id', $link->id)->update([
            'excluded_at' => now(), 'excluded_by_id' => $actor->id, 'exclusion' => $reason, 'updated_at' => now(),
        ]);
    }

    private static function linked(): Query
    {
        return DB::table('proficiency_impacts as i')
            ->join('proficiency_findings as f', fn (JoinClause $join) => $join->on('f.id', 'i.finding_id')->on('f.lab_id', 'i.lab_id'))
            ->join('proficiency_tests as t', fn (JoinClause $join) => $join->on('t.id', 'f.proficiency_test_id')->on('t.lab_id', 'i.lab_id'))
            ->leftJoin('v_non_conformities as nc', fn (JoinClause $join) => $join->on('nc.id', 'f.non_conformity_id')->on('nc.lab_id', 'i.lab_id'));
    }

    /** Correlated to sample_entries, so a lot counts once whatever the number of results behind it. */
    public static function pendingForQueue(): Query
    {
        return self::linked()->whereColumn('i.lab_id', 'sample_entries.lab_id')->whereColumn('i.sample_entry_id', 'sample_entries.id')
            ->whereNull('i.excluded_at')->whereRaw('case when f.non_conformity_id is null then f.verified_at else nc.verified_at end is null');
    }

    /** @return Collection<int, object> */
    public static function forLot(VAPSampleEntry $lot): Collection
    {
        return self::linked()->where('i.lab_id', $lot->lab_id)->where('i.sample_entry_id', $lot->id)->orderBy('i.id')
            ->selectRaw('jsonb_array_length(f.events) as event_count')
            ->addSelect(['i.id', 'i.excluded_at', 'i.finding_id', 'f.name', 'f.state', 'f.verified_at', 'f.non_conformity_id', 'f.proficiency_test_id',
                'nc.verified_at as case_verified_at', 't.round_reference'])->get();
    }

    public static function pending(object $link): bool
    {
        return ! $link->excluded_at && ! ($link->non_conformity_id ? $link->case_verified_at : $link->verified_at);
    }

    /**
     * @param  Collection<int, object>  $links
     * @return list<array<string, mixed>>
     */
    public static function reviewLinks(Collection $links): array
    {
        return $links->map(fn (object $link): array => [
            'id' => $link->id, 'reference' => $link->round_reference, 'name' => $link->name, 'pending' => self::pending($link),
            'label' => match (true) {
                (bool) $link->excluded_at => 'Impacto excluído',
                $link->non_conformity_id && self::pending($link) => 'Eficácia por confirmar',
                $link->non_conformity_id !== null => 'Eficácia confirmada',
                default => ProficiencyFinding::STATES[$link->state],
            },
            'url' => route('proficiency_tests.show', $link->proficiency_test_id).'#seguimento',
        ])->all();
    }

    /** @return list<array<string, mixed>> */
    public function linkedLots(ProficiencyFinding $finding): array
    {
        $links = DB::table('proficiency_impacts')->where('lab_id', $finding->lab_id)->where('finding_id', $finding->id)->latest('id')->get();
        $lots = VAPSampleEntry::withTrashed()->where('lab_id', $finding->lab_id)->whereKey($links->pluck('sample_entry_id'))
            ->get(['id', 'name', 'code', 'client_submitted_info', 'qc_recheck_required_at', 'deleted_at'])->keyBy('id');

        return $links->map(function (object $link) use ($lots): ?array {
            $entry = $lots->get($link->sample_entry_id);

            return $entry ? [
                'id' => $link->id, 'lot_id' => $entry->id, 'code' => $entry->code, 'name' => $entry->name, 'lot' => data_get($entry->client_submitted_info, 'lot'),
                'decision' => $entry->qualityControlDecision() ?? 'pending', 'reason' => $link->reason, 'exclusion' => $link->exclusion, 'excluded_at' => $link->excluded_at,
                'url' => $entry->trashed() ? null : route('vap_samples.internal_qc', ['stage' => 'all', 'sample' => $entry->id]),
            ] : null;
        })->filter()->values()->all();
    }

    public static function flagAgain(int $lab, ?int $finding = null, ?int $case = null): void
    {
        if (! $finding && ! $case) {
            return;
        }
        $sources = ProficiencyFinding::where('lab_id', $lab)->when($finding, fn (Builder $query) => $query->whereKey($finding))
            ->when($case, fn (Builder $query) => $query->where('non_conformity_id', $case));
        EnvironmentalImpacts::markForReview($lab, DB::table('proficiency_impacts')->where('lab_id', $lab)->whereNull('excluded_at')
            ->whereIn('finding_id', $sources->select('id'))->pluck('sample_entry_id')->all());
    }

    public static function hasCase(int $lab, int $id): bool
    {
        return ProficiencyFinding::where('lab_id', $lab)->where('non_conformity_id', $id)->exists();
    }

    /** @return array{results: list<array<string, mixed>>}|null */
    public static function forCase(User $actor, VAPNonConformity $case): ?array
    {
        $findings = ProficiencyFinding::where('lab_id', $case->lab_id)->where('non_conformity_id', $case->id)->with('round')->orderBy('id')->get();
        if ($findings->isEmpty()) {
            return null;
        }

        return ['results' => $actor->can('view_proficiency_tests') ? $findings->filter(fn (ProficiencyFinding $finding): bool => $finding->round?->lab_id === $case->lab_id)
            ->map(function (ProficiencyFinding $finding) use ($case): array {
                $cell = collect($finding->round->ownResults())->firstWhere('name_key', $finding->name_key);

                return [
                    'id' => $finding->id, 'reference' => $finding->round->round_reference, 'name' => $finding->name, 'pending' => ! $case->verified_at,
                    'score' => $cell['score'] ?? null, 'outcome' => $cell['outcome'] ?? $finding->round->outcome,
                    'label' => $case->verified_at ? 'Eficácia confirmada' : 'A tratar neste dossier',
                    'url' => $finding->round->trashed() ? null : route('proficiency_tests.show', $finding->round).'#seguimento',
                ];
            })->values()->all() : []];
    }
}
