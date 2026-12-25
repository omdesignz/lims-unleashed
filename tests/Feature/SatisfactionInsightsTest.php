<?php

namespace Tests\Feature;

use App\Actions\IssuePortalRatingInvitation;
use App\Actions\SubmitRating;
use App\Models\CriteriaRating;
use App\Models\PortalServiceInvitation;
use App\Models\QualityObjective;
use App\Models\Rating;
use App\Models\RatingRequest;
use App\Models\VAPLab;
use App\Models\Warehouse;
use App\Support\QualityIndicators;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Tests\Concerns\ExercisesCorrectiveActions;
use Tests\TestCase;

final class SatisfactionInsightsTest extends TestCase
{
    use DatabaseTransactions, ExercisesCorrectiveActions {
        ExercisesCorrectiveActions::setUp as protected prepare;
    }

    private Warehouse $site;

    private CriteriaRating $time;

    private CriteriaRating $service;

    protected function setUp(): void
    {
        $this->prepare();
        $this->travelTo(CarbonImmutable::parse('2026-12-21 10:00'));
        foreach (['view_ratings', 'add_ratings', QualityObjective::MANAGE] as $ability) {
            $this->operator->givePermissionTo(Permission::findOrCreate($ability, 'web'));
        }
        $this->site = Warehouse::findOrFail(PortalServiceInvitation::factory()->create(['lab_id' => $this->lab->id])->warehouse_id);
        CriteriaRating::where('type', 'service')->delete();
        $this->time = CriteriaRating::create(['type' => 'service', 'name' => 'Pontualidade']);
        $this->service = CriteriaRating::create(['type' => 'service', 'name' => 'Experiência']);
    }

    private function invitation(): RatingRequest
    {
        return app(IssuePortalRatingInvitation::class)->execute($this->lab->id, $this->operator->id, [
            'recipient_email' => $this->site->email, 'rateable_type' => 'service', 'rateable_id' => 0,
        ]);
    }

    private function responseAt(string $when, int $time, int $service): Rating
    {
        $this->travelTo(CarbonImmutable::parse($when));
        $response = app(SubmitRating::class)->portal($this->invitation()->invitation, $this->site->id, [
            'criteria' => [$this->time->id => $time, $this->service->id => $service], 'review' => 'Confidencial',
        ]);
        $this->travelTo(CarbonImmutable::parse('2026-12-21 10:00'));

        return $response;
    }

    public function test_period_is_by_response_date_and_the_invitation_cohort_is_not_the_response_count(): void
    {
        $this->responseAt('2026-10-01', 4, 4);
        $this->travelTo(CarbonImmutable::parse('2026-10-30'));
        $early = $this->invitation();
        $this->travelTo(CarbonImmutable::parse('2026-11-02'));
        $low = app(SubmitRating::class)->portal($early->invitation, $this->site->id, [
            'criteria' => [$this->time->id => 1, $this->service->id => 5],
        ]);
        $this->responseAt('2026-11-22', 4, 4);
        $this->responseAt('2026-11-30 23:59:59', 3, 5);
        $this->travelTo(CarbonImmutable::parse('2026-11-30'));
        $this->invitation()->update(['status' => 'revoked']);
        $late = $this->invitation();
        app(SubmitRating::class)->internal($this->lab->id, $this->operator->id, 'service', 0, [
            'criteria' => [$this->time->id => 5, $this->service->id => 5],
        ]);
        $this->travelTo(CarbonImmutable::parse('2026-12-02'));
        app(SubmitRating::class)->portal($late->invitation, $this->site->id, [
            'criteria' => [$this->time->id => 5, $this->service->id => 5],
        ]);
        $this->time->update(['name' => 'Outro texto']);
        $filters = ['start_date' => '2026-11-01', 'end_date' => '2026-11-30'];
        $page = $this->get(route('ratings.index', [...$filters, 'tab' => 'trends']))->assertOk()->viewData('page')['props'];
        $figures = $page['satisfaction'];
        $this->assertSame(3, $figures['total']);
        $this->assertSame(3.67, $figures['average']);
        $this->assertSame(66.67, $figures['satisfaction']);
        $this->assertSame(1, $figures['low']);
        $this->assertSame(3, $figures['issued']);
        $this->assertSame(2, $figures['answered']);
        $this->assertSame(66.67, $figures['response_rate']);
        $this->assertSame('2026-10-01', $figures['previous']['from']);
        $this->assertSame('2026-10-31', $figures['previous']['to']);
        $this->assertSame('2026-11-01', $figures['presets'][1]['from']);
        $this->assertSame('2026-11-30', $figures['presets'][1]['to']);
        $this->assertSame(100.0, $figures['previous']['satisfaction']);
        $this->assertSame(1, $figures['previous']['total']);
        $this->assertSame('Pontualidade', $figures['criteria'][0]['name']);
        $this->assertSame(2.67, $figures['criteria'][0]['average']);
        $this->assertSame(4.0, $figures['criteria'][0]['previous']);
        $this->assertSame(3, $figures['trend'][0]['total']);
        $this->assertNull($page['ratings']);
        $this->assertEmpty($page['invitations']);
        $this->assertStringNotContainsString('Confidencial', json_encode($page));
        $this->get(route('ratings.index', $filters))->assertOk()->assertInertia(fn ($p) => $p->where('ratings.total', 3)
            ->where('satisfaction', null)->where('charts', null));
        $this->get(route('ratings.index', [...$filters, 'criterion' => $this->time->id, 'scope' => 'low']))->assertOk()
            ->assertInertia(fn ($p) => $p->has('ratings.data', 1)->where('ratings.data.0.id', $low->id));
        $this->get(route('ratings.index', ['search' => $low->reference()]))->assertOk()
            ->assertInertia(fn ($p) => $p->has('ratings.data', 1)->where('ratings.data.0.id', $low->id));
    }

    public function test_missing_months_are_distinct_from_zero_satisfaction_and_no_other_lab_or_internal_rating_counts(): void
    {
        $this->responseAt('2026-12-03', 3, 3);
        $peer = VAPLab::factory()->create();
        $operator = $this->member(['add_ratings'], $peer);
        $invitation = app(IssuePortalRatingInvitation::class)->execute($peer->id, $operator->id, [
            'recipient_email' => $this->site->email, 'rateable_type' => 'service', 'rateable_id' => 0,
        ]);
        app(SubmitRating::class)->portal($invitation->invitation, $this->site->id, [
            'criteria' => [$this->time->id => 1, $this->service->id => 1], 'review' => 'Other laboratory',
        ]);
        $page = $this->get(route('ratings.index', ['tab' => 'trends']))->assertOk()->viewData('page')['props'];
        $this->assertSame(0.0, $page['satisfaction']['satisfaction']);
        $this->assertSame(0, $page['satisfaction']['low']);
        $this->assertNull($page['satisfaction']['previous']['satisfaction']);
        $this->assertCount(6, $page['satisfaction']['trend']);
        $this->assertNull($page['satisfaction']['trend'][4]['average']);
        $this->assertSame(0, $page['queues']['pending']);
        $this->assertStringNotContainsString('Other laboratory', json_encode($page));
        $this->getJson(route('ratings.index', ['start_date' => '2026-11-01', 'end_date' => '2026-10-31']))->assertJsonValidationErrors('end_date');
    }

    public function test_automatic_targets_share_the_customer_denominator_and_drill_back_to_the_correct_period(): void
    {
        $low = $this->responseAt('2026-11-12', 2, 5);
        $this->responseAt('2026-11-30', 5, 5);
        $this->responseAt('2026-11-21', 3, 3);
        $this->responseAt('2026-11-02', 3, 5);
        $this->get(route('quality-objectives.index', ['indicator' => 'customer_satisfaction']))->assertOk()
            ->assertInertia(fn ($p) => $p->where('startWith', 'customer_satisfaction'));
        foreach (['customer_satisfaction' => 'at_least', 'low_ratings' => 'at_most'] as $source => $direction) {
            $this->postJson(route('quality-objectives.store'), [
                'context_lab_id' => $this->lab->id, 'title' => QualityIndicators::CATALOGUE[$source][0],
                'source' => $source, 'direction' => $direction, 'target' => $direction === 'at_least' ? 85 : 10,
                'unit' => '%', 'frequency' => 'monthly', 'owner_id' => $this->operator->id, 'starts_on' => '2026-11-12',
                'plan' => 'Analisar avaliações e ajustar prazos.',
            ])->assertRedirect();
            $objective = QualityObjective::where('lab_id', $this->lab->id)->where('source', $source)->sole();
            $track = $objective->track(app(QualityIndicators::class));
            $this->assertSame(33.3333, $track[0]['value']);
            $this->assertSame('1 de 3', $track[0]['detail']);
            $this->assertFalse($track[0]['met']);
            $this->assertNull($track[1]['value']);
            $this->get($objective->url())->assertOk()->assertInertia(fn ($p) => $p->where('objective.can_view_ratings', true));
            $this->get(route('ratings.show', $low))->assertOk()->assertInertia(fn ($p) => $p->where('objectives.0.url', $objective->url('2026-11-01')));
        }
        $this->actingAs($this->member(['view_occurrences']))->get($objective->url())->assertOk()
            ->assertInertia(fn ($p) => $p->where('objective.can_view_ratings', false));
    }

    public function test_renamed_criteria_and_follow_up_filters_drill_down_to_the_same_answers_as_the_report(): void
    {
        $first = $this->responseAt('2026-12-01', 1, 4);
        $this->time->update(['name' => 'Prazo de emissão']);
        $second = $this->responseAt('2026-12-20', 2, 5);
        $this->responseAt('2026-12-21', 5, 5);
        $dates = ['start_date' => '2026-12-01', 'end_date' => '2026-12-21', 'type' => 'service'];
        $this->get(route('ratings.index', [...$dates, 'tab' => 'trends']))->assertOk()->assertInertia(fn ($p) => $p
            ->where('satisfaction.low', 2)->where('satisfaction.low_follow_up.pending', 2)
            ->where('satisfaction.low_follow_up.overdue', 1)->where('satisfaction.low_follow_up.closed', 0)
            ->has('satisfaction.criteria', 3));
        foreach (['Pontualidade' => $first, 'Prazo de emissão' => $second] as $label => $row) {
            $this->get(route('ratings.index', [...$dates, 'scope' => 'low', 'criterion' => $this->time->id, 'criterion_label' => $label]))
                ->assertOk()->assertInertia(fn ($p) => $p->has('ratings.data', 1)->where('ratings.data.0.id', $row->id));
        }
        foreach (['low_overdue' => 1, 'low_pending' => 2, 'low_closed' => 0, 'linked' => 0, 'requested' => 0] as $scope => $count) {
            $this->get(route('ratings.index', [...$dates, 'scope' => $scope]))->assertOk()->assertInertia(fn ($p) => $p->has('ratings.data', $count));
        }
    }

    public function test_report_is_a_permission_checked_aggregate_for_the_current_lab_and_period(): void
    {
        $this->responseAt('2026-12-19', 2, 4);
        $period = ['start_date' => '2026-12-01', 'end_date' => '2026-12-21', 'type' => 'service'];
        $url = route('ratings.report', $period);
        $download = $this->get($url)->assertOk()->assertHeader('content-type', 'application/pdf')
            ->assertDownload('satisfacao-2026-12-01-2026-12-21.pdf');
        $this->assertStringStartsWith('%PDF-', $download->getContent());
        $this->assertStringContainsString('no-store', $download->headers->get('Cache-Control'));
        $this->getJson(route('ratings.report', ['start_date' => '2026-12-21', 'end_date' => '2026-12-01']))->assertJsonValidationErrors('end_date');
        $this->get(route('ratings.report', [...$period, 'type' => 'proposal']))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->actingAs($this->member([]))->get($url)->assertForbidden();
        DB::table('lab_user')->where('user_id', $this->operator->id)->where('lab_id', $this->lab->id)->delete();
        $this->actingAs($this->operator)->withSession(['active_lab_id' => $this->lab->id])->get($url)->assertForbidden();
    }
}
