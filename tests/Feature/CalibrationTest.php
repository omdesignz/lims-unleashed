<?php

namespace Tests\Feature;

use App\Models\CalibrationInstrument;
use App\Models\CalibrationJob;
use App\Models\CalibrationProcedure;
use App\Models\CalibrationStandard;
use App\Models\CalibrationStandardCertificate;
use App\Models\Customer;
use App\Models\InventoryItem;
use App\Models\InventoryUnit;
use App\Models\ItemCategory;
use App\Models\Permission;
use App\Models\User;
use App\Models\VAPLab;
use App\Settings\GeneralSettings;
use App\Support\CalibrationCertificateDocument;
use App\Support\CalibrationLabels;
use App\Support\CalibrationTemplates;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use Tests\TestCase;

/** Calibration as a laboratory sells it: instrument in, measured, reviewed, certified, labelled and out. */
class CalibrationTest extends TestCase
{
    use DatabaseTransactions;

    private const ALL = ['view_calibrations', 'add_calibrations', 'edit_calibrations', 'approve_calibrations', 'manage_calibration_resources'];

    private VAPLab $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = VAPLab::factory()->create();
    }

    private function member(array $permissions = self::ALL): User
    {
        $user = User::factory()->create(['is_active' => true]);
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $user->id]);
        $this->withSession(['active_lab_id' => $this->lab->id]);

        return $user;
    }

    /** A balance at two loads, ready to be measured with a certified set of weights. */
    private function job(array $attributes = [], array $configuration = []): CalibrationJob
    {
        $procedure = CalibrationProcedure::factory()->configured(['repetitions' => 3, 'points' => [['value' => 50, 'kind' => 'percent'], ['value' => 100, 'kind' => 'percent']], ...$configuration])->create(['lab_id' => $this->lab->id]);

        return CalibrationJob::factory()->create([
            'lab_id' => $this->lab->id, 'calibration_procedure_id' => $procedure->id,
            'calibration_instrument_id' => CalibrationInstrument::factory()->create(['lab_id' => $this->lab->id])->id, ...$attributes,
        ])->refresh();
    }

    private function weights(array $certificate = []): CalibrationStandard
    {
        return CalibrationStandard::factory()->certified($certificate)->create(['lab_id' => $this->lab->id]);
    }

    /** @return array<string, mixed> */
    private function sheet(CalibrationJob $job, CalibrationStandard $standard, array $changes = []): array
    {
        return array_replace_recursive([
            'revision' => $job->revision, 'calibrated_at' => today()->toDateString(), 'adjusted' => false,
            'environment' => ['temperature_start' => '20,1', 'temperature_end' => '20,4'],
            'measurements' => ['as_found' => [
                'points' => [
                    ['nominal' => 100, 'direction' => 'up', 'references' => [['standard_id' => $standard->id, 'nominal' => 100]], 'readings' => ['100,0002', '100,0003', '100,0002']],
                    ['nominal' => 200, 'direction' => 'up', 'references' => [['standard_id' => $standard->id, 'nominal' => 200]], 'readings' => ['200,0004', '200,0003', '200,0004']],
                ],
                'checks' => [
                    'repeatability' => ['load' => 100, 'readings' => ['100,0002', '100,0001', '100,0002', '100,0003', '100,0002']],
                    'eccentricity' => ['load' => 50, 'readings' => ['50,0001', '50,0002', '50,0001', '50,0000', '50,0002']],
                ],
            ]],
        ], $changes);
    }

    private function step(CalibrationJob $job, string $step, array $data = [])
    {
        return $this->post(route('calibration.jobs.step', [$job, $step]), ['revision' => $job->fresh()->revision, ...$data]);
    }

    /** A job taken all the way to its certificate. */
    private function issued(?User $technician = null, ?User $reviewer = null, array $attributes = []): CalibrationJob
    {
        $technician ??= $this->member();
        $reviewer ??= $this->member();
        $job = $this->job($attributes);
        $this->actingAs($technician)->put(route('calibration.jobs.measurements', $job), $this->sheet($job, $this->weights()))->assertSessionHasNoErrors();
        $this->step($job, 'submit')->assertSessionHasNoErrors();
        $this->actingAs($reviewer);
        $this->step($job, 'issue')->assertSessionHasNoErrors();

        return $job->refresh();
    }

    public function test_several_instruments_of_one_delivery_open_one_order_each(): void
    {
        $customer = Customer::query()->create(['name' => 'Cliente '.fake()->unique()->numerify('#####')]);
        $procedure = CalibrationProcedure::factory()->create(['lab_id' => $this->lab->id]);
        $instruments = CalibrationInstrument::factory()->count(2)->create(['lab_id' => $this->lab->id, 'customer_id' => $customer->id]);

        $this->actingAs($this->member())->post(route('calibration.jobs.store'), [
            'items' => $instruments->map(fn ($instrument): array => ['calibration_instrument_id' => $instrument->id, 'calibration_procedure_id' => $procedure->id])->all(),
            'received_at' => today()->toDateString(), 'due_at' => today()->addWeek()->toDateString(), 'site' => 'laboratory',
            'customer_reference' => 'NE 552', 'conformity_requested' => true, 'interval_agreed' => true,
        ])->assertRedirect(route('calibration.jobs.index'))->assertSessionHasNoErrors();

        $jobs = CalibrationJob::query()->where('lab_id', $this->lab->id)->orderBy('id')->get();
        $year = now()->format('Y');
        $this->assertSame(["OC-{$year}-0001", "OC-{$year}-0002"], $jobs->pluck('number')->all());
        $this->assertSame([$customer->id, $customer->id], $jobs->pluck('customer_id')->all());
        $this->assertSame($procedure->id, $instruments[0]->refresh()->calibration_procedure_id);
        $this->get(route('calibration.jobs.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('Calibration/Jobs/Index')
            ->where('stats.received', 2)->where('board.0.count', 2)->where('board.0.records.0.customer', $customer->name));
    }

    public function test_a_calibration_goes_from_the_bench_to_a_certificate(): void
    {
        $job = $this->issued(attributes: ['interval_agreed' => true]);
        $certificate = $job->certificates()->sole();

        $this->assertSame('issued', $job->status);
        $this->assertSame('CAL-'.now()->format('Y').'-0001', $certificate->number);
        $this->assertTrue($certificate->refresh()->isIntact());
        $point = $certificate->payload['results']['as_found']['points'][0];
        // Mean 100,000233 g against a certified 100,00006 g.
        $this->assertEqualsWithDelta(0.00017333, $point['error'], 1e-8);
        $this->assertSame('pass', $point['conformity']);
        $this->assertSame('pass', $certificate->payload['conformity']);
        $this->assertSame(today()->addYear()->toDateString(), $certificate->payload['next_calibration_at']);
        $this->assertCount(1, $certificate->payload['standards']);
        $this->assertSame(1, $job->standardCertificates()->count());

        $this->get(route('calibration.jobs.show', $job))->assertOk()->assertInertia(fn (Assert $page) => $page->component('Calibration/Jobs/Show')
            ->where('certificates.0.number', $certificate->number)->where('certificates.0.intact', true)->has('history', 3));
        $this->step($job, 'deliver', ['receiver' => 'Ana Lopes'])->assertSessionHasNoErrors();
        $this->assertSame('delivered', $job->refresh()->status);
    }

    public function test_the_person_who_measured_does_not_approve_the_work_when_someone_else_can(): void
    {
        $technician = $this->member();
        $this->member();
        $job = $this->job();
        $this->actingAs($technician)->put(route('calibration.jobs.measurements', $job), $this->sheet($job, $this->weights()));
        $this->step($job, 'submit')->assertSessionHasNoErrors();

        $this->step($job, 'issue')->assertSessionHasErrors('certificate');
        $this->assertSame('review', $job->refresh()->status);
        $this->assertSame(0, $job->certificates()->count());
    }

    public function test_work_with_missing_evidence_is_not_handed_in(): void
    {
        $this->actingAs($this->member());
        $job = $this->job();
        $standard = $this->weights(['calibrated_at' => today()->subYears(3), 'due_at' => today()->subYear()]);
        $sheet = $this->sheet($job, $standard, ['measurements' => ['as_found' => ['points' => [1 => ['references' => [['nominal' => 70]]]]]]]);

        $this->put(route('calibration.jobs.measurements', $job), $sheet)->assertSessionHasNoErrors();
        $response = $this->step($job, 'submit')->assertSessionHasErrors('measurements');

        $problems = implode(' ', $response->getSession()->get('errors')->get('measurements'));
        $this->assertStringContainsString('Calibração vencida', $problems);
        $this->assertStringContainsString('não tem valor certificado para este ponto', $problems);
        $this->assertSame('measuring', $job->refresh()->status);
    }

    public function test_leaving_the_room_limits_needs_a_justification(): void
    {
        $this->actingAs($this->member());
        $job = $this->job(configuration: ['environment' => ['temperature_min' => 18, 'temperature_max' => 22, 'humidity_min' => null, 'humidity_max' => null]]);
        $standard = $this->weights();
        $this->put(route('calibration.jobs.measurements', $job), $this->sheet($job, $standard, ['environment' => ['temperature_end' => 24]]));
        $this->step($job, 'submit')->assertSessionHasErrors('measurements');

        $this->put(route('calibration.jobs.measurements', $job), $this->sheet($job->refresh(), $standard, ['environment' => ['temperature_end' => 24], 'deviation_notes' => 'Falha do ar condicionado; efeito coberto pela incerteza.']));
        $this->step($job, 'submit')->assertSessionHasNoErrors();
    }

    public function test_an_adjusted_instrument_needs_results_before_and_after(): void
    {
        $this->actingAs($this->member());
        $job = $this->job();
        $standard = $this->weights();
        $sheet = $this->sheet($job, $standard, ['adjusted' => true, 'adjustment_notes' => 'Ajuste interno com peso de 200 g.', 'measurements' => ['as_found' => ['points' => [1 => ['readings' => ['200,0104', '200,0103', '200,0104']]]]]]);
        $this->put(route('calibration.jobs.measurements', $job), $sheet);
        $this->step($job, 'submit')->assertSessionHasErrors('measurements');

        $sheet['measurements']['as_left'] = $this->sheet($job, $standard)['measurements']['as_found'];
        $this->put(route('calibration.jobs.measurements', $job), [...$sheet, 'revision' => $job->refresh()->revision]);
        $this->step($job, 'submit')->assertSessionHasNoErrors();
        $this->assertSame('fail', $job->refresh()->results['as_found']['conformity']);
        $this->assertSame('pass', $job->results['as_left']['conformity']);
    }

    public function test_a_stale_page_does_not_overwrite_newer_measurements(): void
    {
        $this->actingAs($this->member());
        $job = $this->job();
        $sheet = $this->sheet($job, $this->weights());
        $this->put(route('calibration.jobs.measurements', $job), $sheet)->assertSessionHasNoErrors();
        $this->put(route('calibration.jobs.measurements', $job), $sheet)->assertSessionHasErrors('revision');
    }

    public function test_a_later_revision_of_the_procedure_does_not_change_work_already_started(): void
    {
        $this->actingAs($this->member());
        $job = $this->job();
        $this->put(route('calibration.jobs.measurements', $job), $this->sheet($job, $this->weights()));
        $procedure = $job->procedure;
        $configuration = [...$procedure->configuration, 'repetitions' => 9];

        $this->put(route('calibration.procedures.update', $procedure), [...$procedure->only(['code', 'title', 'discipline', 'model', 'unit']), 'configuration' => $configuration])->assertSessionHasNoErrors();

        $this->assertSame(['draft', 2], [$procedure->refresh()->status, $procedure->revision]);
        $this->assertSame(3, $job->refresh()->procedure_snapshot['configuration']['repetitions']);
        $this->step($job, 'submit')->assertSessionHasNoErrors();
    }

    public function test_a_correction_issues_a_new_version_that_names_the_one_it_replaces(): void
    {
        $technician = $this->member();
        $reviewer = $this->member();
        $job = $this->issued($technician, $reviewer);
        $original = $job->certificates()->sole();

        $this->step($job, 'amend', ['reason' => 'Número de série trocado.'])->assertSessionHasNoErrors();
        $this->assertSame('issued', $original->refresh()->status);
        $this->actingAs($technician);
        $this->step($job, 'submit');
        $this->actingAs($reviewer);
        $this->step($job, 'issue')->assertSessionHasNoErrors();

        $replacement = $job->refresh()->currentCertificate;
        $this->assertSame($original->number.'-R1', $replacement->number);
        $this->assertSame($original->id, $replacement->replaces_id);
        $this->assertSame('replaced', $original->refresh()->status);
        $this->assertSame('Número de série trocado.', $replacement->payload['replaces']['reason']);
        auth()->logout();
        $this->get(route('calibration.verify', $original->verification_code))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('certificate.status', 'replaced')->where('certificate.replaced_by', $replacement->number));
    }

    public function test_an_issued_certificate_cannot_be_rewritten_or_deleted(): void
    {
        $certificate = $this->issued()->certificates()->sole();
        DB::table('calibration_certificates')->where('id', $certificate->id)->update(['payload' => json_encode([...$certificate->payload, 'conformity' => 'fail'])]);
        $this->assertFalse($certificate->refresh()->isIntact());

        $this->expectException(LogicException::class);
        $certificate->update(['payload' => []]);
    }

    public function test_anyone_can_check_a_certificate_without_seeing_its_results(): void
    {
        $certificate = $this->issued(attributes: ['customer_id' => Customer::query()->create(['name' => 'Cliente '.fake()->unique()->numerify('#####')])->id])->certificates()->sole();
        auth()->logout();

        $this->get(route('calibration.verify', $certificate->verification_code))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Public/CalibrationCertificate')->where('certificate.status', 'issued')->where('certificate.number', $certificate->number)
            ->missing('certificate.results')->missing('certificate.customer'));
        $this->get(route('calibration.verify', str_repeat('a', 32)))->assertOk()->assertInertia(fn (Assert $page) => $page->where('certificate', null));
    }

    public function test_the_certificate_and_its_label_are_printed(): void
    {
        $job = $this->issued(attributes: ['interval_agreed' => true]);
        $certificate = $job->certificates()->sole();
        $html = view('PDFs.calibration-certificate', ['certificate' => $certificate, 'document' => new CalibrationCertificateDocument($certificate), 'settings' => app(GeneralSettings::class)])->render();

        foreach (['Certificado de Calibração', $certificate->number, 'Padrões utilizados', 'M-', 'Incerteza U', '0,00017', 'banda de guarda', 'segundo o intervalo acordado'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringStartsWith('%PDF', $this->get(route('calibration.certificates.pdf', $certificate))->assertOk()->getContent());
        $this->assertStringStartsWith('%PDF', $this->get(route('calibration.labels', ['jobs' => [$job->id], 'size' => 'small', 'paper' => 'a4']))->assertOk()->getContent());
        $label = CalibrationLabels::content($certificate);
        $this->assertSame(today()->addYear()->format('d/m/Y'), $label['next']);
        $this->assertNull($label['warning']);
    }

    public function test_the_next_date_is_left_out_unless_the_interval_was_agreed(): void
    {
        $this->assertNull($this->issued()->certificates()->sole()->payload['next_calibration_at']);
    }

    public function test_a_standard_lists_every_job_that_relied_on_it_and_its_certificate_is_kept(): void
    {
        $job = $this->issued();
        $certificate = $job->standardCertificates()->sole();
        $standard = $certificate->standard;

        $this->get(route('calibration.standards.show', $standard))->assertOk()->assertInertia(fn (Assert $page) => $page->component('Calibration/Standards/Show')
            ->has('jobs', 1)->where('jobs.0.number', $job->number)->where('certificates.0.jobs', 1));
        $this->delete(route('calibration.standards.certificates.destroy', [$standard, $certificate]))->assertStatus(422);
        $this->delete(route('calibration.standards.destroy', $standard))->assertSessionHasErrors('standard');
    }

    public function test_the_drift_of_a_standard_comes_from_its_previous_certificate(): void
    {
        $standard = CalibrationStandard::factory()->create(['lab_id' => $this->lab->id]);
        CalibrationStandardCertificate::factory()->create(['calibration_standard_id' => $standard->id, 'calibrated_at' => today()->subYears(2), 'due_at' => today()->subYear(), 'values' => [['nominal' => 100, 'value' => 100.00002, 'uncertainty' => 0.00005]]]);
        CalibrationStandardCertificate::factory()->create(['calibration_standard_id' => $standard->id, 'calibrated_at' => today()->subMonth(), 'values' => [['nominal' => 100, 'value' => 100.00006, 'uncertainty' => 0.00005]]]);

        $this->actingAs($this->member())->get(route('calibration.standards.show', $standard))->assertInertia(fn (Assert $page) => $page
            ->where('certificates.0.values.0.drift', fn ($drift): bool => abs($drift - 0.00004) < 1e-10));
    }

    public function test_every_starter_procedure_can_be_saved_and_says_what_is_missing(): void
    {
        $user = $this->member();
        $this->actingAs($user);
        foreach (CalibrationTemplates::all() as $key => $template) {
            $this->get(route('calibration.procedures.create', ['template' => $key]))->assertOk();
            $this->post(route('calibration.procedures.store'), [...$template, 'unit' => $template['unit'] ?: 'u', 'code' => 'PC-'.$key])->assertSessionHasNoErrors();
        }
        $thermometer = CalibrationProcedure::query()->where('code', 'PC-thermometer')->where('lab_id', $this->lab->id)->sole();
        $this->post(route('calibration.procedures.approve', $thermometer))->assertSessionHasErrors('procedure');
        $balance = CalibrationProcedure::query()->where('code', 'PC-balance')->where('lab_id', $this->lab->id)->sole();
        $this->post(route('calibration.procedures.approve', $balance))->assertSessionHasNoErrors();
        $this->assertSame('active', $balance->refresh()->status);
        $this->assertSame($user->id, $balance->approved_by_id);
    }

    public function test_instruments_show_when_the_next_calibration_is_due(): void
    {
        $job = $this->issued();
        $instrument = $job->instrument;
        CalibrationInstrument::factory()->create(['lab_id' => $this->lab->id]);

        $this->get(route('calibration.instruments.index'))->assertInertia(fn (Assert $page) => $page->component('Calibration/Instruments/Index')
            ->where('stats.total', 2)->where('stats.never', 1)->where('stats.overdue', 0));
        $this->travel(13)->months();
        $this->get(route('calibration.instruments.index', ['view' => 'overdue']))->assertInertia(fn (Assert $page) => $page
            ->has('instruments.data', 1)->where('instruments.data.0.id', $instrument->id));
        $this->get(route('calibration.instruments.show', $instrument))->assertInertia(fn (Assert $page) => $page->has('trend', 1)->has('trend.0.points', 2));
    }

    public function test_an_instrument_can_be_tied_to_equipment_of_its_own_laboratory_only(): void
    {
        $equipment = fn (string $name, int $labId, array $attributes = []): InventoryItem => InventoryItem::query()->create([
            'lab_id' => $labId, 'name' => $name, 'next_calibration_date' => today()->addYear(),
            'category_id' => ItemCategory::query()->firstOrCreate(['name' => 'Equipamento de calibração', 'inventory_type' => 'equipment'])->id,
            'unit_id' => InventoryUnit::query()->firstOrCreate(['code' => 'cal-un'], ['description' => 'Calibration unit'])->id,
            ...$attributes,
        ]);
        $balance = $equipment('Balança analítica XPR', $this->lab->id);
        $equipment('Balança sem plano', $this->lab->id, ['next_calibration_date' => null]);
        $equipment('Balança do vizinho', VAPLab::factory()->create()->id);
        $equipment('Estufa de secagem', $this->lab->id);

        $this->actingAs($this->member());
        $this->getJson(route('calibration.instruments.equipment', ['q' => 'balança']))->assertOk()
            ->assertJsonCount(1)->assertJsonPath('0.id', $balance->id);
        $this->getJson(route('calibration.instruments.equipment'))->assertOk()->assertJsonCount(2);

        $this->actingAs($this->member([]));
        $this->getJson(route('calibration.instruments.equipment'))->assertForbidden();
    }

    public function test_an_instrument_is_numbered_by_the_laboratory_when_it_has_no_code(): void
    {
        $this->actingAs($this->member());
        $this->postJson(route('calibration.instruments.quick'), ['name' => 'Paquímetro', 'discipline' => 'length', 'unit' => 'mm', 'range_max' => '150', 'resolution' => '0,01'])
            ->assertCreated()->assertJsonPath('code', 'INS-0001')->assertJsonPath('resolution', 0.01);
        $this->post(route('calibration.instruments.store'), ['name' => 'Micrómetro', 'discipline' => 'length', 'unit' => 'mm'])->assertSessionHasNoErrors();
        $this->assertTrue(CalibrationInstrument::query()->where('lab_id', $this->lab->id)->where('code', 'INS-0002')->exists());
    }

    public function test_records_of_another_laboratory_stay_out_of_reach(): void
    {
        $job = $this->issued();
        $certificate = $job->certificates()->sole();
        $standard = $job->standardCertificates()->sole()->standard;
        $this->lab = VAPLab::factory()->create();
        $this->actingAs($this->member());

        foreach ([route('calibration.jobs.show', $job), route('calibration.certificates.pdf', $certificate), route('calibration.standards.show', $standard),
            route('calibration.instruments.show', $job->instrument), route('calibration.procedures.edit', $job->procedure), route('calibration.labels', ['jobs' => [$job->id]])] as $url) {
            $this->get($url)->assertNotFound();
        }
        $this->put(route('calibration.jobs.measurements', $job), ['revision' => $job->revision, 'adjusted' => false, 'measurements' => ['as_found' => null]])->assertNotFound();
        $mine = $this->job();
        $this->put(route('calibration.jobs.measurements', $mine), $this->sheet($mine, $standard))->assertSessionHasErrors('measurements.as_found.points.0.references.0.standard_id');
    }

    public function test_each_action_needs_its_own_permission(): void
    {
        $this->actingAs($this->member([]))->get(route('calibration.jobs.index'))->assertForbidden();
        $this->actingAs($this->member(['view_calibrations']));
        $job = $this->job();
        $this->get(route('calibration.jobs.show', $job))->assertOk();
        $this->step($job, 'cancel', ['reason' => 'x'])->assertForbidden();
        $this->post(route('calibration.jobs.store'), [])->assertForbidden();
        $this->post(route('calibration.standards.store'), [])->assertForbidden();
        $this->actingAs($this->member(['view_calibrations', 'edit_calibrations']));
        $this->step($job, 'issue')->assertForbidden();
    }
}
