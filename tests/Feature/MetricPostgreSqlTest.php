<?php

namespace Tests\Feature;

use App\Models\CollectionProduct;
use App\Models\Invoice;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\VAPSampleEntry;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class MetricPostgreSqlTest extends TestCase
{
    use DatabaseTransactions;

    public function test_average_analysis_duration_uses_postgresql_date_arithmetic(): void
    {
        $user = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $user->assignRole(Role::findOrCreate('admin', 'web'));
        $lab = VAPLab::factory()->create();
        DB::table('lab_user')->insert(['lab_id' => $lab->id, 'user_id' => $user->id]);
        $this->withSession(['active_lab_id' => $lab->id]);

        $short = CollectionProduct::query()->create([
            'analysis_start_date' => '2026-09-01',
            'analysis_end_date' => '2026-09-02',
        ]);
        $long = CollectionProduct::query()->create([
            'analysis_start_date' => '2026-09-01',
            'analysis_end_date' => '2026-09-04',
        ]);

        foreach ([$short, $long] as $product) {
            VAPSampleEntry::factory()->create(['lab_id' => $lab->id, 'collection_product_id' => $product->id, 'status' => 'COMPLETADO']);
        }
        CollectionProduct::query()->create(['analysis_start_date' => '2026-09-01', 'analysis_end_date' => '2026-12-01']);

        $response = $this->actingAs($user)->get(route('metrics.index'));

        $response->assertOk();
        $this->assertSame('2 dias', data_get($response->viewData('page'), 'props.average_response_time'));
    }

    public function test_metrics_share_the_active_sample_scope_and_distinguish_open_cases_from_cancellations(): void
    {
        $user = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $lab = VAPLab::factory()->create();
        DB::table('lab_user')->insert(['lab_id' => $lab->id, 'user_id' => $user->id]);
        $this->actingAs($user)->withSession(['active_lab_id' => $lab->id]);
        $this->get(route('metrics.index'))->assertForbidden();
        $user->givePermissionTo(Permission::findOrCreate('view_samples', 'web'));

        $entries = VAPSampleEntry::factory()->state(['received_at' => '2026-12-31 23:59:59']);
        $entries->create(['lab_id' => $lab->id, 'status' => 'COMPLETADO',
            'analysis_start_date' => '2027-01-01 00:03:12', 'analysis_end_date' => '2027-01-02 01:05:15']);
        $entries->create(['lab_id' => $lab->id, 'status' => 'COMPLETADO',
            'analysis_start_date' => '2027-01-02 01:05:15', 'analysis_end_date' => '2027-01-01 00:03:12']);
        $entries->create(['lab_id' => $lab->id, 'status' => 'CANCELADO']);
        $entries->create(['lab_id' => $lab->id, 'received_at' => '2026-12-01 00:00:00']);
        $entries->create(['lab_id' => $lab->id, 'received_at' => '2027-01-01 00:00:00']);
        $entries->create(['lab_id' => $lab->id])->delete();
        $entries->create();
        $filter = ['date' => ['start' => '2026-12-01', 'end' => '2026-12-31']];
        $this->get(route('metrics.index', $filter))->assertInertia(fn (Assert $page) => $page
            ->component('Metrics/Index')->where('total_records', 4)->where('total_finalized_records', 2)
            ->where('total_to_be_finalized_records', 1)->where('measured_records', 1)
            ->where('average_response_time', '1 dia 1 h 2 min 3 s')->missing('total_invoice_amount')
            ->has('months', 1)->where('months.0.month', '2026-12-01')->where('months.0.cancelled', 1));
        $this->get(route('metrics.index', ['date' => ['start' => '2028-01-01']]))
            ->assertInertia(fn (Assert $page) => $page->where('total_records', 0)
                ->where('measured_records', 0)->where('average_response_time', null)->has('months', 0));
        $this->getJson(route('metrics.index', ['date' => ['start' => '2026-12-31', 'end' => '2026-12-01']]))
            ->assertUnprocessable()->assertJsonValidationErrors('date.end');
        $this->getJson(route('metrics.index', ['date' => ['start' => '2026-02-29']]))
            ->assertUnprocessable()->assertJsonValidationErrors('date.start');
        $this->getJson(route('metrics.index', ['date' => '2026-01-01']))
            ->assertUnprocessable()->assertJsonValidationErrors('date');
    }

    public function test_paid_total_requires_billing_permission_and_matches_the_document_date_and_lab(): void
    {
        $user = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $user->givePermissionTo(Permission::findOrCreate('view_samples', 'web'));
        $lab = VAPLab::factory()->create();
        $peer = VAPLab::factory()->create();
        DB::table('lab_user')->insert(['lab_id' => $lab->id, 'user_id' => $user->id]);
        foreach ([[], ['date' => '2027-01-01'], ['amount_due' => '0.01'], ['status_code' => 'A'], ['lab_id' => $peer->id]] as $changes) {
            $invoice = new Invoice;
            $invoice->forceFill([
                'user_id' => $user->id, 'lab_id' => $lab->id, 'inv_no' => fake()->unique()->bothify('MET-########'),
                'invoice_month' => '12/2026', 'date' => '2026-12-31', 'due_date' => '2027-01-31',
                'total' => '123.45', 'amount_due' => '0.00', 'status_code' => 'N', 'status' => true,
                ...$changes,
            ])->saveQuietly();
        }
        $this->actingAs($user)->withSession(['active_lab_id' => $lab->id]);
        $url = route('metrics.index', ['date' => ['end' => '2026-12-31']]);
        $this->get($url)->assertInertia(fn (Assert $page) => $page->missing('total_invoice_amount'));
        $user->givePermissionTo(Permission::findOrCreate('view_invoices', 'web'));
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('total_invoice_amount', '123.45'));
    }
}
