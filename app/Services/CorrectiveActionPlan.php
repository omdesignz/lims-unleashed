<?php

namespace App\Services;

use App\Models\User;
use App\Models\VAPNonConformity;
use App\Models\VAPNonConformityAction;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class CorrectiveActionPlan
{
    /** @return array{tracked:bool,checks:list<array{key:string,label:string,done:bool}>,ready:bool,total:int,implemented:int,failed:int,verification_due_on:?string} */
    public function progress(VAPNonConformity $record): array
    {
        $actions = $this->active($record);
        $implemented = $actions->filter(fn (VAPNonConformityAction $action): bool => $action->planned() &&
            in_array($action->workStage(), ['implemented', 'effective'], true));
        $history = collect($record->workflow_history);
        $restart = $history->last(fn (array $event): bool => $event['action'] === 'reopen' || ($event['outcome'] ?? null) === 'ineffective');
        $fresh = ! $restart || $history->contains(fn (array $event): bool => $event['action'] === 'implement'
            && $event['revision'] > $restart['revision'] && $implemented->has($event['action_id']));

        $checks = [
            ['key' => 'owner', 'label' => 'Responsável e prazo', 'done' => filled($record->assigned_to_id) && filled($record->due_date)],
            ['key' => 'containment', 'label' => 'Contenção imediata', 'done' => filled($record->containment)],
            ['key' => 'impact', 'label' => 'Impacto avaliado', 'done' => filled($record->impact_assessment)],
            ['key' => 'cause', 'label' => 'Causa raiz identificada', 'done' => filled($record->root_cause)],
            ['key' => 'plan', 'label' => 'Plano com responsáveis e critérios', 'done' => $actions->isNotEmpty() && $actions->every(fn (VAPNonConformityAction $action): bool => $action->planned())],
            ['key' => 'implemented', 'label' => $fresh ? 'Execução comprovada' : 'Nova intervenção após reabertura',
                'done' => $fresh && $implemented->isNotEmpty() && $implemented->count() === $actions->count()],
        ];

        return [
            'tracked' => $record->tracksActions(), 'checks' => $checks,
            'ready' => ! in_array(false, array_column($checks, 'done'), true),
            'total' => $actions->count(), 'implemented' => $implemented->count(),
            'failed' => $actions->whereStrict('was_effective', false)->count(),
            'verification_due_on' => $actions->min('verification_due_on')?->toDateString(),
        ];
    }

    /** @return Collection<int,VAPNonConformityAction> */
    public function active(VAPNonConformity $record): Collection
    {
        return $record->actions->reject(fn (VAPNonConformityAction $action): bool => $action->trashed() || (int) $action->lab_id !== (int) $record->lab_id)->keyBy('id');
    }

    public function ensureReady(VAPNonConformity $record): void
    {
        $plan = $this->progress($record);
        if (! $plan['ready']) {
            $missing = collect($plan['checks'])->where('done', false)->pluck('label')->join(', ');
            throw ValidationException::withMessages(['transition' => 'Complete o trabalho em falta. '.$missing.'.']);
        }
    }

    /** @param array<string,mixed> $context */
    public function canReceiveHandoff(User $user, array $context): bool
    {
        $case = VAPNonConformity::query()->where('lab_id', $context['lab_id'])->open()->find($context['non_conformity_id'] ?? null);
        if (! $case) {
            return false;
        }
        $type = $context['handoff'];
        $history = collect($case->workflow_history);
        if ($type === 'triage') {
            $event = $history->last(fn (array $item): bool => $item['action'] === 'triage');

            return (int) $case->assigned_to_id === $user->id && ($event['revision'] ?? null) === ($context['revision'] ?? -1);
        }

        $action = $case->actions()->where('lab_id', $case->lab_id)->find($context['action_id'] ?? null);
        if (! $action) {
            return false;
        }
        $event = $history->last(fn (array $item): bool => ($item['action_id'] ?? null) === $action->id);
        if (($event['revision'] ?? null) !== ($context['revision'] ?? -1) || $event['action'] !== $type) {
            return false;
        }

        return match ($type) {
            'plan' => (int) $action->assigned_to_id === $user->id && $action->workStage() === 'planned'
                && $user->canAny(['edit_occurrences', 'resolve_non_conformities']),
            'implement' => (int) $case->assigned_to_id === $user->id && $action->workStage() === 'implemented',
            default => false,
        };
    }

    /** @param array<string,mixed> $input */
    public static function requestFingerprint(array $input): string
    {
        unset($input['request_id'], $input['workflow_revision']);
        $input['attachment_files'] = collect($input['attachment_files'] ?? [])->map(
            fn (UploadedFile $file): array => [$file->getClientOriginalName(), hash_file('sha256', $file->getRealPath())]
        )->all();
        ksort($input);

        return hash_hmac('sha256', json_encode($input, JSON_THROW_ON_ERROR), config('app.key'));
    }

    /**
     * @param  list<array{action_id:int,outcome:string,evidence:string}>  $checks
     * @return array{effective:bool,evidence:string,checks:list<array<string,mixed>>}
     */
    public function assess(VAPNonConformity $record, User $operator, array $checks): array
    {
        $this->ensureReady($record);
        $actions = $this->active($record);
        $submitted = collect($checks)->keyBy(fn (array $check): int => (int) $check['action_id']);
        if ($actions->count() !== count($checks) || $actions->keys()->diff($submitted->keys())->isNotEmpty()) {
            throw ValidationException::withMessages(['checks' => 'Avalie cada acção activa uma única vez.']);
        }

        $effective = true;
        $results = [];
        foreach ($actions as $action) {
            $check = $submitted->get($action->id);
            $passed = $check['outcome'] === 'effective';
            $effective = $effective && $passed;
            $action->forceFill([
                'checked_at' => now(), 'checked_by_id' => $operator->id, 'was_effective' => $passed,
                'evidence' => trim($check['evidence']), 'approved_at' => $passed ? now() : null,
            ]);
            abort_unless($action->save(), 409, 'Não foi possível guardar a avaliação.');
            $results[] = [
                'action_id' => $action->id, 'criterion' => $action->effectiveness_criterion,
                ...Arr::only($check, ['outcome', 'evidence']),
            ];
        }
        $summary = collect($results)->map(fn (array $check): string => 'Acção #'.$check['action_id'].' · '
            .($check['outcome'] === 'effective' ? 'Eficaz' : 'Ineficaz').' · '.$check['evidence'])->join("\n");

        return ['effective' => $effective, 'evidence' => $summary, 'checks' => $results];
    }
}
