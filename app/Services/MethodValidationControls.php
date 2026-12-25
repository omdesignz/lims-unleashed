<?php

namespace App\Services;

use App\Models\MethodValidation;
use App\Models\MethodValidationStudy;
use App\Models\Result;
use App\Models\UncertaintyBudget;
use App\Models\User;
use App\Models\VAPSampleEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

final class MethodValidationControls
{
    public function __construct(private readonly InternalQualityControlReview $review) {}

    public static function readable(User $actor): bool
    {
        return $actor->can('view_samples') && $actor->can('view_results');
    }

    /** @return Builder<VAPSampleEntry> */
    private function candidates(MethodValidation|UncertaintyBudget $method): Builder
    {
        return VAPSampleEntry::where('lab_id', $method->lab_id)->internalRawMaterialQualityControl()
            ->whereIn('collection_product_id', $this->review->ownedProductIds($method->lab_id))
            ->whereNull('qc_recheck_required_at')
            ->whereIn('client_submitted_info->qc_release->decision', ['released', 'trend_recorded'])
            ->where(fn (Builder $q) => $q->whereNull('status')->orWhere('status', '!=', 'CANCELADO'))
            ->where(fn (Builder $q) => $q->whereNull('retention_status')->orWhere('retention_status', '!=', 'discarded'))
            ->whereHas('collectionProduct.samples.results', fn (Builder $query) => $query
                ->whereNotNull('approved_date')->where('parameter_id', $method->parameter_id));
    }

    /** @return Collection<int,array<string,mixed>> */
    public function choices(MethodValidation|UncertaintyBudget $method, User $actor, string $search, ?int $entry): Collection
    {
        abort_unless(self::readable($actor), 403);
        if (! $method->parameter_id) {
            return collect();
        }
        if ($entry) {
            $data = $this->snapshot($method, $entry);

            return $data ? collect([$data]) : collect();
        }
        $pattern = '%'.addcslashes(trim($search), '%_\\').'%';

        return $this->candidates($method)->when(filled($search), fn (Builder $q) => $q->where(fn (Builder $matches) => $matches->whereLike('code', $pattern)->orWhereLike('name', $pattern)->orWhereLike('client_submitted_info->lot', $pattern)
            ->orWhereLike('client_submitted_info->batch', $pattern)))
            ->latest('received_at')->latest('id')->limit(30)->get(['id', 'code', 'name', 'received_at'])
            ->map(fn (VAPSampleEntry $row): array => [...$row->only(['id', 'code', 'name']), 'date' => $row->received_at?->toDateString()]);
    }

    /** Resolve results through the issued samples and the same release gate as the control dossier.
     * @return array<string,mixed>|null */
    public function snapshot(MethodValidation|UncertaintyBudget $method, int $id, bool $lock = false): ?array
    {
        if (! $method->parameter_id) {
            return null;
        }
        $entry = $this->candidates($method)->when($lock, fn (Builder $q) => $q->lockForUpdate())->find($id);
        if (! $entry) {
            return null;
        }
        $inspection = $this->review->inspect($entry);
        $gate = $inspection['gate'];
        if (! ($gate['scope_complete'] ?? false) || $gate['evidence_changed']
            || ! in_array($gate['status'], ['ready_for_release', 'trend_only'], true)
            || data_get($gate, 'current_decision.evidence') !== $gate['evidence']) {
            return null;
        }

        $results = Result::whereIn('sample_id', $inspection['linkedSampleIds'])->where('parameter_id', $method->parameter_id)
            ->whereNotNull('approved_date')->whereNotNull('approved_value')->orderBy('id')
            ->when($lock, fn (Builder $q) => $q->lockForUpdate())
            ->when($method instanceof UncertaintyBudget, fn (Builder $q) => $q->with('matrix:id,code,description'))
            ->get(['id', 'approved_value', 'unit_label', 'approved_date', 'protocol_label', 'standard_label', 'nwp_label', 'product_id', 'matrix_id'])
            ->map(fn (Result $row): array => [
                'id' => $row->id, 'value' => (string) $row->approved_value, 'unit' => $row->unit_label,
                'number' => $this->number($row, $method->unit),
                ...($method instanceof UncertaintyBudget ? [
                    'matches' => ResultUncertainty::covers($method->method, $method->matrix,
                        [$row->standard_label, $row->protocol_label, $row->nwp_label], [$row->matrix?->code, $row->matrix?->description]),
                    'group' => MethodValidationEvidence::signature([$row->product_id, $row->matrix_id, $row->standard_label, $row->protocol_label, $row->nwp_label, data_get($entry->client_submitted_info, 'lot') ?? data_get($entry->client_submitted_info, 'batch')]),
                ] : []),
            ]);
        if ($results->isEmpty()) {
            return null;
        }

        return [
            ...$entry->only(['id', 'code', 'name']), 'decision' => $entry->qualityControlDecision(),
            'date' => $entry->received_at?->toDateString(), 'revision' => $gate['revision'],
            'results' => $results->all(),
            'importable' => $results->count() <= 200 && ! $results->contains(fn (array $row): bool => $row['number'] === null),
        ];
    }

    private function number(Result $row, ?string $unit): ?float
    {
        $raw = str_replace(['−', ','], ['-', '.'], trim((string) $row->approved_value));
        if (! MethodValidationEvidence::sameUnit($unit, $row->unit_label)
            || ! preg_match('/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d{1,2})?$/D', $raw)
            || abs((float) $raw) > 100000000000) {
            return null;
        }

        return (float) $raw;
    }

    /** @param array<string,mixed> $values */
    public function record(MethodValidation $method, MethodValidationStudy $study, User $actor, array $values): void
    {
        $links = collect($values['controls'] ?? []);
        $import = (bool) ($values['from_controls'] ?? false);
        if (! $links->isEmpty() || $study->control_evidence || $import) {
            abort_unless(self::readable($actor), 403);
        }
        if ($import && ($links->isEmpty() || $study->qualitative() || $study->characteristic === 'linearity' || ! empty($values['readings']))) {
            throw ValidationException::withMessages(['controls' => 'Escolha fichas de CQ compatíveis e uma única origem para as leituras.']);
        }
        $records = $links->sortBy('id')->map(function (array $link) use ($method, $import, $values): array {
            $review = $this->snapshot($method, (int) $link['id'], true);
            if (! $review || ! hash_equals($review['revision'], $link['revision'])) {
                throw ValidationException::withMessages(['controls' => 'A ficha de CQ mudou ou não tem uma decisão válida para este parâmetro. Volte a seleccioná-la.']);
            }
            if ($review['date'] && $review['date'] > $values['performed_at']) {
                throw ValidationException::withMessages(['performed_at' => 'A data do estudo é anterior à recepção do controlo seleccionado.']);
            }
            if ($import && ! $review['importable']) {
                throw ValidationException::withMessages(['controls' => 'A importação exige leituras numéricas na unidade do método, sem conversão.']);
            }

            return $review;
        })->sortKeys()->values();
        if ($records->pluck('results')->collapse()->pluck('id')->duplicates()->isNotEmpty()) {
            throw ValidationException::withMessages(['controls' => 'As fichas seleccionadas repetem resultados.']);
        }

        $study->control_evidence = $records->isEmpty() ? null : $records->all();
        $study->from_controls = $import;
        if ($import) {
            $study->readings = $records->map(fn (array $entry): array => array_column($entry['results'], 'number'))->all();
        }
    }

    /** @return list<int> */
    public function changed(MethodValidation $method, MethodValidationStudy $study, bool $lock): array
    {
        $changed = [];
        foreach ($study->control_evidence ?? [] as $saved) {
            $current = $this->snapshot($method, $saved['id'], $lock);
            if (! $current || $current != $saved) {
                $changed[] = $saved['id'];
            }
        }

        return $changed;
    }

    /** @param list<int> $changed
     * @return list<array<string,mixed>> */
    public static function cards(MethodValidationStudy $study, User $user, array $changed): array
    {
        if (! self::readable($user)) {
            return [];
        }

        return collect($study->control_evidence)->map(fn (array $record): array => [
            ...$record, 'changed' => in_array($record['id'], $changed, true),
            'url' => route('vap_samples.internal_qc', ['stage' => 'all', 'sample' => $record['id']]),
        ])->all();
    }
}
