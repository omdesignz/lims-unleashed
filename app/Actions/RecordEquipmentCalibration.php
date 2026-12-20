<?php

namespace App\Actions;

use App\Models\InventoryItem;
use App\Models\MaintenanceCategory;
use App\Models\MaintenanceTask;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * A calibration recorded from the equipment itself. It becomes a completed task in the
 * maintenance record, and completing that task is what moves the equipment's dates.
 */
class RecordEquipmentCalibration
{
    public const CATEGORIES = ['external' => 'CAL_EXT', 'internal' => 'CAL_INT'];

    public const OUTCOMES = ['passed' => 'Aprovada', 'adjusted' => 'Aprovada com ajuste', 'failed' => 'Reprovada'];

    public function __construct(private readonly SaveMaintenanceTask $saveTask) {}

    public static function allowed(Request $request): bool
    {
        return ! $request->session()->has('impersonate')
            && $request->user()->can('add_maintenance_tasks') && $request->user()->can('edit_maintenance_tasks');
    }

    /** @param array<string, mixed> $data */
    public function execute(int $userId, int $labId, InventoryItem $item, array $data): MaintenanceTask
    {
        $category = $this->category($labId, $data['kind']);
        if (! $category) {
            throw ValidationException::withMessages([
                'kind' => 'Crie primeiro a categoria de manutenção com o código '.self::CATEGORIES[$data['kind']].'.',
            ]);
        }
        $failed = $data['outcome'] === 'failed';
        $supplierId = $data['supplier_id'] ?? null;

        return $this->saveTask->execute($userId, $labId, [
            'name' => 'Calibração de '.mb_substr($item->name, 0, 240),
            'category_id' => $category->id,
            'equipment_id' => $item->id,
            'due_date' => $data['calibration_date'],
            // Without a period the next date stays on the day it failed, which blocks the equipment.
            'periodicity' => $failed ? null : (int) CarbonImmutable::parse($data['calibration_date'])->diffInDays($data['next_calibration_date']),
            'periodicity_unit' => $failed ? null : 'days',
            'executed_by_supplier' => $supplierId !== null,
            'supplier_id' => $supplierId,
            'is_planned' => false,
            'is_executed' => true,
            'acceptance_criteria' => $data['tolerance'] ?? null,
            'range' => $data['range'] ?? null,
            'calibration_status' => $failed ? 'rejected' : 'approved',
            'calibration_certificate_no' => $data['certificate_number'] ?? null,
            'result' => $this->result($data),
            'obs' => $data['notes'] ?? null,
        ]);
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
