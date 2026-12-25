<?php

namespace App\Services;

use App\Models\CalibrationCertificate;
use App\Models\CalibrationStandard;
use App\Models\CalibrationStandardCertificate;
use App\Models\CalibrationTraceIssue;
use App\Models\User;
use App\Support\CalibrationCertificateDocument;
use App\Support\CalibrationEngine;
use App\Support\CalibrationReferences;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Edges always join exact certificate versions. A later renewal does not re-parent a calibration. */
final class CalibrationTraceability
{
    public function __construct(private readonly LaboratoryWorkflowOwnership $ownership) {}

    public function independentReviewerRequired(User $actor, int $lab, ?int $author): bool
    {
        return $author === $actor->id && $this->ownership->eligibleUsers($lab)->whereKeyNot($actor->id)->get()
            ->contains(fn (User $candidate): bool => $candidate->can('view_calibrations') && $candidate->can('approve_calibrations'));
    }

    /** @param list<int> $roots
     * @return list<int> */
    public static function descendants(int $lab, array $roots): array
    {
        return array_keys(self::origins($lab, $roots));
    }

    /** @param list<int> $roots
     * @return array<int,list<int>> each affected certificate and the exact starting versions it depends on */
    public static function origins(int $lab, array $roots): array
    {
        $seen = [];
        foreach ($roots as $id) {
            $seen[$id] = [$id];
        }
        $next = $seen;
        while ($next) {
            $ids = array_keys($next);
            $derived = DB::table('calibration_trace_uses as u')
                ->join('calibration_standard_certificates as cert', 'cert.source_certificate_id', '=', 'u.issued_id')
                ->join('calibration_standards as standard', 'cert.calibration_standard_id', '=', 'standard.id')
                ->where('u.lab_id', $lab)->where('standard.lab_id', $lab)->whereIn('u.reference_id', $ids)
                ->where('cert.decision', '!=', 'cancelled')->select(['u.reference_id as parent_id', 'cert.id as certificate_id']);
            $edges = DB::table('calibration_reference_links as links')
                ->join('calibration_standard_certificates as cert', 'links.certificate_id', '=', 'cert.id')
                ->join('calibration_standards as standard', 'cert.calibration_standard_id', '=', 'standard.id')
                ->where('standard.lab_id', $lab)->whereIn('links.parent_id', $ids)->where('cert.decision', '!=', 'cancelled')
                ->select(['links.parent_id', 'links.certificate_id'])->union($derived)->orderBy('certificate_id')->get();

            $incoming = $next;
            $next = [];
            foreach ($edges as $edge) {
                $child = $edge->certificate_id;
                $new = array_diff($incoming[$edge->parent_id], $seen[$child] ?? []);
                if ($new) {
                    $seen[$child] = [...($seen[$child] ?? []), ...$new];
                    $next[$child] = [...($next[$child] ?? []), ...$new];
                }
            }
        }

        return $seen;
    }

    /** Expiry limits new use. Only an investigation or invalid evidence reaches back through existing chains.
     * @return list<int> */
    public static function blocked(int $lab): array
    {
        return array_keys(self::origins($lab, self::blockedRoots($lab)));
    }

    /** @return list<int> */
    private static function blockedRoots(int $lab): array
    {
        $roots = CalibrationTraceIssue::where('lab_id', $lab)->whereNull('verified_at')->pluck('reference_id');
        $invalid = CalibrationStandardCertificate::query()->whereHas('standard', fn (Builder $q) => $q->where('lab_id', $lab))
            ->where(fn (Builder $q) => $q->where('decision', 'withdrawn')->orWhereNotNull('source_certificate_id'))
            ->with('source')->get()->filter(fn (CalibrationStandardCertificate $cert): bool => $cert->decision === 'withdrawn'
                || ! self::validSource($cert->source, $lab))->pluck('id');

        return $roots->merge($invalid)->unique()->values()->all();
    }

    /** @return list<int> */
    public static function heldCertificates(int $lab): array
    {
        $ids = self::blocked($lab);

        return $ids ? DB::table('calibration_trace_uses')->where('lab_id', $lab)->whereIn('reference_id', $ids)
            ->whereNotNull('issued_id')->distinct()->pluck('issued_id')->all() : [];
    }

    /** @param list<int> $issued
     * @return Collection<int,list<array{code:string,number:string,url:string}>> */
    public static function holds(int $lab, array $issued): Collection
    {
        if (! $issued) {
            return collect();
        }
        $roots = self::blockedRoots($lab);
        $origins = self::origins($lab, $roots);
        if (! $origins) {
            return collect();
        }
        $uses = DB::table('calibration_trace_uses')->where('lab_id', $lab)
            ->whereIn('issued_id', $issued)->whereIn('reference_id', array_keys($origins))
            ->get(['issued_id', 'reference_id'])->groupBy('issued_id')
            ->map(fn (Collection $rows): array => $rows->flatMap(fn ($row) => $origins[$row->reference_id])->unique()->values()->all());
        $reasons = CalibrationStandardCertificate::query()->whereKey($uses->flatten()->unique()->values()->all())
            ->whereHas('standard', fn (Builder $q) => $q->where('lab_id', $lab))->with('standard:id,code')->get()
            ->mapWithKeys(fn (CalibrationStandardCertificate $cert): array => [$cert->id => [
                'code' => $cert->standard->code, 'number' => $cert->number, 'url' => CalibrationTraceUsage::url($cert),
            ]]);

        return $uses->map(fn (array $ids): array => $reasons->only($ids)->values()->all());
    }

    private static function validSource(?CalibrationCertificate $source, int $lab): bool
    {
        return $source && (int) $source->lab_id === $lab && $source->status === 'issued' && $source->isIntact()
            && ! in_array($source->payload['conformity'] ?? null, ['fail', 'conditional_fail'], true);
    }

    private function matchesInstrument(?CalibrationCertificate $source, CalibrationStandard $standard): bool
    {
        return self::validSource($source, $standard->lab_id) && filled($source->payload['standards'] ?? null)
            && ($source->payload['instrument']['unit'] ?? null) === $standard->unit
            && $this->kindFor($source) === $standard->kind
            && (! $standard->serial_number || ($source->payload['instrument']['serial_number'] ?? null) === $standard->serial_number);
    }

    private function kindFor(CalibrationCertificate $source): string
    {
        return in_array($source->payload['procedure']['model'], [CalibrationEngine::MEASURE, CalibrationEngine::SUBSTITUTION], true)
            ? CalibrationStandard::SET : CalibrationStandard::SCALE;
    }

    private static function sources(CalibrationStandard $standard): Builder
    {
        return CalibrationCertificate::query()->where('lab_id', $standard->lab_id)->where('status', 'issued')
            ->whereHas('job', fn (Builder $job) => $job->where('lab_id', $standard->lab_id)->whereNull('customer_id')
                ->whereHas('instrument', fn (Builder $instrument) => $instrument->where('lab_id', $standard->lab_id)
                    ->whereNull('customer_id')->where('inventory_item_id', $standard->inventory_item_id)));
    }

    /** @return Collection<int,array<string,mixed>> */
    public function internalOptions(CalibrationStandard $standard): Collection
    {
        if (! $standard->inventory_item_id) {
            return collect();
        }

        return self::sources($standard)->whereNotIn('id', self::heldCertificates($standard->lab_id))->latest('issued_at')->get()
            ->filter(fn (CalibrationCertificate $source): bool => $this->matchesInstrument($source, $standard))
            ->map(fn (CalibrationCertificate $source): array => $this->describeSource($source))->values();
    }

    /** @return array<string,mixed> */
    private function describeSource(CalibrationCertificate $source): array
    {
        $payload = $source->payload;
        $run = ($payload['job']['adjusted'] ?? false) ? 'as_left' : 'as_found';
        $scale = $this->kindFor($source) === CalibrationStandard::SCALE;
        $points = collect((new CalibrationCertificateDocument($source))->rows($run))
            ->map(fn (array $row): array => [
                'direction' => $row['direction'], 'coverage_factor' => CalibrationEngine::number($row['factor']),
                'nominal' => CalibrationEngine::number($row[$scale ? 'second' : 'first']),
                'value' => CalibrationEngine::number($row[$scale ? 'first' : 'second']),
                'uncertainty' => CalibrationEngine::number($row['uncertainty']),
            ])->filter(fn (array $point): bool => ! in_array(null, $point, true) && $point['uncertainty'] > 0)
            ->groupBy(fn (array $point): string => $point['direction'].'-'.$point['coverage_factor'])
            ->map(fn (Collection $rows): array => [
                'direction' => $rows->first()['direction'], 'coverage_factor' => $rows->first()['coverage_factor'],
                'values' => $rows->map(fn (array $row): array => array_intersect_key($row, array_flip(['nominal', 'value', 'uncertainty'])))->all(),
            ])->values()->all();

        return [
            'groups' => $points, 'adjusted' => $run === 'as_left',
            'id' => $source->id, 'number' => $source->number, 'issuer' => $payload['laboratory']['name'],
            'calibrated_at' => $payload['job']['calibrated_at'], 'due_at' => $payload['next_calibration_at'] ?? null,
            'method' => $payload['procedure']['method_reference'] ?? $payload['procedure']['code'],
            'parents' => collect($payload['standards'])->map(fn (array $ref): string => $ref['code'].' · '.$ref['certificate']['number'])->all(),
        ];
    }

    /** The rounded numbers on the issued certificate are the evidence, including U and k.
     * @param array<string,mixed> $values
     * @param list<array<string,mixed>> $groups */
    private function checkPublishedPoints(array $values, array $groups): void
    {
        foreach ($groups as $group) {
            if ((float) $values['coverage_factor'] !== (float) $group['coverage_factor']) {
                continue;
            }
            $remaining = $group['values'];
            foreach ($values['values'] as $point) {
                $valuesToMatch = [
                    'nominal' => (float) $point['nominal'], 'value' => (float) $point['value'], 'uncertainty' => (float) $point['uncertainty'],
                ];
                $match = array_search($valuesToMatch, $remaining, true);
                if ($match === false) {
                    continue 2;
                }
                unset($remaining[$match]);
            }

            return;
        }

        throw ValidationException::withMessages(['values' => 'Importe os pontos do certificado original. A indicação, o valor, a incerteza e o factor k têm de coincidir na mesma série.']);
    }

    /** Called under the laboratory lock both at submission and at acceptance.
     * @param array<string,mixed> $values
     * @return list<int> */
    public function parents(CalibrationStandard $standard, array $values): array
    {
        $lab = (int) $standard->lab_id;
        $parents = $values['parent_ids'] ?? [];
        if ($values['origin'] === 'internal') {
            $source = $standard->inventory_item_id ? self::sources($standard)->lockForUpdate()->find($values['source_certificate_id']) : null;
            if (! $this->matchesInstrument($source, $standard) || in_array($source->id, self::heldCertificates($lab), true)) {
                throw ValidationException::withMessages(['source_certificate_id' => 'Escolha um certificado válido deste equipamento, com o mesmo tipo, unidade e número de série.']);
            }
            $data = $this->describeSource($source);
            if ($data['number'] !== $values['number'] || $data['issuer'] !== $values['issuer'] || $data['calibrated_at'] !== $values['calibrated_at']
                || ($data['due_at'] && $values['due_at'] > $data['due_at'])) {
                throw ValidationException::withMessages(['source_certificate_id' => 'Confirme o número, emissor e datas com o certificado original. A validade não pode ser prolongada.']);
            }
            $this->checkPublishedPoints($values, $data['groups']);
            $parents = collect($source->payload['standards'])->pluck('certificate.id')->all();
        }
        if ($values['origin'] === 'external') {
            return [];
        }

        $ids = array_map('intval', $parents);
        sort($ids);
        $references = CalibrationStandardCertificate::query()->whereHas('standard', fn (Builder $q) => $q->where('lab_id', $lab))
            ->whereKey($ids)->with('standard')->orderBy('id')->lockForUpdate()->get();
        $blocked = self::blocked($lab);
        $day = CarbonImmutable::parse($values['calibrated_at']);
        $field = $values['origin'] === 'internal' ? 'source_certificate_id' : 'parent_ids';
        if (! $ids || count($ids) !== $references->count() || $references->pluck('calibration_standard_id')->duplicates()->isNotEmpty()) {
            throw ValidationException::withMessages([$field => 'Seleccione um certificado por padrão, todos deste laboratório.']);
        }
        foreach ($references as $reference) {
            $parent = $reference->standard;
            if ($parent->id === $standard->id || ($standard->inventory_item_id && $standard->inventory_item_id === $parent->inventory_item_id)
                || collect(self::chain($reference))->contains('standard_id', $standard->id)) {
                throw ValidationException::withMessages([$field => 'Um padrão não pode depender de si próprio, mesmo através de outro padrão.']);
            }
            if ($values['origin'] === 'comparison' && $standard->discipline !== 'other'
                && ! in_array($parent->discipline, [$standard->discipline, 'other'], true)) {
                throw ValidationException::withMessages([$field => 'O padrão '.$parent->code.' corresponde a outra grandeza. Confirme a referência de comparação.']);
            }
            if (! in_array($reference->decision, CalibrationStandardCertificate::ACCEPTED, true)
                || ! $reference->covers($day) || in_array($reference->id, $blocked, true)
                || ($values['origin'] !== 'internal' && ($parent->status !== 'active' || $parent->trashed()))) {
                throw ValidationException::withMessages([$field => 'O certificado '.$reference->number.' não é utilizável para esta data. Reveja a validade e a cadeia de origem.']);
            }
        }

        if ($values['origin'] === 'comparison') {
            $available = CalibrationReferences::on($lab, $day, only: $references->pluck('calibration_standard_id')->all());
            foreach ($references as $reference) {
                $current = $available->get($reference->calibration_standard_id);
                if (! $current || $current['problem'] || $current['certificate']['id'] !== $reference->id) {
                    throw ValidationException::withMessages([$field => 'O padrão '.$reference->standard->code.' não está disponível com este certificado na data indicada.']);
                }
            }
        }

        return $ids;
    }

    /** @return list<array<string,mixed>> */
    public static function chain(CalibrationStandardCertificate $certificate): array
    {
        return $certificate->chain_snapshot ?? [self::node($certificate, [])];
    }

    /** @param list<int> $parents
     * @return array<string,mixed> */
    private static function node(CalibrationStandardCertificate $certificate, array $parents): array
    {
        $standard = $certificate->standard;
        $points = array_column($certificate->values ?? [], 'nominal');

        return [
            'id' => $certificate->id, 'standard_id' => $standard->id, 'code' => $standard->code, 'name' => $standard->name,
            'serial_number' => $standard->serial_number, 'unit' => $standard->unit,
            ...$certificate->only(['number', 'issuer', 'accreditation', 'origin', 'method', 'reference', 'coverage_factor', 'decision', 'source_certificate_id']),
            'calibrated_at' => $certificate->calibrated_at->toDateString(), 'due_at' => $certificate->due_at->toDateString(),
            'reviewed_at' => $certificate->reviewed_at?->toIso8601String(), 'parent_ids' => $parents,
            'range' => $points ? [min($points), max($points)] : null,
        ];
    }

    /** Keep a shared ancestor once, preserving each individual edge.
     * @return list<array<string,mixed>> */
    public static function snapshot(CalibrationStandardCertificate $certificate): array
    {
        $parents = $certificate->parents()->with('standard')->get();

        return collect([self::node($certificate, $parents->modelKeys())])
            ->concat($parents->flatMap(self::chain(...)))->unique('id')->values()->all();
    }
}
