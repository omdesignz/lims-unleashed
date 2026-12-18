<?php

namespace App\Support;

use App\Models\InventoryItem;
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
     * @return array<string, mixed>
     */
    public function evidence(?int $equipmentId, int $labId, ?array $existing = null): array
    {
        if (! $equipmentId) {
            return ['equipment_id' => null];
        }

        if ((int) data_get($existing, 'equipment_id') === $equipmentId && filled(data_get($existing, 'recorded_at'))) {
            return $existing;
        }

        $item = InventoryItem::forLaboratory($labId)->equipment()->find($equipmentId);

        if (! $item) {
            return ['equipment_id' => $equipmentId];
        }

        return [
            'equipment_id' => $item->id,
            'name' => $item->name,
            'code' => $item->internal_code ?: $item->code,
            'metrology_status' => $item->metrology_status,
            'next_calibration_date' => $item->next_calibration_date?->toDateString(),
            'recorded_at' => now()->toIso8601String(),
        ];
    }

    public function ensureResultsReady(array $results, int $labId): void
    {
        $equipmentIds = collect($results)
            ->pluck('equipment_id')
            ->filter()
            ->unique()
            ->values();

        if ($equipmentIds->isEmpty()) {
            return;
        }

        $equipment = InventoryItem::forLaboratory($labId)
            ->equipment()
            ->whereIn('id', $equipmentIds)
            ->get()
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

            if (! $item->is_metrologically_ready) {
                throw ValidationException::withMessages([
                    "results.{$index}.equipment_id" => sprintf(
                        'O equipamento %s não está liberado para ensaio. Estado metrológico actual: %s.',
                        $item->name,
                        $item->metrology_status
                    ),
                ]);
            }
        }
    }
}
