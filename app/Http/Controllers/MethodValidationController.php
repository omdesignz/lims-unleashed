<?php

namespace App\Http\Controllers;

use App\Http\Requests\MethodValidationRequest;
use App\Models\MethodValidation;
use App\Models\MethodValidationStudy;
use App\Models\Parameter;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\SampleLaboratoryAccess;
use App\Settings\GeneralSettings;
use App\Support\MethodValidationCalculation;
use App\Support\PdfResponse;
use App\Support\QualityRecords;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use PDF;

final class MethodValidationController extends Controller
{
    /** Changing one of these changes what was approved. */
    private const SCOPE = ['parameter_id', 'method', 'matrix', 'unit', 'range_min', 'range_max', 'requirements', 'kind'];

    /** What is usually studied: a method already published only has to be confirmed here. */
    private const STARTERS = [
        'verification' => ['repeatability', 'trueness', 'detection_limit'],
        'validation' => ['selectivity', 'linearity', 'detection_limit', 'repeatability', 'intermediate_precision', 'trueness', 'robustness'],
    ];

    public function __construct(
        private readonly SampleLaboratoryAccess $access,
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly QualityRecords $records,
    ) {}

    public function index(Request $request): Response
    {
        abort_unless($request->user()->canAny(MethodValidation::READ), 403);
        $labId = $this->access->activeLabId();
        $canManage = $this->canManage($request);

        return Inertia::render('QMS/MethodValidations', [
            'canManage' => $canManage, 'labId' => $labId,
            'validations' => MethodValidation::query()->where('lab_id', $labId)->with(['parameter:id,name,code', 'studies', 'responsible:id,name', 'approvedBy:id,name'])->orderBy('title')->orderBy('id')->get()->map($this->card(...)),
            'characteristics' => MethodValidationCalculation::CHARACTERISTICS,
            'kinds' => MethodValidation::KINDS,
            ...($canManage ? $this->choices($labId) : []),
        ]);
    }

    public function show(Request $request, int $validation): Response
    {
        $validation = $this->find($request, $validation);
        $canManage = $this->canManage($request);

        return Inertia::render('QMS/MethodValidation', [
            'canManage' => $canManage,
            'validation' => [
                ...$this->card($validation), ...$validation->only(['lab_id', 'parameter_id', 'range_min', 'range_max', 'requirements', 'responsible_id', 'conclusion']), 'revision' => $validation->revision(),
            ],
            'studies' => $validation->studies->map(fn (MethodValidationStudy $study): array => [
                ...$study->only(['id', 'characteristic', 'title', 'readings', 'reference_value', 'reference_uncertainty', 'limit_min', 'limit_max', 'judged', 'notes', 'performed_by_id']),
                'performed_at' => $study->performed_at?->toDateString(), 'performed_by' => $study->performedBy?->name, 'revision' => $study->revision(), 'result' => $study->result(),
            ]),
            'characteristics' => MethodValidationCalculation::CHARACTERISTICS,
            'kinds' => MethodValidation::KINDS,
            'suggested' => array_values(array_diff(self::STARTERS[$validation->kind], $validation->studies->pluck('characteristic')->all())),
            'history' => $validation->recentHistory(),
            ...($canManage ? $this->choices($validation->lab_id) : []),
        ]);
    }

    public function store(MethodValidationRequest $request): RedirectResponse
    {
        $validation = $this->records->create($request, MethodValidation::class, [...$request->values(), 'created_by_id' => $request->user()->id], 'Abriu o estudo do método');

        return to_route('method-validations.show', $validation)->with('success', 'Estudo aberto.');
    }

    public function update(MethodValidationRequest $request, int $validation): RedirectResponse
    {
        $this->records->change($request, MethodValidation::class, $validation, 'updated', 'Alterou o estudo', function (MethodValidation $validation) use ($request): void {
            $validation->fill($request->values());
            if ($validation->status === MethodValidation::APPROVED && $validation->isDirty(self::SCOPE)) {
                $validation->fill(['status' => MethodValidation::DRAFT, 'approved_at' => null, 'approved_by_id' => null]);
            }
        });

        return back()->with('success', 'Estudo guardado.');
    }

    public function approve(MethodValidationRequest $request, int $validation): RedirectResponse
    {
        $this->records->change($request, MethodValidation::class, $validation, 'approved', 'Aprovou o método para uso', function (MethodValidation $validation) use ($request): void {
            $results = $validation->studies()->get()->map(fn (MethodValidationStudy $study): array => ['name' => $this->name($study), ...$study->result()]);
            $open = $results->whereNull('meets');
            $failed = $results->where('meets', false);
            match (true) {
                $results->isEmpty() => throw ValidationException::withMessages(['approval' => 'Ainda não há nenhuma característica estudada.']),
                $open->isNotEmpty() => throw ValidationException::withMessages(['approval' => 'Falta concluir: '.$open->pluck('name')->implode(', ').'.']),
                $failed->isNotEmpty() => throw ValidationException::withMessages(['approval' => 'O método não cumpre: '.$failed->pluck('name')->implode(', ').'. Restrinja o uso ou repita o estudo.']),
                default => null,
            };
            $validation->fill([...$request->values(), 'status' => MethodValidation::APPROVED, 'approved_at' => now(), 'approved_by_id' => $request->user()->id]);
        });

        return back()->with('success', 'Método aprovado para uso.');
    }

    public function destroy(MethodValidationRequest $request, int $validation): RedirectResponse
    {
        $this->records->archive($request, MethodValidation::class, $validation, 'Arquivou o estudo');

        return to_route('method-validations.index')->with('success', 'Estudo arquivado.');
    }

    public function storeStudy(MethodValidationRequest $request, int $validation): RedirectResponse
    {
        DB::transaction(function () use ($request, $validation): void {
            $validation = $this->lock($validation);
            $this->records->create($request, MethodValidationStudy::class, [...$request->values(), 'validation_id' => $validation->id], 'Registou uma característica do método');
            $validation->reopen($request->user());
        });

        return back()->with('success', 'Característica guardada.');
    }

    public function updateStudy(MethodValidationRequest $request, int $validation, int $study): RedirectResponse
    {
        DB::transaction(function () use ($request, $validation, $study): void {
            $validation = $this->lock($validation);
            $changed = false;
            $this->records->change($request, MethodValidationStudy::class, $study, 'updated', 'Alterou uma característica do método', function (MethodValidationStudy $study) use ($request, $validation, &$changed): void {
                abort_unless($study->validation_id === $validation->id, 404);
                $changed = $study->fill($request->values())->isDirty(MethodValidationStudy::FIGURES);
            });
            if ($changed) {
                $validation->reopen($request->user());
            }
        });

        return back()->with('success', 'Característica guardada.');
    }

    public function destroyStudy(MethodValidationRequest $request, int $validation, int $study): RedirectResponse
    {
        DB::transaction(function () use ($request, $validation, $study): void {
            $validation = $this->lock($validation);
            $this->records->archive($request, MethodValidationStudy::class, $study, 'Retirou uma característica do método', fn (MethodValidationStudy $study) => abort_unless($study->validation_id === $validation->id, 404));
            $validation->reopen($request->user());
        });

        return back()->with('success', 'Característica retirada.');
    }

    public function exportPdf(Request $request, int $validation): HttpResponse
    {
        $validation = $this->find($request, $validation);

        return PdfResponse::download(PDF::loadView('PDFs.method-validation', [
            'validation' => $validation, 'names' => $validation->studies->mapWithKeys(fn (MethodValidationStudy $study): array => [$study->id => $this->name($study)]), 'settings' => app(GeneralSettings::class),
        ]), 'validacao-'.$validation->reference().'-'.now()->format('Ymd-His').'.pdf');
    }

    private function name(MethodValidationStudy $study): string
    {
        return $study->title ?: MethodValidationCalculation::CHARACTERISTICS[$study->characteristic];
    }

    private function lock(int $id): MethodValidation
    {
        return MethodValidation::query()->where('lab_id', $this->access->activeLabId())->lockForUpdate()->findOrFail($id);
    }

    /** @return array<string, mixed> */
    private function card(MethodValidation $validation): array
    {
        return [
            ...$validation->only(['id', 'title', 'kind', 'method', 'matrix', 'unit', 'range_min', 'range_max', 'status']), 'reference' => $validation->reference(),
            'parameter' => $validation->parameter?->only(['id', 'name', 'code']), 'responsible' => $validation->responsible?->name,
            'approved_at' => $validation->approved_at?->toIso8601String(), 'approved_by' => $validation->approvedBy?->name,
            'review_due_at' => $validation->review_due_at?->toDateString(), 'review_late' => (bool) $validation->review_due_at?->isBefore(today()),
            'progress' => $validation->studies->map(fn (MethodValidationStudy $study): array => ['id' => $study->id, 'name' => $this->name($study), 'meets' => $study->result()['meets']]),
        ];
    }

    /** @return array<string, mixed> */
    private function choices(int $labId): array
    {
        return [
            'people' => $this->ownership->eligibleUsers($labId)->orderBy('name')->get(['id', 'name']),
            'parameters' => Parameter::query()->orderBy('name')->get(['id', 'name', 'code']),
        ];
    }

    private function canManage(Request $request): bool
    {
        return $request->user()->can(MethodValidation::MANAGE) && ! $request->session()->has('impersonate');
    }

    private function find(Request $request, int $id): MethodValidation
    {
        abort_unless($request->user()->canAny(MethodValidation::READ), 403);

        return MethodValidation::query()->where('lab_id', $this->access->activeLabId())
            ->with(['parameter:id,name,code', 'studies.performedBy:id,name', 'responsible:id,name', 'approvedBy:id,name', 'lab:id,name'])->findOrFail($id);
    }
}
