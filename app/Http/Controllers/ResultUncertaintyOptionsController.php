<?php

namespace App\Http\Controllers;

use App\Models\UncertaintyBudget;
use App\Services\ResultUncertainty;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ResultUncertaintyOptionsController extends Controller
{
    public function __invoke(Request $request, SampleLaboratoryAccess $access, ResultUncertainty $uncertainty): JsonResponse
    {
        abort_unless($request->user()->canAny(['insert_results', 'view_results', 'verify_results', 'approve_results']), 403);
        $lab = $access->activeLabId();
        abort_if($request->has('context_lab_id') && $request->integer('context_lab_id') !== $lab, 409);

        return response()->json(UncertaintyBudget::where('lab_id', $lab)->whereNotNull('approved_result')->whereNull('withdrawal')
            ->with(['sources' => fn ($rows) => $rows->where('lab_id', $lab)])->orderBy('title')->get()
            ->map(fn (UncertaintyBudget $budget): ?array => $uncertainty->option($budget))->filter()->values())
            ->header('Cache-Control', 'private, no-store');
    }
}
