<?php

namespace App\Http\Controllers;

use App\Actions\RecordEquipmentCalibration;
use App\Http\Requests\RecordEquipmentCalibrationRequest;
use App\Models\InventoryItem;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Http\RedirectResponse;

class InventoryCalibrationController extends Controller
{
    public function __construct(private readonly SampleLaboratoryAccess $laboratoryAccess) {}

    public function store(RecordEquipmentCalibrationRequest $request, InventoryItem $item, RecordEquipmentCalibration $recordCalibration): RedirectResponse
    {
        $task = $recordCalibration->execute($request->user()->id, $this->laboratoryAccess->activeLabId(), $item, $request->validated());

        return back()->with('success', match ($task->calibration_status) {
            'rejected' => "Calibração reprovada registada ({$task->maintenance_task_no}). O equipamento fica fora de uso até nova calibração.",
            'pending' => "Calibração registada ({$task->maintenance_task_no}). Aguarda decisão antes da verificação.",
            default => "Calibração registada ({$task->maintenance_task_no}). Verifique o equipamento antes de autorizar o uso.",
        });
    }
}
