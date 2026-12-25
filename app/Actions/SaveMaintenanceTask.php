<?php

namespace App\Actions;

use App\Models\EquipmentControl;
use App\Models\InventoryItem;
use App\Models\MaintenanceCategory;
use App\Models\MaintenanceTask;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\SupplierQualification;
use App\Support\MaintenanceTaskValidation;
use Carbon\Carbon;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class SaveMaintenanceTask
{
    public function __construct(
        private readonly LaboratoryWorkflowMutationAccess $access,
        private readonly CompleteMaintenanceTasks $complete,
    ) {}

    /** @param array<string, mixed> $data @param array<string,mixed> $evidence */
    public function execute(int $userId, int $labId, array $data, ?int $taskId = null, array $evidence = []): MaintenanceTask
    {
        return DB::transaction(function () use ($userId, $labId, $data, $taskId, $evidence): MaintenanceTask {
            abort_if(request()->hasSession() && request()->session()->has('impersonate'), 403);
            $permission = $taskId ? 'edit_maintenance_tasks' : 'add_maintenance_tasks';
            $this->access->operator($userId, $labId, $permission);
            $task = $taskId
                ? MaintenanceTask::forLaboratory($labId)->lockForUpdate()->findOrFail($taskId)
                : new MaintenanceTask;
            $validated = Validator::make(
                MaintenanceTaskValidation::mergeCurrentState($data, $taskId ? $task : null),
                MaintenanceTaskValidation::rules($labId, $taskId ? $task : null),
                MaintenanceTaskValidation::messages(),
            )->validate();

            InventoryItem::forLaboratory($labId)->equipment()->lockForUpdate()->findOrFail($validated['equipment_id']);
            $category = MaintenanceCategory::availableToLaboratory($labId)->when($taskId, fn ($query) => $query->withTrashed())
                ->lockForUpdate()->findOrFail($validated['category_id']);
            $active = $task->exists && EquipmentControl::where('active_task_id', $task->id)->exists();
            $linked = $task->exists && ($task->previous_task_id || $active);
            if ($linked && $task->category_id != $validated['category_id']) {
                throw ValidationException::withMessages(['category_id' => 'A categoria faz parte da intervenção em curso ou da sua sequência.']);
            }
            if ($linked && $task->equipment_id != $validated['equipment_id']) {
                throw ValidationException::withMessages(['equipment_id' => 'Esta intervenção já está vinculada ao equipamento.']);
            }
            if (EquipmentControl::query()->where('inventory_item_id', $validated['equipment_id'])->where('state', 'retired')->exists()) {
                throw ValidationException::withMessages(['equipment_id' => 'Reabra o equipamento retirado antes de planear uma intervenção.']);
            }
            $executed = $task->is_executed;
            $completing = (bool) $validated['is_executed'] && ! $task->is_executed;
            $task->fill(Arr::only($validated, MaintenanceTaskValidation::EDITABLE_FIELDS));
            if ($executed && $task->isDirty(array_diff(MaintenanceTaskValidation::EDITABLE_FIELDS, ['obs', 'cost']))) {
                throw ValidationException::withMessages(['is_executed' => 'A execução está fechada. Registe uma nova intervenção para corrigir o resultado.']);
            }
            if (! $executed && ! $task->executed_by_supplier && (! $task->exists || $task->isDirty(['supplier_id', 'executed_by_supplier']))) {
                $task->supplier_id = null;
            }
            if ($active && $task->isDirty(['supplier_id', 'executed_by_supplier', 'due_date'])) {
                throw ValidationException::withMessages(['supplier_id' => 'Interrompa primeiro a intervenção para alterar o prestador ou a data.']);
            }
            if (! $executed && ! $active && (! $task->exists || $task->isDirty(['supplier_id', 'executed_by_supplier', 'equipment_id', 'due_date', 'is_planned']))) {
                app(SupplierQualification::class)->service($labId, $task, $category->code);
            }
            if (! $task->exists) {
                $task->previous_task_id = $evidence['previous_task_id'] ?? null;
                $task->maintenance_task_year = now()->year;
            }
            if (! $task->exists || $task->isDirty(['due_date', 'periodicity', 'periodicity_unit'])) {
                $task->next_date = $task->periodicity && $task->periodicity_unit
                    ? Carbon::parse($task->due_date)->addUnit($task->periodicity_unit, (int) $task->periodicity, false)
                    : null;
            }
            if ($completing) {
                $task->is_executed = false;
            }
            if (! $task->exists || $task->isDirty()) {
                abort_unless($task->save(), 409, 'Não foi possível guardar a tarefa. Nenhuma alteração foi guardada.');
            }
            if ($completing) {
                $this->complete->execute($userId, $labId, [$task->id], $validated['performed_on'] ?? null, $evidence);
                $task->refresh();
            }
            $this->access->operator($userId, $labId, $permission);

            return $task;
        }, 3);
    }
}
