<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Department;
use App\Models\Proposal;
use App\Models\ProposalTemplate;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ProposalShowTest extends TestCase
{
    use DatabaseTransactions;

    public function test_proposal_show_exposes_chart_payloads(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->givePermissionTo(Permission::findOrCreate('view_proposals', 'web'));
        $lab = VAPLab::factory()->create();
        DB::table('lab_user')->insert(['lab_id' => $lab->id, 'user_id' => $user->id]);
        $template = ProposalTemplate::query()->create([
            'name' => 'Proposal chart fixture', 'content' => '<p>Fixture</p>', 'user_id' => $user->id,
        ]);
        $customer = Customer::query()->create(['name' => 'Chart customer']);
        $warehouse = Warehouse::query()->create(['name' => 'Chart site', 'customer_id' => $customer->id]);
        $proposal = new Proposal([
            'proposal_year' => now()->year, 'user_id' => $user->id,
            'department_id' => Department::factory()->create()->id, 'template_id' => $template->id,
            'customer_id' => $customer->id, 'warehouse_id' => $warehouse->id,
        ]);
        $proposal->lab_id = $lab->id;
        $proposal->save();
        DB::table('proposals')->where('id', $proposal->id)->update([
            'created_at' => today()->subDay(), 'tolerance_days' => 7, 'status' => 'VIEWED',
        ]);
        activity()->performedOn($proposal)->log('Visualização');
        activity()->performedOn($proposal)->event('revised')->log('Correcção');

        $this->actingAs($user)
            ->get(route('proposals.show', $proposal->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Proposals/Show')
                ->where('record.data.id', $proposal->id)
                ->where('record.data.status', 'VIEWED')
                ->where('record.data.warehouse', 'Chart site')
                ->where('record.data.revision_count', 1)
                ->where('charts.workflow_summary.series.0', 1)
                ->where('charts.workflow_summary.series.3', 6)
                ->has('record.data.qr')
                ->missing('record.data.unique_hash')
                ->where('charts.financial_breakdown.labels.0', 'Subtotal')
                ->where('charts.item_composition.labels.0', 'Itens tributáveis')
                ->where('charts.workflow_summary.labels.0', 'Revisões')
            );

        $queue = $this->get(route('proposals.index', ['filter' => ['customer_id' => $customer->id]]))->assertOk();
        $this->assertSame(1, $queue->inertiaProps('record.meta.total'));
        $this->assertSame(1, $queue->inertiaProps('record.data.0.revision_count'));
        $fields = array_column($queue->inertiaProps('fields'), 'value');
        $this->assertSame($fields, array_unique($fields));
        $sortable = collect($queue->inertiaProps('fields'))->where('sortable', true)->pluck('value')->all();
        $this->assertSame(Proposal::getAllowedSorts(), $sortable);
        $this->get(route('proposals.index', ['sort' => '-created_at', 'per_page' => 25]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('initialSortField', 'created_at')
            ->where('initialSortDirection', 'desc')
            ->where('record.meta.per_page', 25)
            );
        $row = $queue->inertiaProps('record.data.0');
        $this->assertSame(['id', 'name'], array_keys($row['customer_id']));
        $this->assertSame($proposal->fresh()->details, $row['details']);
        foreach (['file_path', 'unique_hash', 'qr'] as $field) {
            $this->assertArrayNotHasKey($field, $row);
        }
        $customer->delete();
        $warehouse->delete();
        $this->get(route('proposals.show', $proposal->id))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('record.data.customer', null)
            ->where('record.data.warehouse', null)
        );
    }
}
