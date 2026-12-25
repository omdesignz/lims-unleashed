<?php

namespace App\Http\Controllers;

use App\Actions\SaveProficiencyPlan;
use App\Http\Requests\ProficiencyPlanRequest;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Http\RedirectResponse;

final class ProficiencyPlanController extends Controller
{
    public function save(ProficiencyPlanRequest $request, SaveProficiencyPlan $action, SampleLaboratoryAccess $access, ?int $plan = null): RedirectResponse
    {
        $record = $action->execute($request->user()->id, $access->activeLabId(), $plan, $request->validated());

        return back()->with('success', match ($request->validated('operation')) {
            'pause' => "{$record->parameter} suspenso no plano.",
            'resume' => "{$record->parameter} retomado no plano.",
            default => "Plano de {$record->parameter} guardado.",
        });
    }
}
