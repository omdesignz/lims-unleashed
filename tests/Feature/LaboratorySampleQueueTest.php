<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\LabNetwork;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\VAPSampleEntry;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class LaboratorySampleQueueTest extends TestCase
{
    use DatabaseTransactions;

    public function test_queue_indexes_can_be_applied_and_reversed_without_changing_records(): void
    {
        $migration = require database_path('migrations/2026_09_27_052804_add_laboratory_queue_indexes_to_sample_entries_table.php');
        $schema = Schema::getFacadeRoot();
        if ($schema->hasIndex('sample_entries', 'sample_entries_lab_queue_index')) {
            $migration->down();
        }
        $count = VAPSampleEntry::count();
        $migration->up();
        $this->assertTrue($schema->hasIndex('sample_entries', ['lab_id', 'id']));
        $this->assertTrue($schema->hasIndex('sample_entries', ['lab_id', 'status', 'id']));
        $migration->down();
        $this->assertFalse($schema->hasIndex('sample_entries', 'sample_entries_lab_queue_index'));
        $this->assertFalse($schema->hasIndex('sample_entries', 'sample_entries_lab_status_queue_index'));
        $this->assertSame($count, VAPSampleEntry::count());
    }

    private function operator(VAPLab $lab): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->givePermissionTo(Permission::findOrCreate('view_samples', 'web'));
        DB::table('lab_user')->insert(['user_id' => $user->id, 'lab_id' => $lab->id]);

        return $user;
    }

    public function test_queue_is_paginated_and_search_cannot_escape_the_active_lab(): void
    {
        $lab = VAPLab::factory()->create();
        $user = $this->operator($lab);
        VAPSampleEntry::factory()->count(27)->create(['lab_id' => $lab->id, 'name' => 'Water sample']);
        VAPSampleEntry::factory()->create(['code' => 'Water-secret', 'name' => 'Private sample']);
        $this->actingAs($user)->get(route('vap_samples.queue', ['search' => 'Water']))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->component('VAPSamples/Queue')
            ->has('samples.data', 25)->where('samples.meta.total', 27)
            ->where('filters.search', 'Water')
            ->missing('samples.data.0.obs')->missing('samples.data.0.details'));
        $this->get(route('vap_samples.queue', ['search' => 'Water', 'page' => 2]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->has('samples.data', 2)
            ->where('samples.meta.current_page', 2)->where('samples.meta.total', 27));
    }

    public function test_queue_query_count_does_not_grow_with_page_size(): void
    {
        $lab = VAPLab::factory()->create();
        $customer = Customer::query()->create(['name' => 'Performance fixture customer']);
        VAPSampleEntry::factory()->count(1000)->create([
            'lab_id' => $lab->id,
            'customer_id' => $customer->id,
        ]);
        $this->actingAs($this->operator($lab));
        $this->get(route('vap_samples.queue'))->assertOk();
        $measurements = [];
        $connection = DB::connection();

        foreach ([25, 100] as $pageSize) {
            $connection->flushQueryLog();
            $connection->enableQueryLog();
            $started = hrtime(true);
            try {
                $response = $this->get(route('vap_samples.queue', ['per_page' => $pageSize]));
                $measurements[$pageSize] = [
                    'queries' => count($connection->getQueryLog()),
                    'milliseconds' => round((hrtime(true) - $started) / 1_000_000, 2),
                ];
            } finally {
                $connection->disableQueryLog();
                $connection->flushQueryLog();
            }
            $response->assertOk()->assertInertia(fn (Assert $page) => $page
                ->has('samples.data', $pageSize)
                ->where('samples.meta.total', 1000)
                ->where('samples.data.0.customer.name', $customer->name));
        }

        $this->assertGreaterThan(0, $measurements[25]['queries']);
        $this->assertSame($measurements[25]['queries'], $measurements[100]['queries']);
        fwrite(STDERR, 'Sample queue baseline (1000 records): '.json_encode($measurements).PHP_EOL);
    }

    public function test_status_counts_cover_only_the_active_lab_and_ignore_filters(): void
    {
        $lab = VAPLab::factory()->create();
        VAPSampleEntry::factory()->count(2)->create(['lab_id' => $lab->id, 'status' => 'EN_PAUSA']);
        VAPSampleEntry::factory()->create(['lab_id' => $lab->id, 'status' => 'EN_PROGRESO']);
        VAPSampleEntry::factory()->create(['status' => 'EN_PAUSA']);
        $this->actingAs($this->operator($lab))->get(route('vap_samples.queue', ['status' => 'EN_PROGRESO']))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('counts.EN_PAUSA', 2)->where('counts.EN_PROGRESO', 1)
            ->where('counts.POR_INICIAR', 0)->where('counts.COMPLETADO', 0)->where('counts.CANCELADO', 0)
            ->has('samples.data', 1));
    }

    public function test_filters_are_validated_and_wildcards_are_literal(): void
    {
        $lab = VAPLab::factory()->create();
        $this->actingAs($this->operator($lab));
        VAPSampleEntry::factory()->create(['lab_id' => $lab->id, 'name' => 'Water 100%', 'status' => 'EN_PAUSA']);
        VAPSampleEntry::factory()->create(['lab_id' => $lab->id, 'name' => 'Water 100X']);
        $this->get(route('vap_samples.queue', ['search' => '%', 'status' => 'EN_PAUSA']))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->has('samples.data', 1)->where('samples.data.0.name', 'Water 100%'));
        $this->getJson(route('vap_samples.queue', ['per_page' => 10000, 'page' => -1, 'status' => 'invalid', 'search' => str_repeat('x', 101)]))
            ->assertUnprocessable()->assertJsonValidationErrors(['per_page', 'page', 'status', 'search']);
    }

    public function test_forged_lab_session_falls_back_to_a_direct_membership(): void
    {
        $lab = VAPLab::factory()->create();
        $other = VAPLab::factory()->create();
        $local = VAPSampleEntry::factory()->create(['lab_id' => $lab->id]);
        VAPSampleEntry::factory()->create(['lab_id' => $other->id]);
        $this->actingAs($this->operator($lab))->withSession(['active_lab_id' => $other->id])
            ->get(route('vap_samples.queue'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('lab.id', $lab->id)
                ->has('samples.data', 1)->where('samples.data.0.id', $local->id));
    }

    public function test_network_overview_never_grants_peer_sample_details(): void
    {
        $network = LabNetwork::factory()->create();
        $main = VAPLab::factory()->create(['network_id' => $network->id]);
        $peer = VAPLab::factory()->create(['network_id' => $network->id]);
        $network->update(['main_lab_id' => $main->id]);
        $user = $this->operator($main);
        DB::table('lab_user')->where('user_id', $user->id)->update(['can_view_network' => true]);
        $sample = VAPSampleEntry::factory()->create(['lab_id' => $peer->id]);
        $this->actingAs($user)->getJson(route('vap_samples.queue.show', $sample))->assertNotFound();
    }

    public function test_admin_without_membership_cannot_bypass_lab_boundary(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $sample = VAPSampleEntry::factory()->create();
        $this->actingAs($admin)->get(route('vap_samples.queue'))->assertForbidden();
        $this->getJson(route('vap_samples.queue.show', $sample))->assertForbidden();
    }

    public function test_permission_is_required_for_queue_and_quick_view(): void
    {
        $lab = VAPLab::factory()->create();
        $user = User::factory()->create(['is_active' => true]);
        DB::table('lab_user')->insert(['user_id' => $user->id, 'lab_id' => $lab->id]);
        $sample = VAPSampleEntry::factory()->create(['lab_id' => $lab->id]);
        $this->actingAs($user)->get(route('vap_samples.queue'))->assertForbidden();
        $this->getJson(route('vap_samples.queue.show', $sample))->assertForbidden();
    }

    public function test_quick_view_exposes_only_its_allowlisted_fields_and_handles_null_dates(): void
    {
        $lab = VAPLab::factory()->create();
        $sample = VAPSampleEntry::factory()->create([
            'lab_id' => $lab->id, 'received_at' => null, 'retention_due_at' => null,
            'obs' => 'Transport verified', 'client_submitted_info' => ['private_note' => 'Not for the queue'],
        ]);
        $this->actingAs($this->operator($lab))->getJson(route('vap_samples.queue.show', $sample))
            ->assertOk()->assertJsonPath('data.id', $sample->id)
            ->assertJsonPath('data.received_at', null)
            ->assertJsonPath('data.details.observations', 'Transport verified')
            ->assertJsonMissingPath('data.client_submitted_info');
    }

    public function test_deleted_samples_are_absent_from_queue_and_quick_view(): void
    {
        $lab = VAPLab::factory()->create();
        $sample = VAPSampleEntry::factory()->create(['lab_id' => $lab->id]);
        $sample->delete();
        $this->actingAs($this->operator($lab))->get(route('vap_samples.queue'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('samples.data', 0));
        $this->getJson(route('vap_samples.queue.show', $sample))->assertNotFound();
    }

    public function test_workbench_and_queue_treat_zero_as_search_text_and_keep_legacy_dates_out_of_deadline_counts(): void
    {
        $lab = VAPLab::factory()->create();
        $this->actingAs($this->operator($lab));
        foreach ([
            ['Ponto 0', 'A', '2024-02-29'],
            ['Arquivo', 'B', '2023-02-29'],
            ['Sem prazo', 'C', '0000-00-00'],
            ['Recepção', 'D', ''],
            ['Inválido', 'E', '123'],
            ['Hoje', 'F', today()->toDateString()],
        ] as [$name, $code, $due]) {
            VAPSampleEntry::factory()->create([
                'lab_id' => $lab->id, 'name' => $name, 'code' => $code.'-'.fake()->lexify('??????'),
                'status' => 'EN_PROGRESO', 'client_submitted_info' => ['report_due_on' => $due],
            ]);
        }
        foreach (['dashboard', 'vap_samples.queue'] as $route) {
            $this->get(route($route, ['search' => '0']))->assertOk()->assertInertia(fn (Assert $page) => $page
                ->has('samples.data', 1)->where('samples.data.0.name', 'Ponto 0')
                ->where('samples.data.0.overdue', true)
                ->where($route === 'dashboard' ? 'metrics.overdue' : 'overdue', 1)
                ->where($route === 'dashboard' ? 'metrics.in_progress' : 'counts.EN_PROGRESO', 6));
            $this->get(route($route, ['search' => 'Arquivo']))->assertOk()->assertInertia(fn (Assert $page) => $page
                ->has('samples.data', 1)->where('samples.data.0.report_due_on', null)
                ->where('samples.data.0.overdue', false));
            $this->get(route($route, ['search' => 'Hoje']))->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('samples.data.0.report_due_on', today()->toDateString())->where('samples.data.0.overdue', false));
        }
        $this->get(route('vap_samples.queue', ['due' => 'overdue']))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('samples.data', 1)->where('samples.data.0.name', 'Ponto 0'));
    }

    public function test_queue_orders_open_work_by_urgency_and_agreed_delivery_date(): void
    {
        $lab = VAPLab::factory()->create();
        $user = $this->operator($lab);
        $make = fn (string $name, array $info, string $status = 'POR_INICIAR') => VAPSampleEntry::factory()->create([
            'lab_id' => $lab->id, 'name' => $name, 'status' => $status, 'client_submitted_info' => $info, 'received_at' => now()->subDays(3),
        ]);
        $make('No date', []);
        $make('Due later', ['report_due_on' => now()->addDays(9)->toDateString()]);
        $make('Late', ['report_due_on' => now()->subDays(2)->toDateString()]);
        $make('Urgent', ['report_due_on' => now()->addDays(5)->toDateString(), 'priority' => 'urgent']);
        $make('Closed late', ['report_due_on' => now()->subDays(20)->toDateString(), 'priority' => 'urgent'], 'COMPLETADO');
        VAPSampleEntry::factory()->create(['name' => 'Other lab late', 'client_submitted_info' => ['report_due_on' => now()->subDays(4)->toDateString()]]);

        $this->actingAs($user)->get(route('vap_samples.queue'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('overdue', 1)
            ->where('samples.data.0.name', 'Urgent')->where('samples.data.0.urgent', true)->where('samples.data.0.overdue', false)
            ->where('samples.data.1.name', 'Late')->where('samples.data.1.overdue', true)
            ->where('samples.data.2.name', 'Due later')
            ->where('samples.data.3.name', 'No date')->where('samples.data.3.report_due_on', null)
            ->where('samples.data.4.name', 'Closed late')->where('samples.data.4.overdue', false));

        $this->get(route('vap_samples.queue', ['due' => 'overdue']))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('samples.data', 1)->where('samples.data.0.name', 'Late')->where('filters.due', 'overdue'));
        $this->get(route('vap_samples.queue', ['due' => 'soon']))->assertSessionHasErrors('due');

        $this->get(route('dashboard'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('metrics.overdue', 1)->where('samples.data.0.name', 'Urgent')->where('samples.data.1.overdue', true));
    }
}
