<?php

namespace App\Services;

use App\Models\EquipmentControl;
use App\Models\InventoryItem;
use App\Models\MaintenanceCategory;
use App\Models\MaintenanceTask;
use App\Models\User;
use App\Support\EquipmentStatus;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

final class EquipmentRegister
{
    public function __construct(
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly EquipmentLinks $links,
        private readonly EquipmentImpact $impact,
    ) {}

    /** @return array<string,mixed> */
    public function detail(InventoryItem $item, User $actor, bool $print = false): array
    {
        $item->load('equipmentControl.owner:id,name');
        $control = $item->equipmentControl;
        abort_if($control && $control->lab_id !== (int) $item->lab_id, 404);
        $lab = (int) $item->lab_id;
        $canWrite = ! session()->has('impersonate');
        $manager = EquipmentStatus::manages($actor);
        $plan = $canWrite && $actor->can('add_maintenance_tasks');
        $read = $actor->can('view_maintenance_tasks');
        $ids = $control?->impact_required ? EquipmentImpact::outstandingIds($control) : collect();
        $prior = collect($control?->events)->pluck('details.reviewed_ids')->filter()->flatten()->unique()->values();
        $reviewed = $prior->isNotEmpty() && $actor->can('view_results') ? collect($this->impact->affected($item, $prior))->keyBy('id') : null;
        $links = $control ? $this->links->forEquipment($actor, $control) : [];
        $events = $this->events($control, $actor, $reviewed, collect($links)->keyBy('link_id'));
        $lastCheck = $events->firstWhere('operation', 'verify');
        $pending = $control?->pendingCalibrationTask();
        $certificate = ! $control?->active_calibration_job_id && $control?->certificate_id && $actor->can('view_calibrations') ? $control->certificate_id : null;

        return [
            'context_lab_id' => $lab, 'revision' => EquipmentStatus::revision($item, $control),
            'reference' => $control?->reference() ?? 'EQ-'.str_pad((string) $item->id, 4, '0', STR_PAD_LEFT),
            'today' => today()->toDateString(), 'status' => EquipmentStatus::summary($item),
            'technical_issue' => ! in_array($control?->calibration_disposition, ['rejected', 'voided', 'pending'], true)
                && (! $control?->calibration_required || ($item->last_calibration_date && $item->next_calibration_date))
                && ! $item->next_calibration_date?->lt(today())
                && ($item->metrology_status === 'incomplete' || $item->metrology_review_due_at?->lt(today())),
            'owner_id' => $control?->owner_id, 'owner' => $control?->owner?->name, 'critical' => $control?->critical ?? false,
            'procedure' => $control?->procedure, 'interval_days' => $control?->interval_days,
            'calibration_required' => $control?->calibration_required ?? false, 'calibration_disposition' => $control?->calibration_disposition,
            'active_job_url' => $control?->active_calibration_job_id && $actor->can('view_calibrations')
                ? route('calibration.jobs.show', $control->active_calibration_job_id) : null,
            'pending_calibration_id' => $read ? $pending : null,
            'certificate_url' => $certificate ? route('calibration.certificates.pdf', $certificate) : null,
            'pending_certificate' => $certificate && ! $pending && $control->calibration_disposition === 'pending'
                ? Arr::only($control->latestCalibration() ?? [], ['certificate', 'performed_on', 'result']) : null,
            'active_task_id' => $read ? $control?->active_task_id : null, 'check_after' => $control?->check_after?->toDateString(),
            'verified_on' => $control?->verified_on?->toDateString(), 'verification_due_on' => $control?->verification_due_on?->toDateString(),
            'independent_review' => $control?->critical && $control->verified_by_id === $actor->id && $control->state === 'review',
            'impact_required' => $control?->impact_required ?? false, 'affected_count' => $ids->count(),
            'affected' => $ids->isNotEmpty() && $actor->can('view_results') ? $this->impact->affected($item, $ids) : [],
            'events' => $events->all(), 'last_check' => $lastCheck,
            'links' => $links,
            'traceability' => app(CalibrationTraceUsage::class)->equipment($item, $actor),
            'environmental' => $actor->can('view_temperatures') ? EnvironmentalWorkspace::forEquipment($item) : null,
            'tasks' => $read ? $this->tasks($item) : [],
            'can' => [
                'manage' => $manager, 'verify' => EquipmentStatus::verifies($actor), 'plan' => $plan,
                'references' => $canWrite && $actor->can('view_calibrations'),
                'internal' => $canWrite && $actor->can('add_calibrations'),
                'service' => $read && $canWrite && $actor->can('edit_maintenance_tasks'), 'tasks' => $read,
                'report' => $canWrite && $actor->can('view_occurrences') && $actor->can('add_occurrences'),
            ],
            'people' => ! $print && $manager ? $this->ownership->eligibleUsers($lab)->orderBy('name')->get(['id', 'name']) : [],
            'categories' => ! $print && $plan ? MaintenanceCategory::availableToLaboratory($lab)->orderBy('name')->get(['id', 'name', 'code']) : [],
        ];
    }

    /** @return Collection<int,array<string,mixed>> */
    public function events(?EquipmentControl $control, User $actor, ?Collection $reviewed = null, ?Collection $links = null): Collection
    {
        $maintenance = $actor->can('view_maintenance_tasks');
        $calibrations = $actor->can('view_calibrations');

        return collect($control?->events)->reverse()->map(function (array $event) use ($maintenance, $reviewed, $calibrations, $links): array {
            $details = $event['details'];
            if (isset($details['link_id'])) {
                $link = $links?->get($details['link_id']);
                if ($link) {
                    $details['source'] = Arr::only($link, ['label', 'reference', 'url']);
                    if ($link['type'] === 'control_point') {
                        $details['source']['reference'] .= ' · '.$link['name'];
                    }
                }
                unset($details['link_id']);
            }
            if (isset($details['reviewed_ids'])) {
                $details['reviewed_count'] = count($details['reviewed_ids']);
                $details['reviewed'] = $reviewed?->only($details['reviewed_ids'])->values()->all() ?? [];
                unset($details['reviewed_ids']);
            }
            if (isset($details['impact'])) {
                $details['impact']['count'] = count($details['impact']['result_ids']);
                unset($details['impact']['result_ids']);
            }
            if (! $calibrations && in_array($event['operation'], ['receive', 'cancel', 'void'], true)) {
                $details = [];
            }
            $service = in_array($event['operation'], ['calibration', 'assess', 'plan', 'start', 'stop', 'maintenance'], true);
            $certificateOnly = in_array($event['operation'], ['calibration', 'assess'], true) && ! isset($details['task_id']);
            if ($service && ! ($certificateOnly ? $calibrations : $maintenance)) {
                $details = Arr::only($details, ['performed_on', 'impact', 'decision', 'valid_until']);
                $event['files'] = [];
            }

            return [
                ...$event, 'title' => EquipmentControl::EVENTS[$event['operation']], 'details' => $details,
                'state_label' => EquipmentControl::STATES[$event['state']],
            ];
        })->values();
    }

    /** @return array<string,mixed>|null */
    public function forTask(MaintenanceTask $task, User $actor): ?array
    {
        if (! $actor->can('view_iequipments') || ! $task->equipment || ! InventoryItem::equipment()->whereKey($task->equipment_id)->exists()) {
            return null;
        }
        $item = $task->equipment;
        $control = $item->equipmentControl;
        abort_if($control && $control->lab_id !== (int) $item->lab_id, 404);

        return [
            'context_lab_id' => (int) $item->lab_id, 'today' => today()->toDateString(),
            'revision' => EquipmentStatus::revision($item, $control), 'status' => EquipmentStatus::summary($item),
            'verified_on' => $control?->verified_on?->toDateString(),
            'certificate_url' => $control?->certificate_id && $actor->can('view_calibrations') && $control->pendingCalibrationTask() === $task->id
                ? route('calibration.certificates.pdf', $control->certificate_id) : null,
            'pending_calibration_id' => $control?->pendingCalibrationTask(),
            'active_task_id' => $control?->active_task_id, 'task' => $this->intervention($task),
            'files' => $this->events($control, $actor)->filter(fn (array $event): bool => ($event['details']['task_id'] ?? null) === $task->id)
                ->pluck('files')->flatten(1)->values()->all(),
        ];
    }

    /** @return list<array<string,mixed>> */
    private function tasks(InventoryItem $item): array
    {
        $tasks = $item->maintenance_tasks()->with('category:id,name,code', 'supplier:id,name')
            ->orderBy('is_executed')->orderBy('due_date')->orderByDesc('id')->get();
        $continued = $tasks->pluck('previous_task_id')->filter()->flip();

        return $tasks->map(fn (MaintenanceTask $task): array => $this->intervention($task, ! $continued->has($task->id)))->all();
    }

    /** @return array<string,mixed> */
    private function intervention(MaintenanceTask $task, bool $canRepeat = false): array
    {
        $calibration = in_array($task->category?->code, ['CAL_INT', 'CAL_EXT'], true);

        return [
            ...$task->only('id', 'name', 'description', 'acceptance_criteria', 'category_id', 'supplier_id', 'is_executed', 'periodicity', 'periodicity_unit',
                'result', 'calibration_status', 'calibration_certificate_no', 'previous_task_id'),
            'number' => $task->maintenance_task_no, 'revision' => $task->revision(),
            'supplier' => $task->supplier?->name, 'category' => $task->category?->name,
            'calibration' => $calibration,
            'due_date' => $task->due_date?->toDateString(), 'performed_on' => $task->previous_date?->toDateString(),
            'can_repeat' => $task->is_executed && $task->periodicity && (! $calibration || $task->calibration_status === 'approved') && $canRepeat && $task->periodicity_unit !== 'hours',
            'late' => ! $task->is_executed && $task->due_date?->lt(today()),
        ];
    }
}
