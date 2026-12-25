<?php

namespace Tests\Feature;

use App\Models\Complaint;
use App\Models\Customer;
use App\Models\Occurrence;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\VAPNonConformity;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ComplaintWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    private VAPLab $lab;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-19 10:00:00'));
        Role::findOrCreate('admin', 'web');
        $this->lab = VAPLab::factory()->create();
        $this->operator = $this->member('Edson Quiala', ['view_occurrences', 'add_occurrences', 'edit_occurrences']);
        Notification::fake();
        $this->actingAs($this->operator)->withSession(['active_lab_id' => $this->lab->id]);
    }

    /** @param list<string> $permissions */
    private function member(string $name, array $permissions = []): User
    {
        $user = User::factory()->create(['name' => $name, 'is_active' => true, 'email_verified_at' => now()]);
        DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $user->id]);
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user;
    }

    /** @param array<string, mixed> $attributes */
    private function complaint(string $title, array $attributes = []): Complaint
    {
        return Complaint::query()->create([
            'lab_id' => $this->lab->id, 'reference' => fake()->unique()->bothify('CMP-TEST-########'), 'title' => $title,
            'description' => 'O certificado chegou tarde.', 'status' => 'open', 'severity' => 'medium',
            'confidentiality_level' => 'internal', 'reported_by_name' => 'Cliente', 'received_at' => now()->subHours(3), ...$attributes,
        ]);
    }

    public function test_the_register_counts_and_lays_out_only_this_laboratory(): void
    {
        $this->complaint('Antiga sem resposta', ['received_at' => now()->subDays(5)]);
        $this->complaint('Crítica de hoje', ['severity' => 'critical']);
        $this->complaint('Minha', ['status' => 'in_review', 'assigned_to_id' => $this->operator->id]);
        $this->complaint('Respondida', ['status' => 'resolved', 'resolved_at' => now()]);
        $this->complaint('Alheia', ['lab_id' => VAPLab::factory()->create()->id]);

        $this->get(route('complaints.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Complaints/Index')
            ->where('stats', ['total' => 4, 'open' => 3, 'resolved' => 1, 'mine' => 1, 'unassigned' => 2, 'unacknowledged' => 1, 'critical' => 1])
            ->where('board.open.count', 2)
            ->where('board.open.records.0.title', 'Crítica de hoje')
            ->where('board.open.records.1.is_late', true)
            ->where('board.in_review.records.0.owner', 'Edson Quiala')
            ->has('complaints.data', 4));

        $this->get(route('complaints.index', ['scope' => 'unacknowledged', 'search' => 'ANTIGA']))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('complaints.data', 1)
            ->where('complaints.data.0.title', 'Antiga sem resposta'));
        $this->get(route('complaints.index', ['scope' => 'outro']))->assertSessionHasErrors('scope');
    }

    public function test_period_indicators_count_only_answers_with_a_deadline_and_link_to_the_underlying_cases(): void
    {
        $late = $this->complaint('Resposta atrasada', ['received_at' => today()->subDays(7), 'status' => 'closed', 'category' => 'delay', 'resolved_at' => now()->subDay()]);
        $late->forceFill(['response_due_on' => today()->subDays(2), 'closure_basis' => 'no_reply', 'reopen_count' => 2])->save();
        $this->complaint('No prazo', ['category' => 'report', 'status' => 'resolved', 'resolved_at' => now()])
            ->forceFill(['response_due_on' => today(), 'feedback' => 'accepted'])->save();
        $this->complaint('Sem prazo', ['category' => 'report', 'status' => 'resolved', 'resolved_at' => now()]);
        $this->complaint('Aberta', ['category' => 'report']);
        $this->complaint('Antiga', ['received_at' => today()->subYear()->endOfDay()]);
        $this->complaint('Outro laboratório', ['lab_id' => VAPLab::factory()->create()->id]);

        $this->get(route('complaints.index', ['scope' => 'missed']))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('performance.period.total', 4)->where('performance.period.measured', 2)
            ->where('performance.period.missed', 1)->where('performance.period.silent', 1)->where('performance.period.reopened', 1)
            ->where('performance.period.accepted', 1)->where('performance.period.categories.0', ['type' => 'report', 'total' => 3, 'open' => 1])
            ->has('complaints.data', 1)->where('complaints.data.0.id', $late->id));
        foreach (['silent', 'ever_reopened'] as $scope) {
            $this->get(route('complaints.index', ['scope' => $scope]))->assertOk()->assertInertia(fn (Assert $page) => $page
                ->has('complaints.data', 1)->where('complaints.data.0.id', $late->id));
        }
        $this->get(route('complaints.index', ['scope' => 'accepted']))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('complaints.data', 1)->where('complaints.data.0.title', 'No prazo'));
        $this->get(route('complaints.index', ['start_date' => '2026-12-19', 'end_date' => '2026-12-19', 'category' => 'report']))
            ->assertInertia(fn (Assert $page) => $page->has('complaints.data', 3));
        $this->get(route('complaints.index', ['start_date' => '2026-12-19', 'end_date' => '2026-12-18']))->assertSessionHasErrors('end_date');
    }

    public function test_indicators_drill_into_the_exact_customer_even_if_two_clients_share_a_name(): void
    {
        $first = Customer::create(['name' => 'Oficina Central', 'code' => 'CLI-'.fake()->unique()->numerify('######')]);
        $second = Customer::create(['name' => 'Oficina Central', 'code' => 'CLI-'.fake()->unique()->numerify('######')]);
        $target = $this->complaint('Primeira entrega', ['customer_id' => $first->id]);
        $this->complaint('Outro pedido', ['customer_id' => $second->id]);
        $this->complaint('Antiga', ['customer_id' => $first->id, 'received_at' => today()->subYears(2)]);
        $this->complaint('Outro laboratório', ['customer_id' => $first->id, 'lab_id' => VAPLab::factory()->create()->id]);

        $this->get(route('complaints.index', ['search' => 'Oficina Central']))->assertInertia(fn (Assert $p) => $p
            ->where('stats.total', 3)->has('performance.customers', 2)->where('performance.customers.0.count', 1));
        $this->get(route('complaints.index', ['customer_id' => $first->id, 'start_date' => today()->subYear()->toDateString()]))
            ->assertInertia(fn (Assert $p) => $p->where('stats.total', 1)->where('complaints.data.0.id', $target->id));
        $this->get(route('complaints.index', ['customer_id' => -5]))->assertSessionHasErrors('customer_id');
    }

    public function test_a_complaint_is_registered_and_opens_its_dossier(): void
    {
        $this->get(route('complaints.create'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('Complaints/Create')->has('team', 1));

        $response = $this->post(route('complaints.store'), [
            'title' => 'Certificado atrasado', 'description' => 'Pedido há duas semanas.', 'severity' => 'high',
            'confidentiality_level' => 'internal', 'reported_by_name' => 'Ana', 'assigned_to_id' => $this->operator->id,
        ])->assertSessionHasNoErrors();

        $complaint = Complaint::query()->where('lab_id', $this->lab->id)->sole();
        $response->assertRedirect(route('complaints.show', $complaint));
        $this->assertSame('open', $complaint->status);
        $this->get(route('complaints.show', $complaint))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('complaint.title', 'Certificado atrasado')
            ->where('history.0.created', true)
            ->where('history.0.actor', 'Edson Quiala')
            ->where('history.0.owner', 'Edson Quiala'));

        $this->post(route('complaints.store'), ['received_at' => now()->addDay()->toDateTimeString()])
            ->assertSessionHasErrors(['title', 'description', 'severity', 'confidentiality_level', 'reported_by_name', 'received_at']);
    }

    public function test_it_is_only_answered_with_a_cause_and_keeps_the_day_it_was_answered(): void
    {
        $complaint = $this->complaint('Resultado trocado');
        $update = fn (array $data) => $this->put(route('complaints.update', $complaint), $data);

        $update(['status' => 'resolved'])->assertSessionHasErrors(['root_cause', 'corrective_action']);
        $this->assertSame('open', $complaint->refresh()->status);

        $update(['status' => 'in_review'])->assertSessionHasNoErrors();
        $this->assertEquals(now(), $complaint->refresh()->acknowledged_at);

        $answer = ['root_cause' => 'Etiquetas trocadas.', 'corrective_action' => 'Certificado reemitido.'];
        $update(['status' => 'resolved', ...$answer])->assertSessionHasNoErrors();
        $answeredAt = $complaint->refresh()->resolved_at;
        $this->assertNotNull($answeredAt);

        $this->travel(3)->days();
        $update(['status' => 'closed', ...$answer])->assertSessionHasNoErrors();
        $this->assertEquals($answeredAt, $complaint->refresh()->resolved_at);

        $update(['status' => 'in_review', ...$answer])->assertSessionHasNoErrors();
        $this->assertNull($complaint->refresh()->resolved_at);

        $this->get(route('complaints.show', $complaint))->assertInertia(fn (Assert $page) => $page
            ->has('history', 4)
            ->where('history.0.from', 'closed')
            ->where('history.0.status', 'in_review'));
    }

    public function test_a_stale_page_cannot_overwrite_somebody_elses_answer(): void
    {
        $complaint = $this->complaint('Duas pessoas');
        $revision = $complaint->refresh()->revision();

        $this->put(route('complaints.update', $complaint), ['status' => 'in_review', 'root_cause' => 'Primeira', 'revision' => $revision])->assertSessionHasNoErrors();
        $this->put(route('complaints.update', $complaint), ['status' => 'in_review', 'root_cause' => 'Segunda', 'revision' => $revision])->assertSessionHasErrors('revision');
        $this->assertSame('Primeira', $complaint->refresh()->root_cause);
    }

    public function test_other_laboratories_and_people_without_permission_are_kept_out(): void
    {
        $foreign = $this->complaint('Alheia', ['lab_id' => VAPLab::factory()->create()->id]);
        $this->get(route('complaints.show', $foreign))->assertNotFound();
        $this->put(route('complaints.update', $foreign), ['status' => 'in_review'])->assertNotFound();

        $local = $this->complaint('Local');
        $this->actingAs($this->member('Sem permissão'));
        $this->get(route('complaints.index'))->assertForbidden();
        $this->get(route('complaints.create'))->assertForbidden();
        $this->get(route('complaints.show', $local))->assertForbidden();
        $this->put(route('complaints.update', $local), ['status' => 'in_review'])->assertForbidden();
        $this->post(route('complaints.store'), [])->assertForbidden();
    }

    public function test_a_non_conformity_starts_from_a_complaint_or_an_occurrence_and_is_listed_there(): void
    {
        $complaint = $this->complaint('Resultado trocado', ['severity' => 'high']);
        $this->get(route('vap_non_conformities.create', ['complaint' => $complaint->id]))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('prefill.source.url', route('complaints.show', $complaint))
            ->where('prefill.description', fn (string $text): bool => str_contains($text, $complaint->reference)));

        VAPNonConformity::query()->create([
            'lab_id' => $this->lab->id, 'nc_number' => fake()->unique()->bothify('NC-CMP-########'), 'title' => 'Troca de etiquetas',
            'description' => "Reclamação {$complaint->reference}.", 'reported_by' => 'Edson', 'reported_at' => now(),
            'status' => 'opened', 'severity' => 'high', 'category' => 'quality',
        ]);
        $this->get(route('complaints.show', $complaint))->assertInertia(fn (Assert $page) => $page
            ->has('nonConformities', 1)->where('nonConformities.0.title', 'Troca de etiquetas'));

        $occurrence = new Occurrence(['issue_description' => 'Frasco partido', 'date_reported' => today(), 'cause_corrective_actions' => 'Caixa sem divisórias']);
        $occurrence->forceFill(['lab_id' => $this->lab->id, 'occurrence_year' => '2026'])->save();
        $this->get(route('vap_non_conformities.create', ['occurrence' => $occurrence->id]))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('prefill.title', 'Frasco partido')
            ->where('prefill.root_cause', 'Caixa sem divisórias')
            ->where('prefill.source.url', route('occurrences.show', $occurrence)));
        $this->get(route('vap_non_conformities.create', ['complaint' => $this->complaint('Alheia', ['lab_id' => VAPLab::factory()->create()->id])->id]))->assertNotFound();
    }
}
