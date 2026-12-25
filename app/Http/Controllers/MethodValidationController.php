<?php

namespace App\Http\Controllers;

use App\Actions\ManageMethodValidation;
use App\Http\Requests\MethodValidationOptionsRequest;
use App\Http\Requests\MethodValidationRequest;
use App\Models\MethodValidation;
use App\Services\MethodValidationEvidence;
use App\Services\MethodValidationRegister;
use App\Services\MethodValidationWorkflow;
use App\Services\SampleLaboratoryAccess;
use App\Settings\GeneralSettings;
use App\Support\PdfResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use PDF;

final class MethodValidationController extends Controller
{
    public function __construct(
        private readonly SampleLaboratoryAccess $access,
        private readonly MethodValidationRegister $register,
        private readonly ManageMethodValidation $manage,
    ) {}

    public function index(Request $request): Response
    {
        abort_unless($request->user()->canAny(MethodValidation::READ), 403);
        $lab = $this->access->activeLabId();

        $archive = $request->boolean('archived');

        return Inertia::render('QMS/MethodValidations', [
            'archive' => $archive, 'archivedCount' => MethodValidation::onlyTrashed()->where('lab_id', $lab)->count(),
            ...$this->register->shared($lab, $request->user()), 'validations' => $this->register->cards($lab, $archive),
        ]);
    }

    public function show(Request $request, int $validation): Response
    {
        $method = $this->find($request, $validation);

        return Inertia::render('QMS/MethodValidation', [
            ...$this->register->shared($method->lab_id, $request->user()),
            ...$this->register->dossier($method, $request->user(), $request->integer('budget')),
            ...($method->trashed() ? ['canManage' => false] : []),
        ]);
    }

    public function options(MethodValidationOptionsRequest $request, int $validation, MethodValidationEvidence $evidence): JsonResponse
    {
        $method = MethodValidation::where('lab_id', $this->access->activeLabId())->findOrFail($validation);

        return response()->json($evidence->choices($method, $request->user(), $request->validated()))
            ->header('Cache-Control', 'no-store, private');
    }

    public function store(MethodValidationRequest $request): RedirectResponse
    {
        $validation = $this->manage->create($request);

        return to_route('method-validations.show', $validation)->with('success', 'Plano criado.');
    }

    public function update(MethodValidationRequest $request, int $validation): RedirectResponse
    {
        $this->manage->change($request, $validation, 'updated', 'Alterou o plano do estudo');

        return back()->with('success', 'Plano guardado.');
    }

    public function transition(MethodValidationRequest $request, int $validation): RedirectResponse
    {
        $event = Str::afterLast($request->route()->getName(), '.');
        [$description, $message] = match ($event) {
            'start' => ['Confirmou o plano e os critérios', 'Plano confirmado. Registe os resultados.'],
            'budget' => $request->filled('budget_id')
                ? ['Associou o orçamento de incerteza', 'Orçamento associado.']
                : ['Retirou o orçamento de incerteza', 'Associação retirada.'],
            'submit' => ['Submeteu os resultados para revisão', 'Estudo enviado para revisão.'],
            'return' => ['Devolveu o estudo para correcção', 'Estudo devolvido. A fundamentação ficou no histórico.'],
            'approve' => ['Aprovou o método para uso', 'Método aprovado para uso.'],
            'replan' => ['Reabriu o plano para revisão', 'Plano reaberto. Confirme os critérios e reavalie os resultados.'],
        };
        $this->manage->change($request, $validation, $event, $description);

        return back()->with('success', $message);
    }

    public function destroy(MethodValidationRequest $request, int $validation): RedirectResponse
    {
        $this->manage->archive($request, $validation);

        return to_route('method-validations.index')->with('success', 'Estudo arquivado.');
    }

    public function study(MethodValidationRequest $request, int $validation, ?int $study = null): RedirectResponse
    {
        $operation = match (Str::afterLast($request->route()->getName(), '.')) {
            'store' => 'add', 'update' => 'criteria', 'destroy' => 'remove', 'record' => 'record', 'note' => 'note',
        };
        $this->manage->study($request, $validation, $study, $operation);

        return back()->with('success', match ($operation) {
            'remove' => 'Característica retirada.', 'record' => 'Resultados registados.', 'note' => 'Nota guardada.',
            default => 'Critério guardado.',
        });
    }

    public function exportPdf(Request $request, int $validation, GeneralSettings $settings): HttpResponse
    {
        $method = $this->find($request, $validation);

        return PdfResponse::download(PDF::loadView('PDFs.method-validation', [
            'validation' => $method, 'names' => $method->studies->mapWithKeys(fn ($study): array => [$study->id => $study->label()]),
            'settings' => $settings, 'dossier' => $this->register->dossier($method, $request->user()),
        ]), 'validacao-'.$method->reference().'-'.now()->format('Ymd-His').'.pdf')->header('Cache-Control', 'private, no-store');
    }

    private function find(Request $request, int $id): MethodValidation
    {
        abort_unless($request->user()->canAny(MethodValidation::READ), 403);
        $lab = $this->access->activeLabId();

        return MethodValidation::withTrashed()->where('lab_id', $lab)
            ->with([...MethodValidationWorkflow::relations($lab), 'lab:id,name'])->findOrFail($id);
    }
}
