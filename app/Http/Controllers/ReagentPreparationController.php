<?php

namespace App\Http\Controllers;

use App\Actions\RecordReagentPreparation;
use App\Actions\RegisterRawMaterialSamples;
use App\Http\Requests\RecordQualityReagentRequest;
use App\Http\Requests\StoreReagentPreparationRequest;
use App\Services\ReagentQualityControl;
use App\Services\ReagentRegister;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ReagentPreparationController extends Controller
{
    public function __construct(private readonly SampleLaboratoryAccess $access) {}

    public function create(Request $request, ReagentRegister $register): Response
    {
        $inputs = $request->validate([
            'item' => ['nullable', 'integer', 'min:1'],
            'source' => ['nullable', 'integer', 'min:1'],
            'repeat' => ['nullable', 'integer', 'min:1', 'prohibits:item,source'],
        ]);

        return Inertia::render('VAPInventory/Reagents/Prepare', $register->form(
            $this->access->activeLabId(), $request->user(), $inputs['item'] ?? null, $inputs['source'] ?? null, $inputs['repeat'] ?? null
        ));
    }

    public function sources(Request $request, ReagentRegister $register): JsonResponse
    {
        $lab = $this->access->activeLabId();
        $inputs = $request->validate([
            'context_lab_id' => ['required', 'integer', Rule::in([$lab])],
            'search' => ['nullable', 'string', 'max:255'],
            'quality' => ['nullable', 'boolean'],
        ]);

        return response()->json($register->search($lab, $request->user(), $inputs['search'] ?? '', $request->boolean('quality')));
    }

    public function controls(Request $request, ReagentQualityControl $control): JsonResponse
    {
        $lab = $this->access->activeLabId();
        abort_unless(ReagentQualityControl::canRecord($request->user()), 403);
        $inputs = $request->validate([
            'context_lab_id' => ['required', 'integer', Rule::in([$lab])],
            'search' => ['nullable', 'string', 'max:120'],
            'entry' => ['nullable', 'integer', 'min:1', 'prohibits:search'],
        ]);

        return response()->json($control->choices($lab, $inputs['search'] ?? '', $inputs['entry'] ?? null))
            ->header('Cache-Control', 'no-store, private');
    }

    public function store(StoreReagentPreparationRequest $request, RecordReagentPreparation $prepare, RegisterRawMaterialSamples $register): RedirectResponse
    {
        $batch = $prepare->execute($this->access->activeLabId(), $request->user()->id, $request->values());
        $samples = $register->afterReceipt($request->user(), [$batch]);

        return to_route('vap-inventory.lots.show', $batch->id)->with('success', $samples
            ? 'Preparação registada. Amostras de controlo: '.implode(', ', $samples).'.'
            : 'Preparação registada. Consulte o estado do lote antes de utilizar.');
    }

    public function quality(RecordQualityReagentRequest $request, int $entry, ReagentQualityControl $control): RedirectResponse
    {
        $control->record($this->access->activeLabId(), $request->user()->id, $entry, $request->validated());

        $destination = $request->boolean('open_control')
            ? to_route('vap_samples.internal_qc', ['stage' => 'all', 'sample' => $entry])
            : back();

        return $destination->with('toast', ['title' => 'Consumo registado', 'message' => 'O lote e o movimento ficam associados a este controlo.']);
    }
}
