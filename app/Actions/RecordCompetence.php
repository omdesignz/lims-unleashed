<?php

namespace App\Actions;

use App\Http\Requests\CompetencePlanRequest;
use App\Models\CompetencePlan;
use App\Models\Department;
use App\Models\ISOActivityLog;
use App\Models\User;
use App\Models\VAPLab;
use App\Services\CompetenceDocuments;
use App\Services\CompetenceSources;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\NonConformityEvidence;
use App\Support\QualityRecords;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RecordCompetence
{
    public const EVENTS = [
        'plan' => 'Planeou a formação', 'reschedule' => 'Actualizou o prazo e a avaliação',
        'complete' => 'Registou a formação', 'assess' => 'Avaliou a competência', 'return' => 'Pediu reforço da formação',
        'authorize' => 'Autorizou o exercício da actividade', 'suspend' => 'Suspendeu a autorização', 'resume' => 'Reactivou a autorização',
        'withdraw' => 'Revogou a autorização', 'cancel' => 'Encerrou sem autorização',
        'documents' => 'Actualizou os documentos de formação', 'distribute' => 'Enviou uma revisão para leitura',
        'review' => 'Confirmou a competência após revisão documental',
        'link' => 'Associou uma origem', 'unlink' => 'Retirou o pedido de formação',
    ];

    public function __construct(
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly LaboratoryWorkflowMutationAccess $access,
        private readonly QualityRecords $records,
        private readonly NonConformityEvidence $evidence,
        private readonly CompetenceSources $sources,
        private readonly CompetenceDocuments $documents,
        private readonly ManageCompetenceAuthorization $authorization,
    ) {}

    /** @return Collection<int,CompetencePlan> */
    public function create(CompetencePlanRequest $request): Collection
    {
        return DB::transaction(function () use ($request): Collection {
            $lab = $request->integer('context_lab_id');
            $values = $request->values();
            $ids = array_map('intval', $values['user_ids']);
            $scheduled = $request->boolean('schedule_now');
            $people = $this->people($lab, [$request->user()->id, ...$ids, $values['trainer_id'] ?? null, $values['assessor_id'] ?? null]);
            $actor = $this->manager($request, $lab);
            if (array_diff($ids, $people->modelKeys())) {
                throw ValidationException::withMessages(['user_ids' => 'Seleccione apenas membros activos e verificados deste laboratório.']);
            }
            $department = $request->integer('department_id') ?: null;
            $this->department($department);
            $renewal = $request->integer('renewal_of_id') ?: null;
            if ($renewal && count($ids) !== 1) {
                throw ValidationException::withMessages(['renewal_of_id' => 'Cada renovação pertence a uma pessoa.']);
            }
            $scope = trim($values['capability']);
            if (! $renewal) {
                foreach (CompetencePlan::ACTIVITIES as $code => $name) {
                    if (in_array(mb_strtolower($scope), [$code, mb_strtolower($name)], true)) {
                        $scope = $code;
                    }
                }
            }
            $documents = $this->documents->select($actor, $lab, $values['document_version_ids'] ?? []);
            $readings = $request->boolean('issue_readings')
                ? $this->documents->distributeAtEnrolment($documents, $actor, $ids, $values['due_on']) : [];
            $created = collect();
            foreach ($ids as $id) {
                $this->authorization->checkScope($lab, $people[$id], $scope, $department, $renewal);
                $plan = CompetencePlan::query()->create([
                    ...Arr::only($values, ['need', 'priority', 'due_on']), 'lab_id' => $lab, 'user_id' => $id,
                    'created_by_id' => $actor->id, 'capability' => $scope, 'department_id' => $department, 'renewal_of_id' => $renewal,
                ]);
                $this->documents->replace($plan, $documents);
                $origin = isset($values['source_type']) ? $this->sources->attach($plan, $actor, $values) : null;
                $this->event($plan, $actor, 'identify', ['reason' => $plan->need, 'link_id' => $origin, 'renewal_of_id' => $renewal]);
                foreach ($readings[$id] ?? [] as $version) {
                    $this->event($plan, $actor, 'distribute', ['version_id' => $version, 'due_on' => $values['due_on']]);
                }
                if ($scheduled) {
                    $this->schedule($plan, $values, $people);
                    $this->event($plan, $actor, 'plan', $this->scheduleEvidence($plan, $people));
                }
                abort_unless($plan->save(), 409);
                ISOActivityLog::recordQualityChange($plan->refresh(), $actor, 'created', 'Identificou uma necessidade de formação', []);
                $created->push($plan);
            }

            return $created;
        }, 3);
    }

    public function execute(CompetencePlanRequest $request, int $id): CompetencePlan
    {
        return DB::transaction(function () use ($request, $id): CompetencePlan {
            $values = $request->values();
            $op = $values['operation'];
            $lab = $request->integer('context_lab_id');
            $plan = CompetencePlan::query()->visibleTo($request->user(), $lab)->findOrFail($id);
            $people = $this->people($lab, [$request->user()->id, $plan->user_id, $plan->trainer_id, $plan->assessor_id,
                $values['trainer_id'] ?? null, $values['assessor_id'] ?? null]);
            $actor = $people->get($request->user()->id);
            abort_unless($actor && ! $request->session()->has('impersonate'), 403);
            if (! in_array($op, ['complete', 'assess'], true)) {
                $actor = $this->manager($request, $lab);
            }

            return $this->records->change($request, CompetencePlan::class, $id, $op, self::EVENTS[$op],
                function (CompetencePlan $plan) use ($op, $actor, $values, $people): void {
                    if ($op === 'complete' || $op === 'assess') {
                        abort_unless($plan->user_id !== $actor->id && ($op === 'complete' ? $plan->trainer_id : $plan->assessor_id) === $actor->id, 403);
                    }
                    if (! in_array($op, ['cancel', 'withdraw', 'suspend', 'unlink'], true) && ! $people->has($plan->user_id)) {
                        throw ValidationException::withMessages(['operation' => 'A pessoa em formação já não é membro activo deste laboratório.']);
                    }
                    if (! in_array($op, self::allowed($plan), true)) {
                        throw ValidationException::withMessages(['operation' => 'Esta decisão não está disponível nesta fase. Actualize a ficha.']);
                    }
                    $details = $this->transition($plan, $actor, $op, $values, $people);
                    if ($values['attachment_files'] ?? []) {
                        $details['files'] = $this->evidence->add($plan, $values['attachment_files']);
                    }
                    if (! in_array($op, ['link', 'unlink'], true)) {
                        $details += Arr::only($values, ['reason']);
                    }
                    $this->event($plan, $actor, $op, $details);
                });
        }, 3);
    }

    /** @return list<string> */
    public static function allowed(CompetencePlan $plan): array
    {
        $base = match ($plan->status) {
            'identified' => ['plan'],
            'planned' => ['complete', 'plan'],
            'trained' => ['assess', 'reschedule', 'return'],
            'passed' => ['authorize', 'return'],
            'authorized' => ['suspend', 'withdraw', 'review', 'distribute', 'link'],
            'suspended' => ['resume', 'withdraw', 'review', 'distribute'],
            default => [],
        };

        return in_array($plan->status, CompetencePlan::OPEN, true)
            ? [...$base, 'documents', 'distribute', 'link', 'unlink', 'cancel'] : $base;
    }

    /** @param list<int|string|null> $ids
     * @return \Illuminate\Database\Eloquent\Collection<int,User>
     */
    private function people(int $lab, array $ids): Collection
    {
        $ids = array_values(array_unique(array_filter($ids)));
        VAPLab::query()->lockForUpdate()->findOrFail($lab);
        DB::table('lab_user')->where('lab_id', $lab)->whereIn('user_id', $ids)->orderBy('user_id')->lockForUpdate()->get();

        return $this->ownership->eligibleUsers($lab)->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    private function manager(CompetencePlanRequest $request, int $lab): User
    {
        $actor = $this->access->operator($request->user()->id, $lab, 'edit_users');
        abort_unless(CompetencePlan::manages($actor), 403);

        return $actor;
    }

    private function department(?int $department): void
    {
        if ($department && ! Department::query()->lockForUpdate()->find($department)) {
            throw ValidationException::withMessages(['department_id' => 'Seleccione um departamento disponível.']);
        }
    }

    /** @param array<string,mixed> $values
     * @param  Collection<int,User>  $people
     */
    private function schedule(CompetencePlan $plan, array $values, Collection $people): void
    {
        foreach (['trainer_id', 'assessor_id'] as $field) {
            if (! $people->has($values[$field]) || (int) $values[$field] === $plan->user_id) {
                throw ValidationException::withMessages([$field => 'Seleccione outro membro activo do laboratório, diferente da pessoa em formação.']);
            }
        }
        $this->documents->verify($plan, false);
        $plan->forceFill(Arr::only($values, ['due_on', 'scheduled_on', 'trainer_id', 'assessor_id', 'programme', 'criteria', 'method']));
        $plan->minimum_score = $values['minimum_score'] ?? null;
        if ($plan->status === 'identified') {
            $plan->cycle++;
        }
        $plan->status = 'planned';
    }

    /** @param Collection<int,User> $people
     * @return array<string,mixed>
     */
    private function scheduleEvidence(CompetencePlan $plan, Collection $people): array
    {
        return [...$plan->only(['programme', 'method', 'criteria', 'minimum_score']),
            'trainer' => $people[$plan->trainer_id]->name, 'assessor' => $people[$plan->assessor_id]->name,
            'scheduled_on' => $plan->scheduled_on->toDateString(), 'due_on' => $plan->due_on->toDateString()];
    }

    /** @param array<string,mixed> $values
     * @param  Collection<int,User>  $people
     * @return array<string,mixed>
     */
    private function transition(CompetencePlan $plan, User $actor, string $op, array $values, Collection $people): array
    {
        switch ($op) {
            case 'plan':
                $this->schedule($plan, $values, $people);

                return $this->scheduleEvidence($plan, $people);
            case 'reschedule':
                $assessor = $people->get($values['assessor_id']);
                if (! $assessor || $assessor->id === $plan->user_id) {
                    throw ValidationException::withMessages(['assessor_id' => 'Indique outra pessoa activa para a avaliação.']);
                }
                $plan->assessor_id = $assessor->id;
                $plan->due_on = $values['due_on'];

                return ['assessor' => $assessor->name, 'due_on' => $values['due_on']];
            case 'complete':
                $this->documents->verify($plan, false);
                if ($values['trained_on'] < $plan->scheduled_on->toDateString()) {
                    throw ValidationException::withMessages(['trained_on' => 'A formação não pode preceder a data planeada. Actualize o plano se necessário.']);
                }
                $plan->trained_on = $values['trained_on'];
                $plan->training_reference = $values['training_reference'];
                $plan->status = 'trained';

                return Arr::only($values, ['trained_on', 'training_reference', 'evidence']);
            case 'assess':
                $readings = $this->documents->verify($plan, true, $values['assessed_on']);
                if ($values['assessed_on'] < $plan->trained_on->toDateString()) {
                    throw ValidationException::withMessages(['assessed_on' => 'A avaliação não pode preceder a formação.']);
                }
                $score = $values['score'] ?? null;
                if ($plan->minimum_score !== null && ($score === null || ($score < $plan->minimum_score && $values['outcome'] === 'passed'))) {
                    throw ValidationException::withMessages(['score' => 'Registe a classificação. A aprovação exige pelo menos '.$plan->minimum_score.'%.']);
                }
                if ($values['outcome'] === 'retrain') {
                    $this->restart($plan);
                } else {
                    $plan->status = 'passed';
                    $plan->assessed_on = $values['assessed_on'];
                    $plan->score = $score;
                }

                return ['readings' => $readings, ...Arr::only($values, ['assessed_on', 'outcome', 'score', 'evidence', 'next_steps'])];
            case 'return':
                $this->restart($plan);

                return [];
            case 'authorize':
            case 'resume':
            case 'suspend':
            case 'withdraw':
                $readings = [];
                if (in_array($op, ['authorize', 'resume'], true)) {
                    $this->department($plan->department_id);
                    $readings = $this->documents->verify($plan, true);
                }
                $this->authorization->decide($plan, $actor, $op, $values);
                if ($op === 'authorize') {
                    $this->sources->resolve($plan, $actor);
                }

                return ['qualification_id' => $plan->qualification_id, 'readings' => $readings, ...Arr::only($values, ['authorized_until'])];
            case 'cancel':
                $this->sources->resolve($plan, $actor, $values['reason']);
                $plan->renewal_of_id = null;
                $plan->status = 'cancelled';

                return [];
            case 'review':
            case 'documents':
                if ($op === 'review') {
                    abort_if($actor->id === $plan->user_id, 403);
                }
                $files = $this->documents->select($actor, $plan->lab_id, $values['document_version_ids']);
                $readings = $this->documents->replace($plan, $files, $op === 'review');
                if ($op === 'documents' && $plan->status !== 'identified') {
                    $this->restart($plan);
                }

                return ['readings' => $readings];
            case 'distribute':
                $this->documents->distribute($plan, $actor, $values['version_id'], $values['due_on']);

                return Arr::only($values, ['version_id', 'due_on']);
            case 'link':
                if ($plan->status === 'authorized') {
                    $this->documents->verify($plan, true);
                }

                return ['link_id' => $this->sources->attach($plan, $actor, $values)];
            case 'unlink':
                $this->sources->withdraw($plan, $actor, $values['link_id'], $values['reason']);

                return ['link_id' => $values['link_id']];
        }

        abort(422);
    }

    private function restart(CompetencePlan $plan): void
    {
        $plan->forceFill(['status' => 'identified', 'trained_on' => null, 'training_reference' => null,
            'assessed_on' => null, 'score' => null, 'scheduled_on' => null]);
    }

    /** @param array<string,mixed> $values */
    private function event(CompetencePlan $plan, User $actor, string $op, array $values): void
    {
        $plan->events = [...($plan->events ?? []), [
            'operation' => $op, 'by' => $actor->name, 'actor_id' => $actor->id, 'at' => now()->toIso8601String(),
            'cycle' => $plan->cycle, 'status' => $plan->status,
            'editions' => isset($values['version_id']) ? [$values['version_id']] : DB::table('competence_documents')->where('plan_id', $plan->id)->whereNull('replaced_at')->pluck('version_id')->all(),
            ...$values,
        ]];
    }
}
