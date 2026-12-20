<?php

namespace App\Http\Controllers;

use App\Actions\SaveOccurrence;
use App\Actions\SetOccurrenceArchived;
use App\Http\Requests\FilterOccurrencesRequest;
use App\Http\Requests\OccurrenceRequest;
use App\Http\Requests\SetOccurrenceArchivedRequest;
use App\Http\Resources\OccurrenceResource;
use App\Models\Occurrence;
use App\Services\SampleLaboratoryAccess;
use App\Support\OccurrenceQuery;
use App\Support\RelatedNonConformities;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class OccurrenceController extends Controller
{
    public function __construct(private readonly SampleLaboratoryAccess $laboratoryAccess) {}

    public function index(FilterOccurrencesRequest $request, OccurrenceQuery $occurrences): Response
    {
        $labId = $this->laboratoryAccess->activeLabId();

        return Inertia::render('Occurrences/Index', [
            'record' => OccurrenceResource::collection(
                $occurrences->query($labId, $request->validated())
                    ->with(['category', 'department', 'origin', 'user', 'status'])
                    ->latest('id')->paginate(10)->withQueryString()
            ),
            'stats' => $occurrences->stats($labId),
            'board' => fn (): array => $occurrences->board($labId),
            'slideOverEdit' => false,
            'fields' => collect(['occurrence_no', 'issue_description', 'date_reported', 'implementation_date', 'date_resolved'])
                ->map(fn (string $field): array => [
                    'name' => trans('gestlab.general.labels.occurrences.'.$field),
                    'value' => $field,
                ])->all(),
            'model' => Occurrence::MENU_NAME,
            'abilities' => collect(config('gestlab.default_abilities'))
                ->map(fn (string $ability): string => $ability.'_'.Occurrence::MENU_NAME),
            'query' => $request->only(['search', 'filter', 'date', 'stage']),
        ]);
    }

    public function create(Request $request): Response
    {
        abort_unless($request->user()->can('add_occurrences'), 403);
        $this->laboratoryAccess->activeLabId();

        return Inertia::render('Occurrences/Create');
    }

    public function store(OccurrenceRequest $request, SaveOccurrence $save): RedirectResponse
    {
        $occurrence = $save->execute($this->laboratoryAccess->activeLabId(), $request->user()->id, $request->validated());

        return redirect()->route('occurrences.show', $occurrence)->with('toast', [
            'title' => trans('gestlab.toasts.notification'),
            'message' => trans('gestlab.toasts.record_successfully_created'),
        ]);
    }

    public function show(Request $request, Occurrence $occurrence, OccurrenceQuery $occurrences, RelatedNonConformities $related): Response
    {
        $this->authorizeRecord($request, $occurrence, 'view_occurrences');

        return Inertia::render('Occurrences/Show', [
            'record' => OccurrenceResource::make($occurrence->load(['category', 'department', 'origin', 'user', 'status'])),
            'history' => $occurrences->history($occurrence),
            'nonConformities' => $related->mentioning((int) $occurrence->lab_id, $occurrence->occurrence_no),
        ]);
    }

    public function edit(Request $request, Occurrence $occurrence): Response
    {
        $this->authorizeRecord($request, $occurrence, 'edit_occurrences');

        return Inertia::render('Occurrences/Edit', [
            'record' => OccurrenceResource::make($occurrence->load(['category', 'department', 'origin', 'user', 'status'])),
        ]);
    }

    public function update(OccurrenceRequest $request, Occurrence $occurrence, SaveOccurrence $save): RedirectResponse
    {
        $save->execute($this->laboratoryAccess->activeLabId(), $request->user()->id, $request->validated(), $occurrence->id);

        return redirect()->route('occurrences.show', $occurrence)->with('toast', [
            'title' => trans('gestlab.toasts.notification'),
            'message' => trans('gestlab.toasts.record_successfully_updated'),
        ]);
    }

    public function destroy(SetOccurrenceArchivedRequest $request, SetOccurrenceArchived $archive): RedirectResponse
    {
        $archive->execute($this->laboratoryAccess->activeLabId(), $request->user()->id, $request->validated('recordIds'), true);

        return $this->archiveResponse('record_successfully_deleted');
    }

    public function restore(SetOccurrenceArchivedRequest $request, SetOccurrenceArchived $archive): RedirectResponse
    {
        $archive->execute($this->laboratoryAccess->activeLabId(), $request->user()->id, $request->validated('recordIds'), false);

        return $this->archiveResponse('record_successfully_restored');
    }

    private function authorizeRecord(Request $request, Occurrence $occurrence, string $permission): void
    {
        abort_unless($request->user()->can($permission), 403);
        abort_unless((int) $occurrence->lab_id === $this->laboratoryAccess->activeLabId(), 404);
    }

    private function archiveResponse(string $message): RedirectResponse
    {
        return redirect()->back()->with('toast', [
            'title' => trans('gestlab.toasts.notification'),
            'message' => trans('gestlab.toasts.'.$message),
        ]);
    }
}
