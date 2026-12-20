<?php

namespace App\Support\Reports;

use App\Models\MaintenanceTask;
use App\Models\User;
use Illuminate\Support\Collection;

final class EquipmentReport extends LaboratoryReport
{
    public function key(): string
    {
        return 'equipment';
    }

    public function title(): string
    {
        return 'Equipamento e manutenção';
    }

    public function question(): string
    {
        return 'Se a manutenção e a calibração do equipamento foram feitas, e quanto custaram.';
    }

    public function group(): string
    {
        return 'Recursos';
    }

    public function allows(User $reader): bool
    {
        return $reader->can('view_maintenance_tasks');
    }

    public function write(ReportSheet $sheet, ReportScope $scope): void
    {
        $period = $scope->period;
        $tasks = $this->tasks($scope);
        $then = $this->tasks($scope->before());
        $late = $tasks->filter($this->isLate(...));
        $coming = MaintenanceTask::query()->forLaboratory($scope->labId)->where('is_executed', false)->whereBetween('due_date', [today()->toDateString(), today()->addDays(60)->toDateString()])
            ->with(['equipment:id,name,internal_code', 'category:id,name'])->orderBy('due_date')->get();

        $sheet->figure('Tarefas previstas', $tasks->count(), 'count', $then->count());
        $sheet->figure('Feitas', $this->share($tasks->where('is_executed', true)->count(), $tasks->count()), 'percent', $this->share($then->where('is_executed', true)->count(), $then->count()), 'more', $tasks->where('is_executed', true)->count().' de '.$tasks->count());
        $sheet->figure('Em atraso', $late->count(), 'count', null, 'less', '', $late->isNotEmpty());
        $sheet->figure('Custo', (float) $tasks->sum('cost'), 'currency', (float) $then->sum('cost'));
        $sheet->figure('Nos próximos 60 dias', $coming->count(), 'count');

        if ($late->isNotEmpty()) {
            $machines = $late->pluck('equipment_id')->unique()->count();
            $sheet->finding($this->counted($late->count(), 'tarefa está', 'tarefas estão').' em atraso, em '.$this->counted($machines, 'equipamento', 'equipamentos').'.', 'bad');
        }

        $steps = array_keys($period->steps());
        $inStep = $tasks->groupBy(fn (MaintenanceTask $task): string => $period->stepOf($task->due_date));
        $per = fn (callable $is): array => array_map(fn (string $step): int => ($inStep[$step] ?? collect())->filter($is)->count(), $steps);
        $sheet->chart('Tarefas pela data prevista', 'column', array_values($period->steps()), [
            ['name' => 'Feitas', 'data' => $per(fn (MaintenanceTask $task): bool => $task->is_executed), 'tone' => 'ok'],
            ['name' => 'Em atraso', 'data' => $per($this->isLate(...)), 'tone' => 'bad'],
            ['name' => 'Por fazer', 'data' => $per(fn (MaintenanceTask $task): bool => ! $task->is_executed && ! $this->isLate($task)), 'tone' => 'neutral'],
        ], 'count', true);

        $sheet->table('Por equipamento', ['name' => ['Equipamento'], 'code' => ['Código'], 'tasks' => ['Tarefas', 'count'], 'done' => ['Feitas', 'count'], 'late' => ['Em atraso', 'count'], 'cost' => ['Custo', 'currency']],
            $tasks->groupBy('equipment_id')->map(fn (Collection $own): array => [
                'name' => $own->first()->equipment?->name ?? 'Sem equipamento', 'code' => $own->first()->equipment?->internal_code, 'tasks' => $own->count(),
                'done' => $own->where('is_executed', true)->count(), 'late' => $own->filter($this->isLate(...))->count(), 'cost' => (float) $own->sum('cost'),
            ])->sortBy([['late', 'desc'], ['tasks', 'desc'], ['name', 'asc']]));
        $columns = ['number' => ['Tarefa'], 'equipment' => ['Equipamento'], 'kind' => ['Categoria'], 'what' => ['O que fazer'], 'due' => ['Data prevista', 'date']];
        $line = fn (MaintenanceTask $task): array => ['number' => $task->maintenance_task_no, 'equipment' => $task->equipment?->name, 'kind' => $task->category?->name, 'what' => $task->name, 'due' => $task->due_date];
        $sheet->table('Em atraso', $columns, $late->sortBy('due_date')->map($line));
        $sheet->table('Nos próximos 60 dias', $columns, $coming->map($line));
    }

    /** @return Collection<int, MaintenanceTask> */
    private function tasks(ReportScope $scope): Collection
    {
        return MaintenanceTask::query()->forLaboratory($scope->labId)->whereBetween('due_date', $scope->period->dates())->with(['equipment:id,name,internal_code', 'category:id,name'])->get();
    }

    private function isLate(MaintenanceTask $task): bool
    {
        return ! $task->is_executed && $task->due_date->isBefore(today());
    }
}
