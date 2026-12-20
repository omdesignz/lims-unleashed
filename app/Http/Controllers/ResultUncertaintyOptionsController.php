<?php

namespace App\Http\Controllers;

use App\Models\UncertaintyBudget;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The uncertainty budgets approved in the active laboratory, offered to whoever records a
 * result. A budget under revision goes on answering with what was last approved.
 */
class ResultUncertaintyOptionsController extends Controller
{
    public function __invoke(Request $request, SampleLaboratoryAccess $access): JsonResponse
    {
        abort_unless($request->user()->can('insert_results') || $request->user()->can('view_results'), 403);

        return response()->json(UncertaintyBudget::query()->where('lab_id', $access->activeLabId())
            ->whereNotNull('approved_result')->whereNotNull('parameter_id')->orderBy('title')->get()
            ->map(fn (UncertaintyBudget $budget): array => [
                ...$budget->only(['id', 'parameter_id', 'title', 'method', 'matrix', 'approved_result']), 'reference' => $budget->reference(),
            ])->values());
    }
}
