<?php

namespace Tests\Feature;

use App\Models\CollectionProduct;
use App\Models\Customer;
use App\Models\QualityCertificate;
use App\Models\Role;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\VAPSampleEntry;
use App\Support\LaboratoryWorkloadSummary;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class LaboratoryWorkloadSummaryTest extends TestCase
{
    use DatabaseTransactions;

    public function test_unified_summary_counts_all_records_beyond_the_page_and_excludes_other_labs_and_cancellations(): void
    {
        $lab = VAPLab::factory()->create();
        $user = User::factory()->create();
        VAPSampleEntry::factory()->count(251)->create(['lab_id' => $lab->id]);
        VAPSampleEntry::factory()->create(['lab_id' => $lab->id, 'client_submitted_info' => ['request_origin' => 'internal', 'report_due_on' => today()->subDay()->toDateString()]]);
        VAPSampleEntry::factory()->create(['lab_id' => $lab->id, 'status' => 'CANCELADO']);
        VAPSampleEntry::factory()->create();
        $summary = app(LaboratoryWorkloadSummary::class)->forLaboratory($lab->id, $user->id);
        $this->assertSame(252, $summary['total']);
        $this->assertSame(252, $summary['open']);
        $this->assertSame(251, $summary['origins']['direct']);
        $this->assertSame(1, $summary['origins']['internal']);
        $this->assertSame(1, $summary['overdue']);
        $this->assertSame(251, $summary['without_due_date']);
        $this->assertSame(252, $summary['unassigned']);
        $this->assertNull($summary['average_turnaround_days']);
    }

    public function test_assignment_deadline_filters_and_turnaround_use_owned_records_and_real_release_dates(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(Role::findOrCreate('admin', 'web'));
        $lab = VAPLab::factory()->create();
        DB::table('lab_user')->insert(['lab_id' => $lab->id, 'user_id' => $user->id]);
        $this->actingAs($user)->withSession(['active_lab_id' => $lab->id]);
        $owned = new CollectionProduct(['owner_id' => $user->id]);
        $owned->saveQuietly();
        $mine = VAPSampleEntry::factory()->create(['lab_id' => $lab->id, 'collection_product_id' => $owned->id,
            'client_submitted_info' => ['report_due_on' => today()->subDay()->toDateString()]]);
        VAPSampleEntry::factory()->create(['lab_id' => $lab->id, 'client_submitted_info' => ['report_due_on' => today()->toDateString()]]);
        $releasedProduct = new CollectionProduct;
        $releasedProduct->saveQuietly();
        VAPSampleEntry::factory()->create(['lab_id' => $lab->id, 'collection_product_id' => $releasedProduct->id,
            'received_at' => now()->subDays(4), 'client_submitted_info' => ['report_due_on' => now()->subDays(3)->toDateString()]]);
        $report = new QualityCertificate(['collection_id' => $releasedProduct->id, 'code' => 'WK-'.fake()->uuid(), 'validated_at' => now()->subDays(2)]);
        $report->saveQuietly();
        $summary = app(LaboratoryWorkloadSummary::class)->forLaboratory($lab->id, $user->id);
        $this->assertSame(2, $summary['open']);
        $this->assertSame(1, $summary['issued']);
        $this->assertSame(1, $summary['assigned_to_me']);
        $this->assertSame(1, $summary['unassigned']);
        $this->assertSame(1, $summary['overdue']);
        $this->assertSame(2.0, $summary['average_turnaround_days']);
        $this->get(route('laboratory-workflow.index', ['assignment' => 'mine', 'overdue' => 1]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('workSamples.total', 1)->where('workSamples.data.0.id', $mine->id)
                ->where('workload.total', 3)->where('workload.open', 2));
        $this->get(route('laboratory-workflow.index', ['assignment' => 'unassigned']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('workSamples.total', 1));
    }

    public function test_invalid_legacy_dates_do_not_create_phantom_overdue_work_for_an_unissued_report(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(Role::findOrCreate('admin', 'web'));
        $lab = VAPLab::factory()->create();
        DB::table('lab_user')->insert(['lab_id' => $lab->id, 'user_id' => $user->id]);
        $this->actingAs($user)->withSession(['active_lab_id' => $lab->id]);
        VAPSampleEntry::factory()->create(['lab_id' => $lab->id, 'code' => 'INCOMPLETE', 'client_submitted_info' => ['report_due_on' => '2025-02-29']]);
        $late = VAPSampleEntry::factory()->create([
            'lab_id' => $lab->id, 'status' => 'COMPLETADO', 'client_submitted_info' => ['report_due_on' => today()->subDay()->toDateString()],
        ]);
        $this->get(route('laboratory-workflow.index', ['search' => 'INCOMPLETE']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('workload.without_due_date', 1)->where('workload.overdue', 1)
                ->where('workSamples.total', 1)->where('workSamples.data.0.overdue', false)->where('workSamples.data.0.report_due_on', null));
        $this->get(route('laboratory-workflow.index', ['overdue' => 1]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('workSamples.total', 1)->where('workSamples.data.0.id', $late->id)
                ->where('workSamples.data.0.overdue', true));
    }

    public function test_mismatched_product_never_exposes_owner_or_release_state(): void
    {
        $lab = VAPLab::factory()->create();
        $product = new CollectionProduct(['owner_id' => User::factory()->create()->id, 'customer_id' => Customer::query()->create(['name' => 'Foreign customer'])->id]);
        $product->saveQuietly();
        VAPSampleEntry::factory()->create(['lab_id' => $lab->id, 'collection_product_id' => $product->id,
            'customer_id' => Customer::query()->create(['name' => 'Own customer'])->id]);
        $report = new QualityCertificate(['collection_id' => $product->id, 'code' => 'WK-'.fake()->uuid(), 'validated_at' => now()]);
        $report->saveQuietly();
        $summary = app(LaboratoryWorkloadSummary::class)->forLaboratory($lab->id, 999);
        $this->assertSame(1, $summary['open']);
        $this->assertSame(1, $summary['unassigned']);
        $this->assertSame(0, $summary['issued']);
    }
}
