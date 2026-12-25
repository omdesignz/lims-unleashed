<?php

namespace App\Services;

use App\Models\Analysis;
use App\Models\Result;
use App\Models\VAPSampleEntry;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Spatie\Activitylog\Models\Activity;

class InternalQualityControlEvidence
{
    /** @param array<mixed> $values */
    public function fingerprint(array $values): string
    {
        return hash_hmac('sha256', json_encode($values, JSON_THROW_ON_ERROR), config('app.key'));
    }

    /** Budgets joined the result record later. Preserve pre-existing reviewed evidence until a budget is used.
     * @return array<string,mixed>
     */
    public function resultAttributes(Result $row): array
    {
        $values = $row->getAttributes();

        return isset($values['uncertainty_budget_id']) || isset($values['uncertainty_snapshot'])
            ? $values : Arr::except($values, ['uncertainty_budget_id', 'uncertainty_snapshot']);
    }

    /**
     * Keep the original result values in their authorised record. The audit
     * only needs a per-row fingerprint to locate subsequent changes.
     *
     * @param  Collection<int,Result>  $results
     * @return array{analysis:string, results:array<int,string>, counters:array<int,string>}
     */
    public function analysis(Analysis $analysis, Collection $results): array
    {
        $readings = [];
        $counters = [];
        foreach ($results as $result) {
            $readings[$result->id] = $this->fingerprint(Arr::except($this->resultAttributes($result), ['requested_counter_analysis', 'updated_at']));
            if ($result->requested_counter_analysis || $result->counter_analysis) {
                $counters[$result->id] = $this->fingerprint([$result->requested_counter_analysis, $result->counter_analysis?->getAttributes()]);
            }
        }

        return ['analysis' => $this->fingerprint($analysis->getAttributes()), 'results' => $readings, 'counters' => $counters];
    }

    /**
     * @param  Collection<int,array<string,mixed>>  $analyses
     * @return array<string,mixed>
     */
    public function snapshot(VAPSampleEntry $entry, Collection $analyses): array
    {
        $info = $entry->client_submitted_info ?? [];
        $identity = ['lot', 'batch', 'supplier_name', 'supplier_id', 'product_name', 'product_id'];
        $receipt = ['conditioning_status', 'conditioning_notes', 'packaging_condition', 'temperature_condition', 'quantity', 'packaging', 'packaging_id'];
        $snapshot = [
            'lot' => $this->fingerprint([$entry->only(['name', 'code']), Arr::only($info, $identity)]),
            'receipt' => $this->fingerprint([$entry->received_at, Arr::only($info, $receipt)]),
            'status' => $this->fingerprint([$entry->status, $entry->retention_status]),
            'scope' => $this->fingerprint(Arr::except($info, [...$identity, ...$receipt, 'qc_release', 'qc_release_history'])),
            'analyses' => [], 'results' => [], 'counters' => [],
        ];
        foreach ($analyses as $analysis) {
            $snapshot['analyses'][$analysis['id']] = $analysis['signatures']['analysis'];
            $snapshot['results'] += $analysis['signatures']['results'];
            $snapshot['counters'] += $analysis['signatures']['counters'];
        }

        return $snapshot;
    }

    /**
     * @param  array<string,mixed>  $current
     * @param  list<array<string,mixed>>  $visibleReadings
     * @return array{labels:list<string>,readingIds:list<int>}
     */
    public function changes(VAPSampleEntry $entry, ?string $evidence, array $current, array $visibleReadings): array
    {
        if (! $evidence) {
            return ['labels' => [], 'readingIds' => []];
        }

        $event = Activity::query()->where('log_name', 'internal_quality_control')
            ->where('subject_type', $entry->getMorphClass())->where('subject_id', $entry->id)
            ->where('properties->evidence', $evidence)->latest('id')->first(['properties']);
        $previous = data_get($event?->properties, 'snapshot');
        if (! is_array($previous)) {
            return ['labels' => [], 'readingIds' => []];
        }

        $changes = [];
        if (($previous['reagents'] ?? null) !== ($current['reagents'] ?? null)) {
            $changes[] = 'Lotes e consumos de reagentes';
        }
        if (($previous['traceability'] ?? null) !== ($current['traceability'] ?? null)) {
            $changes[] = 'Padrões e rastreabilidade das medições';
        }
        if (($previous['environmental'] ?? null) !== ($current['environmental'] ?? null)) {
            $changes[] = 'Avaliação ambiental do lote';
        }
        if (($previous['proficiency'] ?? null) !== ($current['proficiency'] ?? null)) {
            $changes[] = 'Ensaio de proficiência com efeito no lote';
        }
        foreach ([
            'lot' => 'Identificação do lote ou fornecedor',
            'receipt' => 'Recepção e acondicionamento',
            'status' => 'Estado ou retenção da amostra',
            'scope' => 'Plano ou informação da amostra',
            'analyses' => 'Análises associadas',
            'counters' => 'Contra-análises',
        ] as $key => $label) {
            if (isset($previous[$key]) && $previous[$key] != $current[$key]) {
                $changes[] = $label;
            }
        }
        $old = $previous['results'] ?? [];
        $different = array_diff_assoc($current['results'], $old) + array_diff_key($old, $current['results']);
        if ($different) {
            $labels = collect($visibleReadings)->whereIn('id', array_keys($different))
                ->map(fn (array $item): string => $item['parameter'].($item['profile'] ? ' ('.$item['profile'].')' : ''));
            $changes[] = (count($different) === 1 ? '1 resultado alterado' : count($different).' resultados alterados')
                .($labels->isNotEmpty() ? ' · '.$labels->take(5)->join(', ') : '')
                .($labels->count() > 5 ? ' · +'.($labels->count() - 5) : '');
        }

        return ['labels' => $changes, 'readingIds' => array_keys($different)];
    }
}
