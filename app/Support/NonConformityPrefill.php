<?php

namespace App\Support;

use App\Enums\InventoryCategoryType;
use App\Models\AuditCheck;
use App\Models\CalibrationTraceIssue;
use App\Models\Complaint;
use App\Models\EnvironmentalCondition;
use App\Models\InternalAudit;
use App\Models\InventoryItem;
use App\Models\Occurrence;
use App\Models\ProficiencyFinding;
use App\Models\ProficiencyTest;
use App\Models\QualityObjective;
use App\Models\QualityRisk;
use App\Models\User;
use App\Models\VAPNonConformity;
use App\Services\CalibrationTraceUsage;
use App\Services\InventoryCatalogueAccess;
use App\Services\ObjectiveRegister;
use App\Services\ProficiencyFollowUp;
use App\Services\QualityControlDeviations;
use App\Services\SupplierConnections;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * First draft of a non-conformity opened from the record where the deviation was
 * seen. The source is always read from the active laboratory; nothing is stored.
 */
class NonConformityPrefill
{
    public function __construct(private readonly InventoryCatalogueAccess $catalogueAccess, private readonly QualityControlDeviations $quality) {}

    /**
     * @param  array<string, mixed>  $sources
     * @return array<string, mixed>
     */
    public function for(User $user, int $labId, array $sources): array
    {
        $draft = match (true) {
            filled($sources['supplier'] ?? null) => app(SupplierConnections::class)->draft($user, $labId, 'supplier', (int) $sources['supplier']),
            filled($sources['supplier_order'] ?? null) => app(SupplierConnections::class)->draft($user, $labId, 'supplier_order', (int) $sources['supplier_order']),
            filled($sources['supplier_task'] ?? null) => app(SupplierConnections::class)->draft($user, $labId, 'supplier_task', (int) $sources['supplier_task']),
            filled($sources['calibration_trace'] ?? null) => $this->fromTrace($user, $labId, (int) $sources['calibration_trace']),
            filled($sources['environmental_condition'] ?? null) => $this->fromReading($user, $labId, (int) $sources['environmental_condition']),
            filled($sources['inventory_item'] ?? null) => $this->fromItem($user, $labId, (int) $sources['inventory_item']),
            filled($sources['complaint'] ?? null) && $user->can('view_occurrences') => $this->fromComplaint($labId, (int) $sources['complaint']),
            filled($sources['occurrence'] ?? null) && $user->can('view_occurrences') => $this->fromOccurrence($labId, (int) $sources['occurrence']),
            filled($sources['control_point'] ?? null) => $this->quality->draft($user, $labId, 'control_point', (int) $sources['control_point']),
            filled($sources['internal_qc'] ?? null) => $this->quality->draft($user, $labId, 'internal_qc', (int) $sources['internal_qc']),
            filled($sources['proficiency_test'] ?? null) && $user->can('view_proficiency_tests') => $this->fromProficiencyTest($labId, (int) $sources['proficiency_test']),
            filled($sources['audit_check'] ?? null) => $this->fromAuditCheck($user, $labId, (int) $sources['audit_check']),
            filled($sources['quality_objective'] ?? null) => $this->fromObjective($user, $labId, (int) $sources['quality_objective'], $sources['period_start']),
            filled($sources['risk'] ?? null) => $this->fromRisk($user, $labId, (int) $sources['risk']),
            filled($sources['repeats'] ?? null) => $this->fromPrevious($labId, (int) $sources['repeats']),
            default => [],
        };

        return ['reported_by' => $user->name, ...$draft];
    }

    /** @return array<string, mixed> */
    private function fromTrace(User $user, int $labId, int $id): array
    {
        abort_unless($user->can('view_calibrations') && $user->can('manage_calibration_resources'), 403);
        $issue = CalibrationTraceIssue::where('lab_id', $labId)->with(['certificate.standard', 'nonConformity'])->findOrFail($id);
        $certificate = $issue->certificate;
        abort_unless($certificate->lab_id === $labId, 404);
        abort_if($issue->verified_at && ! $issue->non_conformity_id, 409, 'Esta investigação já está verificada.');
        $source = $certificate->standard->code.' · '.$certificate->number;

        return [
            'title' => Str::limit('Rastreabilidade do padrão '.$source, 255, ''),
            'description' => $issue->reason, 'severity' => 'high', 'category' => 'quality',
            'occurrence_area' => 'Metrologia', 'reported_at' => $issue->created_at->toIso8601String(),
            'comments' => implode("\n", array_filter([
                $issue->reference().' · '.$source.' · '.$certificate->issuer,
                'Ordens a avaliar · '.count($issue->affected['jobs'] ?? []),
                'Certificados emitidos · '.count($issue->affected['issued'] ?? []),
                $issue->assessment,
            ])),
            'source' => [
                'kind' => 'calibration_trace', 'id' => $issue->id, 'revision' => $issue->revision(),
                'label' => $issue->reference().' · '.$source, 'url' => CalibrationTraceUsage::url($certificate),
                ...($issue->nonConformity && (int) $issue->nonConformity->lab_id === $labId
                    ? ['existing' => QualityControlDeviations::card($issue->nonConformity)] : []),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function fromReading(User $user, int $labId, int $id): array
    {
        abort_unless($user->can('view_temperatures'), 403);
        $reading = EnvironmentalCondition::where('lab_id', $labId)->where('status', 'critical')->with('deviation.nonConformity')->findOrFail($id);
        $deviation = $reading->deviation;
        abort_if($deviation && $deviation->lab_id !== $labId, 404);
        abort_if($deviation?->verified_at && ! $deviation->non_conformity_id, 409, 'Reabra o desvio antes de o associar.');
        $deviations = [];

        foreach (EnvironmentalLimits::CHANNELS as $value => [$min, $max, $label, $unit]) {
            if ($reading->{$value} === null) {
                continue;
            }
            $measured = (float) $reading->{$value};
            if ($reading->{$max} !== null && $measured > (float) $reading->{$max}) {
                $deviations[] = sprintf('%s de %s %s, acima do máximo de %s %s', $label, $this->number($measured), $unit, $this->number($reading->{$max}), $unit);
            } elseif ($reading->{$min} !== null && $measured < (float) $reading->{$min}) {
                $deviations[] = sprintf('%s de %s %s, abaixo do mínimo de %s %s', $label, $this->number($measured), $unit, $this->number($reading->{$min}), $unit);
            }
        }

        $place = $reading->location ? "{$reading->area} ({$reading->location})" : $reading->area;
        $at = $reading->recorded_at->format('d/m/Y H:i');

        return [
            'title' => Str::limit("Condições ambientais fora dos limites: {$reading->area}", 255, ''),
            'description' => $deviations === []
                ? "Leitura de {$at} em {$place}."
                : "Leitura de {$at} em {$place}: ".implode('; ', $deviations).'.',
            'severity' => 'high',
            'category' => 'environmental',
            'occurrence_area' => Str::limit($place, 255, ''),
            'reported_at' => $reading->recorded_at->toIso8601String(),
            'comments' => $deviation?->containment ? implode("\n", [
                'Desvio ambiental AMB-'.$reading->id.' · Impacto possível desde '.$deviation->affected_from->format('d/m/Y H:i'),
                'Contenção · '.$deviation->containment,
                'Avaliação do impacto · '.$deviation->impact,
            ]) : null,
            'root_cause' => $deviation?->cause,
            'corrective_actions' => $deviation?->correction,
            ...($user->can('view_iequipments') && $reading->equipment_snapshot ? [
                'equipment_id' => Str::limit(implode(' · ', array_filter(Arr::only($reading->equipment_snapshot, ['code', 'name']))), 255, ''),
            ] : []),
            'source' => [
                'kind' => 'environmental_condition', 'id' => $reading->id, 'revision' => $reading->workRevision(),
                'label' => "Leitura ambiental de {$at}", 'url' => route('environmental-conditions.deviations.show', $reading),
                ...($deviation?->nonConformity && (int) $deviation->nonConformity->lab_id === $labId
                    ? ['existing' => QualityControlDeviations::card($deviation->nonConformity)] : []),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function fromItem(User $user, int $labId, int $id): array
    {
        $item = InventoryItem::query()->where('lab_id', $labId)->findOrFail($id);
        $this->catalogueAccess->authorize($user, $item, 'view');
        $reference = trim(implode(' · ', array_filter([$item->code, $item->name])));
        $source = ['label' => $reference, 'url' => route('vap-inventory.items.show', $item)];
        $details = [];
        if ($this->catalogueAccess->itemType($item) === InventoryCategoryType::EQUIPMENT) {
            $control = $item->equipmentControl;
            abort_if($control && $control->lab_id !== $labId, 404);
            $source += ['kind' => 'equipment', 'id' => $item->id, 'revision' => EquipmentStatus::revision($item, $control)];
            $state = EquipmentStatus::summary($item);
            $details = ['description' => trim($reference.' · '.$state['label'].'. '.($state['calibration_issue'] ?? '')),
                'severity' => $control?->impact_required ? 'high' : 'medium', 'category' => 'quality'];
        }

        return [
            'title' => Str::limit("Não conformidade em {$item->name}", 255, ''),
            'equipment_id' => Str::limit($reference, 255, ''),
            ...$details,
            'batch_number' => $item->lot,
            'occurrence_area' => $item->location,
            'source' => $source,
        ];
    }

    /** @return array<string, mixed> */
    private function fromComplaint(int $labId, int $id): array
    {
        $complaint = Complaint::query()->where('lab_id', $labId)->findOrFail($id);

        return [
            'title' => $complaint->title,
            'description' => "Reclamação {$complaint->reference}. {$complaint->description}",
            'severity' => $complaint->severity,
            'root_cause' => $complaint->root_cause,
            'source' => ['kind' => 'complaint', 'id' => $complaint->id, 'revision' => $complaint->revision(), 'label' => "Reclamação {$complaint->reference}", 'url' => route('complaints.show', $complaint)],
        ];
    }

    /** @return array<string, mixed> */
    private function fromOccurrence(int $labId, int $id): array
    {
        $occurrence = Occurrence::query()->where('lab_id', $labId)->findOrFail($id);

        return [
            'title' => Str::limit((string) $occurrence->issue_description, 90),
            'description' => "Ocorrência {$occurrence->occurrence_no}. {$occurrence->issue_description}",
            'department_id' => $occurrence->department_id,
            'root_cause' => $occurrence->cause_corrective_actions,
            'source' => ['label' => "Ocorrência {$occurrence->occurrence_no}", 'url' => route('occurrences.show', $occurrence)],
        ];
    }

    /** @return array<string, mixed> */
    private function fromProficiencyTest(int $labId, int $id): array
    {
        $round = ProficiencyTest::query()->where('lab_id', $labId)->findOrFail($id);
        $failed = collect($round->ownResults())->whereIn('outcome', ['questionable', 'unsatisfactory'])
            ->map(fn (array $result): string => $result['name'].($result['score'] === null ? '' : ' ('.$this->number($result['score']).')'))->implode(', ');
        $findings = $round->findings()->with('nonConformity')->get();
        $round->setRelation('findings', $findings);
        $waiting = ! $round->isClosed() && ProficiencyFollowUp::pending($round)->contains(fn (array $row): bool => ! $row['finding']?->non_conformity_id);
        $case = $findings->pluck('nonConformity')->filter(fn (?VAPNonConformity $record): bool => $record !== null && (int) $record->lab_id === $labId && ! $record->verified_at)->first();
        $unsatisfactory = $round->outcome === 'unsatisfactory' || collect($round->ownResults())->contains('outcome', 'unsatisfactory');

        return [
            'title' => "Ensaio de proficiência {$round->round_reference}: ".($unsatisfactory ? 'resultado insatisfatório' : 'resultado questionável'),
            'description' => "Ronda {$round->round_reference} ({$round->name}), {$round->provider_name}.".($failed === '' ? '' : " Parâmetros: {$failed}."),
            'severity' => $unsatisfactory ? 'high' : 'medium',
            'category' => 'quality',
            'corrective_action' => $round->corrective_actions,
            'comments' => $findings->pluck('impact')->filter()->isEmpty() ? null : "Avaliação do impacto\n".$findings->filter(fn (ProficiencyFinding $finding): bool => filled($finding->impact))
                ->map(fn (ProficiencyFinding $finding): string => "{$finding->name} · {$finding->impact}")->implode("\n"),
            'root_cause' => $findings->pluck('cause')->filter()->unique()->implode("\n") ?: null,
            'source' => [
                'label' => "Ronda {$round->round_reference}", 'url' => route('proficiency_tests.show', $round),
                // A closed round, or one with everything in hand, can still be mentioned; it has nothing left to attach.
                ...($waiting ? ['kind' => 'proficiency_test', 'id' => $round->id, 'revision' => $round->workRevision()] : []),
                ...(! $waiting && $case ? ['existing' => QualityControlDeviations::card($case)] : []),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function fromAuditCheck(User $user, int $labId, int $id): array
    {
        abort_unless($user->can(InternalAudit::MANAGE) && $user->can('view_occurrences') && $user->can('add_occurrences')
            && ! request()->session()->has('impersonate'), 403);
        $check = AuditCheck::query()->where('lab_id', $labId)->whereIn('verdict', AuditCheck::FINDINGS)
            ->whereHas('audit', fn ($query) => $query->where('lab_id', $labId)->where('status', '!=', InternalAudit::CANCELLED))
            ->with('audit')->findOrFail($id);
        abort_if(blank($check->evidence) || ($check->followed_up_at && ! $check->non_conformity_id), 404);
        $case = $check->non_conformity_id ? VAPNonConformity::withTrashed()->where('lab_id', $labId)->findOrFail($check->non_conformity_id) : null;

        return [
            'title' => Str::limit((string) ($check->evidence ?: $check->question), 90),
            'description' => "Constatação {$check->reference()} da auditoria «{$check->audit->title}»".($check->clause ? ", cláusula {$check->clause}" : '').".\n{$check->question}\n{$check->evidence}",
            'severity' => 'medium',
            'category' => 'quality',
            'department_id' => $check->audit->department_id,
            'source' => [
                'kind' => 'audit_check', 'id' => $check->id, 'revision' => $check->sourceRevision(),
                'label' => "Constatação {$check->reference()}", 'url' => $check->findingUrl(),
                'existing' => $case ? ['number' => $case->nc_number, 'url' => route('vap_non_conformities.show', $case)] : null,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function fromObjective(User $user, int $lab, int $id, string $start): array
    {
        abort_unless($user->can(QualityObjective::MANAGE) && $user->can('view_occurrences') && $user->can('add_occurrences')
            && ! request()->session()->has('impersonate'), 403);
        $objective = QualityObjective::query()->where('lab_id', $lab)->where('status', 'active')->findOrFail($id);
        $row = app(ObjectiveRegister::class)->one($user, $objective);
        $period = collect($row['track'])->firstWhere('start', $start);
        abort_unless($period && $period['pending'], 404);
        $existing = collect($period['sources'])->firstWhere('type', 'non_conformity');
        $unit = $objective->unit ? ' '.$objective->unit : '';
        $target = QualityObjective::DIRECTIONS[$objective->direction].' '.str_replace('.', ',', (string) $objective->target).$unit;
        $value = str_replace('.', ',', (string) $period['value']).$unit;
        $label = $objective->reference().' · '.$period['from'].' a '.$period['end'];

        return [
            'title' => Str::limit('Desvio · '.$objective->title, 110),
            'description' => Str::limit(trim("{$label}\n{$objective->title}\nMeta de {$target}\nResultado de {$value}\n".$period['note']."\n".($period['follow_up']['analysis'] ?? '')), 3000),
            'category' => 'quality',
            'source' => [
                'kind' => 'quality_objective', 'id' => $objective->id, 'period_start' => $start, 'revision' => $row['progress_revision'],
                'label' => $label, 'url' => $objective->url($start),
                'existing' => isset($existing['url']) ? ['number' => $existing['reference'], 'url' => $existing['url']] : null,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function fromRisk(User $user, int $labId, int $id): array
    {
        abort_unless($user->can(QualityRisk::MANAGE) && $user->can('view_occurrences') && $user->can('add_occurrences')
            && ! request()->session()->has('impersonate'), 403);
        $risk = QualityRisk::query()->where('lab_id', $labId)->where('status', 'open')->findOrFail($id);

        return [
            'title' => Str::limit($risk->title, 90),
            'description' => Str::limit(trim("{$risk->reference()} · {$risk->title}\n{$risk->effect}"), 3000),
            'category' => 'quality',
            'source' => [
                'kind' => 'risk', 'id' => $risk->id, 'revision' => $risk->revision(),
                'label' => QualityRisk::KINDS[$risk->kind].' '.$risk->reference(), 'url' => route('risks.show', $risk),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function fromPrevious(int $labId, int $id): array
    {
        $previous = VAPNonConformity::query()->where('lab_id', $labId)->findOrFail($id);

        return [
            ...$previous->only(['title', 'severity', 'category', 'department_id', 'test_method', 'equipment_id', 'batch_number', 'occurrence_area']),
            'description' => "Repetição da {$previous->nc_number}. ",
            'source' => ['label' => "Repetição da {$previous->nc_number}", 'url' => route('vap_non_conformities.show', $previous)],
        ];
    }

    private function number(string|float $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 2, ',', ' '), '0'), ',');
    }
}
