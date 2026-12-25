<?php

namespace App\Support;

use App\Models\InventoryItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EquipmentMetrologyGate
{
    /** @var array<string, string> */
    public const STATUS_LABELS = [
        'not_required' => 'Sem controlo metrológico',
        'validated' => 'Calibração válida',
        'review_due' => 'Calibração a vencer',
        'hold' => 'Calibração vencida',
        'incomplete' => 'Dados metrológicos incompletos',
    ];

    /**
     * What is recorded with a result about the equipment used: its identity and
     * metrological state at the time it was cited. An existing record for the
     * same equipment is kept, so later stages do not rewrite the evidence.
     *
     * @param  array<string, mixed>|null  $existing
     * @param  Collection<int,InventoryItem>|null  $checked
     * @return array<string, mixed>
     */
    public function evidence(?int $equipmentId, int $labId, ?array $existing = null, ?Collection $checked = null): array
    {
        if (! $equipmentId) {
            return ['equipment_id' => null];
        }

        if ((int) data_get($existing, 'equipment_id') === $equipmentId && filled(data_get($existing, 'recorded_at'))) {
            return $existing;
        }

        $item = $checked !== null ? $checked->get($equipmentId) : InventoryItem::forLaboratory($labId)->equipment()->with(EquipmentStatus::SUMMARY)->find($equipmentId);

        if (! $item || (int) $item->lab_id !== $labId) {
            return ['equipment_id' => $equipmentId];
        }

        $control = $item->equipmentControl;

        return [
            'equipment_id' => $item->id,
            'name' => $item->name,
            'code' => $item->internal_code ?: $item->code,
            'metrology_status' => $item->metrology_status,
            'calibrated_on' => $item->last_calibration_date?->toDateString(),
            'next_calibration_date' => $item->next_calibration_date?->toDateString(),
            'recorded_at' => now()->toIso8601String(),
            ...($control && $control->lab_id === $labId ? ['control' => [
                'reference' => $control->reference(), 'state' => $control->state,
                'verified_on' => $control->verified_on?->toDateString(),
                'verification_due_on' => $control->verification_due_on?->toDateString(),
            ]] : []),
        ];
    }

    /** @param list<array<string,mixed>> $results
     * @return Collection<int,InventoryItem> Equipment checked in this transaction, indexed by id.
     */
    public function ensureResultsReady(array $results, int $labId): Collection
    {
        $equipmentIds = collect($results)
            ->pluck('equipment_id')
            ->filter()
            ->unique()
            ->values();

        if ($equipmentIds->isEmpty()) {
            return collect();
        }

        $equipment = InventoryItem::forLaboratory($labId)
            ->equipment()
            ->whereIn('id', $equipmentIds)->orderBy('id')
            ->when(DB::transactionLevel() > 0, fn ($query) => $query->lockForUpdate())
            ->with(EquipmentStatus::SUMMARY)->get()
            ->keyBy('id');

        foreach ($results as $index => $result) {
            $equipmentId = $result['equipment_id'] ?? null;

            if (! $equipmentId) {
                continue;
            }

            $item = $equipment->get($equipmentId);

            if (! $item) {
                throw ValidationException::withMessages([
                    "results.{$index}.equipment_id" => 'O equipamento seleccionado não foi encontrado.',
                ]);
            }

            $state = EquipmentStatus::summary($item);
            if (! $state['ready']) {
                throw ValidationException::withMessages([
                    "results.{$index}.equipment_id" => sprintf(
                        'O equipamento %s não está disponível. %s',
                        $item->name,
                        $state['calibration_issue'] ?? $state['label'].'.'
                    ),
                ]);
            }
        }

        return $equipment;
    }
}
