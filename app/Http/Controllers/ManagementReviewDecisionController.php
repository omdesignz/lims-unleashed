<?php

namespace App\Http\Controllers;

use App\Actions\RecordReviewDecision;
use App\Http\Requests\ReviewDecisionRequest;
use App\Models\ManagementReview;
use App\Services\NonConformityEvidence;
use App\Services\SampleLaboratoryAccess;
use App\Support\ManagementReviewNotifier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ManagementReviewDecisionController extends Controller
{
    public function record(ReviewDecisionRequest $request, RecordReviewDecision $work, ManagementReviewNotifier $notifications, int $managementReview, ?int $decision = null): RedirectResponse
    {
        $item = $work->execute($request, $managementReview, $decision);
        $operation = $request->validated('operation');
        rescue(fn () => $notifications->decision($item, $operation));

        return to_route('management-reviews.show', [$managementReview, 'tab' => 'decisions', 'decision' => $item->trashed() ? null : $item->id])
            ->with('success', $item->trashed() ? 'Proposta retirada.' : 'Decisão guardada.');
    }

    public function download(Request $request, SampleLaboratoryAccess $access, NonConformityEvidence $evidence, int $managementReview, int $decision, int $media): StreamedResponse
    {
        abort_unless($request->user()->can('view_occurrences'), 403);
        $lab = $access->activeLabId();
        $review = ManagementReview::query()->where('lab_id', $lab)->findOrFail($managementReview);
        $item = $review->commitments()->where('lab_id', $lab)->findOrFail($decision);
        $manifest = collect($item->events)->flatMap(fn (array $event): array => $event['files'] ?? []);

        return $evidence->download($item, $manifest, $media);
    }
}
