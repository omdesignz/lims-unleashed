<?php

namespace App\Services;

use App\Models\CalibrationCertificate;
use App\Models\CalibrationStandard;
use App\Models\CalibrationStandardCertificate;
use App\Models\CalibrationTraceIssue;
use App\Models\EquipmentControl;
use App\Models\InventoryItem;
use App\Models\ReferenceMaterialCertificate;
use App\Models\User;
use App\Models\VAPSampleEntry;
use App\Support\CalibrationReferences;
use App\Support\EquipmentStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CalibrationTraceUsage
{
    public function issued(CalibrationCertificate $certificate): void
    {
        $standards = collect($certificate->payload['standards']);
        $direct = $standards->pluck('certificate.id')->filter()->unique();
        $baselines = $standards->pluck('drift_source.id')->filter()->unique()->diff($direct);
        $day = $certificate->payload['job']['calibrated_at'];
        $this->record($certificate->lab_id, $direct->values()->all(), $certificate->issued_by_id, $day, ['issued_id' => $certificate->id]);
        $this->record($certificate->lab_id, $baselines->values()->all(), $certificate->issued_by_id, $day, [
            'issued_id' => $certificate->id, 'purpose' => 'Estimativa da deriva',
        ]);
    }

    /** @param list<int> $references
     * @param array{issued_id?:int,task_id?:int,sample_entry_id?:int,batch_id?:int,material_certificate_id?:int,purpose?:string} $use */
    public function record(int $lab, array $references, int $user, string $date, array $use): void
    {
        if ($references) {
            DB::table('calibration_trace_uses')->insert(array_map(fn (int $id): array => [
                'lab_id' => $lab, 'reference_id' => $id, 'created_by_id' => $user, 'used_on' => $date,
                'created_at' => now(), 'updated_at' => now(), ...$use,
            ], $references));
        }
    }

    /** @param list<int> $ids
     * @return Collection<int,array<string,mixed>> */
    public function resolve(int $lab, array $ids, string $date, ?int $equipment = null): Collection
    {
        $certificates = CalibrationStandardCertificate::query()->whereKey($ids)
            ->whereHas('standard', fn (Builder $q) => $q->where('lab_id', $lab))->orderBy('id')->lockForUpdate()->get();
        $available = CalibrationReferences::on($lab, CarbonImmutable::parse($date), only: $certificates->pluck('calibration_standard_id')->all());
        if (count($ids) !== $available->count() || $available->contains(fn (array $ref): bool => $ref['problem']
            || ! in_array($ref['certificate']['id'], $ids, true))) {
            throw ValidationException::withMessages(['reference_ids' => 'Escolha certificados disponíveis na data de utilização. Confirme se a validade ou a cadeia mudaram.']);
        }
        if ($equipment && CalibrationStandard::where('lab_id', $lab)->where('inventory_item_id', $equipment)
            ->whereKey($available->pluck('chain')->collapse()->pluck('standard_id'))->exists()) {
            throw ValidationException::withMessages(['reference_ids' => 'O equipamento não pode servir de referência para si próprio.']);
        }

        return $available;
    }

    /** @param list<int> $ids */
    private function uses(int $lab, array $ids): Query
    {
        return DB::table('calibration_trace_uses as u')->where('u.lab_id', $lab)->whereIn('u.reference_id', $ids);
    }

    /** @param list<int> $ids
     * @return Collection<int,object> */
    private function directJobs(int $lab, array $ids): Collection
    {
        return DB::table('calibration_job_standards as p')->join('calibration_jobs as j', 'j.id', '=', 'p.calibration_job_id')
            ->where('j.lab_id', $lab)->whereNull('j.deleted_at')->whereIn('p.calibration_standard_certificate_id', $ids)
            ->get(['p.calibration_standard_certificate_id as reference_id', 'j.id as job_id']);
    }

    /** @param list<int> $ids
     * @return Collection<int,object> */
    private function issuedVersions(int $lab, array $ids): Collection
    {
        return $this->uses($lab, $ids)->join('calibration_certificates as c', 'c.id', '=', 'u.issued_id')
            ->where('c.lab_id', $lab)->latest('c.issued_at')
            ->get(['u.reference_id', 'u.used_on', 'u.purpose', 'c.calibration_job_id as job_id', 'c.id', 'c.number', 'c.status']);
    }

    /** @param list<int> $ids
     * @return Collection<int,object> */
    private function tasks(int $lab, array $ids): Collection
    {
        return $this->uses($lab, $ids)->join('maintenance_tasks as t', 't.id', '=', 'u.task_id')
            ->join('i_items as item', 'item.id', '=', 't.equipment_id')->where('item.lab_id', $lab)
            ->get(['u.reference_id', 'u.used_on', 't.equipment_id', 't.id', 't.maintenance_task_no as number', 'item.name', 'item.code']);
    }

    /** @param list<int> $blocked
     * @return array<string,mixed> */
    public function dossier(CalibrationStandard $standard, User $actor, array $blocked, ?int $selected = null): array
    {
        $lab = (int) $standard->lab_id;
        $roots = $selected ? [$selected] : $standard->certificates->modelKeys();
        $origins = CalibrationTraceability::origins($lab, $roots);
        $ids = array_keys($origins);
        $children = CalibrationStandardCertificate::query()->whereKey(array_diff($ids, $roots))
            ->with('standard')->whereHas('standard', fn (Builder $q) => $q->where('lab_id', $lab))->get()
            ->map(fn (CalibrationStandardCertificate $c): array => [
                'id' => $c->id, 'number' => $c->number, 'decision' => $c->decision, 'code' => $c->standard->code,
                'url' => self::url($c), 'roots' => $origins[$c->id], 'blocked' => in_array($c->id, $blocked, true),
            ]);
        $materialUses = ReagentRegister::readable($actor) ? ReferenceMaterialRegister::referenceUses($lab, $ids) : collect();
        $materialCards = ReferenceMaterialRegister::cards($lab, $materialUses->pluck('batch_id')->all())->keyBy('id');
        $jobs = $this->directJobs($lab, $ids);
        $issued = $this->issuedVersions($lab, $ids);
        $lotIds = $actor->can('view_samples') ? VAPSampleEntry::where('lab_id', $lab)->internalRawMaterialQualityControl()
            ->whereIn('id', $this->uses($lab, $ids)->select('u.sample_entry_id'))->get(['id', 'name', 'code'])->keyBy('id') : collect();

        return [
            'job_ids' => $jobs->pluck('job_id')->merge($issued->pluck('job_id'))->unique()->values()->all(),
            'jobs' => $jobs, 'issued' => $issued, 'children' => $children,
            'equipment' => $actor->can('view_iequipments') ? $this->tasks($lab, $ids)->map(fn (object $row): array => [
                'reference_id' => $row->reference_id, 'used_on' => $row->used_on, 'name' => $row->name,
                'code' => $row->code, 'number' => $actor->can('view_maintenance_tasks') ? $row->number : null,
                'url' => route('vap-inventory.items.show', $row->equipment_id),
            ]) : [],
            'materials' => $materialUses->filter(fn (object $row): bool => $materialCards->has($row->batch_id))
                ->map(fn (object $row): array => [
                    ...$materialCards[$row->batch_id], 'reference_id' => $row->reference_id, 'used_on' => $row->used_on,
                    'purpose' => $row->number.' · v'.$row->version,
                    'url' => ReferenceMaterialCertificate::versionUrl($row->batch_id, $row->version),
                ])->values(),
            'reagents' => ReagentTraceability::referenceUses($lab, $ids, $actor),
            'lots' => $lotIds->isEmpty() ? [] : $this->uses($lab, $ids)->whereIn('u.sample_entry_id', $lotIds->keys())->latest('used_on')->get()
                ->map(fn (object $row): array => [
                    'reference_id' => $row->reference_id, 'used_on' => $row->used_on, 'purpose' => $row->purpose,
                    'name' => $lotIds[$row->sample_entry_id]->name, 'code' => $lotIds[$row->sample_entry_id]->code,
                    'url' => route('vap_samples.internal_qc', ['stage' => 'all', 'sample' => $row->sample_entry_id]),
                ]),
        ];
    }

    /** @return array{references:list<int>,issued:list<int>,jobs:list<int>,tasks:list<int>,equipment:array<int,list<string>>,lots:list<int>,reagents:list<int>,materials:list<int>} */
    public function affected(CalibrationStandardCertificate $certificate): array
    {
        $lab = $certificate->lab_id;
        $ids = CalibrationTraceability::descendants($lab, [$certificate->id]);
        $versions = $this->issuedVersions($lab, $ids);
        $tasks = $this->tasks($lab, $ids);
        $jobs = $this->directJobs($lab, $ids)->pluck('job_id')->merge($versions->pluck('job_id'))->unique()->values();
        $uses = $this->uses($lab, $ids);
        $equipment = DB::table('calibration_standard_certificates as cert')
            ->join('calibration_standards as s', 's.id', '=', 'cert.calibration_standard_id')
            ->where('s.lab_id', $lab)->whereNotNull('s.inventory_item_id')->whereIn('cert.id', $ids)
            ->whereIn('cert.decision', CalibrationStandardCertificate::ACCEPTED)
            ->get(['s.inventory_item_id as equipment_id', 'cert.calibrated_at as used_on']);
        $equipment = $equipment->concat($tasks)->concat(
            $uses->join('calibration_certificates as c', 'c.id', '=', 'u.issued_id')
                ->join('calibration_jobs as j', 'j.id', '=', 'c.calibration_job_id')
                ->join('calibration_instruments as i', 'i.id', '=', 'j.calibration_instrument_id')
                ->where('c.lab_id', $lab)->where('j.lab_id', $lab)->where('i.lab_id', $lab)
                ->whereNull('j.customer_id')->whereNotNull('i.inventory_item_id')->get(['i.inventory_item_id as equipment_id', 'u.used_on'])
        )->groupBy('equipment_id')->map(fn (Collection $uses): array => $uses->pluck('used_on')->unique()->sort()->values()->all());
        $materials = ReferenceMaterialRegister::referenceUses($lab, $ids)->pluck('batch_id')->unique()->values()->all();
        $roots = $this->uses($lab, $ids)->whereNotNull('u.batch_id')->distinct()->pluck('u.batch_id')->all();
        $affected = ReagentTraceability::affected($lab, [...$roots, ...$materials]);
        $reagents = array_values(array_diff($affected, $materials));
        $entries = $this->uses($lab, $ids)->whereNotNull('u.sample_entry_id')->pluck('u.sample_entry_id');
        if ($affected) {
            $entries = $entries->merge(ReagentTraceability::uses($lab, $affected)->whereNotNull('sample_entry_id')->pluck('sample_entry_id'));
        }
        $lots = VAPSampleEntry::where('lab_id', $lab)->internalRawMaterialQualityControl()
            ->whereIn('id', $entries)->pluck('id');

        return [
            'references' => $ids, 'issued' => $versions->pluck('id')->unique()->values()->all(), 'jobs' => $jobs->all(),
            'tasks' => $tasks->pluck('id')->unique()->values()->all(), 'equipment' => $equipment->all(), 'lots' => $lots->all(), 'reagents' => $reagents, 'materials' => $materials,
        ];
    }

    public static function url(CalibrationStandardCertificate $certificate): string
    {
        return route('calibration.standards.show', ['standard' => $certificate->calibration_standard_id, 'certificate' => $certificate->id]);
    }

    /** @param Collection<int,CalibrationTraceIssue> $issues
     * @return Collection<int,array<string,mixed>> */
    public function issueCards(int $lab, Collection $issues, User $actor): Collection
    {
        if ($issues->isEmpty()) {
            return collect();
        }

        $equipment = $actor->can('view_iequipments')
            ? InventoryItem::forLaboratory($lab)->equipment()->withTrashed()->with(EquipmentStatus::SUMMARY)
                ->whereKey($issues->flatMap(fn ($issue) => array_keys($issue->affected['equipment']))->unique()->values()->all())->get()
                ->mapWithKeys(fn (InventoryItem $item): array => [$item->id => [
                    'name' => $item->name, 'status' => $item->trashed() ? 'Arquivado' : EquipmentStatus::summary($item)['label'], 'code' => $item->code,
                    'url' => $item->trashed() ? null : route('vap-inventory.items.show', $item),
                ]]) : collect();
        $lots = $actor->can('view_samples')
            ? VAPSampleEntry::where('lab_id', $lab)->internalRawMaterialQualityControl()
                ->whereKey($issues->pluck('affected.lots')->flatten()->unique()->values()->all())->get(['id', 'name', 'code'])
                ->mapWithKeys(fn (VAPSampleEntry $entry): array => [$entry->id => [
                    'name' => $entry->name, 'code' => $entry->code, 'url' => route('vap_samples.internal_qc', ['stage' => 'all', 'sample' => $entry->id]),
                ]]) : collect();
        $categories = ['references', 'issued', 'jobs'];
        $materials = collect();
        $reagents = collect();
        if (ReagentRegister::readable($actor)) {
            $categories[] = 'materials';
            $materials = ReferenceMaterialRegister::cards($lab, $issues->pluck('affected.materials')->flatten()->filter()->unique()->values()->all())->keyBy('id');
            $categories[] = 'reagents';
            $reagents = ReagentTraceability::cards($lab, $issues->pluck('affected.reagents')->flatten()->filter()->unique()->values()->all())->keyBy('id');
        }
        if ($actor->can('view_iequipments')) {
            $categories[] = 'equipment';
        }
        if ($actor->can('view_samples')) {
            $categories[] = 'lots';
        }
        if ($actor->can('view_results')) {
            $categories[] = 'results';
        }

        return $issues->mapWithKeys(function (CalibrationTraceIssue $issue) use ($actor, $categories, $lots, $equipment, $lab, $reagents, $materials): array {
            $case = $issue->nonConformity;
            $affected = $issue->affected;

            return [$issue->id => [
                ...$issue->only(['id', 'reason', 'state', 'owner_id', 'assessment', 'disposition', 'verification', 'events']),
                'reference' => $issue->reference(), 'revision' => $issue->revision(), 'owner' => $issue->owner?->name,
                'due_on' => $issue->due_on?->toDateString(), 'verified_at' => $issue->verified_at?->toIso8601String(),
                'state_label' => CalibrationTraceIssue::STATES[$issue->state], 'linked' => (bool) $issue->non_conformity_id,
                'otherReviewer' => $issue->state === 'verification' && app(CalibrationTraceability::class)->independentReviewerRequired($actor, $lab, $issue->assessed_by_id),
                'case' => $case && (int) $case->lab_id === $lab && $actor->can('view_occurrences') ? QualityControlDeviations::card($case) : null,
                'counts' => array_map('count', Arr::only($affected, $categories)),
                'equipment' => $equipment->only(array_keys($affected['equipment']))->values()->all(),
                'lots' => $lots->only($affected['lots'])->values()->all(),
                'materials' => $materials->only($affected['materials'] ?? [])->values()->all(),
                'reagents' => $reagents->only($affected['reagents'] ?? [])->values()->all(),
            ]];
        });
    }

    public static function equipmentProblem(EquipmentControl $control): ?string
    {
        $lab = $control->lab_id;
        $pending = DB::table('equipment_links as l')->join('calibration_trace_issues as issue', 'l.source_id', '=', 'issue.id')
            ->where('l.lab_id', $lab)->where('issue.lab_id', $lab)->where('l.source_type', 'calibration_trace')
            ->where('l.control_id', $control->id)->whereNull('issue.verified_at')->exists();
        if ($pending) {
            return 'Conclua a investigação de rastreabilidade antes de verificar ou autorizar o equipamento.';
        }
        $task = $control->latestCalibration()['task_id'] ?? null;
        $standard = CalibrationStandard::where('lab_id', $lab)->where('inventory_item_id', $control->inventory_item_id)
            ->where('status', 'active')->first();
        $own = $standard?->certificates()->whereIn('decision', CalibrationStandardCertificate::HISTORICAL)->where('calibrated_at', '<=', today())->first();
        if (! $task && ! $control->certificate_id && ! $own) {
            return null;
        }
        $blocked = CalibrationTraceability::blocked($lab);
        $invalid = ($control->certificate_id || $task) && DB::table('calibration_trace_uses')->where('lab_id', $lab)
            ->whereIn('reference_id', $blocked)->where(function (Query $q) use ($control, $task): void {
                $q->when($control->certificate_id, fn (Query $issue) => $issue->where('issued_id', $control->certificate_id))
                    ->when($task, fn (Query $work) => $work->orWhere('task_id', $task));
            })->exists();

        return ($invalid || ($own && in_array($own->id, $blocked, true)))
            ? 'A calibração depende de uma referência inválida. Registe uma nova calibração antes de autorizar o equipamento.' : null;
    }

    public static function ensureEquipmentClear(EquipmentControl $control): void
    {
        if ($problem = self::equipmentProblem($control)) {
            throw ValidationException::withMessages(['operation' => $problem]);
        }
    }

    /** @return array<string,mixed> */
    public function equipment(InventoryItem $item, User $actor): array
    {
        $lab = (int) $item->lab_id;
        $control = $item->equipmentControl;
        $problem = $control ? self::equipmentProblem($control) : null;
        if (! $actor->can('view_calibrations')) {
            return ['problem' => $problem];
        }
        $standard = CalibrationStandard::where('lab_id', $lab)->where('inventory_item_id', $item->id)->first();
        $task = $control?->latestCalibration()['task_id'] ?? null;
        $references = collect();
        if ($control?->certificate_id || $task) {
            $references = DB::table('calibration_trace_uses as u')->where('u.lab_id', $lab)
                ->join('calibration_standard_certificates as cert', 'cert.id', '=', 'u.reference_id')
                ->join('calibration_standards as s', 's.id', '=', 'cert.calibration_standard_id')->where('s.lab_id', $lab)
                ->where(function (Query $q) use ($control, $task): void {
                    $q->when($control->certificate_id, fn (Query $issue) => $issue->where('u.issued_id', $control->certificate_id))
                        ->when($task, fn (Query $work) => $work->orWhere('u.task_id', $task));
                })->orderBy('s.code')->get(['s.id', 's.name', 's.code', 'u.reference_id', 'cert.number', 'u.used_on'])
                ->map(fn (object $row): array => [
                    'code' => $row->code, 'number' => $row->number, 'name' => $row->name, 'used_on' => $row->used_on,
                    'url' => route('calibration.standards.show', ['standard' => $row->id, 'certificate' => $row->reference_id]),
                ]);
        }

        return [
            'problem' => $problem, 'references' => $references,
            'standard' => $standard ? ['code' => $standard->code, 'name' => $standard->name,
                'url' => route('calibration.standards.show', $standard)] : null,
            'register' => ! $standard && ! session()->has('impersonate') && $actor->can('manage_calibration_resources')
                ? route('calibration.standards.index', ['item' => $item->id]) : null,
        ];
    }
}
