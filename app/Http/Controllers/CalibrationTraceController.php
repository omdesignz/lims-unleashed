<?php

namespace App\Http\Controllers;

use App\Actions\HandleCalibrationTraceIssue;
use App\Http\Requests\CalibrationTraceIssueRequest;
use App\Http\Requests\RecordCalibrationReferenceRequest;
use App\Models\CalibrationStandardCertificate;
use App\Models\CalibrationTraceIssue;
use App\Models\VAPNonConformity;
use App\Models\VAPSampleEntry;
use App\Services\CalibrationQualityLinks;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class CalibrationTraceController extends Controller
{
    public function __construct(private readonly SampleLaboratoryAccess $access) {}

    public function alert(CalibrationTraceIssueRequest $request, CalibrationStandardCertificate $certificate, HandleCalibrationTraceIssue $action): RedirectResponse
    {
        $action->alert($request->user()->id, $this->access->activeLabId(), $certificate->id, $request->validated());

        return back()->with('toast', ['title' => 'Investigação aberta', 'message' => 'A utilização desta cadeia está suspensa. Confirme os trabalhos afectados.']);
    }

    public function work(CalibrationTraceIssueRequest $request, CalibrationTraceIssue $issue, HandleCalibrationTraceIssue $action): RedirectResponse
    {
        $action->work($request->user()->id, $this->access->activeLabId(), $issue->id, $request->validated());

        return back()->with('toast', ['title' => 'Investigação actualizada', 'message' => $issue->reference()]);
    }

    public function lot(RecordCalibrationReferenceRequest $request, VAPSampleEntry $entry, CalibrationQualityLinks $links): RedirectResponse
    {
        $links->recordLot($this->access->activeLabId(), $request->user()->id, $entry->id, $request->validated());

        return back()->with('toast', ['title' => 'Padrões associados', 'message' => 'O registo de CQ conserva os certificados utilizados.']);
    }

    public function cases(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless(! $request->session()->has('impersonate') && $actor->can('view_calibrations')
            && $actor->can('manage_calibration_resources') && $actor->can('view_occurrences') && $actor->can('edit_occurrences'), 403);
        $term = '%'.addcslashes($request->string('q')->trim()->limit(100, '')->toString(), '\\%_').'%';

        return response()->json(VAPNonConformity::where('lab_id', $this->access->activeLabId())->whereIn('status', ['opened', 'in_progress'])
            ->whereNull('verified_at')->whereAny(['nc_number', 'title'], 'ilike', $term)->latest('reported_at')->latest('id')->limit(30)
            ->get(['id', 'nc_number', 'title', 'workflow_revision'])->map(fn (VAPNonConformity $case): array => [
                'value' => $case->id, 'label' => $case->nc_number.' · '.$case->title, 'revision' => $case->workflow_revision,
            ]));
    }
}
