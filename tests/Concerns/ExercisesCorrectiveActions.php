<?php

namespace Tests\Concerns;

use App\Models\User;
use App\Models\VAPLab;
use App\Models\VAPNonConformity;
use App\Models\VAPNonConformityAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;

trait ExercisesCorrectiveActions
{
    private VAPLab $lab;

    private User $operator;

    private VAPNonConformity $record;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->lab = VAPLab::factory()->create();
        $this->operator = $this->member(['view_occurrences', 'add_occurrences', 'edit_occurrences', 'delete_occurrences', 'restore_occurrences',
            'resolve_non_conformities', 'verify_non_conformities', 'close_non_conformities', 'reopen_non_conformities',
            'view_samples', 'edit_samples', 'delete_samples', 'view_control_charts', 'edit_control_charts', 'delete_control_charts']);
        $this->actingAs($this->operator)->withSession(['active_lab_id' => $this->lab->id]);
    }

    /** @param list<string> $permissions */
    private function member(array $permissions = [], ?VAPLab $lab = null): User
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'is_active' => true]);
        DB::table('lab_user')->insert(['lab_id' => ($lab ?? $this->lab)->id, 'user_id' => $user->id]);
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user;
    }

    /** @return array<string,mixed> */
    private function payload(): array
    {
        return [
            'nc_number' => 'NC-'.Str::random(10), 'title' => 'Desvio na leitura', 'description' => 'Verificar a origem da leitura.',
            'status' => 'opened', 'severity' => 'high', 'category' => 'quality', 'reported_by' => $this->operator->name,
            'reported_at' => now()->toDateTimeString(), 'assigned_to_id' => $this->operator->id, 'assigned_to' => $this->operator->name,
            'due_date' => now()->addDays(3)->toDateTimeString(),
        ];
    }

    /** @param array<string,mixed> $fields */
    private function openCase(array $fields = []): VAPNonConformity
    {
        $input = [...$this->payload(), ...$fields];
        $this->postJson(route('vap_non_conformities.store'), $input)->assertRedirect();
        $this->record = VAPNonConformity::where('lab_id', $this->lab->id)->where('nc_number', $input['nc_number'])->sole();

        return $this->record;
    }

    /** @return array<string,mixed> */
    private function dossier(): array
    {
        return data_get($this->get(route('vap_non_conformities.show', $this->record))->assertOk()->viewData('page'), 'props');
    }

    /** @param array<string,mixed> $input */
    private function work(string $operation, array $input = []): TestResponse
    {
        return $this->postJson(route('vap_non_conformities.work', [$this->record, $operation]), [
            'request_id' => (string) Str::uuid(), 'workflow_revision' => $this->record->fresh()->workflow_revision, ...$input,
        ]);
    }

    private function investigate(): void
    {
        $this->work('investigate', [
            'containment' => 'Suspensão da emissão.', 'impact_assessment' => 'Dois relatórios a rever.',
            'root_cause' => 'Referência desactualizada no posto.', 'preventive_actions' => 'Controlar a versão no início do turno.',
        ])->assertRedirect();
    }

    /** @return array<string,mixed> */
    private function planFields(): array
    {
        return [
            'corrective_action' => 'Actualizar o registo de referência.', 'assigned_to_id' => $this->operator->id,
            'due_at' => now()->addDay()->toDateTimeString(), 'verification_due_on' => today()->addWeek()->toDateString(),
            'effectiveness_criterion' => 'A versão coincide com o documento aprovado nos próximos registos.',
        ];
    }

    /** @param array<string,mixed> $fields */
    private function implement(array $fields = []): VAPNonConformityAction
    {
        $this->work('plan', [...$this->planFields(), ...$fields])->assertRedirect();
        $action = $this->record->actions()->when(isset($fields['action_id']), fn ($query) => $query->whereKey($fields['action_id']))->latest('id')->firstOrFail();
        $this->work('implement', ['action_id' => $action->id, 'evidence' => 'Registo actualizado, versão 5.'])->assertRedirect();

        return $action->fresh();
    }

    /** @param array<string,mixed> $fields */
    private function transition(string $transition, array $fields = []): TestResponse
    {
        return $this->postJson(route('vap_non_conformities.transition', [$this->record, $transition]), [
            'request_id' => (string) Str::uuid(), 'workflow_revision' => $this->record->fresh()->workflow_revision,
            'evidence' => 'Documentado em registo interno.', ...$fields,
        ]);
    }

    /** @return array{action_id:int,outcome:string,evidence:string} */
    private function assessment(VAPNonConformityAction $action, bool $effective = true): array
    {
        return ['action_id' => $action->id, 'outcome' => $effective ? 'effective' : 'ineffective',
            'evidence' => $effective ? 'Os registos revistos usam a versão 5.' : 'Nova divergência na revisão.'];
    }
}
