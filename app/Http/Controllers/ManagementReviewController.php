<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreManagementReviewRequest;
use App\Http\Requests\UpdateManagementReviewRequest;
use App\Models\ManagementReview;
use App\Models\User;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\SampleLaboratoryAccess;
use App\Support\ManagementReviewInputs;
use App\Support\NotificationTemplateService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ManagementReviewController extends Controller
{
    public function __construct(private readonly SampleLaboratoryAccess $laboratoryAccess) {}

    public function index(Request $request): Response
    {
        abort_unless($request->user()->can('view_occurrences'), 403);
        $labId = $this->laboratoryAccess->activeLabId();
        $filters = $request->validate(['status' => ['nullable', Rule::in(ManagementReview::STATUSES)]]);
        $reviews = fn () => ManagementReview::query()->where('lab_id', $labId);
        $next = $reviews()->where('status', '!=', 'completed')->with('conductedBy:id,name')->orderBy('review_date')->orderBy('id')->first();

        return Inertia::render('ManagementReviews/Index', [
            'reviews' => $reviews()->with(['conductedBy:id,name', 'approvedBy:id,name'])
                ->when($filters['status'] ?? null, fn ($builder, $status) => $builder->where('status', $status))
                ->latest('review_date')->latest('id')->paginate(15)->withQueryString()
                ->through(fn (ManagementReview $review): array => $this->row($review)),
            'filters' => $filters,
            'stats' => [
                'total' => $reviews()->count(),
                ...collect(ManagementReview::STATUSES)->mapWithKeys(fn (string $status): array => [$status => $reviews()->where('status', $status)->count()])->all(),
            ],
            'next' => $next ? $this->row($next) : null,
            'lastReviewDate' => $reviews()->where('status', 'completed')->max('review_date'),
            'team' => $this->team($labId),
        ]);
    }

    public function store(StoreManagementReviewRequest $request, NotificationTemplateService $templates): RedirectResponse
    {
        $labId = $this->laboratoryAccess->activeLabId();

        $review = DB::transaction(function () use ($request, $labId): ManagementReview {
            $review = ManagementReview::query()->create([...$request->validated(), 'lab_id' => $labId, 'status' => 'planned']);
            $review->update(['reference' => 'MR-'.now()->format('Y').'-'.str_pad((string) $review->id, 6, '0', STR_PAD_LEFT)]);
            $this->log($request->user(), $review, 'Registou uma revisão pela gestão');

            return $review;
        });

        $targets = $this->administrators($labId)->merge($review->conductedBy ? collect([$review->conductedBy]) : collect())->unique('id');

        if ($targets->isNotEmpty()) {
            $templates->notify($targets, 'quality.management_review.scheduled', [
                'lab_id' => $labId,
                'document_number' => $review->reference,
                'review_date' => $review->review_date?->format('d/m/Y') ?? 'data em aberto',
                'document_url' => route('management-reviews.show', $review),
            ]);
        }

        return redirect()->route('management-reviews.show', $review)->with('success', 'Revisão pela gestão registada com sucesso.');
    }

    public function show(Request $request, ManagementReview $managementReview, ManagementReviewInputs $inputs): Response
    {
        abort_unless((int) $managementReview->lab_id === $this->laboratoryAccess->activeLabId(), 404);
        abort_unless($request->user()->can('view_occurrences'), 403);
        $managementReview->load(['conductedBy:id,name', 'approvedBy:id,name']);
        $period = $inputs->period($managementReview);
        $previous = $inputs->previous($managementReview);

        return Inertia::render('ManagementReviews/Show', [
            'review' => [
                ...$this->row($managementReview),
                ...$managementReview->only(['summary', 'decisions', 'risks_and_opportunities', 'improvements', 'conducted_by_id', 'approved_by_id']),
            ],
            'revision' => $managementReview->revision(),
            'inputs' => $inputs->for($request->user(), $managementReview),
            'period' => ['from' => $period['from']->toDateString(), 'to' => $period['to']->toDateString()],
            'previous' => $previous ? [...$this->row($previous), 'decisions' => $previous->decisions] : null,
            'team' => $this->team((int) $managementReview->lab_id),
        ]);
    }

    public function update(UpdateManagementReviewRequest $request, ManagementReview $managementReview, NotificationTemplateService $templates): RedirectResponse
    {
        $validated = $request->validated();
        $concluded = DB::transaction(function () use ($request, $managementReview, &$validated): bool {
            $review = ManagementReview::query()->lockForUpdate()->findOrFail($managementReview->id);

            if (filled($validated['revision'] ?? null) && ! hash_equals($review->revision(), $validated['revision'])) {
                throw ValidationException::withMessages(['revision' => 'Esta revisão foi alterada entretanto. Actualize a página antes de guardar.']);
            }

            unset($validated['revision']);
            $wasConcluded = $review->status === 'completed';
            $review->fill($validated);
            // The approval keeps its date until the review is reopened or somebody else approves it.
            $review->approved_at = match (true) {
                $review->status !== 'completed' => null,
                $wasConcluded && ! $review->isDirty('approved_by_id') => $review->approved_at ?? now(),
                default => now(),
            };
            $review->save();
            $this->log($request->user(), $review, 'Atualizou uma revisão pela gestão');

            return ! $wasConcluded && $review->status === 'completed';
        });

        if ($concluded) {
            $templates->notify($this->administrators((int) $managementReview->lab_id), 'quality.management_review.completed', [
                'lab_id' => (int) $managementReview->lab_id,
                'document_number' => $managementReview->reference,
                'document_url' => route('management-reviews.show', $managementReview),
            ]);
        }

        return redirect()->back()->with('success', 'Revisão pela gestão actualizada com sucesso.');
    }

    /** @return array<string, mixed> */
    private function row(ManagementReview $review): array
    {
        return [
            ...$review->only(['id', 'reference', 'status', 'scope']),
            'review_date' => $review->review_date?->toDateString(),
            'is_late' => $review->status !== 'completed' && (bool) $review->review_date?->lt(today()),
            'conducted_by' => $review->conductedBy?->name,
            'approved_by' => $review->approvedBy?->name,
            'approved_at' => $review->approved_at?->toIso8601String(),
            'decisions_count' => collect(preg_split('/\R/', (string) $review->decisions))->filter(fn (string $line): bool => trim($line) !== '')->count(),
        ];
    }

    private function log(User $user, ManagementReview $review, string $description): void
    {
        activity()->causedBy($user)->performedOn($review)
            ->withProperties(['management_review_reference' => $review->reference, 'status' => $review->status])->log($description);
    }

    /** @return Collection<int, User> */
    private function administrators(int $labId): Collection
    {
        return User::role('admin')->whereIn('id', DB::table('lab_user')->where('lab_id', $labId)->select('user_id'))->get();
    }

    /** @return Collection<int, User> */
    private function team(int $labId): Collection
    {
        return app(LaboratoryWorkflowOwnership::class)->eligibleUsers($labId)->orderBy('name')->get(['users.id', 'name']);
    }
}
