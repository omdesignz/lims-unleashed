<?php

namespace App\Actions;

use App\Models\EquipmentControl;
use App\Models\MaintenanceTask;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\SupplierQualification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UpdateMaintenanceTaskLifecycle
{
    public function __construct(
        private readonly LaboratoryWorkflowMutationAccess $access,
        private readonly SaveMaintenanceTask $save,
    ) {}

    /** @param list<int> $taskIds */
    public function execute(int $userId, int $labId, array $taskIds, string $action, ?string $newDate = null): void
    {
        Validator::make(['task_ids' => $taskIds, 'action' => $action, 'new_date' => $newDate], [
            'task_ids' => ['required', 'array', 'min:1', 'max:100'],
            'task_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'action' => ['required', Rule::in(['reschedule', 'delete', 'restore'])],
            'new_date' => ['nullable', 'required_if:action,reschedule', 'date_format:Y-m-d'],
        ])->validate();

        DB::transaction(function () use ($userId, $labId, $taskIds, $action, $newDate): void {
            abort_if(request()->hasSession() && request()->session()->has('impersonate'), 403);
            $permission = match ($action) {
                'delete' => 'delete_maintenance_tasks',
                'restore' => 'restore_maintenance_tasks',
                'reschedule' => 'edit_maintenance_tasks',
            };
            $this->access->operator($userId, $labId, $permission);
            $tasks = MaintenanceTask::forLaboratory($labId)
                ->when($action !== 'reschedule', fn ($query) => $query->withTrashed())
                ->whereKey($taskIds)->orderBy('id')->lockForUpdate()->get();
            abort_unless($tasks->count() === count($taskIds), 404);

            foreach ($tasks as $task) {
                if ($action === 'delete' && ! $task->trashed()) {
                    $control = EquipmentControl::query()->where('inventory_item_id', $task->equipment_id)->lockForUpdate()->first();
                    if ($control?->active_task_id === $task->id) {
                        throw ValidationException::withMessages(['task_ids' => 'Termine ou interrompa a intervenção em curso antes de arquivar.']);
                    }
                    if ($control?->pendingCalibrationTask() === $task->id) {
                        throw ValidationException::withMessages(['task_ids' => 'Registe a decisão da calibração pendente antes de arquivar.']);
                    }
                }
                if ($action === 'restore' && $task->trashed() && ! $task->is_executed
                    && EquipmentControl::query()->where('inventory_item_id', $task->equipment_id)->lockForUpdate()->first()?->state === 'retired') {
                    throw ValidationException::withMessages(['task_ids' => 'Reabra o equipamento antes de restaurar uma intervenção planeada.']);
                }
                if ($action === 'restore' && $task->trashed() && $task->previous_task_id
                    && MaintenanceTask::query()->where('previous_task_id', $task->previous_task_id)->exists()) {
                    throw ValidationException::withMessages(['task_ids' => 'A próxima intervenção já foi planeada.']);
                }
                if ($action === 'reschedule') {
                    $this->save->execute($userId, $labId, ['due_date' => $newDate], $task->id);
                } elseif ($action === 'delete' && ! $task->trashed()) {
                    abort_unless($task->delete(), 409, 'Não foi possível arquivar todas as tarefas. Nenhuma alteração foi guardada.');
                } elseif ($action === 'restore' && $task->trashed()) {
                    if (! $task->is_executed && $task->executed_by_supplier) {
                        app(SupplierQualification::class)->service($labId, $task, $task->category?->code);
                    }
                    abort_unless($task->restore(), 409, 'Não foi possível restaurar todas as tarefas. Nenhuma alteração foi guardada.');
                }
            }
            $this->access->operator($userId, $labId, $permission);
        }, 3);
    }
}
