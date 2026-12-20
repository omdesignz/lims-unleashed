<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Department;
use App\Models\Unit;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\VAPProposal;
use App\Models\VAPProposalTemplate;
use App\Models\Warehouse;
use App\Notifications\OperationalNotification;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ProposalPipelineTest extends TestCase
{
    use DatabaseTransactions;

    private User $operator;

    private VAPLab $lab;

    private Customer $customer;

    private Warehouse $warehouse;

    private Department $department;

    private VAPProposalTemplate $template;

    protected function setUp(): void
    {
        parent::setUp();

        config(['broadcasting.default' => 'null']);
        Carbon::setTestNow('2026-12-16 10:00:00');
        $this->lab = VAPLab::factory()->create();
        $this->operator = User::factory()->create(['is_active' => true]);
        foreach (['view_proposals', 'add_proposals', 'edit_proposals'] as $permission) {
            $this->operator->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $this->operator->id]);
        $this->customer = Customer::create(['name' => 'Cliente do funil']);
        $this->warehouse = Warehouse::create([
            'name' => 'Local '.str()->uuid(), 'address' => 'Rua do Funil', 'customer_id' => $this->customer->id, 'email' => fake()->unique()->safeEmail(),
        ]);
        $this->department = Department::factory()->create();
        $this->template = VAPProposalTemplate::create([
            'name' => 'Modelo '.str()->uuid(), 'content' => '<p>Proposta</p>', 'user_id' => $this->operator->id, 'is_active' => true,
        ]);
        $this->actingAs($this->operator)->withSession(['active_lab_id' => $this->lab->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_the_board_gives_every_stage_its_count_value_and_next_records(): void
    {
        $late = $this->proposal('PENDING', 100, createdDaysAgo: 1, validFor: 20);
        $soon = $this->proposal('REVISED', 150, createdDaysAgo: 1, validFor: 10);
        $sent = $this->proposal('SENT', 200, createdDaysAgo: 2);
        $viewed = $this->proposal('VIEWED', 300, createdDaysAgo: 2);
        $won = $this->proposal('ACCEPTED', 400, createdDaysAgo: 40);
        $rejected = $this->proposal('REJECTED', 500, createdDaysAgo: 5);
        $rejected->complianceAgreement()->create(['rejection_reason' => 'Preço acima do orçamento']);
        $expired = $this->proposal('SENT', 600, createdDaysAgo: 40);

        $response = $this->get(route('vap-proposals.index'))->assertOk();
        $board = $response->inertiaProps('board');

        $this->assertSame(['ready', 'sent', 'viewed', 'accepted', 'lost'], array_keys($board));
        $this->assertSame([$soon->id, $late->id], array_column($board['ready']['records'], 'id'));
        $this->assertEquals(250, $board['ready']['value']);
        $this->assertSame([$sent->id], array_column($board['sent']['records'], 'id'));
        $this->assertSame([$viewed->id], array_column($board['viewed']['records'], 'id'));
        $this->assertSame([$won->id], array_column($board['accepted']['records'], 'id'));
        $this->assertSame(2, $board['lost']['count']);
        $this->assertEquals(1100, $board['lost']['value']);
        $lost = collect($board['lost']['records'])->keyBy('id');
        $this->assertSame('Preço acima do orçamento', $lost[$rejected->id]['rejection_reason']);
        $this->assertNull($lost[$expired->id]['rejection_reason']);
        $this->assertArrayNotHasKey('compliance_agreement', $lost[$rejected->id]);
        $this->assertEquals(750, $response->inertiaProps('stats.open_value'));
    }

    public function test_proposals_that_stopped_or_are_about_to_expire_ask_for_follow_up(): void
    {
        $expected = [
            'unsent' => $this->proposal('PENDING', 10, createdDaysAgo: 3),
            'unopened' => $this->proposal('SENT', 10, createdDaysAgo: 8, movements: ['sent' => 5]),
            'undecided' => $this->proposal('VIEWED', 10, createdDaysAgo: 9, movements: ['sent' => 8, 'viewed_by_client' => 6]),
            'expiring' => $this->proposal('VIEWED', 10, createdDaysAgo: 25, movements: ['viewed_by_client' => 0]),
        ];
        $this->proposal('PENDING', 10, createdDaysAgo: 2);
        $this->proposal('SENT', 10, createdDaysAgo: 20, movements: ['sent' => 4]);
        $this->proposal('SENT', 10, createdDaysAgo: 20, movements: ['sent' => 15, 'reminded' => 1]);
        $this->proposal('SENT', 10, createdDaysAgo: 40);
        $this->proposal('ACCEPTED', 10, createdDaysAgo: 28);

        $response = $this->get(route('vap-proposals.index', ['status' => 'FOLLOW_UP']))->assertOk();
        $rows = collect($response->inertiaProps('proposals.data'))->keyBy('id');

        $this->assertSame(4, $response->inertiaProps('stats.follow_up'));
        $this->assertEqualsCanonicalizing(collect($expected)->pluck('id')->all(), $rows->keys()->all());
        foreach ($expected as $signal => $proposal) {
            $this->assertSame($signal, $rows[$proposal->id]['signal']);
        }
        // The same rule decides which rows carry a signal and which rows the filter returns.
        $all = collect($this->get(route('vap-proposals.index'))->inertiaProps('proposals.data'));
        $this->assertEqualsCanonicalizing($rows->keys()->all(), $all->whereNotNull('signal')->pluck('id')->all());
    }

    public function test_performance_counts_decisions_in_the_month_they_were_made(): void
    {
        $this->proposal('ACCEPTED', 1000, createdDaysAgo: 40, movements: ['accepted' => 30]);
        $this->proposal('ACCEPTED', 500, createdDaysAgo: 10, movements: ['accepted' => 0]);
        $rejected = $this->proposal('REJECTED', 250, createdDaysAgo: 10, movements: ['rejected' => 5]);
        $rejected->complianceAgreement()->create(['rejection_reason' => 'Escolheu outro laboratório']);
        $this->proposal('ACCEPTED', 9000, createdDaysAgo: 400, movements: ['accepted' => 390]);
        $this->proposal('SENT', 70, createdDaysAgo: 1);

        $performance = $this->get(route('vap-proposals.index'))->assertOk()->inertiaProps('performance');

        $this->assertSame(3, $performance['decided']);
        $this->assertSame(2, $performance['accepted']);
        $this->assertEquals(1500, $performance['accepted_value']);
        $this->assertEquals(66.7, $performance['rate']);
        $this->assertEquals(8.3, $performance['decision_days']);
        $this->assertSame(['2026-07', '2026-08', '2026-09', '2026-10', '2026-11', '2026-12'], array_column($performance['months'], 'month'));
        $months = array_column($performance['months'], null, 'month');
        $this->assertEquals([1000, 1000], [$months['2026-11']['offered'], $months['2026-11']['accepted']]);
        $this->assertEquals([820, 500], [$months['2026-12']['offered'], $months['2026-12']['accepted']]);
        $this->assertSame(['Escolheu outro laboratório'], array_column($performance['reasons'], 'reason'));
    }

    public function test_the_pipeline_never_shows_proposals_of_another_laboratory(): void
    {
        $peer = $this->proposal('SENT', 999, createdDaysAgo: 8, lab: VAPLab::factory()->create());
        $response = $this->get(route('vap-proposals.index'))->assertOk();

        $this->assertSame(0, $response->inertiaProps('board.sent.count'));
        $this->assertSame(0, $response->inertiaProps('stats.follow_up'));
        $this->assertEquals(0, $response->inertiaProps('performance.months.5.offered'));
        $this->assertNull($this->get(route('vap-proposals.create', ['from' => $peer->id]))->assertOk()->inertiaProps('source'));
        $this->post(route('vap-proposals.remind', $peer))->assertNotFound();
    }

    public function test_a_new_proposal_can_start_from_an_earlier_one(): void
    {
        $source = $this->proposal('REJECTED', 250, createdDaysAgo: 5);
        $source->update(['obs' => "Recolha incluída.\n\nMotivo da rejeição: Preço elevado"]);
        $source->items()->create([
            'item_description' => 'Análise de água', 'qty' => 5, 'unit_price' => 50, 'total' => 250,
            'unit_id' => Unit::create(['code' => 'U-'.str()->uuid(), 'description' => 'Amostra'])->id, 'charge_tax' => false, 'withhold_tax' => false,
        ]);

        $response = $this->get(route('vap-proposals.create', ['from' => $source->id]))->assertOk();
        $props = $response->inertiaProps('source');

        $this->assertSame($this->customer->id, $props['customer']['id']);
        $this->assertSame($this->warehouse->id, $props['warehouse']['id']);
        $this->assertSame('Análise de água', $props['items'][0]['item_description']);
        $this->assertSame('Recolha incluída.', $props['obs']);
        $this->assertSame($this->template->id, $response->inertiaProps('selectedTemplateId'));
        foreach (['unique_hash', 'status', 'total'] as $private) {
            $this->assertArrayNotHasKey($private, $props);
        }
        $this->assertNull($this->get(route('vap-proposals.create'))->assertOk()->inertiaProps('source'));

        $this->operator->revokePermissionTo('view_proposals');
        $this->assertNull($this->get(route('vap-proposals.create', ['from' => $source->id]))->assertOk()->inertiaProps('source'));
    }

    public function test_the_customer_is_reminded_once_a_day_and_the_reminder_is_recorded(): void
    {
        Notification::fake();
        $proposal = $this->proposal('SENT', 100, createdDaysAgo: 8, movements: ['sent' => 6]);
        $show = $this->get(route('vap-proposals.show', $proposal))->assertOk();
        $this->assertTrue($show->inertiaProps('canRemind'));
        $this->assertFalse($show->inertiaProps('contactedToday'));

        $this->post(route('vap-proposals.remind', $proposal))->assertRedirect()->assertSessionHasNoErrors();

        Notification::assertSentTo($this->warehouse, OperationalNotification::class,
            fn (OperationalNotification $notification): bool => $notification->payload['key'] === 'commercial.proposal.reminder');
        Notification::assertCount(1);
        $show = $this->get(route('vap-proposals.show', $proposal))->assertOk();
        $this->assertTrue($show->inertiaProps('contactedToday'));
        $this->assertSame('reminded', $show->inertiaProps('history.0.event'));
        $this->assertSame($this->operator->name, $show->inertiaProps('history.0.causer.name'));
        $this->assertSame('SENT', $proposal->fresh()->status);

        $this->post(route('vap-proposals.remind', $proposal))->assertSessionHasErrors('reminder');
        Notification::assertCount(1);
        Carbon::setTestNow(now()->addDay());
        $this->post(route('vap-proposals.remind', $proposal))->assertSessionHasNoErrors();
        Notification::assertCount(2);
    }

    public function test_only_valid_proposals_waiting_for_a_decision_can_be_reminded(): void
    {
        Notification::fake();
        foreach ([['PENDING', 1], ['ACCEPTED', 1], ['REJECTED', 1], ['SENT', 40]] as [$status, $daysAgo]) {
            $proposal = $this->proposal($status, 100, createdDaysAgo: $daysAgo);
            $this->assertFalse($this->get(route('vap-proposals.show', $proposal))->assertOk()->inertiaProps('canRemind'));
            $this->post(route('vap-proposals.remind', $proposal))->assertConflict();
        }
        $sent = $this->proposal('SENT', 100, createdDaysAgo: 8);
        $this->operator->revokePermissionTo('edit_proposals');
        $this->post(route('vap-proposals.remind', $sent))->assertForbidden();
        Notification::assertNothingSent();
    }

    public function test_the_history_tells_each_step_once_and_leaves_out_technical_updates(): void
    {
        $proposal = $this->proposal('SENT', 100, createdDaysAgo: 4, movements: ['created_by_staff' => 4, 'sent' => 3]);
        $proposal->update(['status' => 'REJECTED']);
        activity()->performedOn($proposal)->withProperties(['reason' => 'Prazo demasiado longo'])->log('rejected');

        $history = $this->get(route('vap-proposals.show', $proposal))->assertOk()->inertiaProps('history');

        $this->assertSame(['rejected', 'sent', 'created_by_staff'], array_column($history, 'event'));
        $this->assertSame('Prazo demasiado longo', $history[0]['properties']['reason']);
    }

    /** @param array<string, int> $movements days ago by kind of movement */
    private function proposal(string $status, int $total, int $createdDaysAgo, int $validFor = 30, array $movements = [], ?VAPLab $lab = null): VAPProposal
    {
        $proposal = new VAPProposal([
            'proposal_year' => now()->year, 'proposal_no' => 'PIPE-'.str()->uuid(), 'customer_id' => $this->customer->id,
            'warehouse_id' => $this->warehouse->id, 'department_id' => $this->department->id, 'user_id' => $this->operator->id,
            'template_id' => $this->template->id, 'status' => $status, 'details' => [], 'unique_hash' => (string) str()->uuid(),
            'service_location' => 'Luanda', 'sub_total' => $total, 'total' => $total, 'tolerance_days' => $validFor,
        ]);
        $proposal->lab_id = ($lab ?? $this->lab)->id;
        $proposal->save();
        DB::table('proposals')->where('id', $proposal->id)->update([
            'created_at' => now()->subDays($createdDaysAgo), 'updated_at' => now()->subDays($createdDaysAgo),
        ]);
        foreach ($movements as $movement => $daysAgo) {
            activity()->performedOn($proposal)->createdAt(now()->subDays($daysAgo))->log($movement);
        }

        return $proposal->fresh();
    }
}
