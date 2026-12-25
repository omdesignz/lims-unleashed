<?php

namespace App\Actions;

use App\Http\Requests\QualityImprovementRequest;
use App\Models\ImprovementAction;
use App\Models\ISOActivityLog;
use App\Models\QualityImprovement;
use App\Models\User;
use App\Services\DocumentQualityLinks;
use App\Services\ImprovementRegister;
use App\Services\ImprovementSources;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\NonConformityEvidence;
use App\Support\QualityRecords;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RecordImprovement
{
    public const EVENTS = [
        'propose' => 'Propôs uma melhoria', 'edit' => 'Actualizou a proposta', 'plan' => 'Aprovou o plano',
        'complete' => 'Executou uma acção', 'note' => 'Acrescentou evidência', 'verify' => 'Avaliou a eficácia',
        'reassign' => 'Alterou uma acção', 'reschedule' => 'Actualizou a coordenação e verificação',
        'link' => 'Associou uma origem', 'unlink' => 'Retirou uma ligação', 'dismiss' => 'Decidiu não prosseguir',
        'revise' => 'Devolveu o plano para revisão', 'reopen' => 'Reabriu a melhoria',
    ];

    public function __construct(
        private readonly LaboratoryWorkflowMutationAccess $access,
        private readonly QualityRecords $records,
        private readonly ImprovementSources $sources,
        private readonly ImprovementRegister $register,
        private readonly NonConformityEvidence $files,
    ) {}

    public function create(QualityImprovementRequest $request): QualityImprovement
    {
        return DB::transaction(function () use ($request): QualityImprovement {
            $lab = $request->integer('context_lab_id');
            $actor = $this->access->operator($request->user()->id, $lab, $request->permission());
            $data = $request->values();
            $item = QualityImprovement::create([
                ...Arr::only($data, ['title', 'opportunity', 'benefit', 'area', 'priority']),
                'lab_id' => $lab, 'owner_id' => $actor->id, 'created_by_id' => $actor->id, 'decide_by' => today()->addWeek(),
            ]);
            $source = isset($data['source_type']) ? $this->sources->attach($actor, $item, $data, true) : [];
            $this->event($item, $actor, 'propose', $source);
            abort_unless($item->save(), 409);
            ISOActivityLog::recordQualityChange($item->refresh(), $actor, 'created', self::EVENTS['propose'], []);

            return $item;
        }, 3);
    }

    public function execute(QualityImprovementRequest $request, int $id): QualityImprovement
    {
        return DB::transaction(function () use ($request, $id): QualityImprovement {
            $lab = $request->integer('context_lab_id');
            $actor = $this->access->operator($request->user()->id, $lab, $request->permission());
            $op = $request->validated('operation');
            abort_unless(ImprovementSources::visible($actor, $lab)->whereKey($id)->exists(), 404);

            return $this->records->change($request, QualityImprovement::class, $id, $op, self::EVENTS[$op],
                function (QualityImprovement $item) use ($request, $lab, $actor, $op): void {
                    $data = $request->values();
                    $context = $this->sources->context($actor, $lab, collect([$item]), true)[$item->id];
                    $stage = $context['outdated'] ? 'recheck' : $item->status;
                    $allowed = match ($stage) {
                        'proposed', 'rework' => ['edit', 'plan', 'note', 'dismiss', 'link', 'unlink'],
                        'implementing' => ['complete', 'note', 'reassign', 'reschedule', 'revise'],
                        'verifying' => ['note', 'verify', 'reschedule', 'revise'],
                        'recheck' => ['verify', 'reschedule', 'reopen'],
                        'effective', 'dismissed' => ['reopen'],
                        default => [],
                    };
                    if (! in_array($op, $allowed, true)) {
                        throw ValidationException::withMessages(['operation' => 'A melhoria mudou de etapa. Consulte o estado actual antes de continuar.']);
                    }
                    if (in_array($op, ['plan', 'verify'], true) && ! hash_equals($context['evidence_stamp'], $data['evidence_stamp'])) {
                        throw ValidationException::withMessages(['evidence_stamp' => 'As origens foram actualizadas. Confirme novamente os resultados.']);
                    }
                    $types = $item->accessTypes($context['links']);
                    abort_if(array_diff($types, array_keys(ImprovementSources::available($actor))), 404);
                    $assignees = collect([$item->owner_id, $data['owner_id'] ?? null, $data['reviewer_id'] ?? null, ...array_column($data['actions'] ?? [], 'owner_id')])
                        ->filter()->unique()->values()->all();
                    $people = ImprovementRegister::eligible($this->register->people($lab, $assignees), $types);
                    $detail = match ($op) {
                        'edit' => $this->edit($item, $data, $people),
                        'link' => $this->link($item, $actor, $data, $people),
                        'unlink' => $this->unlink($item, $data, $context),
                        'plan' => $this->plan($item, $data, $context, $people),
                        'reassign', 'complete' => $this->action($item, $actor, $op, $data, $people, $context['baseline_period']),
                        'reschedule' => $this->reschedule($item, $data, $people, $context['baseline_period']),
                        'verify' => $this->verify($item, $actor, $data, $context, $people),
                        'reopen', 'revise', 'dismiss' => $this->decision($item, $op),
                        'note' => [],
                    };
                    $this->event($item, $actor, $op, [
                        'note' => $data['note'] ?? null, 'files' => $this->files->add($item, $data['attachment_files'] ?? []), ...$detail,
                    ]);
                });
        }, 3);
    }

    /** @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private function edit(QualityImprovement $item, array $data, Collection $people): array
    {
        $owner = $this->person($people, $data['owner_id'], 'owner_id');
        $previous = [...$item->only(['title', 'opportunity', 'benefit']), 'owner' => $item->owner?->name, 'decide_by' => $item->decide_by->toDateString()];
        $item->fill(Arr::only($data, ['title', 'opportunity', 'benefit', 'area', 'priority', 'owner_id', 'decide_by']));

        return ['owner' => $owner['name'], 'decide_by' => $data['decide_by'], 'priority' => $data['priority'],
            'before' => array_diff_assoc($previous, [...$item->only(['title', 'opportunity', 'benefit']), 'owner' => $owner['name'], 'decide_by' => $data['decide_by']]),
        ];
    }

    /** @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private function link(QualityImprovement $item, User $actor, array $data, Collection $people): array
    {
        if (! in_array($data['source_type'], $people->get($item->owner_id)['types'] ?? [], true)) {
            throw ValidationException::withMessages(['source_type' => 'O responsável actual não pode consultar esta origem. Altere a atribuição primeiro.']);
        }

        return $this->sources->attach($actor, $item, $data);
    }

    /** @param array<string,mixed> $data
     * @param  array<string,mixed>  $context
     * @return array<string,mixed>
     */
    private function unlink(QualityImprovement $item, array $data, array $context): array
    {
        $link = collect($context['links'])->firstWhere('link_id', $data['link_id']);
        if ($link && ($link['baseline_cycle'] || $link['confirmation_cycle'])) {
            throw ValidationException::withMessages(['link_id' => 'Conserve os períodos já usados na medição de um ciclo.']);
        }
        if (! $link || ! DB::table('quality_improvement_links')->where('lab_id', $item->lab_id)->where('improvement_id', $item->id)
            ->where('id', $data['link_id'])->delete()) {
            throw ValidationException::withMessages(['link_id' => 'Reveja as origens associadas à melhoria.']);
        }

        return ['link_id' => $link['link_id'], 'source_type' => $link['type'], 'reference' => $link['reference']];
    }

    /** @param array<string,mixed> $data
     * @param  array<string,mixed>  $context
     * @return array<string,mixed>
     */
    private function plan(QualityImprovement $item, array $data, array $context, Collection $people): array
    {
        $owner = $this->person($people, $data['owner_id'], 'owner_id');
        $reviewer = $this->person($people, $data['reviewer_id'], 'reviewer_id');
        $links = collect($context['links']);
        $required = array_map('intval', $data['required_links'] ?? []);
        if ($links->contains('missing', true) || array_diff($required, $links->where('type', '!=', 'quality_objective')->pluck('link_id')->all())) {
            throw ValidationException::withMessages(['required_links' => 'Confirme as origens disponíveis antes de aprovar o plano.']);
        }

        $item->forceFill([
            ...Arr::only($data, ['owner_id', 'reviewer_id', 'method', 'verify_on']),
            'cycle' => $item->cycle + 1, 'status' => 'implementing', 'implemented_at' => null, 'result' => null,
            'verified_at' => null, 'checked_revision' => null, 'confirmation_start' => null,
            'objective_id' => null, 'baseline_start' => null, 'baseline_revision' => null,
        ]);
        if ($data['measure'] === 'objective') {
            $link = $links->where('type', 'quality_objective')->firstWhere('link_id', $data['metric_link_id']);
            if (! $link || ! $link['active'] || ! $link['ready'] || $link['metric']['met'] !== false) {
                throw ValidationException::withMessages(['metric_link_id' => 'Escolha um período concluído de um objectivo activo, com meta por atingir e sem correcções pendentes.']);
            }
            $this->checkWindow($link, max(array_column($data['actions'], 'due_on')), $data['verify_on'], 'metric_link_id');
            $item->forceFill([
                ...Arr::only($link['metric'], ['target', 'direction', 'unit']), 'baseline' => $link['metric']['value'],
                'indicator' => $link['title'], 'objective_id' => $link['id'], 'baseline_start' => $link['period_start'], 'baseline_revision' => $link['proof'],
            ]);
        } else {
            $item->forceFill(Arr::only($data, ['unit', 'indicator', 'baseline', 'direction', 'target']));
            $this->checkValue($item, 'baseline', $item->baseline);
            $this->checkValue($item, 'target', $item->target);
            if ($item->meets($item->baseline)) {
                throw ValidationException::withMessages(['target' => 'A meta deve representar uma melhoria em relação ao valor inicial.']);
            }
        }
        foreach ($data['actions'] as $index => $step) {
            $this->person($people, $step['owner_id'], 'actions.'.$index.'.owner_id');
            if ((int) $step['owner_id'] === $item->reviewer_id || $item->owner_id === $item->reviewer_id) {
                throw ValidationException::withMessages(['reviewer_id' => 'Escolha uma pessoa independente da execução e da coordenação.']);
            }
            $item->actions()->create([...$step, 'lab_id' => $item->lab_id, 'cycle' => $item->cycle]);
        }

        return [
            ...$item->only(['indicator', 'baseline', 'target', 'unit', 'direction', 'method']),
            'verify_on' => $data['verify_on'], 'owner_id' => $owner['id'], 'owner' => $owner['name'], 'reviewer' => $reviewer['name'],
            'conditions' => $this->conditions($context['links'], $required), 'reading_detail' => $link['metric']['detail'] ?? null,
            'required_links' => $required, 'metric' => $link['reference'] ?? null, 'metric_link_id' => $link['link_id'] ?? null,
        ];
    }

    /** Preserve each condition as it stood when the plan or conclusion was signed.
     * @param  list<array<string,mixed>>  $links
     * @param  list<int>  $required
     * @return list<array{reference:string,ready:bool,state:string}>
     */
    private function conditions(array $links, array $required): array
    {
        return collect($links)->whereInStrict('link_id', $required)
            ->map(fn (array $link): array => Arr::only($link, ['reference', 'ready', 'state']))->values()->all();
    }

    /** @param array<string,mixed> $source */
    private function checkWindow(array $source, string $lastDay, string $review, string $field): void
    {
        $earliest = ImprovementSources::firstReading($source['metric']['frequency'], $lastDay);
        $date = CarbonImmutable::parse($earliest);
        if ($source['ends_on'] && $source['ends_on'] < $date->subDay()->toDateString()) {
            throw ValidationException::withMessages([$field => 'O objectivo termina antes de haver um período completo após a execução. Reveja os prazos ou use um indicador próprio.']);
        }
        if ($review < $earliest) {
            $message = 'Preveja a verificação após um período completo, a partir de '.$date->format('d/m/Y').'.';
            throw ValidationException::withMessages([$field === 'due_on' ? $field : 'verify_on' => $message]);
        }
    }

    /** @param array<string,mixed> $data
     * @param  array<string,mixed>|null  $baseline
     * @return array<string,mixed>
     */
    private function action(QualityImprovement $item, User $actor, string $op, array $data, Collection $people, ?array $baseline): array
    {
        $current = $item->actions()->where('lab_id', $item->lab_id)->where('cycle', $item->cycle)->whereNull('completed_at');
        $step = $current->clone()->lockForUpdate()->find($data['action_id']);
        if (! $step) {
            throw ValidationException::withMessages(['action_id' => 'Escolha uma acção pendente do ciclo actual.']);
        }
        if ($op === 'reassign') {
            $owner = $this->person($people, $data['owner_id'], 'owner_id');
            if ($owner['id'] === $item->reviewer_id) {
                throw ValidationException::withMessages(['owner_id' => 'A verificação e a execução cabem a pessoas diferentes.']);
            }
            if ($data['due_on'] > $item->verify_on->toDateString()) {
                throw ValidationException::withMessages(['due_on' => 'Ajuste primeiro a data da verificação.']);
            }
            if ($baseline) {
                $this->checkWindow($baseline, $data['due_on'], $item->verify_on->toDateString(), 'due_on');
            }
            $before = ['previous_owner' => $step->owner?->name, 'previous_due_on' => $step->due_on->toDateString()];
            $step->fill(Arr::only($data, ['owner_id', 'due_on']));
            abort_unless($step->save(), 409);

            return [...$before, 'action_id' => $step->id, 'description' => $step->description, 'owner' => $owner['name'], 'due_on' => $data['due_on']];
        }
        abort_unless($step->owner_id === $actor->id && $item->reviewer_id !== $actor->id, 403);
        $step->forceFill(['completed_by_id' => $actor->id, 'implementation' => $data['note'], 'completed_at' => now()]);
        abort_unless($step->save(), 409);
        if (! $current->exists()) {
            $item->status = 'verifying';
            $item->implemented_at = now();
        }

        return ['action_id' => $step->id, 'description' => $step->description, 'last' => $item->status === 'verifying'];
    }

    /** @param array<string,mixed> $data
     * @param  array<string,mixed>|null  $baseline
     * @return array<string,mixed>
     */
    private function reschedule(QualityImprovement $item, array $data, Collection $people, ?array $baseline): array
    {
        $owner = $this->person($people, $data['owner_id'], 'owner_id');
        $reviewer = $this->person($people, $data['reviewer_id'], 'reviewer_id');
        $actions = $item->actions()->where('lab_id', $item->lab_id)->where('cycle', $item->cycle)->get();
        if ($owner['id'] === $reviewer['id'] || in_array($reviewer['id'], $item->coordinators(), true) || $actions->contains('owner_id', $reviewer['id']) || $actions->contains('completed_by_id', $reviewer['id'])) {
            throw ValidationException::withMessages(['reviewer_id' => 'Escolha alguém que não tenha coordenado nem executado acções neste ciclo.']);
        }
        if ($actions->whereNull('completed_at')->contains(fn (ImprovementAction $step): bool => $step->due_on->toDateString() > $data['verify_on'])) {
            throw ValidationException::withMessages(['verify_on' => 'A verificação deve ser prevista para depois de terminarem as acções.']);
        }
        if ($baseline) {
            $lastDay = $item->implemented_at ?? $actions->whereNull('completed_at')->max('due_on')?->max(today()) ?? today();
            $this->checkWindow($baseline, $lastDay->toDateString(), $data['verify_on'], 'verify_on');
        }
        $item->forceFill(Arr::only($data, ['owner_id', 'reviewer_id', 'verify_on']));

        return ['owner_id' => $owner['id'], 'owner' => $owner['name'], 'reviewer' => $reviewer['name'], 'verify_on' => $data['verify_on']];
    }

    /** @param array<string,mixed> $data
     * @param  array<string,mixed>  $context
     * @return array<string,mixed>
     */
    private function verify(QualityImprovement $item, User $actor, array $data, array $context, Collection $people): array
    {
        abort_unless($item->reviewer_id === $actor->id && ! in_array($actor->id, $item->coordinators(), true), 403);
        $steps = $item->actions()->where('lab_id', $item->lab_id)->where('cycle', $item->cycle)->lockForUpdate()->get();
        if (! $item->implemented_at || $steps->isEmpty() || $steps->contains('completed_by_id', $actor->id)
            || $steps->contains('owner_id', $actor->id) || $steps->whereNull('completed_at')->isNotEmpty()) {
            throw ValidationException::withMessages(['operation' => 'Conclua todas as acções antes da verificação independente.']);
        }
        if ($item->verify_on->isAfter(today())) {
            throw ValidationException::withMessages(['operation' => 'Aguarde a data de verificação prevista no plano.']);
        }
        $confirmation = null;
        if ($item->objective_id) {
            $confirmation = collect($context['confirmations'])->firstWhere('period_start', $data['confirmation_start'] ?? null);
            if (isset($data['result']) || ! $confirmation || $confirmation['proof'] !== ($data['confirmation_revision'] ?? null) || $context['baseline_changed']) {
                throw ValidationException::withMessages(['confirmation_start' => 'Confirme o valor inicial e escolha um período completo posterior à execução, com resultado actual.']);
            }
            $value = $confirmation['metric']['value'];
        } else {
            if (! isset($data['result']) || isset($data['confirmation_start'])) {
                throw ValidationException::withMessages(['result' => 'Indique o resultado medido após a execução.']);
            }
            $value = (float) $data['result'];
            $this->checkValue($item, 'result', $value);
        }
        $effective = $data['outcome'] === 'effective';
        if ($effective) {
            DocumentQualityLinks::ensureAnswered($item->lab_id, 'improvement', $item->id, 'outcome');
        }
        if ($effective && ! $people->has($item->owner_id)) {
            throw ValidationException::withMessages(['outcome' => 'Actualize a coordenação antes de confirmar a eficácia.']);
        }
        if ($effective && (! $item->meets($value) || $context['blocked'])) {
            throw ValidationException::withMessages(['outcome' => 'A meta deve ser atingida e as condições de verificação devem estar cumpridas.']);
        }
        $confirmationLink = null;
        if ($confirmation) {
            $existing = collect($context['links'])->where('type', 'quality_objective')->where('id', $item->objective_id)
                ->firstWhere('period_start', $confirmation['period_start']);
            $confirmationLink = $existing['link_id'] ?? $this->sources->attach($actor, $item, [
                'source_type' => 'quality_objective', 'source_id' => $item->objective_id,
                'period_start' => $confirmation['period_start'], 'source_stamp' => $confirmation['stamp'],
            ])['link_id'];
        }
        $item->forceFill([
            'status' => $effective ? 'effective' : 'rework', 'verified_at' => now(), 'result' => $value,
            'confirmation_start' => $confirmation['period_start'] ?? null,
            'checked_revision' => ImprovementSources::confirmation($context['proof'], $confirmation),
        ]);
        if (! $effective) {
            $item->decide_by = today()->addWeek();
        }

        return [
            ...$item->only(['indicator', 'unit', 'baseline', 'direction', 'target', 'result']),
            'conditions' => $this->conditions($context['links'], $item->requiredLinks()),
            'reading_detail' => $confirmation['metric']['detail'] ?? null, 'target_met' => $item->meets($value),
            'confirmation_link_id' => $confirmationLink, 'confirmation' => $confirmation['reference'] ?? null,
            'next_steps' => $data['next_steps'], 'outcome' => $data['outcome'],
        ];
    }

    /** @return array<string,mixed> */
    private function decision(QualityImprovement $item, string $op): array
    {
        $previous = $item->status;
        if ($op === 'dismiss') {
            DocumentQualityLinks::ensureAnswered($item->lab_id, 'improvement', $item->id, 'operation');
        }
        $item->status = $op === 'dismiss' ? 'dismissed' : ($item->cycle ? 'rework' : 'proposed');
        if ($op !== 'dismiss') {
            $item->decide_by = today()->addWeek();
        }

        return ['previous' => $previous];
    }

    /** @return array{id:int,name:string,types:list<string>} */
    private function person(Collection $people, int $id, string $field): array
    {
        $person = $people->get($id);
        if (! $person) {
            throw ValidationException::withMessages([$field => 'Escolha uma pessoa activa com acesso à melhoria e às suas origens neste laboratório.']);
        }

        return $person;
    }

    private function checkValue(QualityImprovement $item, string $field, float $value): void
    {
        if ($item->unit === '%' && ($value < 0 || $value > 100)) {
            throw ValidationException::withMessages([$field => 'Use uma percentagem de 0 a 100.']);
        }
    }

    /** @param array<string,mixed> $detail */
    private function event(QualityImprovement $item, User $actor, string $op, array $detail): void
    {
        $item->workflow_revision++;
        $item->events = [...($item->events ?? []), [
            'revision' => $item->workflow_revision, 'operation' => $op, 'title' => self::EVENTS[$op],
            'cycle' => $item->cycle, 'status' => $item->status, 'at' => now()->toIso8601String(),
            'by' => $actor->name, 'actor_id' => $actor->id, ...$detail,
        ]];
    }
}
