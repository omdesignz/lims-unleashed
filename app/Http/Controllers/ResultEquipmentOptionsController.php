<?php

namespace App\Http\Controllers;

use App\Models\InventoryItem;
use App\Services\SampleLaboratoryAccess;
use App\Support\EquipmentMetrologyGate;
use App\Support\EquipmentStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Equipment an analyst may cite when recording a result: the active
 * laboratory's equipment, each with its metrological state, so equipment that
 * is not released for testing is visible before the result is submitted.
 */
class ResultEquipmentOptionsController extends Controller
{
    public function __invoke(Request $request, SampleLaboratoryAccess $access): JsonResponse
    {
        abort_unless($request->user()->can('insert_results') || $request->user()->can('view_results'), 403);
        $validated = $request->validate(['q' => ['nullable', 'string', 'max:100']]);
        $search = trim((string) ($validated['q'] ?? ''));

        $equipment = InventoryItem::forLaboratory($access->activeLabId())
            ->equipment()->with(EquipmentStatus::SUMMARY)
            ->when($search !== '', function (Builder $query) use ($search): void {
                $pattern = '%'.addcslashes($search, '%_\\').'%';
                $query->where(fn (Builder $matches) => $matches
                    ->whereLike('name', $pattern)->orWhereLike('internal_code', $pattern)->orWhereLike('code', $pattern)->orWhereLike('serial_number', $pattern));
            })
            ->orderBy('name')
            ->limit(25)
            ->get();

        return response()->json($equipment->map(function (InventoryItem $item): array {
            $state = EquipmentStatus::summary($item);

            return [
                'value' => $item->id,
                'label' => trim(($item->internal_code ?: $item->code ?: '').' '.$item->name),
                'name' => $item->name,
                'code' => $item->internal_code ?: $item->code,
                'ready' => $state['ready'],
                'verification_due_on' => $state['due_on'],
                'metrology_status' => $item->metrology_status,
                'metrology_label' => $state['ready'] || $state['key'] === 'calibration' && ! $item->equipmentControl
                    ? EquipmentMetrologyGate::STATUS_LABELS[$item->metrology_status] ?? $item->metrology_status
                    : $state['calibration_issue'] ?? $state['label'],
                'next_calibration_date' => $item->next_calibration_date?->toDateString(),
            ];
        })->values())->header('Cache-Control', 'private, no-store');
    }
}
