<?php

namespace App\Http\Controllers;

use App\Actions\HandleProficiencyFinding;
use App\Http\Requests\ProficiencyFindingRequest;
use App\Models\ProficiencyFinding;
use App\Models\ProficiencyTest;
use App\Services\EnvironmentalImpacts;
use App\Services\NonConformityEvidence;
use App\Services\ProficiencySamples;
use App\Services\ProficiencyWorkspace;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ProficiencyFindingController extends Controller
{
    public function __construct(private readonly SampleLaboratoryAccess $access) {}

    private function round(Request $request, int $id): ProficiencyTest
    {
        abort_unless($request->user()->can('view_proficiency_tests'), 403);

        return ProficiencyTest::where('lab_id', $this->access->activeLabId())->findOrFail($id);
    }

    /** What a form of the follow-up can point at: a lot, a non-conformity or the sample of the round. */
    public function choices(Request $request, EnvironmentalImpacts $impacts, ProficiencySamples $samples): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor->can('view_proficiency_tests') && $actor->can('edit_proficiency_tests') && ! $request->session()->has('impersonate'), 403);
        $values = $request->validate(['kind' => ['required', 'in:lot,case,sample'], 'q' => ['nullable', 'string', 'max:160']]);
        $lab = $this->access->activeLabId();
        abort_if($values['kind'] === 'sample' && ! $actor->can('view_samples'), 403);

        return response()->json($values['kind'] === 'sample' ? $samples->choices($lab, $values['q'] ?? null) : $impacts->choices($actor, $lab, $values['kind'], $values['q'] ?? null))
            ->header('Cache-Control', 'private, no-store');
    }

    public function work(ProficiencyFindingRequest $request, int $test, HandleProficiencyFinding $action): RedirectResponse
    {
        $action->execute($request->user()->id, $this->access->activeLabId(), $test, $request->validated());

        return to_route('proficiency_tests.show', $test)->with('success', ProficiencyFinding::EVENTS[$request->validated('operation')].'.');
    }

    public function evidence(Request $request, int $test, int $finding, int $media, ProficiencyWorkspace $workspace, NonConformityEvidence $files): StreamedResponse
    {
        $round = $this->round($request, $test);
        $record = $round->findings()->where('lab_id', $round->lab_id)->findOrFail($finding);

        return $files->download($record, $workspace->files($request->user(), $record), $media);
    }

    /** A document kept with one of the stages: the enrolment, the submission, the provider's report. */
    public function stageEvidence(Request $request, int $test, int $media, NonConformityEvidence $files): StreamedResponse
    {
        $round = $this->round($request, $test);

        return $files->download($round, collect($round->milestones)->pluck('files')->collapse(), $media);
    }
}
