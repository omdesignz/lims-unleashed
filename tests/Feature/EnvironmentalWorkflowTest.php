<?php

namespace Tests\Feature;

use App\Models\EnvironmentalCondition;
use App\Models\EnvironmentalDeviation;
use App\Models\EnvironmentalPlan;
use App\Models\EquipmentControl;
use App\Models\ISOActivityLog;
use App\Models\ManagementReview;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\VAPLab;
use App\Support\EquipmentStatus;
use App\Support\ManagementReviewInputs;
use App\Support\QualityAgenda;
use App\Support\QualityIndicators;
use App\Support\Reports\QualityControlReport;
use App\Support\Reports\ReportPeriod;
use App\Support\Reports\ReportScope;
use App\Support\Reports\ReportSheet;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class EnvironmentalWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    private VAPLab $lab;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-10 09:00:15'));
        $this->lab = VAPLab::factory()->create();
        $this->actor = $this->person();
        $this->actingAs($this->actor)->withSession(['active_lab_id' => $this->lab->id]);
    }

    private function person(bool $admin = true): User
    {
        $user = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        if ($admin) {
            $user->assignRole(Role::findOrCreate('admin', 'web'));
        }
        DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $user->id]);

        return $user;
    }

    /** @param array<string,mixed> $values */
    private function plan(array $values = [], ?EnvironmentalPlan $plan = null): TestResponse
    {
        $fields = $values + ['area' => 'Sala A', 'location' => 'Mesa 1', 'operation' => 'configure',
            'owner_id' => $this->actor->id, 'interval_minutes' => 60, 'temperature_max_c' => '24,50',
            'context_lab_id' => $this->lab->id];

        return $plan ? $this->putJson(route('environmental-conditions.plans.update', $plan), $fields + [
            'reason' => 'Revisão do plano', 'revision' => $plan->revision(),
        ]) : $this->postJson(route('environmental-conditions.plans.store'), $fields);
    }

    /** @param array<string,mixed> $values */
    private function measure(?EnvironmentalPlan $plan, array $values = []): TestResponse
    {
        $point = $plan ? ['plan_id' => $plan->id, 'plan_revision' => $plan->revision()] : ['area' => 'Sala A', 'location' => 'Mesa 1'];

        return $this->postJson(route('environmental-conditions.store'), $values + $point + [
            'context_lab_id' => $this->lab->id, 'recorded_at' => now()->toDateTimeString(), 'temperature_c' => '24,5',
        ]);
    }

    private function point(): EnvironmentalPlan
    {
        return EnvironmentalPlan::where('lab_id', $this->lab->id)->sole();
    }

    private function lastReading(): EnvironmentalCondition
    {
        return EnvironmentalCondition::where('lab_id', $this->lab->id)->latest('id')->firstOrFail();
    }

    public function test_a_versioned_plan_controls_all_four_channels_and_preserves_the_original_limits(): void
    {
        $this->plan(['co2_max_ppm' => '500', 'pressure_min_kpa' => '90,5', 'humidity_min_percent' => 0])->assertRedirect();
        $point = $this->point();
        $this->assertSame(1, $point->version);
        $this->assertSame('0.00', $point->limits['humidity_min_percent']);
        $this->assertSame('90.50', $point->limits['pressure_min_kpa']);
        $values = ['humidity_percent' => '0,00', 'pressure_kpa' => '90.50', 'co2_ppm' => 500];
        $this->measure($point, $values)->assertRedirect();
        $good = $this->lastReading();
        $this->assertSame('within_limits', $good->status);
        $this->assertSame('Mesa 1', $good->location);
        $this->assertSame($point->id, $good->plan_id);
        $this->measure($point, ['pressure_kpa' => 90.49, 'status' => 'within_limits'] + $values)->assertRedirect();
        $bad = $this->lastReading();
        $this->assertSame('critical', $bad->status);
        $this->travel(2)->minutes();
        $this->plan(['pressure_min_kpa' => 80], $point)->assertRedirect();
        $current = $this->point();
        $this->assertSame(2, $current->version);
        $this->assertSame(2, $current->history()->withoutGlobalScopes()->count());
        $this->assertSame('90.50', $bad->refresh()->pressure_min_kpa);
        $this->assertSame(1, $bad->plan_version);
        $this->measure($point, $values)->assertJsonValidationErrors('plan_id');
        $this->measure($current, ['pressure_kpa' => 90.49])->assertRedirect();
        $this->assertSame('within_limits', $this->lastReading()->status);
        $this->assertContains(EnvironmentalPlan::LOG, ISOActivityLog::RETAINED_LOGS);
        $this->assertSame('critical', $bad->refresh()->status);
    }

    public function test_a_point_cannot_be_duplicated_bypassed_backdated_or_edited_from_a_stale_page(): void
    {
        $this->plan()->assertRedirect();
        $point = $this->point();
        $this->plan(['area' => 'sala   a', 'location' => 'MESA 1'])->assertJsonValidationErrors('location');
        $this->measure(null, ['area' => '  SALA A ', 'location' => 'Mesa   1'])->assertJsonValidationErrors('plan_id');
        $this->measure($point, ['humidity_percent' => 20, 'temperature_c' => null])->assertJsonValidationErrors('temperature_c');
        $this->measure($point, ['recorded_at' => now()->subMinute()->toDateTimeString()])->assertJsonValidationErrors('recorded_at');
        $this->measure($point, ['temperature_max_c' => 99])->assertJsonValidationErrors('plan_id');
        $this->measure($point, ['area' => 'Outra'])->assertJsonValidationErrors('plan_id');
        $this->plan(['area' => 'Outra'], $point)->assertJsonValidationErrors('area');
        $this->plan(['operation' => 'pause'], $point)->assertRedirect();
        $this->plan(['operation' => 'resume'], $point)->assertJsonValidationErrors('revision');
        $this->measure($this->point())->assertJsonValidationErrors('plan_id');
        $this->assertDatabaseMissing('environmental_conditions', ['lab_id' => $this->lab->id]);
        $this->plan(['operation' => 'resume'], $this->point())->assertRedirect();
        $this->measure($this->point())->assertRedirect();
        $this->assertSame(3, $this->lastReading()->plan_version);
        $this->plan(['location' => 'Mesa 2'])->assertRedirect();
        $this->assertSame(2, EnvironmentalPlan::where('lab_id', $this->lab->id)->count());
    }

    public function test_plan_validates_ranges_precision_membership_and_authority_and_rolls_back_without_evidence(): void
    {
        $this->plan(['temperature_max_c' => null])->assertJsonValidationErrors('limits');
        $this->plan(['interval_minutes' => 0, 'temperature_min_c' => 25, 'humidity_max_percent' => 101,
            'pressure_max_kpa' => -1, 'co2_min_ppm' => '15,501'])->assertJsonValidationErrors([
                'temperature_max_c', 'interval_minutes', 'humidity_max_percent', 'pressure_max_kpa', 'co2_min_ppm',
            ]);
        $this->plan(['owner_id' => User::factory()->create()->id])->assertJsonValidationErrors('owner_id');
        $this->plan(['context_lab_id' => -1])->assertJsonValidationErrors('context_lab_id');
        $this->measure(EnvironmentalPlan::factory()->create())->assertNotFound();
        activity()->disableLogging();
        $this->plan()->assertJsonValidationErrors('history');
        activity()->enableLogging();
        $reader = $this->person(false);
        $reader->givePermissionTo(Permission::findOrCreate('view_temperatures', 'web'));
        $this->actingAs($reader);
        $this->plan()->assertForbidden();
        $this->measure(null)->assertForbidden();
        $this->actingAs($this->actor)->withSession(['impersonate' => $reader->id]);
        $this->plan()->assertForbidden();
        $this->assertDatabaseMissing('environmental_plans', ['lab_id' => $this->lab->id]);
    }

    public function test_an_instrument_is_scoped_checked_again_at_capture_and_snapshotted(): void
    {
        $control = EquipmentControl::factory()->inService()->create(['lab_id' => $this->lab->id]);
        $foreign = EquipmentControl::factory()->inService()->create();
        $item = $control->item;
        $instrument = ['equipment_id' => $item->id, 'equipment_revision' => EquipmentStatus::revision($item, $control->fresh())];
        $this->plan(['equipment_id' => $foreign->inventory_item_id] + $instrument)->assertJsonValidationErrors('equipment_id');
        $this->plan($instrument)->assertRedirect();
        $point = $this->point();
        $this->measure($point)->assertJsonValidationErrors('equipment_id');
        $this->measure($point, ['equipment_revision' => str_repeat('a', 64)] + $instrument)->assertJsonValidationErrors('equipment_id');
        $this->measure($point, $instrument)->assertRedirect();
        $reading = $this->lastReading();
        $this->assertSame($item->id, $reading->equipment_id);
        $this->assertSame('available', $reading->equipment_snapshot['control']['state']);
        $control->update(['state' => 'held']);
        $this->measure($point, $instrument)->assertJsonValidationErrors('equipment_id');
        $this->measure(null, ['location' => 'Mesa 2'] + $instrument)->assertJsonValidationErrors('equipment_id');
        $this->assertSame('available', $reading->refresh()->equipment_snapshot['control']['state']);
        $this->assertSame(1, $point->readings()->count());
    }

    public function test_manual_pressure_and_co2_use_inclusive_bounds_and_missing_bounds_never_pass(): void
    {
        $this->measure(null, ['temperature_c' => null, 'co2_ppm' => 30, 'co2_min_ppm' => 30, 'pressure_kpa' => 0, 'pressure_max_kpa' => 0])->assertRedirect();
        $this->assertSame('within_limits', $this->lastReading()->status);
        $this->measure(null, ['temperature_max_c' => 30, 'co2_ppm' => 30])->assertRedirect();
        $this->assertSame('pending', $this->lastReading()->status);
        $this->measure(null, ['co2_ppm' => 30, 'co2_max_ppm' => '29,99'])->assertRedirect();
        $this->assertSame('critical', $this->lastReading()->status);
        $this->measure(null, ['co2_max_ppm' => 30, 'pressure_min_kpa' => 0])->assertJsonValidationErrors(['co2_ppm', 'pressure_kpa']);
    }

    private function excursion(): EnvironmentalCondition
    {
        $this->measure(null, ['temperature_c' => '26,7', 'temperature_max_c' => 25])->assertRedirect();

        return $this->lastReading();
    }

    /** @param array<string,mixed> $values */
    private function work(EnvironmentalCondition $reading, string $step, array $values = []): TestResponse
    {
        $defaults = match ($step) {
            'contain' => [
                'owner_id' => $this->actor->id, 'due_on' => today()->addDays(2)->toDateString(),
                'containment' => 'Utilização suspensa.', 'impact' => 'Trabalho do turno revisto.',
                'affected_from' => $reading->recorded_at->copy()->subHour()->toDateTimeString(),
            ],
            'investigate' => [
                'cause' => 'Falha do regulador', 'correction' => 'Regulador reparado', 'corrected_at' => now()->toDateTimeString(),
                'disposition' => 'local', 'rationale' => 'Não havia trabalho em curso.',
            ],
            default => [],
        };

        return $this->postJson(route('environmental-conditions.deviations.work', $reading), $values + $defaults + [
            'operation' => $step, 'revision' => $reading->fresh()->workRevision(), 'context_lab_id' => $this->lab->id,
        ]);
    }

    /** @return array<string,mixed> */
    private function proof(EnvironmentalCondition $reading): array
    {
        return ['recovery_id' => $reading->id, 'recovery_revision' => $reading->revision(), 'verification' => 'Confirmado no mesmo ponto.'];
    }

    private function recover(): EnvironmentalCondition
    {
        $this->travel(5)->minutes();
        $this->measure(null, ['temperature_max_c' => 25])->assertRedirect();

        return $this->lastReading();
    }

    public function test_a_later_good_reading_does_not_close_the_deviation_and_evidence_survives_reopening(): void
    {
        $reading = $this->excursion();
        $show = route('environmental-conditions.deviations.show', $reading);
        $this->get($show)->assertOk()->assertInertia(fn (Assert $p) => $p->where('deviation.state', 'open')
            ->where('deviation.revision', $reading->workRevision())->where('can.manage', true));
        $this->work($reading, 'investigate')->assertJsonValidationErrors('operation');
        $this->work($reading, 'contain', ['affected_from' => now()->addMinute()->toDateTimeString()])->assertJsonValidationErrors('affected_from');
        $this->work($reading, 'contain')->assertRedirect($show);
        $this->work($reading, 'contain', ['revision' => $reading->workRevision()])->assertJsonValidationErrors('revision');
        $this->work($reading, 'assign', ['owner_id' => $this->person()->id, 'due_on' => today()->addDay()->toDateString(), 'reason' => 'Mudança de turno.'])->assertRedirect();
        $this->work($reading, 'investigate', ['corrected_at' => now()->subHour()->toDateTimeString()])->assertJsonValidationErrors('corrected_at');
        $this->work($reading, 'investigate')->assertRedirect();
        $good = $this->recover();
        $this->get(route('environmental-conditions.index', ['status' => 'unresolved']))->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('deviations.total', 1)->where('deviations.rows.0.id', $reading->id)->where('conditions.total', 1)
            ->where('conditions.data.0.protected', true)->where('conditions.data.0.follow_up', 'verification'));
        $this->get($show)->assertOk()->assertInertia(fn (Assert $p) => $p->where('recovery.id', $good->id)->where('recoveryIssue', null));
        $this->work($reading, 'verify', $this->proof($good))->assertRedirect($show);
        $deviation = $reading->fresh()->deviation;
        $this->assertSame('verified', $deviation->state);
        $this->assertSame($this->actor->id, $deviation->verified_by_id);
        $this->assertSame($good->id, $deviation->recovery_id);
        $this->assertSame(4, $deviation->history()->withoutGlobalScopes()->count());
        $this->get(route('environmental-conditions.index', ['status' => 'verified']))->assertInertia(fn (Assert $p) => $p
            ->where('deviations.total', 0)->where('stats.critical', 1)->where('conditions.total', 1));
        $this->work($reading, 'reopen', ['reason' => 'Confirmar nova instabilidade.'])->assertRedirect();
        $this->assertSame('investigating', $deviation->refresh()->state);
        $this->assertNull($deviation->verified_at);
        $this->assertSame($good->id, $deviation->events[3]['details']['recovery_id']);
        $this->get(route('environmental-conditions.index', ['reading' => $good->id]))
            ->assertInertia(fn (Assert $p) => $p->where('conditions.data.0.protected', true));
        $this->work($reading, 'investigate', ['corrected_at' => $reading->recorded_at->toDateTimeString()])
            ->assertJsonValidationErrors('corrected_at');
        $this->work($reading, 'investigate')->assertRedirect();
        $this->work($reading, 'verify', $this->proof($good))->assertJsonValidationErrors('recovery_id');
        $this->work($reading, 'verify', $this->proof($this->recover()))->assertRedirect();
        foreach ([$reading, $good] as $protected) {
            $data = ['revision' => $protected->revision(), 'reason' => 'Registo duplicado'];
            $this->deleteJson(route('environmental-conditions.destroy', $protected), $data)->assertJsonValidationErrors('revision');
            $this->putJson(route('environmental-conditions.update', $protected), $data + [
                'recorded_at' => $protected->recorded_at->toDateTimeString(), 'area' => 'Outra sala',
            ])->assertJsonValidationErrors('revision');
        }
    }

    public function test_verification_demands_the_latest_reading_after_correction_at_the_same_point_with_original_limits(): void
    {
        $reading = $this->excursion();
        $this->work($reading, 'contain')->assertRedirect();
        $before = $this->recover();
        $this->work($reading, 'investigate')->assertRedirect();
        $this->work($reading, 'verify', $this->proof($before))->assertJsonValidationErrors('recovery_id');
        $this->travel(1)->minute();
        $this->measure(null, ['location' => 'Mesa 2', 'temperature_max_c' => 25])->assertRedirect();
        $this->work($reading, 'verify', $this->proof($this->lastReading()))->assertJsonValidationErrors('recovery_id');
        $this->measure(null, ['temperature_c' => 28, 'temperature_max_c' => 30])->assertRedirect();
        $this->work($reading, 'verify', $this->proof($this->lastReading()))->assertJsonValidationErrors('recovery_id');
        $this->measure(null, ['temperature_c' => null, 'co2_ppm' => 21, 'co2_min_ppm' => 5])->assertRedirect();
        $this->work($reading, 'verify', $this->proof($this->lastReading()))->assertJsonValidationErrors('recovery_id');
        $good = $this->recover();
        $this->excursion();
        $this->work($reading, 'verify', $this->proof($good))->assertJsonValidationErrors('recovery_id');
        $this->work($reading, 'return', ['reason' => 'O desvio voltou a ocorrer.'])->assertRedirect();
        $this->work($reading, 'investigate', ['disposition' => 'escalate'])->assertRedirect();
        $this->work($reading, 'verify', $this->proof($this->recover()))->assertJsonValidationErrors('operation');
        $this->assertNull($reading->fresh()->deviation->verified_at);
    }

    public function test_due_points_are_separate_and_only_a_reading_under_the_current_revision_resets_the_clock(): void
    {
        $this->plan(['temperature_max_c' => null, 'co2_max_ppm' => 100])->assertRedirect();
        $point = $this->point();
        $this->get(route('environmental-conditions.index', ['plan_id' => $point->id]))->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('plans.0.due', true)->where('plans.0.revision', $point->revision())->where('plans.0.history.0.limits.co2_max_ppm', '100.00'));
        $this->measure($point, ['temperature_c' => null, 'co2_ppm' => 110])->assertRedirect();
        $this->travel(1)->minute();
        $this->measure($point, ['temperature_c' => null, 'co2_ppm' => 98])->assertRedirect();
        $this->get(route('environmental-conditions.index'))->assertInertia(fn (Assert $p) => $p->where('plans.0.due', false)
            ->where('plans.0.open_count', 1)->where('areas.0.readings', 2)->where('areas.0.trend.0.co2', 110)
            ->where('areas.0.trend.0.limits.co2_max_ppm', '100.00')->where('areas.0.compliance', 50));
        $this->plan(['location' => 'Mesa 2'])->assertRedirect();
        $this->measure(EnvironmentalPlan::where('lab_id', $this->lab->id)->where('location', 'Mesa 2')->sole())->assertRedirect();
        $this->get(route('environmental-conditions.index', ['plan_id' => $point->id]))->assertInertia(fn (Assert $p) => $p
            ->has('plans', 2)->has('areas', 2)->where('conditions.total', 2));
        $this->travel(60)->minutes();
        $this->get(route('environmental-conditions.index'))->assertInertia(fn (Assert $p) => $p->where('plans.0.due', true));
        $this->plan(['temperature_max_c' => null, 'co2_max_ppm' => 120], $point)->assertRedirect();
        $this->get(route('environmental-conditions.index'))->assertInertia(fn (Assert $p) => $p
            ->where('plans.0.due', true)->where('plans.0.open_count', 1));
    }

    public function test_deviation_files_are_private_and_rollback_when_audit_logging_fails(): void
    {
        Storage::fake('local');
        $reading = $this->excursion();
        $file = fn () => UploadedFile::fake()->createWithContent('registo.txt', 'Observação de campo');
        activity()->disableLogging();
        $this->work($reading, 'contain', ['attachment_files' => [$file()]])->assertJsonValidationErrors('history');
        activity()->enableLogging();
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertNull($reading->fresh()->deviation);
        $this->work($reading, 'contain', ['attachment_files' => [$file()]])->assertRedirect();
        $record = $reading->fresh()->deviation;
        $this->assertContains(EnvironmentalDeviation::LOG, ISOActivityLog::RETAINED_LOGS);
        $evidence = $record->events[0]['files'][0];
        $url = route('environmental-conditions.deviations.evidence', [$reading, $evidence['id']]);
        $this->assertSame('Observação de campo', $this->get($url)->assertOk()->streamedContent());
        $this->get(route('environmental-conditions.deviations.evidence', [$this->excursion(), $evidence['id']]))->assertNotFound();
        $this->actingAs($this->person(false))->get($url)->assertForbidden();
        $this->actingAs($this->actor);
        Storage::disk('local')->put($record->media()->first()->getPathRelativeToRoot(), 'alterada');
        $this->get($url)->assertStatus(409);
        $this->withSession(['impersonate' => $this->actor->id]);
        $this->work($reading, 'investigate')->assertForbidden();
        $this->assertSame('investigating', $record->refresh()->state);
    }

    public function test_the_agenda_includes_unread_points_and_open_work_and_the_indicator_excludes_unassessed_readings(): void
    {
        $this->measure(null)->assertRedirect();
        $indicator = fn () => app(QualityIndicators::class)->value('environment_inside', $this->lab->id,
            today()->startOfMonth()->toImmutable(), today()->toImmutable());
        $this->assertNull($indicator()['value']);
        $reading = $this->excursion();
        $this->recover();
        $this->assertEquals(50, $indicator()['value']);
        $this->assertSame('1 de 2', $indicator()['detail']);
        $this->plan(['location' => 'Mesa 2'])->assertRedirect();
        $agenda = fn (User $actor) => collect(app(QualityAgenda::class)->items($actor, $this->lab->id))->where('tool', 'environment');
        $this->assertSame([], $agenda($this->person(false))->all());
        $urls = $agenda($this->actor)->pluck('url')->all();
        $this->assertContains(route('environmental-conditions.deviations.show', $reading), $urls);
        $this->assertContains(route('environmental-conditions.index', ['plan_id' => $this->point()->id]), $urls);
        $this->work($reading, 'contain')->assertRedirect();
        $this->work($reading, 'investigate')->assertRedirect();
        $this->work($reading, 'verify', $this->proof($this->recover()))->assertRedirect();
        $this->measure($this->point())->assertRedirect();
        $this->assertCount(1, $agenda($this->actor));
    }

    public function test_filtered_export_contains_the_signed_limits_and_follow_up_without_instrument_or_case_disclosure(): void
    {
        $control = EquipmentControl::factory()->inService()->create(['lab_id' => $this->lab->id]);
        $instrument = ['equipment_id' => $control->inventory_item_id, 'equipment_revision' => EquipmentStatus::revision($control->item, $control->fresh())];
        $this->measure(null, $instrument + ['co2_ppm' => 530, 'co2_max_ppm' => 500])->assertRedirect();
        $reading = $this->lastReading();
        $this->work($reading, 'contain', ['containment' => '=2+2'])->assertRedirect();
        $this->recover();
        $export = function (): array {
            $response = $this->get(route('environmental-conditions.export', ['status' => 'unresolved']))->assertOk();
            $sheet = IOFactory::load($response->baseResponse->getFile()->getPathname())->getActiveSheet();
            $this->assertSame(2, $sheet->getHighestDataRow());
            [$titles, $values] = $sheet->toArray(calculateFormulas: false, formatData: false);

            return array_combine($titles, $values);
        };
        $row = $export();
        $this->assertSame('500.00', $row['CO₂ máximo (ppm)']);
        $this->assertSame('=2+2', $row['Contenção']);
        $this->assertSame('Em investigação', $row['Seguimento']);
        $this->assertSame($control->item->name, $row['Equipamento']);
        $reader = $this->person(false);
        $reader->givePermissionTo(Permission::findOrCreate('view_temperatures', 'web'));
        $this->actingAs($reader);
        $this->assertArrayNotHasKey('Equipamento', $export());
        $this->assertArrayNotHasKey('Não conformidade', $export());
        $this->getJson(route('environmental-conditions.index', ['equipment_id' => $control->inventory_item_id]))->assertJsonValidationErrors('equipment_id');
    }

    public function test_a_repeat_after_a_plan_revision_covers_new_and_original_channels_and_keeps_each_attempt(): void
    {
        $this->plan(['humidity_max_percent' => 60])->assertRedirect();
        $this->measure($this->point(), ['humidity_percent' => 67])->assertRedirect();
        $source = $this->lastReading();
        $before = $source->workRevision();
        $this->work($source, 'contain')->assertRedirect();
        $this->work($source, 'investigate')->assertRedirect();
        $this->travel(2)->minutes();
        $this->plan(['temperature_max_c' => 30, 'co2_max_ppm' => 700], $this->point())->assertRedirect();
        $plan = $this->point();
        $url = route('environmental-conditions.deviations.show', $source);
        $this->get($url)->assertInertia(fn (Assert $p) => $p
            ->where('deviation.confirmation_limits.temperature_max_c', '30.00')
            ->where('deviation.confirmation_limits.humidity_max_percent', '60.00')
            ->where('deviation.confirmation_limits.co2_max_ppm', '700.00')
            ->missing('plan.limits.humidity_max_percent'));
        $follow = ['follow_up_id' => $source->id, 'follow_up_revision' => $source->fresh()->workRevision(), 'co2_ppm' => 620];
        $this->measure($plan, ['follow_up_revision' => $before] + $follow)->assertJsonValidationErrors('follow_up_id');
        $this->measure($plan, $follow)->assertJsonValidationErrors('humidity_percent');
        $this->measure($plan, ['humidity_max_percent' => 80, 'humidity_percent' => 65] + $follow)->assertJsonValidationErrors('plan_id');
        $this->measure($plan, ['humidity_percent' => 65] + $follow)->assertRedirect();
        $failed = $this->lastReading();
        $this->assertSame('critical', $failed->status);
        $this->assertSame($source->id, $failed->follow_up_id);
        $this->assertSame('60.00', $failed->humidity_max_percent);
        $this->work($source, 'verify', $this->proof($failed))->assertJsonValidationErrors('recovery_id');
        $this->travel(1)->minute();
        $this->measure($plan, ['temperature_c' => 28, 'humidity_percent' => 54] + $follow)->assertRedirect($url);
        $this->work($source, 'verify', $this->proof($this->lastReading()))->assertJsonValidationErrors('recovery_id');
        $this->travel(1)->minute();
        $this->measure($plan, ['humidity_percent' => 58] + $follow)->assertRedirect($url);
        $good = $this->lastReading();
        $this->work($source, 'verify', $this->proof($good))->assertRedirect($url);
        $this->get($url)->assertInertia(fn (Assert $p) => $p->has('deviation.repeat_readings', 3)
            ->where('deviation.repeat_readings.0.id', $good->id)->where('deviation.repeat_readings.2.id', $failed->id));
        $this->measure($plan, ['humidity_percent' => 58] + $follow)->assertJsonValidationErrors('follow_up_id');
        $this->deleteJson(route('environmental-conditions.destroy', $failed), ['revision' => $failed->revision(), 'reason' => 'Anular.'])
            ->assertJsonValidationErrors('revision');
    }

    public function test_a_manual_repeat_cannot_change_location_time_or_limits_and_survives_conversion_to_a_plan(): void
    {
        $reading = $this->excursion();
        $this->work($reading, 'contain')->assertRedirect();
        $this->work($reading, 'investigate')->assertRedirect();
        $repeat = ['follow_up_id' => $reading->id, 'follow_up_revision' => $reading->fresh()->workRevision()];
        $this->measure(null, $repeat)->assertJsonValidationErrors('recorded_at');
        $this->travel(1)->minute();
        $this->measure(null, $repeat + ['temperature_max_c' => 42])->assertJsonValidationErrors('plan_id');
        $this->measure(null, $repeat + ['location' => 'Mesa 2'])->assertJsonValidationErrors('follow_up_id');
        $this->measure(null, $repeat)->assertRedirect();
        $this->assertSame('25.00', $this->lastReading()->temperature_max_c);
        $this->travel(1)->minute();
        $this->plan(['area' => 'SALA A', 'location' => 'mesa 1'])->assertRedirect();
        $this->measure(null, $repeat)->assertJsonValidationErrors('plan_id');
        $this->measure($this->point(), $repeat)->assertRedirect();
        $this->work($reading, 'verify', $this->proof($this->lastReading()))->assertRedirect();
        $this->assertSame($this->lastReading()->id, $reading->fresh()->deviation->recovery_id);
    }

    public function test_a_round_checks_the_next_due_time_under_lock_and_does_not_duplicate_a_colleagues_reading(): void
    {
        $this->plan()->assertRedirect();
        $point = $this->point();
        $scheduled = fn (): array => ['round_due_at' => $this->get(route('environmental-conditions.index'))->assertOk()
            ->viewData('page')['props']['plans'][0]['due_at']];
        $first = $scheduled();
        $this->measure(null, $first)->assertJsonValidationErrors('round_due_at');
        $this->measure($point, $first)->assertRedirect(route('environmental-conditions.index'));
        $this->measure($point, $first)->assertJsonValidationErrors('round_due_at');
        $next = $scheduled();
        $this->measure($point, $next)->assertJsonValidationErrors('round_due_at');
        $this->travel(61)->minutes();
        $this->measure($point, $next + ['recorded_at' => now()->subMinutes(3)->toDateTimeString()])
            ->assertJsonValidationErrors('recorded_at');
        $this->measure($point, $first)->assertJsonValidationErrors('round_due_at');
        $this->assertSame(1, $point->readings()->count());
        $this->withHeader('X-Inertia', 'true')->measure($point, $next + ['temperature_c' => '26,3'])
            ->assertRedirect(route('environmental-conditions.deviations.show', $this->lastReading()));
        $this->assertSame(2, $point->readings()->count());
    }

    public function test_quality_reports_keep_pending_measurements_out_of_the_pass_rate_and_show_open_deviations_and_measured_ranges(): void
    {
        $reader = $this->person(false);
        $reader->givePermissionTo(Permission::findOrCreate('view_temperatures', 'web'));
        $review = ManagementReview::factory()->create(['lab_id' => $this->lab->id]);
        $inputs = fn (): array => collect(app(ManagementReviewInputs::class)->for($reader, $review))->firstWhere('key', 'environment');
        $report = function () use ($reader): array {
            $sheet = new ReportSheet;
            app(QualityControlReport::class)->write($sheet, new ReportScope($reader, $this->lab->id, ReportPeriod::preset('this_month')));

            return $sheet->toArray();
        };

        $this->measure(null, ['temperature_c' => null, 'pressure_kpa' => '101,42', 'co2_ppm' => 0])->assertRedirect();
        $this->assertStringContainsString('status=pending', $inputs()['url']);
        $this->assertTrue($inputs()['alert']);
        $this->assertNull($report()['figures'][0]['value']);
        $this->assertTrue($report()['figures'][0]['alert']);
        $this->assertSame(1, $report()['figures'][1]['value']);

        EnvironmentalCondition::whereKey($this->lastReading()->id)->update(['status' => 'normal']);
        $this->get(route('environmental-conditions.index', ['status' => 'pending']))->assertInertia(fn (Assert $p) => $p
            ->where('stats.pending', 1)->where('conditions.total', 1));
        $this->assertStringContainsString('status=pending', $inputs()['url']);
        $this->plan(['location' => 'Mesa 2', 'pressure_max_kpa' => 102])->assertRedirect();
        $this->measure($this->point(), ['pressure_kpa' => 103])->assertRedirect();
        $excursion = $this->lastReading();
        $entry = collect(app(QualityAgenda::class)->items($this->actor, $this->lab->id))->firstWhere('reference', 'AMB-'.$excursion->id);
        $this->assertStringContainsString($this->actor->name, $entry['note']);
        $this->assertEquals(0, $report()['figures'][0]['value']);
        $this->assertSame(2, $report()['figures'][1]['value']);
        $this->work($excursion, 'contain')->assertRedirect();
        $this->work($excursion, 'investigate')->assertRedirect();
        $this->travel(2)->minutes();
        $this->measure($this->point(), ['pressure_kpa' => 101])->assertRedirect();
        $this->assertStringContainsString('status=critical', $inputs()['url']);
        $this->assertSame('em 3 leituras ambientais · 1 por tratar · 1 por avaliar', $inputs()['detail']);
        $data = $report();
        $this->assertEquals(50, $data['figures'][0]['value']);
        $this->assertSame('2 leituras avaliadas · 1 por avaliar', $data['figures'][0]['detail']);
        $this->assertSame(3, $data['figures'][1]['value']);
        $this->assertSame('1 fora dos limites · 1 por tratar', $data['figures'][1]['detail']);
        $summary = collect($data['tables'])->firstWhere('title', 'Condições ambientais')['rows'];
        $this->assertSame(1, $summary[0]['outside']);
        $this->assertSame(1, $summary[0]['unresolved']);
        $this->assertSame(1, $summary[1]['pending']);
        $ranges = collect($data['tables'])->firstWhere('title', 'Pressão e CO₂')['rows'];
        $this->assertEquals(101, $ranges[0]['pressure_min']);
        $this->assertEquals(103, $ranges[0]['pressure_max']);
        $this->assertEquals(0, $ranges[1]['co2_min']);
        $this->work($excursion, 'verify', $this->proof($this->lastReading()))->assertRedirect();
        $this->assertSame('em 3 leituras ambientais · 0 por tratar · 1 por avaliar', $inputs()['detail']);
        $this->assertSame(0, $report()['tables'][0]['rows'][0]['unresolved']);
        $this->assertEquals(50, $report()['figures'][0]['value']);
    }

    public function test_a_change_of_plan_before_sign_off_invalidates_an_earlier_candidate_but_preserves_verified_history(): void
    {
        $source = $this->excursion();
        $this->work($source, 'contain')->assertRedirect();
        $this->work($source, 'investigate')->assertRedirect();
        $manual = $this->recover();
        $this->plan()->assertRedirect();
        $this->work($source, 'verify', $this->proof($manual))->assertJsonValidationErrors('recovery_id');
        $this->measure($this->point())->assertRedirect();
        $first = $this->lastReading();
        $this->plan(['humidity_max_percent' => 60], $this->point())->assertRedirect();
        $this->work($source, 'verify', $this->proof($first))->assertJsonValidationErrors('recovery_id');
        $show = route('environmental-conditions.deviations.show', $source);
        $this->get($show)->assertInertia(fn (Assert $p) => $p->where('recovery.id', $first->id)
            ->where('recoveryIssue', 'O plano mudou. Registe uma nova leitura com a versão actual.'));
        $this->measure($this->point(), ['humidity_percent' => 55])->assertRedirect();
        $second = $this->lastReading();
        $this->plan(['operation' => 'pause'], $this->point())->assertRedirect();
        $this->work($source, 'verify', $this->proof($second))->assertJsonValidationErrors('recovery_id');
        $this->plan(['operation' => 'resume'], $this->point())->assertRedirect();
        $this->work($source, 'verify', $this->proof($second))->assertJsonValidationErrors('recovery_id');
        $this->measure($this->point(), ['humidity_percent' => 55])->assertRedirect();
        $fresh = $this->lastReading();
        $this->work($source, 'verify', $this->proof($fresh))->assertRedirect();
        $this->plan(['humidity_max_percent' => 40], $this->point())->assertRedirect();
        $this->get($show)->assertInertia(fn (Assert $p) => $p->where('deviation.state', 'verified')
            ->where('recovery.id', $fresh->id)->where('recoveryIssue', null)->where('recovery.humidity_max_percent', '60.00'));
    }

    public function test_a_manual_instrument_snapshot_binds_the_time_of_measurement(): void
    {
        $control = EquipmentControl::factory()->inService()->create(['lab_id' => $this->lab->id]);
        $item = $control->item;
        $this->measure(null, [
            'equipment_id' => $item->id, 'equipment_revision' => EquipmentStatus::revision($item, $control->fresh()),
        ])->assertRedirect();
        $reading = $this->lastReading();
        $edit = ['area' => $reading->area, 'revision' => $reading->revision(), 'reason' => 'Transcrição da folha', 'temperature_c' => '23,5'];
        $route = route('environmental-conditions.update', $reading);
        $this->putJson($route, $edit + ['recorded_at' => now()->subHour()->toDateTimeString()])->assertJsonValidationErrors('recorded_at');
        $this->putJson($route, $edit + ['recorded_at' => $reading->recorded_at->format('Y-m-d\TH:i')])->assertRedirect();
        $this->assertSame('23.50', $reading->fresh()->temperature_c);
        $this->assertTrue($reading->recorded_at->eq($reading->fresh()->recorded_at));
        $this->assertSame($reading->equipment_snapshot, $reading->fresh()->equipment_snapshot);
    }

    public function test_deviation_writes_are_bound_to_the_active_laboratory_permissions_and_server_controlled_state(): void
    {
        $own = $this->excursion();
        $foreign = EnvironmentalDeviation::factory()->create();
        $this->get(route('environmental-conditions.deviations.show', $foreign->condition))->assertNotFound();
        $this->get(route('environmental-conditions.deviations.pdf', $foreign->condition))->assertNotFound();
        $this->work($foreign->condition, 'contain')->assertNotFound();
        $this->work($own, 'contain', ['context_lab_id' => $foreign->lab_id])->assertJsonValidationErrors('context_lab_id');
        $this->work($own, 'contain', ['state' => 'verified', 'verified_by_id' => $this->actor->id, 'events' => ['ok']])
            ->assertJsonValidationErrors(['state', 'verified_by_id', 'events']);
        $this->work($own, 'contain', ['owner_id' => User::factory()->create()->id])->assertJsonValidationErrors('owner_id');
        $reader = $this->person(false);
        $reader->givePermissionTo(Permission::findOrCreate('view_temperatures', 'web'));
        $this->actingAs($reader)->get(route('environmental-conditions.deviations.show', $own))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('can.manage', false)->where('can.measure', false)->has('team', 0));
        $this->work($own, 'contain')->assertForbidden();
        $this->actingAs($this->actor)->withSession(['impersonate' => $reader->id]);
        $this->work($own, 'contain')->assertForbidden();
        $this->assertNull($own->fresh()->deviation);
        $this->assertSame('open', $foreign->fresh()->state);
    }

    public function test_the_quality_dashboard_reports_the_next_due_time_only_for_authorised_members_of_the_active_lab(): void
    {
        $summary = fn (): array => $this->get(route('qms.index'))->assertOk()->viewData('page')['props']['summary'];
        EnvironmentalPlan::factory()->create();
        EnvironmentalDeviation::factory()->create();
        $this->plan()->assertRedirect();
        $this->assertSame(1, $summary()['environmental_due']);
        $this->assertSame(0, $summary()['environmental_open']);
        $this->measure($this->point(), ['temperature_c' => 28])->assertRedirect();
        $overview = $summary();
        $this->assertSame(1, $overview['environmental_entries_today']);
        $this->assertSame(1, $overview['environmental_open']);
        $this->assertSame(0, $overview['environmental_due']);
        $this->assertSame(now()->addHour()->toIso8601String(), $overview['environmental_next_at']);
        $this->travel(60)->minutes();
        $this->assertSame(1, $summary()['environmental_due']);
        $this->plan(['operation' => 'pause'], $this->point())->assertRedirect();
        $paused = $summary();
        $this->assertNull($paused['environmental_next_at']);
        $this->assertSame(0, $paused['environmental_due']);
        $this->assertSame(1, $paused['environmental_open']);
        $viewer = $this->person(false);
        $viewer->givePermissionTo(Permission::findOrCreate('view_activity_log', 'web'));
        $this->actingAs($viewer);
        $this->assertSame([], array_filter(array_keys($summary()), fn (string $key): bool => str_starts_with($key, 'environmental_')));
    }
}
