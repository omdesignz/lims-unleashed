<?php

namespace App\Services;

use App\Models\ProficiencyTest;
use App\Models\Result;
use App\Models\User;
use App\Models\VAPSampleEntry;
use App\Support\ProficiencyPerformance;
use App\Support\ProficiencyScore;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** The sample of the round, tested like any other: its approved results are what the laboratory reports. */
final class ProficiencySamples
{
    public const TYPE = 'INTERLABORATORIAL';

    public function __construct(private readonly LaboratoryWorkflowOwnership $ownership) {}

    /** @return Builder<VAPSampleEntry> */
    private function entries(int $lab): Builder
    {
        return VAPSampleEntry::query()->where('lab_id', $lab)->where('sample_type', self::TYPE)->where('status', '!=', 'CANCELADO');
    }

    /** @return list<array{id: int, label: string, detail: ?string}> */
    public function choices(int $lab, ?string $search): array
    {
        $term = '%'.addcslashes(trim((string) $search), '\\%_').'%';

        return $this->entries($lab)->whereAny(['name', 'code'], 'ilike', $term)->orderByRaw('received_at desc nulls last')->latest('id')->limit(30)
            ->get(['id', 'code', 'name', 'received_at'])->map(fn (VAPSampleEntry $entry): array => [
                'id' => $entry->id, 'label' => implode(' · ', array_filter([$entry->code, $entry->name])), 'detail' => $entry->received_at?->format('d/m/Y H:i'),
            ])->all();
    }

    public function attach(ProficiencyTest $round, ?int $id): void
    {
        if ($id !== null && ! $this->entries($round->lab_id)->lockForUpdate()->find($id)) {
            throw ValidationException::withMessages(['sample_entry_id' => 'Escolha uma amostra interlaboratorial deste laboratório.']);
        }
        $round->sample_entry_id = $id;
    }

    /** @return Collection<int, Result> */
    private function results(ProficiencyTest $round): Collection
    {
        $entry = $round->sampleEntry;
        if (! $entry?->collection_product_id || (int) $entry->lab_id !== $round->lab_id) {
            return collect();
        }

        return $this->ownership->resultsForLaboratory($round->lab_id)
            ->whereHas('sample.collection', fn (Builder $code): Builder => $code->where('lab_codes.collection_id', $entry->collection_product_id))
            ->with(['parameter:id,name,code', 'counter_analysis:id,result_id,status'])->orderBy('id')->get();
    }

    /**
     * What the laboratory approved for each parameter of the round.
     *
     * @return list<array{name: string, name_key: string, value: ?string, unit: ?string, uncertainty: ?float, issue: ?string}>
     */
    public function offered(ProficiencyTest $round): array
    {
        $results = $this->results($round);

        return collect($round->parameters ?? [])->map(function (array $row) use ($results): array {
            $name = (string) (($row['name'] ?? null) ?: ($row['code'] ?? ''));
            $keys = array_filter([ProficiencyPerformance::nameKey($name), ProficiencyPerformance::nameKey($row['code'] ?? null)]);
            $matches = $results->filter(fn (Result $result): bool => array_intersect($keys, array_filter([
                ProficiencyPerformance::nameKey($result->parameter_label), ProficiencyPerformance::nameKey($result->parameter?->name), ProficiencyPerformance::nameKey($result->parameter?->code),
            ])) !== []);
            $result = $matches->count() === 1 ? $matches->first() : null;
            $approved = $result && filled($result->approved_value) && filled($result->approved_date);
            $issue = match (true) {
                $matches->isEmpty() => 'Sem ensaio nesta amostra',
                $result === null => 'Há mais de um resultado. Escolha e escreva o valor.',
                ! $approved => 'Por aprovar',
                (bool) $result->requested_counter_analysis => 'Contra-análise em aberto',
                filled($row['unit'] ?? null) && filled($result->unit_label) && self::unit($row['unit']) !== self::unit($result->unit_label) => "Aprovado em {$result->unit_label}; a ronda pede {$row['unit']}",
                default => null,
            };
            $factor = $approved ? ProficiencyScore::number($result->uncertainty_coverage_factor) : null;
            $uncertainty = $approved ? ProficiencyScore::number($result->uncertainty_value) : null;

            return [
                'name' => $name, 'name_key' => ProficiencyPerformance::nameKey($name),
                'value' => $approved ? trim((string) $result->approved_value) : null, 'unit' => $result?->unit_label,
                // The round scores with U at k = 2; without the factor it was given with, it is left for a person to write.
                'uncertainty' => $uncertainty !== null && $factor > 0 ? round($uncertainty * 2 / $factor, 6) : null,
                'issue' => $issue,
            ];
        })->values()->all();
    }

    private static function unit(string $unit): string
    {
        return str_replace(['μ', ' '], ['µ', ''], Str::lower($unit));
    }

    /** Writes the approved values in this laboratory's row. Returns how many. */
    public function fill(ProficiencyTest $round): int
    {
        if (! in_array($round->status, ['planned', 'in_progress'], true)) {
            throw ValidationException::withMessages(['sample_entry_id' => 'Os resultados já foram entregues. Volte a ronda a «Em curso», com o motivo, para os corrigir.']);
        }
        $own = $round->ownParticipant();
        if ($own === null) {
            throw ValidationException::withMessages(['sample_entry_id' => 'Diga primeiro qual dos participantes é este laboratório.']);
        }
        $usable = collect($this->offered($round))->whereNull('issue')->keyBy('name_key');
        if ($usable->isEmpty()) {
            throw ValidationException::withMessages(['sample_entry_id' => 'A amostra ainda não tem resultados aprovados que sirvam a esta ronda.']);
        }

        $person = ProficiencyTest::rowKey($own['code'] ?? null, $own['name'] ?? null);
        $groups = collect($round->participant_results ?? []);
        $position = $groups->search(fn (array $group): bool => ProficiencyTest::rowKey($group['code'] ?? null, $group['name'] ?? null) === $person);
        $cells = collect($position === false ? [] : $groups[$position]['results'] ?? [])
            ->keyBy(fn (array $cell): string => ProficiencyTest::rowKey($cell['parameter_code'] ?? null, $cell['parameter'] ?? null));

        foreach ($round->parameters ?? [] as $row) {
            $offer = $usable->get(ProficiencyPerformance::nameKey(($row['name'] ?? null) ?: ($row['code'] ?? '')));
            if ($offer === null) {
                continue;
            }
            $key = ProficiencyTest::rowKey($row['code'] ?? null, $row['name'] ?? null);
            // A new value is a new score: the earlier one, and its reading, no longer say anything.
            $cells[$key] = [
                'parameter_code' => $row['code'] ?? '', 'parameter' => $row['name'] ?? '', 'unit' => $row['unit'] ?? $offer['unit'],
                ...array_diff_key($cells->get($key, []), array_flip(['value', 'uncertainty', 'z_score', 'outcome'])),
                'value' => $offer['value'], 'z_score' => null, 'outcome' => 'pending',
                ...($offer['uncertainty'] === null ? [] : ['uncertainty' => $offer['uncertainty']]),
            ];
        }
        $group = ['code' => $own['code'] ?? '', 'name' => $own['name'] ?? '', 'results' => $cells->values()->all()];
        $round->participant_results = ($position === false ? $groups->push($group) : $groups->replace([$position => $group]))->values()->all();

        return $usable->count();
    }

    /** @return array<string, mixed>|null */
    public function card(User $viewer, ProficiencyTest $round): ?array
    {
        $entry = $round->sampleEntry;
        if (! $entry || (int) $entry->lab_id !== $round->lab_id || ! $viewer->can('view_samples')) {
            return null;
        }

        return [
            'id' => $entry->id, 'code' => $entry->code, 'name' => $entry->name, 'received_at' => $entry->received_at?->toIso8601String(),
            'conditioning' => data_get($entry->client_submitted_info, 'conditioning_status'),
            'url' => $entry->trashed() ? null : route('vap_samples.show', $entry->id),
            'results' => $viewer->can('view_results') ? $this->offered($round) : null,
        ];
    }
}
