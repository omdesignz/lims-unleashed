<?php

namespace App\Http\Controllers;

use App\Actions\HandleEnvironmentalDeviation;
use App\Http\Requests\EnvironmentalDeviationRequest;
use App\Models\EnvironmentalCondition;
use App\Models\EnvironmentalDeviation;
use App\Services\EnvironmentalImpacts;
use App\Services\EnvironmentalWorkspace;
use App\Services\NonConformityEvidence;
use App\Services\SampleLaboratoryAccess;
use App\Settings\GeneralSettings;
use App\Support\PdfResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;
use PDF;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class EnvironmentalDeviationController extends Controller
{
    public function __construct(private readonly SampleLaboratoryAccess $access, private readonly EnvironmentalWorkspace $workspace) {}

    private function source(Request $request, int $id): EnvironmentalCondition
    {
        abort_unless($request->user()->can('view_temperatures'), 403);

        return EnvironmentalCondition::where('lab_id', $this->access->activeLabId())->where('status', 'critical')->findOrFail($id);
    }

    public function show(Request $request, int $reading): Response
    {
        return Inertia::render('EnvironmentalConditions/Deviation', $this->workspace->detail($request->user(), $this->source($request, $reading)));
    }

    public function pdf(Request $request, int $reading, GeneralSettings $settings): HttpResponse
    {
        $source = $this->source($request, $reading);
        $report = PDF::loadView('PDFs.environmental-deviation', [
            ...$this->workspace->detail($request->user(), $source),
            'settings' => $settings, 'laboratory' => $source->lab->name, 'issued_by' => $request->user()->name,
        ], [], ['format' => 'A4']);

        return PdfResponse::download($report, 'AMB-'.$source->id.'-'.today()->toDateString().'.pdf')->header('Cache-Control', 'private, no-store');
    }

    public function choices(Request $request, EnvironmentalImpacts $impacts): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor->can('view_temperatures') && $actor->can('edit_temperatures') && ! $request->session()->has('impersonate'), 403);
        $values = $request->validate(['kind' => ['required', 'in:lot,case'], 'q' => ['nullable', 'string', 'max:160']]);

        return response()->json($impacts->choices($actor, $this->access->activeLabId(), $values['kind'], $values['q'] ?? null))
            ->header('Cache-Control', 'private, no-store');
    }

    public function work(EnvironmentalDeviationRequest $request, int $reading, HandleEnvironmentalDeviation $action): RedirectResponse
    {
        $action->execute($request->user()->id, $this->access->activeLabId(), $reading, $request->validated());

        return to_route('environmental-conditions.deviations.show', $reading)
            ->with('success', EnvironmentalDeviation::EVENTS[$request->validated('operation')].'.');
    }

    public function evidence(Request $request, int $reading, int $media, NonConformityEvidence $files): StreamedResponse
    {
        $source = $this->source($request, $reading);
        $deviation = $source->deviation;
        abort_unless($deviation && $deviation->lab_id === $source->lab_id, 404);
        $manifest = $this->workspace->events($request->user(), $deviation)->flatMap(fn (array $event): array => $event['files']);

        return $files->download($deviation, $manifest, $media);
    }
}
