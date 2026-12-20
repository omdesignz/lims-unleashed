<?php

namespace App\Support;

use App\Models\AuditCheck;
use App\Models\Complaint;
use App\Models\ControlChartPoint;
use App\Models\EnvironmentalCondition;
use App\Models\InternalAudit;
use App\Models\InventoryItem;
use App\Models\Occurrence;
use App\Models\ProficiencyTest;
use App\Models\User;
use App\Models\VAPNonConformity;
use App\Services\InventoryCatalogueAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * First draft of a non-conformity opened from the record where the deviation was
 * seen. The source is always read from the active laboratory; nothing is stored.
 */
class NonConformityPrefill
{
    private const MEASURES = [
        ['temperature_c', 'temperature_min_c', 'temperature_max_c', 'temperatura', '°C'],
        ['humidity_percent', 'humidity_min_percent', 'humidity_max_percent', 'humidade', '%'],
    ];

    public function __construct(private readonly InventoryCatalogueAccess $catalogueAccess) {}

    /**
     * @param  array<string, mixed>  $sources
     * @return array<string, mixed>
     */
    public function for(User $user, int $labId, array $sources): array
    {
        $draft = match (true) {
            filled($sources['environmental_condition'] ?? null) && $user->can('view_temperatures') => $this->fromReading($labId, (int) $sources['environmental_condition']),
            filled($sources['inventory_item'] ?? null) => $this->fromItem($user, $labId, (int) $sources['inventory_item']),
            filled($sources['complaint'] ?? null) && $user->can('view_occurrences') => $this->fromComplaint($labId, (int) $sources['complaint']),
            filled($sources['occurrence'] ?? null) && $user->can('view_occurrences') => $this->fromOccurrence($labId, (int) $sources['occurrence']),
            filled($sources['control_point'] ?? null) && $user->can('view_control_charts') => $this->fromControlPoint($labId, (int) $sources['control_point']),
            filled($sources['proficiency_test'] ?? null) && $user->can('view_proficiency_tests') => $this->fromProficiencyTest($labId, (int) $sources['proficiency_test']),
            filled($sources['audit_check'] ?? null) && $user->canAny(InternalAudit::READ) => $this->fromAuditCheck($labId, (int) $sources['audit_check']),
            filled($sources['repeats'] ?? null) => $this->fromPrevious($labId, (int) $sources['repeats']),
            default => [],
        };

        return ['reported_by' => $user->name, ...$draft];
    }

    /** @return array<string, mixed> */
    private function fromReading(int $labId, int $id): array
    {
        $reading = EnvironmentalCondition::query()->where('lab_id', $labId)->findOrFail($id);
        $deviations = [];

        foreach (self::MEASURES as [$value, $min, $max, $label, $unit]) {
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
            'title' => "Condições ambientais fora dos limites: {$reading->area}",
            'description' => $deviations === []
                ? "Leitura de {$at} em {$place}."
                : "Leitura de {$at} em {$place}: ".implode('; ', $deviations).'.',
            'severity' => 'high',
            'category' => 'environmental',
            'occurrence_area' => $place,
            'source' => ['label' => "Leitura ambiental de {$at}", 'url' => route('environmental-conditions.index', ['area' => $reading->area])],
        ];
    }

    /** @return array<string, mixed> */
    private function fromItem(User $user, int $labId, int $id): array
    {
        $item = InventoryItem::query()->where('lab_id', $labId)->findOrFail($id);
        $this->catalogueAccess->authorize($user, $item, 'view');
        $reference = trim(implode(' · ', array_filter([$item->code, $item->name])));

        return [
            'title' => "Não conformidade em {$item->name}",
            'equipment_id' => $reference,
            'batch_number' => $item->lot,
            'occurrence_area' => $item->location,
            'source' => ['label' => $reference, 'url' => route('vap-inventory.items.show', $item)],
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
            'source' => ['label' => "Reclamação {$complaint->reference}", 'url' => route('complaints.show', $complaint)],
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
    private function fromControlPoint(int $labId, int $id): array
    {
        $point = ControlChartPoint::query()->whereHas('chart', fn (Builder $query) => $query->where('lab_id', $labId))->with('chart.points')->findOrFail($id);
        $chart = $point->chart;
        $judged = collect((new ControlChartDocument($chart))->points())->firstWhere('id', $id);
        $value = ControlChartDocument::number($point->value).($chart->unit ? ' '.$chart->unit : '');

        return [
            'title' => "Controlo interno fora de controlo: {$chart->name}",
            'description' => trim("Ponto {$judged['sequence']} da carta {$chart->name}, de {$judged['measured_at']}: {$value}. "
                .implode(' ', $judged['rule_labels'])
                .($point->run_reference ? " Corrida {$point->run_reference}." : '')),
            'severity' => 'high',
            'category' => 'quality',
            'test_method' => $chart->method,
            'batch_number' => $chart->material_lot,
            'corrective_action' => $point->corrective_action,
            'source' => ['label' => "Carta de controlo {$chart->name}", 'url' => route('control-charts.show', $chart)],
        ];
    }

    /** @return array<string, mixed> */
    private function fromProficiencyTest(int $labId, int $id): array
    {
        $round = ProficiencyTest::query()->where('lab_id', $labId)->findOrFail($id);
        $failed = collect($round->ownResults())->whereIn('outcome', ['questionable', 'unsatisfactory'])
            ->map(fn (array $result): string => $result['name'].($result['score'] === null ? '' : ' ('.$this->number($result['score']).')'))->implode(', ');
        $unsatisfactory = $round->outcome === 'unsatisfactory' || collect($round->ownResults())->contains('outcome', 'unsatisfactory');

        return [
            'title' => "Ensaio de proficiência {$round->round_reference}: ".($unsatisfactory ? 'resultado insatisfatório' : 'resultado questionável'),
            'description' => "Ronda {$round->round_reference} ({$round->name}), {$round->provider_name}.".($failed === '' ? '' : " Parâmetros: {$failed}."),
            'severity' => $unsatisfactory ? 'high' : 'medium',
            'category' => 'quality',
            'corrective_action' => $round->corrective_actions,
            'source' => ['label' => "Ronda {$round->round_reference}", 'url' => route('proficiency_tests.show', $round)],
        ];
    }

    /** @return array<string, mixed> */
    private function fromAuditCheck(int $labId, int $id): array
    {
        $check = AuditCheck::query()->where('lab_id', $labId)->with('audit')->findOrFail($id);

        return [
            'title' => Str::limit((string) ($check->evidence ?: $check->question), 90),
            // The reference ties the record to the finding, so the audit can follow it.
            'description' => "Constatação {$check->reference()} da auditoria «{$check->audit->title}»".($check->clause ? ", cláusula {$check->clause}" : '').'. '.$check->evidence,
            'severity' => 'medium',
            'category' => 'quality',
            'department_id' => $check->audit->department_id,
            'source' => ['label' => "Constatação {$check->reference()}", 'url' => route('internal-audits.show', $check->audit_id)],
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
