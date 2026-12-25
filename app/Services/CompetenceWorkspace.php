<?php

namespace App\Services;

use App\Actions\RecordCompetence;
use App\Models\CompetencePlan;
use App\Models\Department;
use App\Models\PersonnelQualification;
use App\Models\User;
use App\Models\VAPFile;
use App\Models\VAPFileVersion;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

final class CompetenceWorkspace
{
    public const RELATIONS = ['trainee:id,name', 'trainer:id,name', 'assessor:id,name', 'coordinator:id,name', 'qualification', 'department:id,name'];

    public function __construct(
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly CompetenceDocuments $documents,
        private readonly CompetenceSources $sources,
    ) {}

    /** @return array<string,mixed> */
    public function context(User $actor, int $lab, bool $personal = false): array
    {
        $manager = ! $personal && CompetencePlan::manages($actor);

        return [
            'labId' => $lab, 'today' => today()->toDateString(), 'operatorId' => $actor->id,
            'canEdit' => $manager, 'canViewMatrix' => $actor->can('view_users'), 'readOnly' => session()->has('impersonate'),
            'activities' => CompetencePlan::ACTIVITIES, 'methods' => CompetencePlan::METHODS,
            'sourceTypes' => $manager ? $this->sources->types($actor) : [],
            'departments' => $manager ? Department::query()->orderBy('name')->get(['id', 'name']) : [],
        ];
    }

    /**
     * @param  list<int>  $members
     * @param  Collection<int,mixed>  $plans
     * @return Collection<int,array<string,mixed>>
     */
    public function authorizations(int $lab, array $members, Collection $plans): Collection
    {
        $grants = $plans->whereNotNull('qualification_id')->keyBy('qualification_id');

        return PersonnelQualification::query()->where('lab_id', $lab)->whereIn('user_id', $members)
            ->where(fn (Builder $query) => $query->where('is_active', true)->orWhereIn('id', $grants->where('status', 'suspended')->keys()))
            ->with(['department:id,name', 'qualifiedBy:id,name'])->orderBy('id')->get()
            ->map(function (PersonnelQualification $qualification) use ($grants): array {
                $plan = $grants->get($qualification->id);

                return [
                    ...Arr::only($qualification->toMonitoringArray(), ['id', 'capability', 'department', 'authorized_from',
                        'authorized_until', 'training_completed_at', 'training_reference']),
                    'user_id' => $qualification->user_id, 'plan_id' => $plan['id'] ?? null,
                    'monitoring_status' => ($plan['status'] ?? null) === 'suspended' ? 'suspended' : $qualification->monitoringStatus(),
                ];
            })->toBase();
    }

    /** @return Collection<int,array<string,mixed>> */
    public function rows(User $actor, int $lab, bool $personal = false): Collection
    {
        $plans = CompetencePlan::query()->visibleTo($actor, $lab)->when($personal, fn ($query) => $query->assignedTo($actor))
            ->with(self::RELATIONS)->orderBy('due_on')->latest('id')
            ->get(['id', 'lab_id', 'user_id', 'created_by_id', 'trainer_id', 'assessor_id', 'qualification_id', 'renewal_of_id',
                'status', 'capability', 'department_id', 'priority', 'due_on', 'scheduled_on', 'cycle']);
        $docs = $this->documents->rows($plans, $actor, $lab);
        $available = $this->availablePeople($plans, $lab);

        return $plans->map(fn (CompetencePlan $plan): array => $this->summary($plan, $actor, $docs->get($plan->id, collect()), $available))->values()->toBase();
    }

    /** @param Collection<int,CompetencePlan> $plans
     * @return Collection<int,int>
     */
    private function availablePeople(Collection $plans, int $lab): Collection
    {
        $ids = $plans->flatMap(fn (CompetencePlan $plan): array => [$plan->user_id, $plan->trainer_id, $plan->assessor_id])->filter()->unique();

        return $this->ownership->eligibleUsers($lab)->whereKey($ids->all())->pluck('users.id')->flip();
    }

    /** @return array<string,mixed> */
    private function summary(CompetencePlan $plan, User $actor, Collection $documents, Collection $available): array
    {
        $open = in_array($plan->status, CompetencePlan::OPEN, true);
        $assessment = $plan->status === 'trained';
        $training = $plan->status === 'planned';
        $active = $available->has($plan->user_id);
        $unavailable = match (true) {
            ! $active => 'trainee',
            $training && ! $available->has($plan->trainer_id) => 'trainer',
            ($assessment || $training) && ! $available->has($plan->assessor_id) => 'assessor',
            default => null,
        };
        $owner = match ($plan->status) {
            'planned' => $plan->trainer, 'trained' => $plan->assessor,
            default => $plan->coordinator,
        };
        $date = $training ? $plan->scheduled_on : ($open ? $plan->due_on : $plan->qualification?->authorized_until);
        $changed = $documents->contains('changed', true);
        $unread = $documents->whereNull('read_at')->count();
        $manager = CompetencePlan::manages($actor);
        $mine = ($training && $plan->trainer_id === $actor->id) || ($assessment && $plan->assessor_id === $actor->id)
            || ($manager && (($plan->status === 'passed' && $actor->id !== $plan->user_id) || $plan->status === 'identified'
                || $unavailable || $changed || $documents->contains('can_send', true)))
            || $documents->contains('can_confirm', true);

        return [
            ...CompetenceSources::summary($plan), 'person_id' => $plan->user_id, 'scope' => $plan->capability,
            'active' => $active, 'unavailable' => $unavailable,
            'department' => $plan->department?->name, 'department_id' => $plan->department_id, 'owner' => $open ? $owner?->name : null,
            'priority' => $plan->priority, 'mine' => $mine, 'open' => $open, 'cycle' => $plan->cycle,
            'deadline' => $date?->toDateString(), 'late' => $open && $date?->lt(today()),
            'documents' => $documents->count(), 'changed' => $changed, 'unread' => $unread,
            'renewal_of_id' => $plan->renewal_of_id, 'qualification_id' => $plan->qualification_id,
            'standing' => $plan->qualification?->monitoringStatus(),
        ];
    }

    /** @return array<string,mixed> */
    public function detail(CompetencePlan $plan, User $actor): array
    {
        $plan->loadMissing(self::RELATIONS);
        $documents = $this->documents->rows(collect([$plan]), $actor, $plan->lab_id)->get($plan->id, collect());
        $summary = $this->summary($plan, $actor, $documents, $this->availablePeople(collect([$plan]), $plan->lab_id));
        $manager = CompetencePlan::manages($actor);
        $active = $summary['active'];
        $actions = collect(RecordCompetence::allowed($plan))->filter(function (string $op) use ($plan, $actor, $active, $manager, $summary): bool {
            if (session()->has('impersonate') || (! $active && ! in_array($op, ['cancel', 'unlink', 'withdraw', 'suspend'], true))) {
                return false;
            }
            if ($op === 'complete' || $op === 'assess') {
                return ($op === 'complete' ? $plan->trainer_id : $plan->assessor_id) === $actor->id;
            }
            if (in_array($op, ['authorize', 'suspend', 'resume', 'withdraw', 'review'], true) && $actor->id === $plan->user_id) {
                return false;
            }

            return $manager && ($op !== 'review' || $summary['changed'])
                && ($op !== 'resume' || ! $plan->qualification->authorized_until?->lt(today()));
        })->values();
        $next = $plan->qualification_id ? CompetencePlan::query()->visibleTo($actor, $plan->lab_id)
            ->where('renewal_of_id', $plan->qualification_id)->latest('id')->first() : null;
        $previous = $plan->renewal_of_id ? CompetencePlan::query()->visibleTo($actor, $plan->lab_id)
            ->where('qualification_id', $plan->renewal_of_id)->first() : null;
        $files = $this->eventDocuments($plan, $actor);
        $sources = $this->sources->forPlan($plan, $actor);
        $visibleLinks = $sources->keyBy('id');

        return [
            ...$summary, 'revision' => $plan->revision(), 'actions' => $actions,
            ...$plan->only(['need', 'trainer_id', 'assessor_id', 'programme', 'criteria', 'method', 'minimum_score', 'score', 'training_reference']),
            'trainer' => $plan->trainer?->name, 'assessor' => $plan->assessor?->name, 'coordinator' => $plan->coordinator?->name,
            'scheduled_on' => $plan->scheduled_on?->toDateString(), 'trained_on' => $plan->trained_on?->toDateString(),
            'assessed_on' => $plan->assessed_on?->toDateString(), 'authorized_from' => $plan->qualification?->authorized_from?->toDateString(),
            'authorized_until' => $plan->qualification?->authorized_until?->toDateString(),
            'authorized_by' => $plan->qualification?->qualifiedBy?->name, 'created_on' => $plan->created_at->toDateString(),
            'documents' => $documents, 'sources' => $sources,
            'next' => $next?->url(), 'previous' => $previous?->url(),
            'events' => collect($plan->events)->reverse()
                ->reject(fn (array $event): bool => in_array($event['operation'], ['link', 'unlink'], true)
                    && ! $visibleLinks->has($event['link_id']))
                ->map(fn (array $event): array => [
                    ...Arr::except($event, ['actor_id', 'editions', 'readings', 'version_id', 'link_id', 'next_id', 'qualification_id', 'renewal_of_id']),
                    ...$this->originDetails($visibleLinks, $event),
                    'title' => (RecordCompetence::EVENTS + ['identify' => 'Identificou a necessidade', 'replace' => 'Renovou a autorização'])[$event['operation']],
                    'files' => collect($event['files'] ?? [])->map(fn (array $file): array => [
                        'name' => $file['name'], 'size' => $file['size'], 'url' => route('competence-plans.evidence', [$plan, $file['id']]),
                    ])->values(),
                    'editions' => $files->only($event['editions'] ?? [])->map(fn (array $file, string $id): array => [
                        ...$file, 'read_at' => $event['readings'][$id] ?? null,
                    ])->values(),
                ])->values(),
        ];
    }

    /** @param Collection<int,array<string,mixed>> $links
     * @param  array<string,mixed>  $event
     * @return array<string,mixed>
     */
    private function originDetails(Collection $links, array $event): array
    {
        $link = $links->get($event['link_id'] ?? null);
        if (! $link || ! in_array($event['operation'], ['link', 'unlink'], true)) {
            return [];
        }

        return [
            'source' => Arr::only($link['source'], ['reference', 'url']),
            'reason' => $event['operation'] === 'unlink' ? $link['withdrawal'] : $link['reason'],
        ];
    }

    /** @return Collection<string,array<string,string>> */
    private function eventDocuments(CompetencePlan $plan, User $actor): Collection
    {
        $versions = collect($plan->events)->pluck('editions')->flatten()->unique()->values();
        if ($versions->isEmpty()) {
            return collect();
        }

        return VAPFile::query()->where('lab_id', $plan->lab_id)->visibleTo($actor)
            ->whereHas('versions', fn ($query) => $query->whereKey($versions->all()))->with(['versions', 'permissions'])->get()
            ->flatMap(fn (VAPFile $file): array => $file->versions
                ->filter(fn (VAPFileVersion $v): bool => $versions->contains($v->id) && $file->allowsRevision($actor, $v))
                ->mapWithKeys(fn (VAPFileVersion $v): array => [$v->id => [
                    'name' => ($v->issue['document_number'] ?? $v->issue['name'] ?? $file->name).' · '.$v->revision_code,
                    'url' => route('file-manager.show', [$file, 'version' => $v->id]),
                ]])->all());
    }

    /** @param array<string,mixed> $values
     * @return array<string,mixed>|null
     */
    public function prefill(User $actor, int $lab, array $values): ?array
    {
        if (! $values) {
            return null;
        }
        abort_unless(CompetencePlan::manages($actor), 403);
        if (isset($values['source_type'])) {
            return ['source' => $this->sources->origin($actor, $lab, $values['source_type'], $values['source_id'])];
        }
        if (isset($values['document_version_id'])) {
            $edition = $this->documents->choices($actor, $lab, '', $values['document_version_id'])[0] ?? abort(404);

            return ['documents' => [$edition]];
        }
        if (isset($values['renew'])) {
            $entry = PersonnelQualification::query()->where('lab_id', $lab)->whereIn('user_id', $this->ownership->eligibleUsers($lab)->select('id'))
                ->whereNot('capability', '*')->findOrFail($values['renew']);
            $prior = CompetencePlan::query()->where('lab_id', $lab)->where('qualification_id', $entry->id)->first();
            abort_unless($entry->is_active || $prior?->status === 'suspended', 404);
            $documents = $prior ? $this->documents->rows(collect([$prior]), $actor, $lab)->get($prior->id, collect()) : collect();

            return [
                'user_ids' => [$entry->user_id], 'capability' => $entry->capability, 'department_id' => $entry->department_id,
                'renewal_of_id' => $entry->id, 'expires' => $entry->authorized_until?->toDateString(),
                'documents' => $documents->pluck('current')->filter()->values(), 'missing_documents' => $documents->whereNull('current')->count(),
            ];
        }

        return isset($values['person']) ? ['user_ids' => [$this->ownership->eligibleUsers($lab)->findOrFail($values['person'])->id]] : null;
    }
}
