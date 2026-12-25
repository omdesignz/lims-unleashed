<?php

namespace Tests\Concerns;

use App\Models\QualityImprovement;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;

trait ExercisesImprovements
{
    use DatabaseTransactions, ExercisesCorrectiveActions {
        ExercisesCorrectiveActions::setUp as protected prepare;
    }

    private User $owner;

    private User $reviewer;

    private QualityImprovement $item;

    protected function setUp(): void
    {
        $this->prepare();
        $this->travelTo(Carbon::parse('2026-10-04 10:00'));
        $this->operator->givePermissionTo(Permission::findOrCreate(QualityImprovement::MANAGE, 'web'));
        $this->owner = $this->member(['view_occurrences']);
        $this->reviewer = $this->member(['view_occurrences']);
    }

    private function asMember(?User $actor): static
    {
        inertia()->flushShared();

        return $this->actingAs($actor ?? $this->operator, 'web')->withSession(['active_lab_id' => $this->lab->id]);
    }

    /** @param array<string,mixed> $values */
    private function propose(array $values = [], ?User $actor = null): TestResponse
    {
        return $this->asMember($actor)->postJson(route('improvements.store'), [
            'context_lab_id' => $this->lab->id, 'title' => 'Antecipar a entrega de relatórios', 'area' => 'reports', 'priority' => 'high',
            'opportunity' => 'O prazo raramente é confirmado antes da entrega.', 'benefit' => 'Menos contactos repetidos com o laboratório.', ...$values,
        ]);
    }

    /** @param array<string,mixed> $values */
    private function start(array $values = []): void
    {
        $this->propose($values)->assertSessionHasNoErrors()->assertRedirect();
        $this->item = QualityImprovement::where('lab_id', $this->lab->id)->latest('id')->firstOrFail();
    }

    /** @return array<string,mixed> */
    private function details(?User $actor = null): array
    {
        return data_get($this->asMember($actor)->get($this->item->url())->assertOk()->viewData('page'), 'props.improvement');
    }

    /** @param array<string,mixed> $fields */
    private function work(string $op, array $fields = [], ?User $actor = null): TestResponse
    {
        return $this->asMember($actor)->postJson(route('improvements.work', $this->item), [
            'context_lab_id' => $this->lab->id, 'revision' => $this->item->refresh()->revision(), 'operation' => $op, ...$fields,
        ]);
    }

    /** @return array<string,mixed> */
    private function plan(): array
    {
        return [
            'owner_id' => $this->owner->id, 'reviewer_id' => $this->reviewer->id, 'method' => 'Comparar um mês completo com o período anterior.',
            'verify_on' => today()->addWeek()->toDateString(), 'indicator' => 'Tempo médio de resposta', 'unit' => 'horas',
            'baseline' => '18,5', 'direction' => 'at_most', 'target' => '10', 'measure' => 'manual',
            'evidence_stamp' => $this->details()['evidence_stamp'],
            'actions' => [
                ['owner_id' => $this->owner->id, 'due_on' => today()->addDays(2)->toDateString(), 'description' => 'Registar os prazos.'],
                ['owner_id' => $this->operator->id, 'due_on' => today()->addDays(3)->toDateString(), 'description' => 'Confirmar com o cliente.'],
            ],
        ];
    }

    private function completeAll(): void
    {
        foreach ($this->item->refresh()->actions()->where('cycle', $this->item->cycle)->get() as $step) {
            $this->work('complete', ['action_id' => $step->id, 'note' => 'Execução documentada no registo.'], $step->owner)->assertRedirect();
        }
    }

    /** @return array<string,mixed> */
    private function checkFields(): array
    {
        return [
            'evidence_stamp' => $this->details($this->reviewer)['evidence_stamp'], 'outcome' => 'effective',
            'note' => 'Confirmado no registo de expedição.', 'next_steps' => 'Incorporar na instrução de trabalho.',
        ];
    }
}
