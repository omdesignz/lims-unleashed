<?php

namespace Tests\Feature;

use App\Events\AnalysisResultsApproved;
use App\Models\CollectionProduct;
use App\Models\ControlChart;
use App\Models\Customer;
use App\Models\LabCode;
use App\Models\Matrix;
use App\Models\Parameter;
use App\Models\Product;
use App\Models\Result;
use App\Models\Role;
use App\Models\Sample;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\VAPSampleEntry;
use App\Services\ControlChartFeed;
use App\Services\ControlChartSignals;
use App\Support\Reports\ReportCatalogue;
use App\Support\Reports\ReportPeriod;
use App\Support\Reports\ReportScope;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Quality control samples: samples of a product marked as control material.
 * Their approved results reach the control charts of that material on their
 * own, once each.
 */
class ControlChartFeedTest extends TestCase
{
    use DatabaseTransactions;

    private VAPLab $lab;

    private Product $material;

    private Parameter $parameter;

    protected function setUp(): void
    {
        parent::setUp();
        // The approval event also broadcasts; the test exercises its listeners only.
        config(['broadcasting.default' => 'null']);
        $this->lab = VAPLab::factory()->create();
        $matrix = Matrix::query()->create(['description' => 'Água '.Str::uuid()]);
        $this->material = Product::query()->create(['name' => 'MRC 1643f '.Str::uuid(), 'matrix_id' => $matrix->id, 'is_control_material' => true]);
        $this->parameter = Parameter::query()->create(['name' => 'Chumbo '.Str::uuid(), 'code' => 'PB-'.Str::random(6), 'active' => true]);
    }

    private function chart(array $attributes = []): ControlChart
    {
        return ControlChart::factory()->create([
            'lab_id' => $this->lab->id,
            'parameter_id' => $this->parameter->id,
            'control_product_id' => $this->material->id,
            'centre_line' => 18.5,
            'standard_deviation' => 0.4,
            ...$attributes,
        ]);
    }

    /** A sample of a product received in a laboratory, with its lab code. */
    private function sample(?Product $product = null, ?VAPLab $lab = null): LabCode
    {
        $customer = Customer::query()->create(['name' => 'Laboratório '.Str::uuid()]);
        $collection = new CollectionProduct(['customer_id' => $customer->id, 'product_id' => ($product ?? $this->material)->id]);
        $collection->saveQuietly();
        VAPSampleEntry::factory()->createQuietly(['lab_id' => ($lab ?? $this->lab)->id, 'customer_id' => $customer->id, 'collection_product_id' => $collection->id]);
        $code = new LabCode(['collection_id' => $collection->id, 'code' => 'CQ-'.Str::random(8), 'cl_month' => now()->format('Y')]);
        $code->saveQuietly();

        return $code;
    }

    private function approvedResult(LabCode $code, ?string $approvedValue, array $attributes = []): Result
    {
        $result = new Result;
        $result->forceFill([
            'code_id' => $code->id,
            'collection_id' => $code->collection_id,
            'parameter_id' => $this->parameter->id,
            'approved_value' => $approvedValue,
            'approved_date' => $approvedValue === null ? null : now()->subHour(),
            'inserted_date' => now()->subDays(1),
            ...$attributes,
        ])->saveQuietly();

        return $result;
    }

    public function test_approved_results_of_control_samples_become_points_once(): void
    {
        $chart = $this->chart();
        $first = $this->approvedResult($this->sample(), '18,6');
        $this->approvedResult($this->sample(), '18.9', ['approved_date' => now()]);
        $this->approvedResult($this->sample(), null);                                     // not approved yet
        $this->approvedResult($this->sample(), 'Não detectado');                          // not a number
        $this->approvedResult($this->sample(), '30', ['parameter_id' => Parameter::query()->create(['name' => 'Outro', 'code' => 'X-'.Str::random(5)])->id]);
        $this->approvedResult($this->sample(Product::query()->create(['name' => 'Água de cliente', 'matrix_id' => $this->material->matrix_id])), '25');
        $this->approvedResult($this->sample(lab: VAPLab::factory()->create()), '26');   // another laboratory

        $this->assertSame(2, app(ControlChartFeed::class)->feed($chart));
        $this->assertSame(0, app(ControlChartFeed::class)->feed($chart), 'a result is plotted once');

        $points = $chart->points()->get();
        $this->assertSame([18.6, 18.9], $points->pluck('value')->all());
        $this->assertSame($first->id, $points->first()->result_id);
        $this->assertNotNull($points->first()->sample_entry_id);
        $this->assertStringStartsWith('CQ-', $points->first()->run_reference);
    }

    public function test_an_excluded_point_is_not_brought_back(): void
    {
        $chart = $this->chart();
        $this->approvedResult($this->sample(), '30');
        app(ControlChartFeed::class)->feed($chart);
        $chart->points()->update(['excluded' => true, 'exclusion_reason' => 'Contaminação da amostra de controlo.']);

        $this->assertSame(0, app(ControlChartFeed::class)->feed($chart));
        $this->assertSame(1, $chart->points()->count());
    }

    public function test_a_range_chart_takes_the_first_two_approved_results_of_a_sample(): void
    {
        $chart = $this->chart(['chart_type' => 'range', 'centre_line' => 0.4, 'standard_deviation' => null]);
        $paired = $this->sample();
        $analysis = $this->approvedResult($paired, '5,1', ['approved_date' => now()->subHours(3)]);
        $counter = $this->approvedResult($paired, '5,6', ['approved_date' => now()->subHours(2)]);
        $this->approvedResult($this->sample(), '7');                                      // no duplicate yet

        $this->assertSame(1, app(ControlChartFeed::class)->feed($chart));

        $point = $chart->points()->sole();
        $this->assertEqualsWithDelta(0.5, $point->value, 1e-9);
        $this->assertSame([5.1, 5.6], [$point->replicate_a, $point->replicate_b]);
        $this->assertSame([$analysis->id, $counter->id], [$point->result_id, $point->paired_result_id]);

        $this->approvedResult($paired, '9', ['approved_date' => now()]);               // a third result does not make a new pair
        $this->assertSame(0, app(ControlChartFeed::class)->feed($chart));
    }

    public function test_archived_charts_and_charts_without_a_material_are_not_fed(): void
    {
        $archived = $this->chart(['status' => 'archived']);
        $manual = $this->chart(['control_product_id' => null]);
        $this->approvedResult($this->sample(), '18,5');

        $this->assertSame(0, app(ControlChartFeed::class)->feed($archived));
        $this->assertSame(0, app(ControlChartFeed::class)->feed($manual));
    }

    public function test_approving_a_control_sample_feeds_its_charts(): void
    {
        $chart = $this->chart();
        $code = $this->sample();
        $this->approvedResult($code, '18,7');

        event(new AnalysisResultsApproved(User::factory()->create(), $code));

        $this->assertSame(18.7, $chart->points()->sole()->value);
    }

    public function test_approving_a_customer_sample_feeds_nothing(): void
    {
        $chart = $this->chart();
        $code = $this->sample(Product::query()->create(['name' => 'Água de cliente', 'matrix_id' => $this->material->matrix_id]));
        $this->approvedResult($code, '18,7');

        event(new AnalysisResultsApproved(User::factory()->create(), $code));

        $this->assertSame(0, $chart->points()->count());
    }

    public function test_a_chart_tied_to_a_control_material_brings_its_results_when_created(): void
    {
        $this->actingAsLabAdmin();
        $this->approvedResult($this->sample(), '18,4');
        $this->approvedResult($this->sample(), '18,8');

        $this->post(route('control-charts.store'), [
            'name' => 'Chumbo · MRC',
            'chart_type' => 'mean',
            'parameter_id' => ['value' => $this->parameter->id, 'label' => $this->parameter->name],
            'control_product_id' => ['value' => $this->material->id, 'label' => $this->material->name],
        ])->assertSessionHasNoErrors();

        $chart = ControlChart::query()->where('name', 'Chumbo · MRC')->firstOrFail();
        $this->assertSame(2, $chart->points()->count());

        $this->get(route('control-charts.show', $chart))->assertInertia(fn (Assert $page) => $page
            ->where('chart.feeds_from_results', true)
            ->where('points.0.from_result', true)
            ->has('controlSamples', 2)
            ->where('controlSamples.0.points', 1));

        $this->approvedResult($this->sample(), '18,6');
        $this->post(route('control-charts.feed', $chart))->assertSessionHasNoErrors();
        $this->assertSame(3, $chart->points()->count());
    }

    public function test_only_a_product_marked_as_control_material_can_feed_a_chart(): void
    {
        $this->actingAsLabAdmin();
        $customerProduct = Product::query()->create(['name' => 'Água de cliente', 'matrix_id' => $this->material->matrix_id]);

        $this->post(route('control-charts.store'), ['name' => 'X', 'chart_type' => 'mean', 'control_product_id' => $customerProduct->id])
            ->assertSessionHasErrors('control_product_id');

        $this->getJson(route('control-charts.materials', ['q' => 'MRC 1643f']))
            ->assertOk()
            ->assertJsonFragment(['id' => $this->material->id])
            ->assertJsonMissing(['id' => $customerProduct->id]);
    }

    public function test_the_sample_page_marks_a_quality_control_sample_and_names_its_charts(): void
    {
        $this->actingAsLabAdmin();
        $chart = $this->chart(['name' => 'Chumbo · MRC 1643f']);
        $code = $this->sample();
        $entry = VAPSampleEntry::query()->where('collection_product_id', $code->collection_id)->sole();
        $customerCode = $this->sample(Product::query()->create(['name' => 'Água de cliente', 'matrix_id' => $this->material->matrix_id]));
        $customerEntry = VAPSampleEntry::query()->where('collection_product_id', $customerCode->collection_id)->sole();

        $this->get(route('vap_samples.show', $entry))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('qualityControl.material', $this->material->name)
            ->where('qualityControl.charts.0.name', 'Chumbo · MRC 1643f')
            ->where('qualityControl.charts.0.url', route('control-charts.show', $chart)));
        $this->get(route('vap_samples.show', $customerEntry))->assertOk()->assertInertia(fn (Assert $page) => $page->where('qualityControl', null));
    }

    private function actingAsLabAdmin(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(Role::findOrCreate('admin', 'web'));
        DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $user->id]);
        $this->actingAs($user)->withSession(['active_lab_id' => $this->lab->id]);
    }

    public function test_a_stale_chart_cannot_feed_after_archival_or_withdrawal_of_its_control_material(): void
    {
        $chart = $this->chart();
        $code = $this->sample();
        $this->approvedResult($code, '25,1');
        $chart->fresh()->update(['status' => 'archived']);
        $this->assertSame(0, app(ControlChartFeed::class)->feed($chart));
        $chart->fresh()->update(['status' => 'active']);
        $this->material->update(['is_control_material' => false]);
        $this->assertSame(0, app(ControlChartFeed::class)->feed($chart));
        $this->assertSame(0, $chart->points()->count());
        $this->material->update(['is_control_material' => true]);
        $this->assertSame(1, app(ControlChartFeed::class)->feed($chart));
        $this->assertSame(['action'], $chart->points()->sole()->first_signal['rules']);
        $this->assertSame(0, app(ControlChartFeed::class)->feed($chart));
    }

    public function test_control_sample_links_are_scoped_to_the_viewers_permissions(): void
    {
        $chart = $this->chart();
        $code = $this->sample();
        $this->approvedResult($code, '25,1');
        app(ControlChartFeed::class)->feed($chart);
        $viewer = User::factory()->create(['is_active' => true]);
        DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $viewer->id]);
        $viewer->givePermissionTo(Permission::findOrCreate('view_control_charts', 'web'));
        $this->actingAs($viewer)->withSession(['active_lab_id' => $this->lab->id]);
        $this->get(route('control-charts.show', $chart))->assertInertia(fn (Assert $page) => $page
            ->where('points.0.sample_entry_url', null)->where('points.0.sample_entry_code', null)->has('controlSamples', 0)
            ->where('points.0.run_reference', null)->where('points.0.notes', 'Resultado aprovado de material de controlo.'));
        $this->get(route('control-charts.index'))->assertInertia(fn (Assert $page) => $page
            ->where('charts.0.awaiting_action.0.run_reference', null));
        $this->get(route('control-charts.index', ['search' => $code->code]))->assertInertia(fn (Assert $page) => $page->has('charts', 0));

        $entry = VAPSampleEntry::query()->where('collection_product_id', $code->collection_id)->sole();
        $viewer->givePermissionTo(Permission::findOrCreate('view_samples', 'web'));
        $this->get(route('control-charts.show', $chart))->assertInertia(fn (Assert $page) => $page
            ->where('points.0.sample_entry_url', route('vap_samples.show', $entry))->has('controlSamples', 1)
            ->where('points.0.run_reference', $code->code));
        $this->get(route('control-charts.index', ['search' => $code->code]))->assertInertia(fn (Assert $page) => $page
            ->has('charts', 1)->where('charts.0.awaiting_action.0.run_reference', $code->code));
        $viewer->revokePermissionTo('view_control_charts');
        $this->get(route('vap_samples.show', $entry))->assertInertia(fn (Assert $page) => $page
            ->where('qualityControl.material', $this->material->name)->has('qualityControl.charts', 0));
    }

    public function test_a_chart_cannot_mix_different_sources_once_it_has_received_results(): void
    {
        $this->actingAsLabAdmin();
        $chart = $this->chart();
        $this->approvedResult($this->sample(), '18,9');
        app(ControlChartFeed::class)->feed($chart);
        $url = route('control-charts.update', $chart);
        $page = $this->get(route('control-charts.show', $chart))->assertOk()->viewData('page');
        $this->assertTrue(data_get($page, 'props.chart.has_result_points'));
        $revision = data_get($page, 'props.chart.limits_revision');

        $this->putJson($url, ['revision' => $revision, 'parameter_id' => null])->assertJsonValidationErrors('parameter_id');
        $this->putJson($url, ['revision' => $revision, 'control_product_id' => null])->assertJsonValidationErrors('control_product_id');
        $this->putJson($url, ['revision' => $revision, 'notes' => 'Novo registo de revisão.'])->assertRedirect();
        $this->assertSame($this->parameter->id, $chart->fresh()->parameter_id);
        $this->assertSame($this->material->id, $chart->fresh()->control_product_id);
        $this->assertSame('Novo registo de revisão.', $chart->fresh()->notes);
        $this->assertSame(1, $chart->points()->count());
    }

    public function test_results_cannot_cross_laboratory_codes_or_archived_and_cancelled_sources(): void
    {
        $chart = $this->chart();
        $code = $this->sample();
        $canonical = Sample::query()->create(['cl_id' => $code->id, 'sample_month' => now()->format('y/m')]);
        $correct = $this->approvedResult($code, '18,5', ['sample_id' => $canonical->id, 'code_id' => null]);
        $other = $this->sample(lab: VAPLab::factory()->create());
        $foreign = Sample::query()->create(['cl_id' => $other->id, 'sample_month' => now()->format('y/m')]);
        $this->approvedResult($code, '42', ['sample_id' => $foreign->id]);
        $this->approvedResult($code, '43', ['sample_id' => $foreign->id, 'code_id' => null]);
        $archived = $this->sample();
        $this->approvedResult($archived, '99');
        $archived->deleteQuietly();
        $cancelled = $this->sample();
        $this->approvedResult($cancelled, '33');
        VAPSampleEntry::query()->where('collection_product_id', $cancelled->collection_id)->update(['status' => 'CANCELADO']);
        $this->assertSame(1, app(ControlChartFeed::class)->feed($chart));
        $point = $chart->points()->sole();
        $this->assertSame($correct->id, $point->result_id);
        $this->assertSame($code->code, $point->run_reference);
    }

    public function test_unit_and_lot_differences_are_reported_without_plotting_incompatible_values(): void
    {
        $this->actingAsLabAdmin();
        $chart = $this->chart(['unit' => 'µg/L', 'material_lot' => 'L-42']);
        $correct = $this->sample();
        $correct->collection->forceFill(['lot' => 'L-42'])->saveQuietly();
        $this->approvedResult($correct, '18,5', ['unit_label' => 'μg/L']);
        $this->approvedResult($this->sample(), '100', ['unit_label' => 'mg/L']);
        $this->approvedResult($this->sample(), '200', ['unit_label' => 'µg/l']);
        $other = $this->sample();
        $other->collection->forceFill(['lot' => 'L-43'])->saveQuietly();
        $this->approvedResult($other, '40', ['unit_label' => 'µg/L']);
        $entryLot = $this->sample();
        VAPSampleEntry::query()->where('collection_product_id', $entryLot->collection_id)->sole()
            ->forceFill(['client_submitted_info' => ['lot' => 'L-44']])->saveQuietly();
        $this->approvedResult($entryLot, '41', ['unit_label' => 'µg/L']);
        $feed = app(ControlChartFeed::class);
        $this->assertSame(1, $feed->feed($chart));
        $this->assertSame(18.5, $chart->points()->sole()->value);
        $props = $this->get(route('control-charts.show', $chart))->assertOk()->viewData('page')['props'];
        $issues = collect($props['controlSamples'])->pluck('issues')->flatten()->countBy();
        $this->assertSame(2, $issues['Unidade diferente da carta.']);
        $this->assertSame(2, $issues['Lote diferente do indicado na carta.']);
        $this->assertNull($props['points'][0]['source_issue']);
        $this->assertSame(0, $feed->feed($this->chart(['unit' => null, 'material_lot' => null])));
        $this->putJson(route('control-charts.update', $chart), ['revision' => $props['chart']['limits_revision'], 'unit' => 'mg/L'])->assertJsonValidationErrors('unit');
    }

    public function test_source_corrections_never_rewrite_the_chart_or_silently_change_its_limits(): void
    {
        $this->actingAsLabAdmin();
        $chart = $this->chart();
        $source = $this->approvedResult($this->sample(), '18.50');
        foreach (range(1, 21) as $index) {
            $this->approvedResult($this->sample(), (string) (18.3 + $index / 100), ['inserted_date' => now()]);
        }
        $feed = app(ControlChartFeed::class);
        $this->assertSame(22, $feed->feed($chart));
        $revision = ControlChartSignals::limitsRevision($chart->fresh());
        $source->forceFill(['approved_value' => '18.81'])->save();
        $this->assertSame(0, $feed->feed($chart));
        $this->get(route('vap_samples.internal_qc'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('chartOverview.source_issues', 1));
        $this->get(route('control-charts.index', ['need' => 'source']))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('filters.need', 'source')->where('charts.0.source_issues', 1)
            ->where('charts.0.first_source_issue', $chart->points()->first()->id));
        $this->get(route('control-charts.show', $chart))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('points.0.value', 18.5)->where('points.0.source_issue', 'O valor aprovado mudou depois do registo.')
            ->where('points.1.source_issue', null)->has('points', 22));
        $this->postJson(route('control-charts.limits', $chart), ['revision' => $revision])->assertJsonValidationErrors('limits');
        $this->assertSame(18.5, $chart->fresh()->centre_line);
        $this->post(route('control-charts.limits', $chart), ['revision' => $revision, 'last_points' => 20])->assertSessionHasNoErrors();
        $this->assertSame(20, $chart->fresh()->limits_point_count);
        $source->forceFill(['approved_date' => null])->save();
        $this->get(route('control-charts.show', $chart))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('points.0.source_issue', 'Não foi possível confirmar o resultado aprovado de origem.'));
        $chart->points()->first()->update(['excluded' => true, 'exclusion_reason' => 'Corrigido no processo.']);
        $this->get(route('vap_samples.internal_qc'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('chartOverview.source_issues', 0));
    }

    public function test_duplicate_source_reviews_compare_both_original_values(): void
    {
        $chart = $this->chart(['chart_type' => 'range', 'centre_line' => 0.4, 'standard_deviation' => null]);
        $code = $this->sample();
        $first = $this->approvedResult($code, '5,10');
        $second = $this->approvedResult($code, '5,60');
        $feed = app(ControlChartFeed::class);
        $this->assertSame(1, $feed->feed($chart));
        $point = $chart->points()->sole();
        $this->assertSame([], $feed->discrepancies($chart->fresh())['points']);
        $second->forceFill(['approved_value' => '6,60'])->save();
        $first->forceFill(['approved_value' => '6,10'])->save();
        $this->assertArrayHasKey($point->id, $feed->discrepancies($chart->fresh())['points']);
        $this->assertSame(0.5, $point->fresh()->value);
    }

    public function test_results_from_different_samples_on_the_same_lab_code_are_not_combined(): void
    {
        $chart = $this->chart(['chart_type' => 'range', 'centre_line' => 0.4, 'standard_deviation' => null]);
        $code = $this->sample();
        $a = Sample::query()->create(['cl_id' => $code->id, 'sample_month' => now()->format('y/m')]);
        $b = Sample::query()->create(['cl_id' => $code->id, 'sample_month' => now()->format('y/m')]);
        $first = $this->approvedResult($code, '4,1', ['sample_id' => $a->id]);
        $this->approvedResult($code, '40,2', ['sample_id' => $b->id]);
        $feed = app(ControlChartFeed::class);
        $this->assertSame(0, $feed->feed($chart));
        $second = $this->approvedResult($code, '4,3', ['sample_id' => $a->id]);
        $this->assertSame(1, $feed->feed($chart));
        $point = $chart->points()->sole();
        $this->assertSame([$first->id, $second->id], [$point->result_id, $point->paired_result_id]);
        $this->assertSame(0.2, $point->value);

        $this->approvedResult($code, '40,6', ['sample_id' => $b->id]);
        $this->assertSame(1, $feed->feed($chart));
        $this->assertEqualsCanonicalizing([0.2, 0.4], $chart->points()->get()->pluck('value')->all());
        $this->approvedResult($code, '4,7', ['sample_id' => $a->id]);
        $this->approvedResult($code, '4,9', ['sample_id' => $a->id]);
        $this->assertSame(0, $feed->feed($chart));
        $this->assertSame([], $feed->discrepancies($chart->fresh())['points']);

        $second->forceFill(['sample_id' => $b->id])->save();
        $this->assertSame('As réplicas não têm a mesma amostra de origem.', $feed->discrepancies($chart->fresh())['points'][$point->id]);
    }

    public function test_the_overview_checks_sources_in_one_query_for_the_lab(): void
    {
        $result = $this->approvedResult($this->sample(), '18,4');
        $feed = app(ControlChartFeed::class);
        foreach (range(1, 5) as $index) {
            $feed->feed($this->chart());
        }
        $outside = $this->chart(['lab_id' => VAPLab::factory()->create()->id]);
        $result->forceFill(['approved_value' => '20,4'])->save();
        $charts = ControlChart::query()->where('control_product_id', $this->material->id)->with('points')->get();
        DB::enableQueryLog();
        try {
            DB::flushQueryLog();
            $issues = $feed->openSourceIssues($this->lab->id, $charts);
            $this->assertCount(1, DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }
        $this->assertArrayNotHasKey($outside->id, $issues);
        $this->assertCount(5, $issues);
        $this->assertSame(5, collect($issues)->sum(fn (array $chart): int => count($chart)));
    }

    public function test_a_change_in_source_warning_requires_a_new_review_and_preserves_the_original_warning_in_history(): void
    {
        $this->actingAsLabAdmin();
        $chart = $this->chart();
        $source = $this->approvedResult($this->sample(), '18,5');
        app(ControlChartFeed::class)->feed($chart);
        $point = $chart->points()->sole();
        $show = route('control-charts.show', $chart);
        $save = route('control-charts.points.update', [$chart, $point]);
        $revision = fn (): string => data_get($this->get($show)->assertOk()->viewData('page'), 'props.points.0.revision');
        $old = $revision();
        $source->forceFill(['approved_value' => '18.60'])->save();
        $exclude = ['excluded' => true, 'exclusion_reason' => 'Correcção confirmada no boletim.'];
        $this->putJson($save, ['revision' => $old, ...$exclude])->assertJsonValidationErrors('revision');
        $this->assertFalse($point->fresh()->excluded);
        $this->put($save, ['revision' => $revision(), ...$exclude])->assertSessionHasNoErrors();
        $this->assertTrue($point->fresh()->excluded);

        $excluded = $revision();
        $source->forceFill(['approved_value' => '18.5'])->save();
        $this->putJson($save, ['revision' => $excluded, 'excluded' => false, 'reason' => 'Revisto.'])->assertJsonValidationErrors('revision');
        $this->get($show)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('points.0.source_issue', null)
            ->where('points.0.excluded', true)
            ->where('pointHistory.'.$point->id.'.0.source_issue', 'O valor aprovado mudou depois do registo.'));
    }

    public function test_the_quality_report_links_to_issues_in_its_period_and_distinguishes_earlier_signals(): void
    {
        $this->actingAsLabAdmin();
        $reader = auth()->user();
        $reader->givePermissionTo(Permission::findOrCreate('view_control_charts', 'web'));
        $chart = $this->chart();
        $prior = $this->approvedResult($this->sample(), '18,5', ['inserted_date' => now()->subDays(10)]);
        $first = $this->approvedResult($this->sample(), '24,1', ['inserted_date' => now()->subDays(2)]);
        $changed = $this->approvedResult($this->sample(), '18,4');
        $excluded = $this->approvedResult($this->sample(), '18,2');
        app(ControlChartFeed::class)->feed($chart);
        $points = $chart->points()->get()->keyBy('result_id');
        $points[$excluded->id]->update(['excluded' => true, 'exclusion_reason' => 'Correcção.']);
        $chart->update(['standard_deviation' => 3]);
        foreach ([$prior, $changed, $excluded] as $source) {
            $source->forceFill(['approved_value' => '18.64'])->save();
        }

        $reports = app(ReportCatalogue::class);
        $scope = new ReportScope($reader, $this->lab->id, ReportPeriod::between(today()->subDays(2)->toDateString(), today()->toDateString()));
        $report = fn (): array => $reports->run($reports->find($reader, 'control'), $scope);
        $sheet = $report();
        $row = $sheet['tables'][0]['rows'][0];
        $this->assertSame([2, 0, 1, 1], [$row['points'], $row['out'], $row['open'], $row['sources']]);
        $this->assertSame(route('control-charts.show', [$chart, 'point' => $points[$changed->id]->id]), $row['url']);
        $this->assertStringContainsString('1 ponto tem a origem por confirmar', implode(' ', array_column($sheet['findings'], 'text')));
        $this->assertStringContainsString('1 sinal de controlo aguarda', implode(' ', array_column($sheet['findings'], 'text')));

        $changed->forceFill(['approved_value' => '18,4'])->save();
        $row = $report()['tables'][0]['rows'][0];
        $this->assertSame(0, $row['sources']);
        $this->assertSame(route('control-charts.show', [$chart, 'point' => $points[$first->id]->id]), $row['url']);
    }
}
