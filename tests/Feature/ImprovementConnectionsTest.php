<?php

namespace Tests\Feature;

use App\Actions\IssuePortalRatingInvitation;
use App\Actions\SubmitRating;
use App\Models\AuditCheck;
use App\Models\Complaint;
use App\Models\CriteriaRating;
use App\Models\PortalServiceInvitation;
use App\Models\QualityImprovement;
use App\Models\QualityObjective;
use App\Models\QualityObjectiveMeasurement;
use App\Models\QualityRisk;
use App\Models\Rating;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ImprovementSources;
use App\Support\QualityAgenda;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Spatie\Permission\Models\Permission;
use Tests\Concerns\ExercisesImprovements;
use Tests\TestCase;

final class ImprovementConnectionsTest extends TestCase
{
    use ExercisesImprovements;

    private Warehouse $site;

    private function feedback(int $score = 2): Rating
    {
        foreach (['view_ratings', 'add_ratings'] as $ability) {
            $this->operator->givePermissionTo(Permission::findOrCreate($ability, 'web'));
        }
        $this->site = Warehouse::findOrFail(PortalServiceInvitation::factory()->create(['lab_id' => $this->lab->id])->warehouse_id);
        CriteriaRating::where('type', 'service')->delete();
        $time = CriteriaRating::create(['type' => 'service', 'name' => 'Pontualidade']);
        $invite = app(IssuePortalRatingInvitation::class)->execute($this->lab->id, $this->operator->id, [
            'recipient_email' => $this->site->email, 'rateable_type' => 'service', 'rateable_id' => 0,
        ]);

        return app(SubmitRating::class)->portal($invite->invitation, $this->site->id, [
            'criteria' => [$time->id => $score], 'review' => 'Confirmem a data de entrega, por favor.',
        ]);
    }

    private function finding(): AuditCheck
    {
        return AuditCheck::factory()->create([
            'lab_id' => $this->lab->id, 'verdict' => 'opportunity', 'answered_by_id' => $this->operator->id,
            'answered_at' => now(), 'evidence' => 'Automatizar a confirmação de entrega.',
        ]);
    }

    private function objective(): QualityObjective
    {
        $objective = QualityObjective::factory()->create([
            'lab_id' => $this->lab->id, 'owner_id' => $this->operator->id, 'starts_on' => '2026-09-01', 'title' => 'Entregas confirmadas',
        ]);
        $this->reading($objective, '2026-09-01', 76);

        return $objective;
    }

    private function reading(QualityObjective $objective, string $start, int $value): QualityObjectiveMeasurement
    {
        return QualityObjectiveMeasurement::factory()->create([
            'lab_id' => $this->lab->id, 'objective_id' => $objective->id, 'period_start' => $start, 'value' => $value,
        ]);
    }

    /** @param array<string,mixed> $values
     * @return array<string,mixed>
     */
    private function index(array $values = [], ?User $actor = null): array
    {
        return $this->asMember($actor)->get(route('improvements.index', $values))->assertOk()->viewData('page')['props'];
    }

    /** @return array<string,mixed> */
    private function source(string $type, int $key, ?string $period = null): array
    {
        $values = array_filter(['source_type' => $type, 'source_id' => $key, 'period_start' => $period]);
        $row = $this->index($values)['source'];
        $this->assertSame($key, $row['id']);
        $this->assertSame($period, $row['period_start']);

        return [...$values, 'source_stamp' => $row['stamp']];
    }

    /** @return array<string,mixed> */
    private function useObjective(): array
    {
        return [
            ...Arr::except($this->plan(), ['baseline', 'direction', 'target', 'indicator', 'unit']),
            'measure' => 'objective', 'metric_link_id' => $this->details()['links'][0]['link_id'], 'verify_on' => '2026-12-01',
        ];
    }

    public function test_source_lookups_check_permissions_without_loading_other_measurements_or_the_register(): void
    {
        $rating = $this->feedback();
        $objective = $this->objective();
        $this->start($this->source('quality_objective', $objective->id, '2026-09-01'));

        $loaded = [];
        QualityImprovement::retrieved(function (QualityImprovement $item) use (&$loaded): void {
            $loaded[] = $item->reference();
        });
        QualityObjective::retrieved(function (QualityObjective $objective) use (&$loaded): void {
            $loaded[] = $objective->reference();
        });

        $lookup = ['lookup' => 'rating', 'term' => $rating->reference()];
        $headers = ['X-Inertia' => 'true', 'X-Inertia-Version' => Inertia::getVersion(), 'X-Inertia-Partial-Data' => 'sourceChoices'];
        $index = route('improvements.index', $lookup);
        $this->asMember(null)->get($index, [...$headers, 'X-Inertia-Partial-Component' => 'QMS/Improvements'])
            ->assertOk()->assertJsonCount(1, 'props.sourceChoices')->assertJsonPath('props.sourceChoices.0.id', $rating->id)
            ->assertJsonMissingPath('props.improvements')->assertJsonMissingPath('props.counts');
        $this->assertSame([], $loaded);

        $this->asMember(null)->get(route('improvements.show', [$this->item, ...$lookup]), [...$headers, 'X-Inertia-Partial-Component' => 'QMS/Improvement'])
            ->assertOk()->assertJsonPath('props.sourceChoices.0.id', $rating->id)
            ->assertJsonMissingPath('props.improvement')->assertJsonMissingPath('props.people');
        $this->assertSame([$this->item->reference()], $loaded);
        $this->asMember($this->owner)->get($index, [...$headers, 'X-Inertia-Partial-Component' => 'QMS/Improvements'])->assertForbidden();
    }

    public function test_the_inbox_and_proposal_combine_a_customer_response_a_finding_and_the_exact_objective_period(): void
    {
        $rating = $this->feedback();
        $finding = $this->finding();
        $objective = $this->objective();
        $risk = QualityRisk::factory()->create(['lab_id' => $this->lab->id]);
        $opportunity = QualityRisk::factory()->create(['lab_id' => $this->lab->id, 'kind' => 'opportunity']);
        $inbox = ['queue' => 'suggestions'];
        $ideas = collect($this->index($inbox)['suggestions']);
        $this->assertEqualsCanonicalizing(['rating', 'audit_check', 'quality_objective', 'risk'], $ideas->pluck('type')->all());
        $this->assertSame($opportunity->id, $ideas->firstWhere('type', 'risk')['id']);
        $this->assertStringContainsString('Pontualidade 2/5', $ideas->firstWhere('type', 'rating')['detail']);
        $this->assertStringNotContainsString('Confirmem a data', $ideas->toJson());
        foreach (['SAT-', substr($rating->reference(), 0, -1), $rating->reference(), 'Pontualidade'] as $term) {
            $matches = app(ImprovementSources::class)->search($this->operator, $this->lab->id, 'rating', $term);
            $this->assertSame([$rating->id], array_column($matches, 'id'));
            $this->assertStringNotContainsString('Confirmem a data', json_encode($matches));
        }
        $this->assertSame([], app(ImprovementSources::class)->search($this->operator, $this->lab->id, 'rating', 'ABC123'));
        $this->assertSame([$opportunity->id], array_column(app(ImprovementSources::class)->search($this->operator, $this->lab->id, 'risk', 'OP-'), 'id'));
        $this->assertSame($objective->id, app(ImprovementSources::class)->search($this->operator, $this->lab->id, 'quality_objective', 'OQ-')[0]['id']);
        $this->assertNotContains('rating', array_column($this->index($inbox, $this->owner)['suggestions'], 'type'));
        $this->asMember(null)->get(route('improvements.index', ['source_type' => 'risk', 'source_id' => $risk]))->assertNotFound();
        $source = $this->source('rating', $rating->id);
        $this->propose($source, $this->owner)->assertForbidden();
        $this->propose([...$source, 'source_stamp' => str_repeat('0', 64)])->assertJsonValidationErrors('source_stamp');
        $this->start($source);
        $this->propose($source)->assertJsonValidationErrors('source_stamp');
        $this->assertSame($this->item->id, $this->index($source)['related'][0]['id']);
        $audit = $this->source('audit_check', $finding->id);
        $this->assertSame($this->item->id, $this->index($audit)['attachable'][0]['id']);
        $this->work('link', $audit)->assertRedirect();
        $this->work('link', $audit)->assertJsonValidationErrors('source_stamp');
        $this->work('link', $this->source('quality_objective', $objective->id, '2026-09-01'))->assertRedirect();
        $this->assertSame(['rating', 'audit_check', 'quality_objective'], $this->details()['types']);
        $this->assertSame(['risk'], array_column($this->index($inbox)['suggestions'], 'type'));
        $this->assertSame(1, $this->index(['origin' => 'audit_check'])['improvements']['total']);
        $this->assertSame(0, $this->index([], $this->owner)['counts']['all']);
        $this->work('plan', $this->plan())->assertJsonValidationErrors('owner_id');
        $this->asMember($this->owner)->get($this->item->url())->assertNotFound();
        $this->get(route('improvements.report', $this->item))->assertNotFound();
        $this->work('unlink', ['link_id' => $this->details()['links'][0]['link_id'], 'note' => 'Avaliação associada por engano.'])->assertRedirect();
        $this->assertCount(2, $this->details()['links']);
        $this->asMember($this->owner)->get($this->item->url())->assertNotFound();
        $this->assertSame(1, QualityImprovement::where('lab_id', $this->lab->id)->count());
    }

    public function test_only_a_complete_and_current_period_after_execution_can_confirm_the_gain_and_corrections_trigger_a_new_review(): void
    {
        $objective = $this->objective();
        $this->start($this->source('quality_objective', $objective->id, '2026-09-01'));
        $plan = $this->useObjective();
        $this->work('plan', [...$plan, 'verify_on' => '2026-11-30'])->assertJsonValidationErrors('verify_on');
        $this->work('plan', [...$plan, 'target' => 79])->assertJsonValidationErrors('target');
        $this->work('plan', $plan)->assertRedirect();
        $this->completeAll();
        $row = $this->details();
        $this->assertEquals([76, 95, '%', '2026-12-01'], [$row['baseline'], $row['target'], $row['unit'], $row['read_on']]);
        $this->travelTo(Carbon::parse('2026-12-01 10:00'));
        $this->reading($objective, '2026-10-01', 100);
        $november = $this->reading($objective, '2026-11-01', 96);
        $this->reading($objective, '2026-12-01', 99);
        $options = $this->details()['confirmations'];
        $this->assertSame(['2026-11-01'], array_column($options, 'period_start'));
        $data = [...$this->checkFields(), 'confirmation_start' => '2026-11-01', 'confirmation_revision' => $options[0]['proof']];
        $this->work('verify', [...$data, 'result' => 100], $this->reviewer)->assertJsonValidationErrors('confirmation_start');
        $this->work('verify', [...$data, 'confirmation_start' => '2026-10-01'], $this->reviewer)->assertJsonValidationErrors('confirmation_start');
        $this->work('verify', $data, $this->reviewer)->assertRedirect();
        $verified = $this->details();
        $this->assertSame('effective', $verified['stage']);
        $this->assertSame(1, $verified['links'][0]['baseline_cycle']);
        $this->assertSame(1, $verified['links'][1]['confirmation_cycle']);
        $this->assertSame('2026-11-01', $verified['links'][1]['period_start']);
        $this->assertSame(1, $this->index(['q' => $verified['links'][1]['reference']])['improvements']['total']);
        $this->assertSame($this->item->url(), $this->index($this->source('quality_objective', $objective->id, '2026-11-01'))['related'][0]['url']);
        $november->forceFill(['value' => 86])->save();
        $row = $this->details();
        $this->assertSame('recheck', $row['stage']);
        $this->assertEquals(96, $row['result']);
        $this->assertEquals(86, $row['confirmation']['metric']['value']);
        $this->assertSame(0, $this->index()['results']['effective']);
        $this->work('verify', $data, $this->reviewer)->assertJsonValidationErrors('evidence_stamp');
        $data['evidence_stamp'] = $row['evidence_stamp'];
        $this->work('verify', $data, $this->reviewer)->assertJsonValidationErrors('confirmation_start');
        $new = [...$data, 'confirmation_revision' => $row['confirmation']['proof']];
        $this->work('verify', $new, $this->reviewer)->assertJsonValidationErrors('outcome');
        $this->work('verify', [...$new, 'outcome' => 'ineffective'], $this->reviewer)->assertRedirect();
        $this->assertSame('rework', $this->details()['stage']);
        $this->assertCount(2, $this->details()['links']);
        $this->work('unlink', ['link_id' => $row['links'][1]['link_id'], 'note' => 'Tentativa de retirada.'])->assertJsonValidationErrors('link_id');
        $this->work('plan', [...$this->useObjective(), 'metric_link_id' => $row['links'][1]['link_id'], 'verify_on' => '2027-02-01'])->assertRedirect();
        $this->assertSame(86.0, $this->item->refresh()->baseline);
        $this->assertSame(2, $this->item->cycle);
    }

    public function test_a_change_in_the_initial_reading_invalidates_open_plans_and_a_new_cycle_needs_a_current_measurement(): void
    {
        $objective = $this->objective();
        $this->start($this->source('quality_objective', $objective->id, '2026-09-01'));
        $plan = $this->useObjective();
        $reading = $objective->measurements()->firstOrFail();
        $reading->forceFill(['value' => 80])->save();
        $this->work('plan', $plan)->assertJsonValidationErrors('evidence_stamp');
        $this->work('plan', $this->useObjective())->assertRedirect();
        $reading->forceFill(['value' => 97])->save();
        $this->assertTrue($this->details()['baseline_changed']);
        $this->work('revise', ['note' => 'A leitura de referência foi corrigida.'])->assertRedirect();
        $this->work('plan', $this->useObjective())->assertJsonValidationErrors('metric_link_id');
        $this->assertSame('2027-01-01', ImprovementSources::firstReading('quarterly', '2026-09-30'));
        $this->assertSame('2028-01-01', ImprovementSources::firstReading('yearly', '2026-01-01'));
    }

    public function test_a_customer_request_after_a_positive_response_invalidates_a_required_condition_without_publishing_internal_notes(): void
    {
        $rating = $this->feedback(5);
        $this->owner->givePermissionTo('view_ratings');
        $this->reviewer->givePermissionTo('view_ratings');
        $this->start($this->source('rating', $rating->id));
        $this->work('plan', [...$this->plan(), 'required_links' => [$this->details()['links'][0]['link_id']]])->assertRedirect();
        $this->completeAll();
        $this->travel(8)->days();
        $this->work('verify', [...$this->checkFields(), 'result' => 9], $this->reviewer)->assertRedirect();
        $this->assertSame('effective', $this->details()['stage']);
        inertia()->flushShared();
        $this->actingAs($this->site, 'portal')->postJson(route('portal.ratings.respond', $rating), [
            'operation' => 'request', 'revision' => $rating->refresh()->revision(true), 'body' => 'Podem esclarecer o prazo?',
        ])->assertRedirect();
        $this->get(route('portal.ratings.show', $rating))->assertOk()->assertDontSee($this->item->reference())->assertDontSee('Confirmado no registo');
        $row = $this->details();
        $this->assertSame('recheck', $row['stage']);
        $this->assertTrue($row['blocked']);
        $this->work('verify', [...$this->checkFields(), 'result' => 9], $this->reviewer)->assertJsonValidationErrors('outcome');
        $this->assertSame('open', $rating->refresh()->follow_up_status);
    }

    public function test_source_pages_and_the_team_agenda_link_back_to_the_same_visible_record_and_keep_original_follow_ups_open(): void
    {
        $finding = $this->finding();
        $objective = $this->objective();
        $rating = $this->feedback();
        $opportunity = QualityRisk::factory()->create(['lab_id' => $this->lab->id, 'kind' => 'opportunity']);
        $complaint = Complaint::query()->create([
            'lab_id' => $this->lab->id, 'reference' => fake()->unique()->bothify('CMP-TEST-########'), 'title' => 'Correio atrasado',
            'description' => 'O certificado chegou tarde.', 'status' => 'open', 'severity' => 'medium',
            'confidentiality_level' => 'internal', 'reported_by_name' => 'Cliente', 'received_at' => now()->subHours(3),
        ]);
        $source = $this->source('audit_check', $finding->id);
        $matches = app(ImprovementSources::class)->search($this->operator, $this->lab->id, 'audit_check', $finding->reference());
        $this->assertSame($source['source_stamp'], $matches[0]['stamp']);
        $this->start($source);
        $this->work('link', $this->source('quality_objective', $objective->id, '2026-09-01'))->assertRedirect();
        $this->work('link', $this->source('risk', $opportunity->id))->assertRedirect();
        $this->work('link', $this->source('complaint', $complaint->id))->assertRedirect();
        $this->work('link', $this->source('rating', $rating->id))->assertRedirect();
        foreach ($this->details()['links'] as $link) {
            $page = $this->asMember(null)->get($link['url'])->assertOk()->viewData('page')['props'];
            $related = $page['linkedImprovements'][0];
            $this->assertSame($this->item->url(), $related['url']);
            $this->assertSame($link['id'], $related['source_id']);
            $this->assertSame($link['period_start'], $related['period_start']);
            if ($link['type'] === 'audit_check') {
                $this->assertTrue($page['checks'][0]['protected']);
            }
        }
        $this->asMember($this->owner)->get($finding->findingUrl())->assertOk()->assertInertia(fn ($p) => $p->has('linkedImprovements', 0));
        $workspace = app(QualityAgenda::class)->workspace($this->operator, $this->lab->id);
        $this->assertSame(1, $workspace['counts']['improvements']);
        $this->assertSame($this->item->url(), collect($workspace['agenda'])->firstWhere('tool', 'improvements')['url']);
        $this->assertSame(0, app(QualityAgenda::class)->workspace($this->owner, $this->lab->id)['counts']['improvements']);
        $this->assertSame('open', $complaint->refresh()->status);
        $this->assertSame('open', $rating->refresh()->follow_up_status);
        $this->assertSame('opportunity', $finding->refresh()->verdict);
        $this->assertSame('open', $opportunity->refresh()->status);
    }

    public function test_required_audit_follow_up_cannot_be_bypassed_by_a_good_measurement_and_unlinked_work_does_not_count(): void
    {
        $finding = $this->finding();
        $this->start($this->source('audit_check', $finding->id));
        $plan = $this->plan();
        $link = $this->details()['links'][0]['link_id'];
        $this->work('plan', [...$plan, 'required_links' => [$link + 1]])->assertJsonValidationErrors('required_links');
        $this->work('plan', [...$plan, 'required_links' => [$link]])->assertRedirect();
        $this->work('unlink', ['link_id' => $link, 'note' => 'Remover'])->assertJsonValidationErrors('operation');
        $this->completeAll();
        $this->travel(8)->days();
        $this->assertSame(1, $this->index(['queue' => 'blocked'])['improvements']['total']);
        $review = [...$this->checkFields(), 'result' => 8];
        $this->work('verify', $review, $this->reviewer)->assertJsonValidationErrors('outcome');
        $this->work('verify', [...$review, 'outcome' => 'ineffective'], $this->reviewer)->assertRedirect();
        $this->assertSame('rework', $this->details()['stage']);
        $decision = $this->details()['events'][0];
        $this->assertTrue($decision['target_met']);
        $this->assertSame($finding->reference(), $decision['conditions'][0]['reference']);
        $this->assertFalse($decision['conditions'][0]['ready']);
        $this->assertFalse($this->details()['blocked']);
    }

    public function test_a_satisfaction_objective_can_measure_implementation_directly_from_real_portal_ratings_without_manual_readings(): void
    {
        $this->travelTo(Carbon::parse('2026-09-10 10:00'));
        $this->feedback(2);
        $objective = QualityObjective::factory()->create([
            'lab_id' => $this->lab->id, 'owner_id' => $this->operator->id, 'starts_on' => '2026-09-01',
            'source' => 'customer_satisfaction', 'target' => 80, 'title' => 'Satisfação dos clientes',
        ]);
        $this->travelTo(Carbon::parse('2026-10-04 10:00'));
        $this->start($this->source('quality_objective', $objective->id, '2026-09-01'));
        $this->work('plan', $this->useObjective())->assertRedirect();
        $this->assertSame(0.0, $this->item->refresh()->baseline);
        $this->completeAll();
        $this->travelTo(Carbon::parse('2026-11-07 10:00'));
        $this->feedback(5);
        $this->assertSame([], $this->details()['confirmations']);
        $this->travelTo(Carbon::parse('2026-12-01 10:00'));
        $option = $this->details()['confirmations'][0];
        $this->assertSame('1 de 1', $option['metric']['detail']);
        $this->work('verify', [
            ...$this->checkFields(), 'confirmation_start' => '2026-11-01', 'confirmation_revision' => $option['proof'],
        ], $this->reviewer)->assertRedirect();
        $this->assertSame('effective', $this->details()['stage']);
        $this->assertSame(100.0, $this->item->refresh()->result);
        $this->assertSame('1 de 1', $this->details()['events'][0]['reading_detail']);
        $this->assertSame(0, $objective->measurements()->count());
    }

    public function test_an_objective_with_no_possible_following_period_is_reference_material_only(): void
    {
        $objective = $this->objective();
        $objective->forceFill(['ends_on' => '2026-11-20'])->save();
        $this->start($this->source('quality_objective', $objective->id, '2026-09-01'));
        $this->assertFalse($this->details()['links'][0]['can_measure']);
        $this->work('plan', $this->useObjective())->assertJsonValidationErrors('metric_link_id');
        $this->work('plan', $this->plan())->assertRedirect();
        $this->assertNull($this->item->refresh()->objective_id);
        $this->assertSame($objective->id, $this->details()['links'][0]['id']);
    }

    public function test_calendar_windows_survive_rescheduling_and_an_earlier_coordinator_cannot_verify_their_own_cycle(): void
    {
        $objective = $this->objective();
        $this->start($this->source('quality_objective', $objective->id, '2026-09-01'));
        $plan = $this->useObjective();
        $this->work('plan', [...$plan, 'actions' => [$plan['actions'][1]]])->assertRedirect();
        $step = $this->item->actions()->firstOrFail();
        $change = [
            'owner_id' => $this->operator->id, 'reviewer_id' => $this->reviewer->id, 'verify_on' => '2026-11-25', 'note' => 'Alteração de datas.',
        ];
        $this->work('reschedule', $change)->assertJsonValidationErrors('verify_on');
        $move = ['owner_id' => $this->operator->id, 'action_id' => $step->id, 'due_on' => '2026-11-02', 'note' => 'Adiamento acordado.'];
        $this->work('reassign', $move)->assertJsonValidationErrors('due_on');
        $change['verify_on'] = '2027-01-01';
        $this->work('reschedule', [...$change, 'reviewer_id' => $this->owner->id])->assertJsonValidationErrors('reviewer_id');
        $this->work('reschedule', $change)->assertRedirect();
        $this->work('reassign', $move)->assertRedirect();
        $this->assertEqualsCanonicalizing([$this->owner->id, $this->operator->id], $this->details()['coordinators']);
        $this->completeAll();
        $this->work('reschedule', [...$change, 'reviewer_id' => $this->owner->id])->assertJsonValidationErrors('reviewer_id');
        $this->assertSame($this->reviewer->id, $this->item->refresh()->reviewer_id);
    }
}
