<?php

namespace App\Actions;

use App\Models\EquipmentControl;
use App\Models\InventoryItem;
use App\Models\MaintenanceTask;
use App\Services\EquipmentServiceHistory;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\SupplierQualification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CompleteMaintenanceTasks
{
    public function __construct(private readonly LaboratoryWorkflowMutationAccess $access, private readonly EquipmentServiceHistory $history) {}

    /** @param list<int> $taskIds @param array<string,mixed> $evidence */
    public function execute(int $userId, int $labId, array $taskIds, ?string $performedOn = null, array $evidence = []): void
    {
        DB::transaction(function () use ($userId, $labId, $taskIds, $performedOn, $evidence): void {
            abort_if(request()->hasSession() && request()->session()->has('impersonate'), 403);
            $actor = $this->access->operator($userId, $labId, 'edit_maintenance_tasks');
            $tasks = MaintenanceTask::forLaboratory($labId)->whereKey($taskIds)->orderBy('id')
                ->lockForUpdate()->with('category')->get();
            abort_unless($tasks->isNotEmpty() && $tasks->count() === count(array_unique($taskIds)), 404);
            $equipment = InventoryItem::forLaboratory($labId)->equipment()->whereKey($tasks->pluck('equipment_id')->unique())
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $activeTasks = EquipmentControl::where('lab_id', $labId)->whereIn('active_task_id', $taskIds)->pluck('active_task_id')->flip();
            foreach ($tasks as $task) {
                abort_unless($equipment->has($task->equipment_id), 404);
                if (blank($task->result)) {
                    throw ValidationException::withMessages([
                        'task_ids' => 'Registe o resultado de cada tarefa seleccionada antes de concluir. Tarefa sem resultado: '.$task->maintenance_task_no,
                    ]);
                }
            }
            foreach ($tasks as $task) {
                if ($task->is_executed) {
                    continue;
                }
                $actual = $performedOn ? Carbon::parse($performedOn)->startOfDay() : min($task->due_date ?? today(), today());
                if ($actual->gt(today())) {
                    throw ValidationException::withMessages(['performed_on' => 'A execução não pode ter data futura.']);
                }
                if ($task->executed_by_supplier && ! $activeTasks->has($task->id)) {
                    app(SupplierQualification::class)->service($labId, $task, $task->category?->code);
                }
                $scheduled = $task->due_date?->toDateString();
                $payload = ['is_executed' => true, 'previous_date' => $actual, 'due_date' => $actual];
                if ($task->periodicity && $task->periodicity_unit) {
                    $payload['due_date'] = $actual->copy()->addUnit($task->periodicity_unit, (int) $task->periodicity, false);
                    if ($task->calibration_status === 'approved' && in_array($task->category?->code, ['CAL_INT', 'CAL_EXT'], true)
                        && filled($evidence['valid_until'] ?? null)) {
                        $payload['due_date'] = Carbon::parse($evidence['valid_until']);
                    }
                    $payload['next_date'] = $payload['due_date']->copy()->addUnit($task->periodicity_unit, (int) $task->periodicity, false);
                }
                abort_unless($task->update($payload), 409, 'Não foi possível concluir todas as tarefas. Nenhuma alteração foi guardada.');
                $this->history->completed($equipment[$task->equipment_id], $task, $actor, [...$evidence, 'scheduled_on' => $scheduled]);
            }
            $this->access->operator($userId, $labId, 'edit_maintenance_tasks');
        });
    }
}
