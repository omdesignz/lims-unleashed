<?php

namespace App\Http\Controllers;

use App\Http\Requests\CalibrationProcedureRequest;
use App\Models\CalibrationProcedure;
use App\Services\SampleLaboratoryAccess;
use App\Support\CalibrationEngine;
use App\Support\CalibrationTemplates;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** The laboratory's own calibration procedures: points, readings, uncertainty budget and decision rule. */
class CalibrationProcedureController extends Controller
{
    public function __construct(private readonly SampleLaboratoryAccess $laboratoryAccess) {}

    public function index(Request $request): Response
    {
        abort_unless($request->user()->can('view_calibrations'), 403);

        return Inertia::render('Calibration/Procedures/Index', [
            'procedures' => CalibrationProcedure::query()->where('lab_id', $this->laboratoryAccess->activeLabId())
                ->with('approvedBy:id,name')->withCount(['jobs', 'instruments'])->orderByRaw("status = 'retired'")->orderBy('code')->get()
                ->map(fn (CalibrationProcedure $procedure): array => [
                    ...$procedure->only(['id', 'code', 'title', 'revision', 'discipline', 'model', 'unit', 'method_reference', 'status', 'jobs_count', 'instruments_count']),
                    'points' => count($procedure->configuration['points'] ?? []), 'repetitions' => $procedure->configuration['repetitions'] ?? null,
                    'components' => count($procedure->configuration['components'] ?? []), 'accredited' => (bool) ($procedure->configuration['accredited'] ?? false),
                    'approved_by' => $procedure->approvedBy?->name, 'approved_at' => $procedure->approved_at?->toDateString(),
                    'missing' => $this->missing($procedure),
                ]),
            'disciplines' => CalibrationProcedure::DISCIPLINES,
            'models' => CalibrationProcedure::MODELS,
            'templates' => collect(CalibrationTemplates::all())->map(fn (array $template, string $key): array => [
                'key' => $key, 'title' => $template['title'], 'discipline' => $template['discipline'], 'method_reference' => $template['method_reference'], 'description' => $template['description'],
            ])->values(),
        ]);
    }

    public function create(Request $request): Response
    {
        abort_unless($request->user()->can('manage_calibration_resources'), 403);
        $copied = $request->integer('from') ? CalibrationProcedure::query()->where('lab_id', $this->laboratoryAccess->activeLabId())->findOrFail($request->integer('from')) : null;
        $templates = CalibrationTemplates::all();

        return $this->editor($copied
            ? [...$copied->snapshot(), 'id' => null, 'code' => '', 'title' => $copied->title.' (cópia)', 'description' => $copied->description, 'status' => 'draft', 'revision' => 1]
            : [...($templates[$request->string('template')->toString()] ?? $templates['blank']), 'id' => null, 'code' => '', 'status' => 'draft', 'revision' => 1]);
    }

    public function store(CalibrationProcedureRequest $request): RedirectResponse
    {
        $procedure = CalibrationProcedure::query()->create([
            ...$request->procedure(), 'lab_id' => $this->laboratoryAccess->activeLabId(), 'status' => 'draft', 'revision' => 1, 'created_by_id' => $request->user()->id,
        ]);

        return to_route('calibration.procedures.edit', $procedure)->with('toast', ['title' => 'Procedimento guardado', 'message' => 'Fica em rascunho até ser aprovado.']);
    }

    public function edit(Request $request, CalibrationProcedure $procedure): Response
    {
        $this->authorizeProcedure($request, $procedure, 'view_calibrations');

        return $this->editor([...$procedure->snapshot(), ...$procedure->only(['description', 'status']), 'approved_by' => $procedure->approvedBy?->name, 'approved_at' => $procedure->approved_at?->toDateString(), 'missing' => $this->missing($procedure)]);
    }

    /** A change to a procedure in force is a new revision, which has to be approved again. */
    public function update(CalibrationProcedureRequest $request, CalibrationProcedure $procedure): RedirectResponse
    {
        $this->authorizeProcedure($request, $procedure, 'manage_calibration_resources');
        $procedure->fill($request->procedure());
        if (! $procedure->isDirty()) {
            return back()->with('toast', ['title' => 'Sem alterações', 'message' => 'O procedimento está como estava.']);
        }
        if ($procedure->status !== 'draft') {
            $procedure->fill(['status' => 'draft', 'revision' => $procedure->revision + 1, 'approved_by_id' => null, 'approved_at' => null]);
        }
        $procedure->save();

        return back()->with('toast', ['title' => 'Procedimento guardado', 'message' => 'Revisão '.$procedure->revision.' em rascunho. Aprove-a para voltar a usar.']);
    }

    public function approve(Request $request, CalibrationProcedure $procedure): RedirectResponse
    {
        $this->authorizeProcedure($request, $procedure, 'approve_calibrations');
        $missing = $this->missing($procedure);
        if ($missing !== []) {
            throw ValidationException::withMessages(['procedure' => $missing]);
        }
        $procedure->update(['status' => 'active', 'approved_by_id' => $request->user()->id, 'approved_at' => now()]);

        return back()->with('toast', ['title' => 'Procedimento em vigor', 'message' => $procedure->code.', revisão '.$procedure->revision.'.']);
    }

    public function retire(Request $request, CalibrationProcedure $procedure): RedirectResponse
    {
        $this->authorizeProcedure($request, $procedure, 'manage_calibration_resources');
        $procedure->update(['status' => 'retired']);

        return back()->with('toast', ['title' => 'Procedimento retirado', 'message' => 'As ordens já medidas mantêm-no.']);
    }

    /** What still has to be decided before the procedure can be used. @return list<string> */
    private function missing(CalibrationProcedure $procedure): array
    {
        $configuration = $procedure->configuration;
        $missing = [];
        $sources = array_column($configuration['components'] ?? [], 'source');

        foreach ($configuration['components'] ?? [] as $component) {
            if ($component['source'] === 'fixed' && CalibrationEngine::number($component['value'] ?? null) === null) {
                $missing[] = 'Quantifique «'.$component['label'].'» ou retire-a do balanço.';
            }
            // Only an instrument that is read brings its own resolution; here it is the comparator's or the balance's.
            if ($component['source'] === 'resolution' && CalibrationEngine::number($component['value'] ?? null) === null
                && in_array($procedure->model, [CalibrationEngine::MEASURE, CalibrationEngine::SUBSTITUTION], true)) {
                $missing[] = 'Indique o valor de «'.$component['label'].'».';
            }
        }
        if (! in_array('standard', $sources, true)) {
            $missing[] = 'Inclua o certificado do padrão no balanço de incerteza.';
        }
        if (! in_array('repeatability', $sources, true)) {
            $missing[] = 'Inclua a repetibilidade no balanço de incerteza.';
        } elseif ((int) ($configuration['repetitions'] ?? 1) < 2 && empty($configuration['checks']['repeatability'])) {
            $missing[] = 'Com uma leitura por ponto, inclua o ensaio de repetibilidade.';
        }
        if (in_array('eccentricity', $sources, true) && empty($configuration['checks']['eccentricity'])) {
            $missing[] = 'O balanço usa a excentricidade, mas o ensaio não está incluído.';
        }
        if (in_array('hysteresis', $sources, true) && ($configuration['directions'] ?? 'up') !== 'up_down') {
            $missing[] = 'O balanço usa a histerese, mas só há leituras a subir.';
        }
        if (($configuration['accredited'] ?? false) && CalibrationEngine::tolerance($configuration['cmc'] ?? null, 1, null, null) === null) {
            $missing[] = 'Um procedimento acreditado precisa da melhor capacidade de medição (CMC).';
        }

        return $missing;
    }

    /** @param array<string, mixed> $procedure */
    private function editor(array $procedure): Response
    {
        $procedure['configuration'] = [...CalibrationTemplates::blankConfiguration(), ...$procedure['configuration']];

        return Inertia::render('Calibration/Procedures/Edit', [
            'procedure' => $procedure, 'disciplines' => CalibrationProcedure::DISCIPLINES, 'models' => CalibrationProcedure::MODELS,
        ]);
    }

    private function authorizeProcedure(Request $request, CalibrationProcedure $procedure, string $ability): void
    {
        abort_unless($request->user()->can($ability), 403);
        abort_unless((int) $procedure->lab_id === $this->laboratoryAccess->activeLabId(), 404);
    }
}
