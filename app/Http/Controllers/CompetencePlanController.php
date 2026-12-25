<?php

namespace App\Http\Controllers;

use App\Actions\RecordCompetence;
use App\Http\Requests\CompetencePlanRequest;
use App\Models\CompetencePlan;
use App\Models\User;
use App\Services\CompetenceDocuments;
use App\Services\CompetenceSources;
use App\Services\CompetenceWorkspace;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\NonConformityEvidence;
use App\Services\QualityRecordLookup;
use App\Services\SampleLaboratoryAccess;
use App\Settings\GeneralSettings;
use App\Support\CompetenceNotifier;
use App\Support\PdfResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use PDF;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class CompetencePlanController extends Controller
{
    public function __construct(
        private readonly SampleLaboratoryAccess $access,
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly CompetenceWorkspace $workspace,
    ) {}

    private function actor(Request $request): User
    {
        return $this->ownership->eligibleUsers($this->access->activeLabId())->find($request->user()->id) ?? abort(403);
    }

    private function plan(User $actor, int $id): CompetencePlan
    {
        return CompetencePlan::query()->visibleTo($actor, $this->access->activeLabId())->findOrFail($id);
    }

    public function mine(Request $request): Response
    {
        $actor = $this->actor($request);
        $lab = $this->access->activeLabId();

        $plans = $this->workspace->rows($actor, $lab, true);

        return Inertia::render('QMS/Competence', [
            ...$this->workspace->context($actor, $lab, true),
            'personal' => true, 'personalName' => $actor->name, 'people' => [], 'capabilities' => [], 'plans' => $plans,
            'authorizations' => $this->workspace->authorizations($lab, [$actor->id], $plans->where('person_id', $actor->id)),
        ]);
    }

    public function choices(Request $request, CompetenceDocuments $documents, QualityRecordLookup $lookup): JsonResponse
    {
        $actor = $this->actor($request);
        abort_unless(CompetencePlan::manages($actor), 403);
        $lab = $this->access->activeLabId();
        $values = $request->validate([
            'context_lab_id' => ['required', 'integer', Rule::in([$lab])],
            'type' => ['required', Rule::in(['document', 'plan', ...array_keys(CompetenceSources::TYPES)])],
            'term' => ['nullable', 'string', 'max:120'],
        ]);
        $term = trim($values['term'] ?? '');

        if ($values['type'] === 'plan') {
            $like = '%'.addcslashes($term, '%_\\').'%';
            $matches = array_keys(array_filter(CompetencePlan::ACTIVITIES, fn (string $label): bool => mb_stripos($label, $term) !== false));
            $plans = CompetencePlan::query()->visibleTo($actor, $lab)
                ->whereIn('user_id', $this->ownership->eligibleUsers($lab)->select('users.id'))
                ->where(fn ($query) => $query->inTraining()->orWhere(fn ($grant) => $grant->where('status', 'authorized')
                    ->whereHas('qualification', fn ($held) => $held->where('lab_id', $lab)->where('is_active', true)
                        ->whereDate('authorized_from', '<=', today())->whereDate('authorized_until', '>=', today()))))
                ->where(fn ($query) => $query->whereLike('capability', $like)->orWhereIn('capability', $matches)->orWhereHas('trainee', fn ($member) => $member->whereLike('name', $like))
                    ->orWhereHas('department', fn ($query) => $query->whereLike('name', $like))
                    ->orWhereRaw("concat('FC-', lpad(id::text, greatest(4, length(id::text)), '0')) ilike ?", [$like]))
                ->with(['trainee:id,name', 'department:id,name'])->latest('id')->limit(30)->get()
                ->map(fn (CompetencePlan $plan): array => [
                    'id' => $plan->id, 'name' => $plan->trainee?->name.' · '.$plan->label(), 'reference' => $plan->reference(),
                    'revision' => $plan->revision(), 'stage' => CompetencePlan::STAGES[$plan->status],
                    'department' => $plan->department?->name ?? 'Todo o laboratório',
                ])->values();

            return response()->json($plans)->header('Cache-Control', 'private, no-store');
        }

        return response()->json($values['type'] === 'document'
            ? $documents->choices($actor, $lab, $term)
            : $lookup->choices($actor, $lab, $values['type'], $term))->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, int $plan): Response
    {
        $actor = $this->actor($request);
        $item = $this->plan($actor, $plan);

        return Inertia::render('QMS/CompetencePlan', [
            ...$this->workspace->context($actor, $item->lab_id),
            'plan' => $this->workspace->detail($item, $actor),
            'people' => fn () => CompetencePlan::manages($actor)
                ? $this->ownership->eligibleUsers($item->lab_id)->orderBy('name')->get(['id', 'name']) : [],
        ]);
    }

    public function store(CompetencePlanRequest $request, RecordCompetence $work, CompetenceNotifier $notifier): RedirectResponse
    {
        $plans = $work->create($request);
        foreach ($plans as $plan) {
            rescue(fn () => $notifier->send($plan, $request->user()));
        }

        return $plans->count() === 1 ? to_route('competence-plans.show', $plans->first())->with('success', 'Necessidade registada.')
            : to_route('competence-matrix.index', ['view' => 'training'])->with('success', $plans->count().' planos individuais criados.');
    }

    public function work(CompetencePlanRequest $request, int $plan, RecordCompetence $work, CompetenceNotifier $notifier): RedirectResponse
    {
        $item = $work->execute($request, $plan);
        rescue(fn () => $notifier->send($item, $request->user()));

        return to_route('competence-plans.show', $item)->with('success', RecordCompetence::EVENTS[$request->validated('operation')].'.');
    }

    public function evidence(Request $request, int $plan, int $media, NonConformityEvidence $files): StreamedResponse
    {
        $item = $this->plan($this->actor($request), $plan);

        return $files->download($item, collect($item->events)->flatMap(fn (array $event): array => $event['files'] ?? []), $media);
    }

    public function pdf(Request $request, int $plan, GeneralSettings $settings): HttpResponse
    {
        $actor = $this->actor($request);
        $item = $this->plan($actor, $plan);
        $report = PDF::loadView('PDFs.competence-plan', [
            'record' => $this->workspace->detail($item, $actor), 'laboratory' => $item->lab->name,
            'settings' => $settings, 'issued_by' => $actor->name,
        ], [], ['format' => 'A4']);

        return PdfResponse::download($report, $item->reference().'-'.today()->toDateString().'.pdf')->header('Cache-Control', 'private, no-store');
    }
}
