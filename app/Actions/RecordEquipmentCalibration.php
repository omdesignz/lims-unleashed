<?php

namespace App\Actions;

use App\Models\InventoryItem;
use App\Models\MaintenanceCategory;
use App\Models\MaintenanceTask;
use App\Services\CalibrationTraceUsage;
use App\Services\LaboratoryWorkflowMutationAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A calibration recorded from the equipment itself. It becomes a completed task in the
 * maintenance record, and completing that task is what moves the equipment's dates.
 */
class RecordEquipmentCalibration
{
    public const CATEGORIES = ['external' => 'CAL_EXT', 'internal' => 'CAL_INT'];

    public const OUTCOMES = ['passed' => 'Aprovada', 'adjusted' => 'Aprovada com ajuste', 'failed' => 'Reprovada', 'pending' => 'Aguarda decisão'];

    public function __construct(private readonly SaveMaintenanceTask $saveTask) {}

    public static function allowed(Request $request): bool
    {
        return ! $request->session()->has('impersonate')
            && $request->user()->can('add_maintenance_tasks') && $request->user()->can('edit_maintenance_tasks');
    }

    /** @param array<string, mixed> $data */
    public function execute(int $userId, int $labId, InventoryItem $item, array $data): MaintenanceTask
    {
        if (empty($data['reference_ids'])) {
            return $this->record($userId, $labId, $item, $data);
        }

        return DB::transaction(function () use ($userId, $labId, $item, $data): MaintenanceTask {
            $actor = app(LaboratoryWorkflowMutationAccess::class)->operator($userId, $labId, 'view_calibrations');
            abort_unless(! session()->has('impersonate') && $actor->can('view_iequipments') && (int) $item->lab_id === $labId, 403);
            $usage = app(CalibrationTraceUsage::class);
            $ids = array_map('intval', $data['reference_ids']);
            $references = $usage->resolve($labId, $ids, $data['calibration_date'], $item->id);
            $data['standards_used'] = $references->map(fn (array $ref): string => $ref['code'].' · '.$ref['certificate']['number'])
                ->push($data['standards_used'] ?? null)->filter()->implode(', ');
            $task = $this->record($userId, $labId, $item, $data);
            $usage->record($labId, $ids, $userId, $data['calibration_date'], ['task_id' => $task->id]);

            return $task;
        });
    }

    /** @param array<string,mixed> $data */
    private function record(int $userId, int $labId, InventoryItem $item, array $data): MaintenanceTask
    {
        $category = $this->category($labId, $data['kind']);
        if (! $category) {
            throw ValidationException::withMessages([
                'kind' => 'Crie primeiro a categoria de manutenção com o código '.self::CATEGORIES[$data['kind']].'.',
            ]);
        }
        $decision = match ($data['outcome']) {
            'failed' => 'rejected', 'pending' => 'pending', default => 'approved',
        };
        $next = $decision === 'approved' ? $data['next_calibration_date'] : null;
        $months = $data['interval_months'] ?? null;
        $supplierId = $data['supplier_id'] ?? null;

        return $this->saveTask->execute($userId, $labId, [
            'name' => 'Calibração de '.mb_substr($item->name, 0, 240),
            'category_id' => $category->id,
            'equipment_id' => $item->id,
            'due_date' => $data['calibration_date'],
            'performed_on' => $data['calibration_date'],
            'periodicity' => $months ?? ($next ? (int) CarbonImmutable::parse($data['calibration_date'])->diffInDays($next) : null),
            'periodicity_unit' => $months ? 'months' : ($next ? 'days' : null),
            'executed_by_supplier' => $supplierId !== null,
            'supplier_id' => $supplierId,
            'is_planned' => false,
            'is_executed' => true,
            'acceptance_criteria' => $data['tolerance'] ?? null,
            'range' => $data['range'] ?? null,
            'calibration_status' => $decision,
            'calibration_certificate_no' => $data['certificate_number'] ?? null,
            'result' => $this->result($data),
            'obs' => $data['notes'] ?? null,
        ], evidence: $data);
    }

    /** @return array{external: bool, internal: bool} */
    public function kinds(int $labId): array
    {
        return array_map(fn (string $kind): bool => $this->category($labId, $kind) !== null,
            ['external' => 'external', 'internal' => 'internal']);
    }

    private function category(int $labId, string $kind): ?MaintenanceCategory
    {
        return MaintenanceCategory::query()->availableToLaboratory($labId)->where('code', self::CATEGORIES[$kind])
            ->orderByRaw('lab_id ASC NULLS LAST')->first();
    }

    /** @param array<string, mixed> $data */
    private function result(array $data): string
    {
        return collect([
            self::OUTCOMES[$data['outcome']],
            'Executada por '.$data['performed_by'],
            filled($data['measurement_before'] ?? null) ? 'Erro encontrado: '.$data['measurement_before'] : null,
            filled($data['measurement_after'] ?? null) ? 'Erro depois do ajuste: '.$data['measurement_after'] : null,
            filled($data['standards_used'] ?? null) ? 'Padrões: '.$data['standards_used'] : null,
        ])->filter()->implode('. ').'.';
    }
}
