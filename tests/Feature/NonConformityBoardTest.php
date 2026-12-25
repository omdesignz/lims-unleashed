<?php

namespace Tests\Feature;

use App\Models\EnvironmentalCondition;
use App\Models\InventoryItem;
use App\Models\ItemCategory;
use App\Models\Permission;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\VAPNonConformity;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class NonConformityBoardTest extends TestCase
{
    use DatabaseTransactions;

    private VAPLab $lab;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-19 10:00:00'));
        $this->lab = VAPLab::factory()->create();
        $this->operator = $this->member('Edson Quiala');
        foreach (['view_occurrences', 'add_occurrences', 'edit_occurrences'] as $permission) {
            $this->operator->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        Notification::fake();
        $this->actingAs($this->operator)->withSession(['active_lab_id' => $this->lab->id]);
    }

    private function member(string $name): User
    {
        $user = User::factory()->create(['name' => $name, 'is_active' => true, 'email_verified_at' => now()]);
        DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $user->id]);

        return $user;
    }

    /** @param array<string, mixed> $attributes */
    private function record(string $title, array $attributes = []): VAPNonConformity
    {
        $record = new VAPNonConformity([
            'lab_id' => $this->lab->id, 'nc_number' => fake()->unique()->bothify('NC-BOARD-########'),
            'title' => $title, 'description' => 'Evidência observada', 'reported_by' => 'Marta', 'reported_at' => now()->subDays(5),
            'status' => 'opened', 'severity' => 'medium', 'category' => 'quality', ...$attributes,
        ]);
        $record->forceFill(array_intersect_key($attributes, ['closed_at' => 1]))->save();

        return $record;
    }

    public function test_the_board_lays_records_out_by_stage_with_the_nearest_deadline_first(): void
    {
        $this->record('Sem prazo crítica', ['severity' => 'critical']);
        $this->record('Sem prazo baixa', ['severity' => 'low']);
        $this->record('Vencida', ['due_date' => now()->subDay(), 'severity' => 'low']);
        $this->record('Em tratamento', ['status' => 'in_progress', 'assigned_to_id' => $this->operator->id]);
        $this->record('Por verificar', ['status' => 'resolved', 'resolved_at' => now()]);
        $this->record('Por encerrar', ['status' => 'resolved', 'resolved_at' => now(), 'verified_at' => now()]);
        $this->record('Fechada antes', ['status' => 'closed', 'closed_at' => now()->subDays(3)]);
        $this->record('Fechada agora', ['status' => 'closed', 'closed_at' => now()->subDay()]);
        $this->record('Alheia', ['lab_id' => VAPLab::factory()->create()->id]);

        $this->get(route('vap_non_conformities.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('board.opened.count', 3)
            ->where('board.opened.records.0.title', 'Vencida')
            ->where('board.opened.records.0.is_overdue', true)
            ->where('board.opened.records.0.age_days', 5)
            ->where('board.opened.records.1.title', 'Sem prazo crítica')
            ->where('board.opened.records.2.title', 'Sem prazo baixa')
            ->where('board.in_progress.records.0.owner', 'Edson Quiala')
            ->where('board.resolved.records.0.title', 'Por verificar')
            ->where('board.verified.records.0.title', 'Por encerrar')
            ->where('board.closed.records.0.title', 'Fechada agora')
            ->where('stats.mine', 1)->where('stats.unassigned', 3)->where('stats.awaiting', 2)->where('stats.mean_days', 3)
            ->missing('nonConformities.data.0.description'));
    }

    public function test_a_lane_lists_the_most_urgent_records_and_still_counts_them_all(): void
    {
        for ($index = 0; $index < 23; $index++) {
            $this->record("Registo {$index}");
        }

        $this->get(route('vap_non_conformities.index'))->assertInertia(fn (Assert $page) => $page
            ->where('board.opened.count', 23)->has('board.opened.records', 20));
    }

    public function test_scopes_narrow_the_register_without_changing_the_counters(): void
    {
        $this->record('Minha', ['assigned_to_id' => $this->operator->id]);
        $this->record('De outra pessoa', ['assigned_to' => 'Técnico externo']);
        $this->record('Sem responsável', ['due_date' => now()->subHour()]);
        $this->record('Resolvida', ['status' => 'resolved']);

        foreach (['mine' => 'Minha', 'unassigned' => 'Sem responsável', 'overdue' => 'Sem responsável', 'awaiting' => 'Resolvida'] as $scope => $title) {
            $this->get(route('vap_non_conformities.index', ['scope' => $scope]))->assertInertia(fn (Assert $page) => $page
                ->has('nonConformities.data', 1)->where('nonConformities.data.0.title', $title)
                ->where('stats.total', 4)->where('stats.mine', 1));
        }

        $this->get(route('vap_non_conformities.index', ['scope' => 'everything']))->assertSessionHasErrors('scope');
    }

    public function test_recurring_causes_and_related_records_stay_inside_the_laboratory(): void
    {
        $record = $this->record('Balança instável', ['equipment_id' => 'BAL-01', 'occurrence_area' => 'Sala A']);
        $same = $this->record('Balança sem zero', ['equipment_id' => ' bal-01 ']);
        $this->record('Outra sala', ['occurrence_area' => 'Sala B']);
        $this->record('Antiga', ['equipment_id' => 'BAL-01', 'reported_at' => now()->subYears(2)]);
        $this->record('Alheia', ['equipment_id' => 'BAL-01', 'lab_id' => VAPLab::factory()->create()->id]);

        $this->get(route('vap_non_conformities.show', $record))->assertInertia(fn (Assert $page) => $page
            ->has('related', 1)->where('related.0.id', $same->id)->where('related.0.shared', ['equipment_id']));
        $this->get(route('vap_non_conformities.index'))->assertInertia(fn (Assert $page) => $page
            ->has('recurring', 1)->where('recurring.0.field', 'equipment_id')->where('recurring.0.value', 'BAL-01')->where('recurring.0.count', 2));
    }

    public function test_triage_assigns_a_member_and_keeps_the_rest_of_the_dossier(): void
    {
        $record = $this->record('Câmara fria', ['root_cause' => 'Porta aberta', 'occurrence_area' => 'Armazém']);
        $record->actions()->create(['lab_id' => $this->lab->id, 'correction' => 'Fechar a porta']);
        $peer = $this->member('Marta Cassoma');
        $triage = ['workflow_revision' => 0, 'assigned_to_id' => $peer->id, 'due_date' => '2026-12-24 12:00:00', 'severity' => 'high', 'status' => 'in_progress'];

        $this->from(route('vap_non_conformities.index'))->put(route('vap_non_conformities.triage', $record), $triage)
            ->assertRedirect(route('vap_non_conformities.index'))->assertSessionHasNoErrors();

        $record->refresh();
        $this->assertSame([$peer->id, 'Marta Cassoma', 'in_progress', 'high'], [$record->assigned_to_id, $record->assigned_to, $record->status, $record->severity]);
        $this->assertSame('2026-12-24 12:00:00', $record->due_date->format('Y-m-d H:i:s'));
        $this->assertSame(['Porta aberta', 'Armazém', 'Marta'], [$record->root_cause, $record->occurrence_area, $record->reported_by]);
        $this->assertSame(1, $record->actions()->count());
        $this->assertSame(1, $record->workflow_revision);
        $this->assertSame('Edson Quiala', $record->workflow_history[0]['actor_name']);
        $this->assertSame('triage', $record->workflow_history[0]['action']);
        $this->assertSame('Marta Cassoma · Prazo 24/12/2026 12:00 · Severidade alta', $record->workflow_history[0]['evidence']);

        // The same form sent again is stale: somebody else may have changed the dossier meanwhile.
        $this->put(route('vap_non_conformities.triage', $record), $triage)->assertStatus(409);
    }

    public function test_triage_refuses_outsiders_settled_records_and_people_without_permission(): void
    {
        $record = $this->record('Aberta');
        $triage = ['workflow_revision' => 0, 'assigned_to_id' => $this->operator->id, 'due_date' => '2026-12-24', 'severity' => 'high', 'status' => 'in_progress'];

        $this->put(route('vap_non_conformities.triage', $record), [...$triage, 'assigned_to_id' => User::factory()->create()->id])->assertSessionHasErrors('assigned_to_id');
        $this->put(route('vap_non_conformities.triage', $record), [...$triage, 'status' => 'closed'])->assertSessionHasErrors('status');
        $this->put(route('vap_non_conformities.triage', $this->record('Resolvida', ['status' => 'resolved'])), $triage)->assertSessionHasErrors('status');
        $this->put(route('vap_non_conformities.triage', $this->record('Alheia', ['lab_id' => VAPLab::factory()->create()->id])), $triage)->assertNotFound();

        $this->operator->revokePermissionTo('edit_occurrences');
        $this->put(route('vap_non_conformities.triage', $record), $triage)->assertForbidden();
        $this->assertNull($record->fresh()->assigned_to_id);
    }

    public function test_a_deviation_opens_the_form_with_what_is_already_known(): void
    {
        $this->operator->givePermissionTo(Permission::findOrCreate('view_temperatures', 'web'));
        $reading = new EnvironmentalCondition(['area' => 'Câmara fria', 'location' => 'Armazém', 'recorded_at' => '2026-12-19 08:30:00',
            'temperature_c' => 9.3, 'temperature_min_c' => 2, 'temperature_max_c' => 8, 'humidity_percent' => 50]);
        $reading->forceFill(['lab_id' => $this->lab->id, 'status' => 'critical'])->save();

        $this->get(route('vap_non_conformities.create', ['environmental_condition' => $reading->id]))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('prefill.reported_by', 'Edson Quiala')
            ->where('prefill.category', 'environmental')
            ->where('prefill.occurrence_area', 'Câmara fria (Armazém)')
            ->where('prefill.description', 'Leitura de 19/12/2026 08:30 em Câmara fria (Armazém): temperatura de 9,3 °C, acima do máximo de 8 °C.')
            ->has('team', 1));

        $foreign = $reading->replicate();
        $foreign->forceFill(['lab_id' => VAPLab::factory()->create()->id])->save();
        $this->get(route('vap_non_conformities.create', ['environmental_condition' => $foreign->id]))->assertNotFound();

        $previous = $this->record('Balança instável', ['equipment_id' => 'BAL-01']);
        $this->get(route('vap_non_conformities.create', ['repeats' => $previous->id]))->assertInertia(fn (Assert $page) => $page
            ->where('prefill.equipment_id', 'BAL-01')->where('prefill.source.label', "Repetição da {$previous->nc_number}"));
    }

    public function test_an_inventory_item_prefills_only_for_people_who_may_see_it(): void
    {
        $category = ItemCategory::create(['name' => 'Balanças', 'inventory_type' => 'equipment']);
        $item = InventoryItem::create(['lab_id' => $this->lab->id, 'category_id' => $category->id, 'name' => 'Balança analítica', 'location' => 'Sala A']);

        $this->get(route('vap_non_conformities.create', ['inventory_item' => $item->id]))->assertForbidden();
        $this->operator->givePermissionTo(Permission::findOrCreate('view_iequipments', 'web'));
        $this->get(route('vap_non_conformities.create', ['inventory_item' => $item->id]))->assertInertia(fn (Assert $page) => $page
            ->where('prefill.title', 'Não conformidade em Balança analítica')->where('prefill.occurrence_area', 'Sala A'));
    }
}
