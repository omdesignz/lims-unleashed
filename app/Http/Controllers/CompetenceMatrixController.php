<?php

namespace App\Http\Controllers;

use App\Models\CompetencePlan;
use App\Services\CompetenceSources;
use App\Services\CompetenceWorkspace;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\SampleLaboratoryAccess;
use App\Settings\GeneralSettings;
use App\Support\PdfResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use PDF;

/** Who may do what, side by side (ISO/IEC 17025:2017, 6.2), and where only one person stands between the laboratory and a stop. */
final class CompetenceMatrixController extends Controller
{
    public function __construct(private readonly SampleLaboratoryAccess $access, private readonly LaboratoryWorkflowOwnership $ownership, private readonly CompetenceWorkspace $workspace) {}

    public function index(Request $request): Response
    {
        $lab = $this->access->activeLabId();
        $actor = $request->user();
        $values = $request->validate([
            'source_type' => ['required_with:source_id', Rule::in(array_keys(CompetenceSources::TYPES))],
            'source_id' => ['required_with:source_type', 'integer', 'min:1'],
            'document_version_id' => ['sometimes', 'uuid'], 'renew' => ['sometimes', 'integer', 'min:1'],
            'person' => ['sometimes', 'integer', 'min:1'],
        ]);

        return Inertia::render('QMS/Competence', [
            ...$this->matrix(), ...$this->workspace->context($actor, $lab),
            'plans' => fn () => $this->workspace->rows($actor, $lab),
            'prefill' => fn () => $this->workspace->prefill($actor, $lab, $values),
            'view' => in_array($request->query('view'), ['matrix', 'training', 'renewals'], true) ? $request->query('view') : null,
        ]);
    }

    public function exportPdf(): HttpResponse
    {
        return PdfResponse::download(PDF::loadView('PDFs.competence-matrix', [...$this->matrix(), 'settings' => app(GeneralSettings::class)], [], ['format' => 'A4-L']),
            'matriz-de-competencias-'.now()->format('Ymd-His').'.pdf')->header('Cache-Control', 'private, no-store');
    }

    /** @return array{authorizations: Collection<int,array<string,mixed>>, people: Collection<int, array<string, mixed>>, capabilities: Collection<int, array<string, mixed>>} */
    private function matrix(): array
    {
        $labId = $this->access->activeLabId();
        $members = $this->ownership->eligibleUsers($labId)->orderBy('name')->get(['users.id', 'name']);
        $plans = CompetencePlan::query()->where('lab_id', $labId)->whereIn('user_id', $members->modelKeys())
            ->whereIn('status', [...CompetencePlan::OPEN, 'authorized', 'suspended'])
            ->with('department:id,name')->get(['id', 'user_id', 'capability', 'department_id', 'due_on', 'qualification_id', 'status']);
        $held = $this->workspace->authorizations($labId, $members->modelKeys(), $plans);
        $pending = $plans->whereIn('status', CompetencePlan::OPEN)->map(fn (CompetencePlan $plan): array => [
            'id' => 'plan-'.$plan->id, 'plan_id' => $plan->id, 'user_id' => $plan->user_id, 'capability' => $plan->capability,
            'department' => $plan->department?->only(['id', 'name']), 'monitoring_status' => 'training',
            'due_on' => $plan->due_on->toDateString(),
        ]);

        return [
            'people' => $members->map(fn ($person): array => ['id' => $person->id, 'name' => $person->name])->values()->toBase(),
            'authorizations' => $held->values(),
            'capabilities' => $this->coverage($held->concat($pending)),
        ];
    }

    /**
     * Count each person once. Laboratory-wide and wildcard grants apply in narrower scopes,
     * while a plan or suspension keeps the gap visible without providing cover.
     *
     * @param  Collection<int,array<string,mixed>>  $entries
     * @return Collection<int,array<string,mixed>>
     */
    private function coverage(Collection $entries): Collection
    {
        $groups = $entries->groupBy(fn (array $row): string => mb_strtolower(trim($row['capability'])).'|'.($row['department']['id'] ?? 'all'));
        $rank = array_flip(['active', 'expiring_soon', 'expiring_critical', 'scheduled', 'suspended', 'expired', 'training']);

        return $groups->map(function (Collection $rows, string $key) use ($groups, $rank): array {
            $activity = $rows->first()['capability'];
            $department = $rows->first()['department'] ?? null;
            $related = [mb_strtolower(trim($activity)).'|all', '*|'.($department['id'] ?? 'all'), '*|all'];
            $broader = $groups->only(array_diff($related, [$key]))->collapse()
                ->whereIn('monitoring_status', ['active', 'expiring_soon', 'expiring_critical']);
            $holders = $rows->concat($broader)->groupBy('user_id')
                ->map(fn (Collection $own): array => Arr::only($own->sortBy(fn (array $row): int => $rank[$row['monitoring_status']])->first(),
                    ['id', 'user_id', 'plan_id', 'monitoring_status', 'authorized_from', 'authorized_until', 'due_on']));

            return [
                'key' => $key, 'capability' => $activity, 'department_id' => $department['id'] ?? null,
                'name' => $activity === '*' ? 'Todas as actividades' : (CompetencePlan::ACTIVITIES[$activity] ?? $activity),
                'departments' => collect([$department['name'] ?? null])->filter()->values(),
                'holders' => $holders, 'able' => $holders->whereIn('monitoring_status', ['active', 'expiring_soon', 'expiring_critical'])->count(),
                'training' => $rows->where('monitoring_status', 'training')->count(),
            ];
        })->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();
    }
}
