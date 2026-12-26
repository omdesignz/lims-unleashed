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
use App\Models\MaintenanceCategory;
use App\Models\Permission;
use App\Models\User;
use App\Models\VAPLab;
use App\Settings\GeneralSettings;
use App\Support\CalibrationCertificateDocument;
use App\Support\CalibrationEngine;
use App\Support\CalibrationLabels;
use App\Support\CalibrationTemplates;
use App\Support\EquipmentStatus;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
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

        foreach (['Certificado de Calibração', $certificate->number, 'Padrões utilizados', 'Cadeia de rastreabilidade', 'M-', 'Incerteza U', '0,00017', 'As linhas tracejadas indicam a tolerância.', 'banda de guarda', 'segundo o intervalo acordado'] as $text) {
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

    private function internalItem(): InventoryItem
    {
        return InventoryItem::query()->create([
            'lab_id' => $this->lab->id, 'name' => 'Balança interna',
            'category_id' => ItemCategory::query()->firstOrCreate(['name' => 'Instrumentos', 'inventory_type' => 'equipment'])->id,
            'unit_id' => InventoryUnit::query()->firstOrCreate(['code' => 'cal-un'], ['description' => 'Calibration unit'])->id,
            'metrological_uncertainty_value' => 0.01, 'metrological_uncertainty_unit' => 'g', 'metrological_traceability_reference' => 'Padrões externos',
        ]);
    }

    public function test_internal_certificate_records_its_identity_and_void_reopens_the_impact_assessment(): void
    {
        $item = $this->internalItem();
        $instrument = CalibrationInstrument::factory()->create(['lab_id' => $this->lab->id, 'inventory_item_id' => $item->id, 'customer_id' => null]);
        $job = $this->issued(attributes: ['calibration_instrument_id' => $instrument->id, 'interval_agreed' => true]);
        $control = $item->fresh()->equipmentControl;
        $this->assertSame($job->certificates()->sole()->id, $control->certificate_id);
        $this->assertSame('verification', $control->state);
        $this->assertSame('approved', $control->calibration_disposition);
        $this->assertFalse($item->fresh()->is_metrologically_ready);
        $this->step($job, 'void', ['reason' => 'Referência indisponível.'])->assertSessionHasNoErrors();
        $this->assertSame('held', $control->refresh()->state);
        $this->assertSame('voided', $control->calibration_disposition);
        $this->assertTrue($control->impact_required);
        $this->assertSame('void', last($control->events)['operation']);
    }

    public function test_a_material_cannot_be_submitted_as_an_internal_instrument(): void
    {
        $item = InventoryItem::query()->create([
            'lab_id' => $this->lab->id, 'name' => 'Material',
            'category_id' => ItemCategory::query()->firstOrCreate(['name' => 'Material', 'inventory_type' => 'material'])->id,
            'unit_id' => InventoryUnit::query()->firstOrCreate(['code' => 'cal-un'], ['description' => 'Calibration unit'])->id,
        ]);
        $this->actingAs($this->member());
        $this->post(route('calibration.instruments.store'), ['name' => 'Registo incorrecto', 'discipline' => 'length', 'unit' => 'mm', 'inventory_item_id' => $item->id])
            ->assertSessionHasErrors('inventory_item_id');
    }

    public function test_an_internal_certificate_without_conformity_requires_a_real_decision_and_retains_its_binding(): void
    {
        $item = $this->internalItem();
        $instrument = CalibrationInstrument::factory()->create(['lab_id' => $this->lab->id, 'inventory_item_id' => $item->id, 'customer_id' => null]);
        $job = $this->issued(attributes: ['calibration_instrument_id' => $instrument->id, 'conformity_requested' => false]);
        $certificate = $job->certificates()->sole();
        $this->assertNull($certificate->payload['conformity']);
        $this->assertSame('pending', $item->refresh()->equipmentControl->calibration_disposition);
        $this->assertNull($item->next_calibration_date);
        $this->assertFalse($item->is_metrologically_ready);
        $this->assertNull($item->equipmentControl->pendingCalibrationTask());
        Storage::fake('local');
        $review = fn () => $this->post(route('vap-inventory.equipment.work', $item), [
            'attachment_files' => [UploadedFile::fake()->createWithContent('decisao.txt', 'Revisão de certificado')],
            'operation' => 'assess', 'revision' => EquipmentStatus::revision($item, $item->equipmentControl),
            'context_lab_id' => $this->lab->id, 'calibration_status' => 'approved', 'calibration_certificate_no' => 'Não substituir',
            'valid_until' => today()->addMonths(6)->toDateString(), 'reason' => 'Erros revistos contra o plano.',
        ]);
        $this->actingAs($this->member(['view_iequipments', 'edit_iequipments']));
        $this->get(route('vap-inventory.items.show', $item))->assertInertia(fn (Assert $page) => $page
            ->where('equipment.pending_certificate', null)->where('equipment.certificate_url', null));
        $review()->assertForbidden();
        $author = $this->member([...self::ALL, 'view_iequipments', 'edit_iequipments']);
        $this->actingAs($author);
        $this->get(route('vap-inventory.items.show', $item))->assertInertia(fn (Assert $page) => $page
            ->where('equipment.pending_certificate.certificate', $certificate->number)
            ->where('equipment.certificate_url', route('calibration.certificates.pdf', $certificate)));
        $review()->assertSessionHasNoErrors();
        $this->assertSame('verification', $item->refresh()->equipmentControl->state);
        $this->assertSame($certificate->id, $item->equipmentControl->certificate_id);
        $this->assertSame($certificate->number, $item->equipmentControl->latestCalibration()['certificate']);
        $this->assertSame('approved', $item->equipmentControl->calibration_disposition);
        $this->assertFalse($item->is_metrologically_ready);
        $review()->assertSessionHasErrors('task_id');
        $evidence = route('vap-inventory.equipment.evidence', [$item, last($item->equipmentControl->events)['files'][0]['id']]);
        $this->get($evidence)->assertOk()->assertDownload();
        $reader = $this->member(['view_iequipments', 'view_maintenance_tasks']);
        $this->actingAs($reader)->get($evidence)->assertNotFound();
        $this->get(route('vap-inventory.items.show', $item))->assertInertia(fn (Assert $page) => $page
            ->where('equipment.events.0.files', [])->missing('equipment.events.0.details.certificate')->missing('equipment.events.0.details.reason'));
        $this->actingAs($author);
        $this->step($job, 'void', ['reason' => 'Referência indisponível.'])->assertSessionHasNoErrors();
        $this->assertSame('voided', $item->refresh()->equipmentControl->calibration_disposition);
        $this->actingAs($reader)->get(route('vap-inventory.items.show', $item))->assertInertia(fn (Assert $page) => $page
            ->where('equipment.events.0.details', [])->where('equipment.impact_required', true));
    }

    public function test_an_adjustment_does_not_erase_the_failed_as_found_condition_on_internal_equipment(): void
    {
        $this->actingAs($this->member());
        $item = $this->internalItem();
        $instrument = CalibrationInstrument::factory()->create(['lab_id' => $this->lab->id, 'inventory_item_id' => $item->id, 'customer_id' => null]);
        $job = $this->job(['calibration_instrument_id' => $instrument->id]);
        $standard = $this->weights();
        $sheet = $this->sheet($job, $standard, ['adjusted' => true, 'adjustment_notes' => 'Ajuste interno.',
            'measurements' => ['as_found' => ['points' => [1 => ['readings' => ['200,0104', '200,0103', '200,0104']]]]]]);
        $sheet['measurements']['as_left'] = $this->sheet($job, $standard)['measurements']['as_found'];
        $this->put(route('calibration.jobs.measurements', $job), $sheet)->assertSessionHasNoErrors();
        $this->step($job, 'submit')->assertSessionHasNoErrors();
        $this->actingAs($this->member());
        $this->step($job, 'issue')->assertSessionHasNoErrors();
        $control = $item->fresh()->equipmentControl;
        $this->assertSame('approved', $control->calibration_disposition);
        $this->assertSame('verification', $control->state);
        $this->assertTrue($control->impact_required);
        $this->assertTrue($control->latestCalibration()['as_found_failed']);
    }

    public function test_receiving_own_equipment_blocks_use_and_duplicate_orders_and_cancellation_requires_verification(): void
    {
        $actor = $this->member([...self::ALL, 'view_iequipments', 'edit_iequipments', 'delete_iequipments', 'add_maintenance_tasks', 'edit_maintenance_tasks']);
        $this->actingAs($actor);
        $item = $this->internalItem();
        $item->update(['brand' => 'Métrica', 'model' => 'X-400', 'serial_number' => 'AN-47', 'location' => 'Sala 2']);
        $open = route('calibration.jobs.create', ['item' => $item->id]);
        $this->get($open)->assertInertia(fn (Assert $page) => $page->where('item.model', 'X-400')->where('item.brand', 'Métrica')
            ->where('item.serial_number', 'AN-47')->where('item.location', 'Sala 2')->where('instrument', null));
        $instrument = CalibrationInstrument::factory()->create(['lab_id' => $this->lab->id, 'inventory_item_id' => $item->id, 'customer_id' => null]);
        $this->get($open)->assertInertia(fn (Assert $page) => $page->where('instrument.id', $instrument->id)->where('item', null));
        $procedure = CalibrationProcedure::factory()->create(['lab_id' => $this->lab->id]);
        $data = ['items' => [['calibration_instrument_id' => $instrument->id, 'calibration_procedure_id' => $procedure->id]],
            'received_at' => today()->toDateString(), 'site' => 'laboratory', 'conformity_requested' => true, 'interval_agreed' => true];
        $this->assertTrue($item->fresh()->is_metrologically_ready);
        $this->withSession(['impersonate' => $actor->id])->post(route('calibration.jobs.store'), $data)->assertForbidden();
        $this->assertFalse($instrument->jobs()->exists());
        $this->assertNull($item->fresh()->equipmentControl);
        $this->session(['impersonate' => null]);
        $this->post(route('calibration.jobs.store'), $data)->assertSessionHasNoErrors();
        $job = $instrument->jobs()->sole();
        $control = $item->fresh()->equipmentControl;
        $this->assertSame('calibrating', $control->state);
        $this->assertSame($job->id, $control->active_calibration_job_id);
        $this->assertFalse($item->fresh()->is_metrologically_ready);
        $this->get(route('vap-inventory.items.show', $item))->assertInertia(fn (Assert $page) => $page
            ->where('equipment.active_job_url', route('calibration.jobs.show', $job))
            ->where('equipment.status.ready', false));
        $this->get(route('calibration.jobs.show', $job))->assertInertia(fn (Assert $page) => $page
            ->where('instrument.own_equipment.id', $item->id)->where('instrument.own_equipment.status.key', 'calibrating'));
        $this->get(route('calibration.instruments.show', $instrument))->assertInertia(fn (Assert $page) => $page
            ->where('instrument.own_equipment.status.ready', false)->where('instrument.own_equipment.status.key', 'calibrating'));
        $this->get(route('vap-inventory.items.calibration.schedule', ['status' => 'pending']))->assertInertia(fn (Assert $page) => $page
            ->where('stats.pending', 1)->where('items.data.0.pending', true)->where('items.data.0.next_calibration_date', null));
        $this->post(route('calibration.jobs.store'), $data)->assertSessionHasErrors('items');
        $this->assertSame(1, $instrument->jobs()->count());
        $this->put(route('calibration.instruments.update', $instrument), [
            'name' => $instrument->name, 'discipline' => $instrument->discipline, 'unit' => $instrument->unit, 'inventory_item_id' => $this->internalItem()->id,
        ])->assertSessionHasErrors('inventory_item_id');
        $this->assertSame($item->id, $instrument->fresh()->inventory_item_id);
        $this->delete(route('vap-inventory.items.destroy', $item))->assertSessionHasErrors('id');
        $this->post(route('vap-inventory.equipment.work', $item), ['operation' => 'retire', 'revision' => EquipmentStatus::revision($item->fresh(), $control),
            'context_lab_id' => $this->lab->id, 'reason' => 'Retirar.'])->assertSessionHasErrors('operation');
        $this->actingAs($this->member(['view_iequipments']))->get(route('vap-inventory.items.show', $item))->assertInertia(fn (Assert $page) => $page
            ->where('equipment.active_job_url', null)->where('equipment.events.0.details', []));
        $this->actingAs($actor);
        $this->step($job, 'cancel', ['reason' => 'Intervenção adiada.'])->assertSessionHasNoErrors();
        $this->assertNull($control->refresh()->active_calibration_job_id);
        $this->assertSame('verification', $control->state);
        $this->assertFalse($item->fresh()->is_metrologically_ready);
        $this->assertSame(['receive', 'cancel'], array_column($control->events, 'operation'));
    }

    private function issueInternalOrder(?int $interval, User $reviewer): InventoryItem
    {
        $this->actingAs($this->member());
        $item = $this->internalItem();
        $instrument = CalibrationInstrument::factory()->create(['lab_id' => $this->lab->id, 'inventory_item_id' => $item->id, 'customer_id' => null, 'interval_months' => $interval]);
        $procedure = CalibrationProcedure::factory()->configured(['repetitions' => 3, 'points' => [['value' => 50, 'kind' => 'percent'], ['value' => 100, 'kind' => 'percent']]])->create(['lab_id' => $this->lab->id]);
        $this->post(route('calibration.jobs.store'), [
            'items' => [['calibration_instrument_id' => $instrument->id, 'calibration_procedure_id' => $procedure->id]],
            'received_at' => today()->toDateString(), 'site' => 'laboratory', 'conformity_requested' => true, 'interval_agreed' => false,
        ])->assertSessionHasNoErrors();
        $job = $instrument->jobs()->sole();
        $this->put(route('calibration.jobs.measurements', $job), $this->sheet($job, $this->weights()))->assertSessionHasNoErrors();
        $this->step($job, 'submit')->assertSessionHasNoErrors();
        $this->assertSame($job->id, $item->fresh()->equipmentControl->active_calibration_job_id);
        $this->actingAs($reviewer);
        $this->step($job, 'issue')->assertSessionHasNoErrors();
        $this->assertSame('pass', $job->certificates()->sole()->payload['conformity']);
        $this->assertSame($job->certificates()->sole()->id, $item->refresh()->equipmentControl->certificate_id);

        return $item;
    }

    public function test_internal_order_keeps_a_monthly_interval_on_the_maintenance_record(): void
    {
        $this->travelTo(today()->setDate(2028, 1, 31)->setTime(12, 0));
        MaintenanceCategory::query()->firstOrCreate(['code' => 'CAL_INT'], ['name' => 'Calibração interna']);
        $item = $this->issueInternalOrder(1, $this->member([...self::ALL, 'view_maintenance_tasks', 'add_maintenance_tasks', 'edit_maintenance_tasks']));
        $control = $item->equipmentControl;
        $task = $item->maintenance_tasks()->sole();
        $this->assertNull($control->active_calibration_job_id);
        $this->assertSame('approved', $control->calibration_disposition);
        $this->assertSame('verification', $control->state);
        $this->assertFalse($item->is_metrologically_ready);
        $this->assertSame('2028-02-29', $item->next_calibration_date->toDateString());
        $this->assertSame('months', $task->periodicity_unit);
        $this->assertSame(1, (int) $task->periodicity);
        $this->assertSame('2028-02-29', $task->due_date->toDateString());
        $this->assertSame('2028-03-29', $task->next_date->toDateString());
        $this->assertSame($task->id, $control->latestCalibration()['task_id']);
        $this->assertSame(['receive', 'calibration'], array_column($control->events, 'operation'));
    }

    public function test_pass_without_a_configured_interval_waits_for_review_and_closes_the_active_order_only_on_issue(): void
    {
        $item = $this->issueInternalOrder(null, $this->member());
        $control = $item->equipmentControl;
        $this->assertSame('pending', $control->calibration_disposition);
        $this->assertNull($control->active_calibration_job_id);
        $this->assertNull($item->fresh()->next_calibration_date);
        $this->assertFalse($item->fresh()->is_metrologically_ready);
    }

    public function test_internal_instrument_search_uses_serial_and_prefills_identity_only_with_inventory_access(): void
    {
        $item = $this->internalItem();
        $item->update(['model' => 'B-10', 'serial_number' => 'SN-7788', 'brand' => 'Padrão', 'location' => 'Sala 1', 'internal_code' => 'LAB-47']);
        $this->actingAs($this->member());
        $url = route('calibration.instruments.equipment', ['q' => 'SN-7788']);
        $this->getJson($url)->assertOk()->assertJsonCount(0);
        $this->actingAs($this->member([...self::ALL, 'view_iequipments']));
        $this->getJson($url)->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $item->id)
            ->assertJsonPath('0.serial_number', 'SN-7788')->assertJsonPath('0.location', 'Sala 1')
            ->assertJsonPath('0.model', 'B-10')->assertJsonMissingPath('0.metrological_traceability_reference');
        $item->equipmentControl()->create(['lab_id' => $this->lab->id, 'state' => 'retired']);
        $this->getJson($url)->assertOk()->assertJsonCount(0);
    }

    public function test_a_mixed_or_stale_reception_never_changes_the_labs_equipment(): void
    {
        $this->actingAs($this->member());
        $item = $this->internalItem();
        $procedure = CalibrationProcedure::factory()->create(['lab_id' => $this->lab->id]);
        $customer = Customer::query()->create(['name' => 'Cliente '.fake()->unique()->numerify('#####')]);
        $lab = CalibrationInstrument::factory()->create(['lab_id' => $this->lab->id, 'inventory_item_id' => $item->id, 'customer_id' => null]);
        $external = CalibrationInstrument::factory()->create(['lab_id' => $this->lab->id, 'customer_id' => $customer->id]);
        $entry = fn (CalibrationInstrument $instrument): array => ['calibration_instrument_id' => $instrument->id, 'calibration_procedure_id' => $procedure->id];
        $order = ['received_at' => today()->toDateString(), 'site' => 'laboratory', 'conformity_requested' => true, 'interval_agreed' => false];
        $url = route('calibration.jobs.store');
        $this->post($url, [...$order, 'items' => [$entry($lab), $entry($external)]])->assertSessionHasErrors('items');
        $this->post($url, [...$order, 'items' => [$entry($lab)], 'customer_id' => $customer->id])->assertSessionHasErrors('items');
        $this->post($url, [...$order, 'items' => [$entry($external)], 'customer_id' => null])->assertSessionHasErrors('items');
        $this->assertNull($item->fresh()->equipmentControl);
        $this->assertFalse(CalibrationJob::query()->where('lab_id', $this->lab->id)->exists());
    }

    public function test_a_backdated_renewal_never_rewrites_the_saved_sheet_during_review(): void
    {
        $this->actingAs($this->member());
        $standard = $this->weights();
        $job = $this->job();
        $first = $standard->certificates()->sole();
        $this->put(route('calibration.jobs.measurements', $job), $this->sheet($job, $standard))->assertSessionHasNoErrors();
        $snapshot = $job->refresh()->reference_snapshot;
        $results = $job->results;
        $this->step($job, 'submit')->assertSessionHasNoErrors();
        $renewal = CalibrationStandardCertificate::factory()->create(['calibration_standard_id' => $standard->id, 'calibrated_at' => today()->subDays(2)]);
        $this->step($job, 'issue')->assertSessionHasErrors('certificate');
        $this->assertSame($snapshot, $job->refresh()->reference_snapshot);
        $this->assertSame($results, $job->results);
        $this->get(route('calibration.jobs.show', $job))->assertInertia(fn (Assert $p) => $p
            ->where('standards.0.certificate.id', $first->id)->has('missing', 1));
        $this->step($job, 'return', ['reason' => 'Rever a identificação do padrão.'])->assertSessionHasNoErrors();
        $this->put(route('calibration.jobs.measurements', $job), $this->sheet($job->refresh(), $standard, [
            'reference_versions' => [$standard->id => $snapshot[0]['version']],
        ]))->assertSessionHasErrors('reference_versions');
        $this->put(route('calibration.jobs.measurements', $job), $this->sheet($job->refresh(), $standard))->assertSessionHasNoErrors();
        $this->step($job, 'submit')->assertSessionHasNoErrors();
        $this->step($job, 'issue')->assertSessionHasNoErrors();
        $issued = $job->certificates()->sole();
        $this->assertSame($renewal->id, $issued->payload['standards'][0]['chain'][0]['id']);
        $this->assertTrue($issued->isIntact());
    }

    public function test_an_investigation_suspends_delivery_printing_and_public_confirmation_without_rewriting_the_signed_record(): void
    {
        $operator = $this->member();
        $job = $this->issued($operator, $this->member());
        $issued = $job->certificates()->sole();
        $reference = $job->standardCertificates()->sole();
        $this->actingAs($operator)->postJson(route('calibration.trace.alert', $reference), [
            'context_lab_id' => $this->lab->id, 'revision' => $reference->revision(), 'owner_id' => $operator->id,
            'due_on' => today()->addDays(3)->toDateString(), 'reason' => 'Aviso do laboratório emissor.',
        ])->assertRedirect();
        $this->get(route('calibration.verify', $issued->verification_code))->assertInertia(fn (Assert $p) => $p
            ->where('certificate.status', 'review')->missing('certificate.standards')->missing('certificate.reason'));
        $this->get(route('calibration.certificates.pdf', $issued))->assertConflict();
        $this->get(route('calibration.labels', ['jobs' => [$job->id]]))->assertConflict();
        $this->get(route('calibration.jobs.index'))->assertInertia(fn (Assert $p) => $p->where('jobs.data.0.certificate.held', true));
        $this->get(route('calibration.instruments.show', $job->instrument))->assertInertia(fn (Assert $p) => $p->where('jobs.0.certificate.held', true));
        $this->step($job, 'deliver', ['receiver' => 'Cliente'])->assertSessionHasErrors('certificate');
        $this->assertTrue($issued->refresh()->isIntact());
        $this->assertSame('issued', $job->refresh()->status);
        $this->step($job, 'amend', ['reason' => 'Nova medição.'])->assertSessionHasNoErrors();
        $this->put(route('calibration.jobs.measurements', $job), $this->sheet($job->refresh(), $this->weights()))->assertSessionHasNoErrors();
        $this->assertSame(0, $reference->jobs()->count());
        $this->get(route('calibration.standards.show', $reference->standard))->assertInertia(fn (Assert $p) => $p
            ->where('usage.issued.0.number', $issued->number)->where('jobs.0.number', $job->number));
        $this->get(route('calibration.certificates.pdf', $issued))->assertConflict();
    }

    public function test_an_internal_source_must_match_the_equipment_and_its_void_opens_a_trace_investigation(): void
    {
        $author = $this->member([...self::ALL, 'view_iequipments']);
        $reviewer = $this->member([...self::ALL, 'view_iequipments']);
        $item = $this->internalItem();
        $instrument = CalibrationInstrument::factory()->create(['lab_id' => $this->lab->id, 'inventory_item_id' => $item->id, 'customer_id' => null]);
        $job = $this->issued($author, $reviewer, ['calibration_instrument_id' => $instrument->id, 'interval_agreed' => true]);
        $source = $job->certificates()->sole();
        $standard = CalibrationStandard::factory()->create(['lab_id' => $this->lab->id, 'inventory_item_id' => $item->id, 'serial_number' => $instrument->serial_number, 'kind' => CalibrationStandard::SCALE])->refresh();
        $groups = $this->actingAs($author)->get(route('calibration.standards.show', $standard))->assertOk()->viewData('page')['props']['sources'][0]['groups'];
        $published = (new CalibrationCertificateDocument($source))->rows('as_found')[0];
        $this->assertEquals(CalibrationEngine::number($published['second']), $groups[0]['values'][0]['nominal']);
        $this->assertEquals(CalibrationEngine::number($published['first']), $groups[0]['values'][0]['value']);
        $data = [
            'origin' => 'internal', 'source_certificate_id' => $source->id, 'context_lab_id' => $this->lab->id, 'revision' => $standard->revision(),
            'number' => $source->number, 'issuer' => $source->payload['laboratory']['name'], 'method' => 'Comparação PC-21',
            'calibrated_at' => $source->payload['job']['calibrated_at'], 'due_at' => $source->payload['next_calibration_at'],
            'drift' => 0.00001, 'coverage_factor' => $groups[0]['coverage_factor'], 'values' => $groups[0]['values'],
        ];
        $other = $this->weights();
        $this->actingAs($author)->post(route('calibration.standards.certificates.store', $other), ['revision' => $other->refresh()->revision()] + $data)
            ->assertSessionHasErrors('source_certificate_id');
        $wrong = $data;
        $wrong['values'][0]['uncertainty'] *= 0.5;
        $this->post(route('calibration.standards.certificates.store', $standard), $wrong)->assertSessionHasErrors('values');
        $this->post(route('calibration.standards.certificates.store', $standard), $data)->assertSessionHasNoErrors();
        $cert = $standard->certificates()->sole();
        $this->actingAs($reviewer)->postJson(route('calibration.standards.certificates.review', [$standard, $cert]), [
            'decision' => 'approved', 'review_note' => 'Dados confirmados com o original.', 'revision' => $cert->revision(), 'context_lab_id' => $this->lab->id,
        ])->assertRedirect();
        $this->assertSame($job->standardCertificates()->sole()->id, $cert->parents()->sole()->id);
        $this->step($job, 'void', ['reason' => 'Origem a corrigir.'])->assertSessionHasNoErrors();
        $this->assertSame('open', $cert->issues()->sole()->state);
        $this->assertSame('held', $item->fresh()->equipmentControl->state);
    }

    public function test_a_drift_baseline_is_retained_and_can_put_the_signed_work_under_investigation(): void
    {
        $operator = $this->member();
        $this->actingAs($operator);
        $standard = $this->weights();
        $baseline = $standard->certificates()->sole();
        $latest = CalibrationStandardCertificate::factory()->create([
            'calibration_standard_id' => $standard->id, 'calibrated_at' => today()->subWeek(),
        ]);
        $job = $this->job();
        $this->put(route('calibration.jobs.measurements', $job), $this->sheet($job, $standard))->assertSessionHasNoErrors();
        $this->step($job, 'submit')->assertSessionHasNoErrors();
        $this->step($job, 'issue')->assertSessionHasNoErrors();
        $issued = $job->certificates()->sole();
        $this->assertSame($latest->id, $issued->payload['standards'][0]['certificate']['id']);
        $this->assertSame($baseline->id, $issued->payload['standards'][0]['drift_source']['id']);
        $this->assertDatabaseHas('calibration_trace_uses', ['issued_id' => $issued->id, 'reference_id' => $baseline->id, 'purpose' => 'Estimativa da deriva']);
        $this->postJson(route('calibration.trace.alert', $baseline), [
            'context_lab_id' => $this->lab->id, 'revision' => $baseline->revision(), 'owner_id' => $operator->id,
            'due_on' => today()->addDays(3)->toDateString(), 'reason' => 'A referência usada para a deriva deve ser revista.',
        ])->assertRedirect();
        $this->assertSame([$issued->id], $baseline->issues()->sole()->affected['issued']);
        $this->get(route('calibration.jobs.show', $job))->assertInertia(fn (Assert $p) => $p
            ->where('certificates.0.held', true)->where('certificates.0.holds.0.number', $baseline->number)
            ->where('certificates.0.holds.0.url', route('calibration.standards.show', ['standard' => $standard->id, 'certificate' => $baseline->id])));
        $this->get(route('calibration.certificates.pdf', $issued))->assertConflict();
        $this->get(route('calibration.standards.show', $standard))->assertInertia(fn (Assert $p) => $p
            ->where('certificates.0.drift_source.number', $baseline->number)
            ->where('standard.problem', fn (string $message): bool => str_contains($message, 'deriva')));
        $this->assertTrue($issued->refresh()->isIntact());
    }

    public function test_a_suspended_certificate_can_still_be_voided_during_an_unfinished_amendment(): void
    {
        $reviewer = $this->member();
        $operator = $this->member(['view_calibrations', 'edit_calibrations']);
        $job = $this->issued($operator, $reviewer);
        $issued = $job->certificates()->sole();
        $reference = $job->standardCertificates()->sole();
        $this->step($job, 'amend', ['reason' => 'Repetir com outra referência.'])->assertSessionHasNoErrors();
        $this->postJson(route('calibration.trace.alert', $reference), [
            'context_lab_id' => $this->lab->id, 'revision' => $reference->revision(), 'owner_id' => $reviewer->id,
            'due_on' => today()->addDays(3)->toDateString(), 'reason' => 'Certificado de origem inválido.',
        ])->assertRedirect();

        $reason = ['reason' => 'Sem condições para repetir a medição.'];
        $this->actingAs($operator);
        $this->step($job, 'void', $reason)->assertForbidden();
        $this->actingAs($reviewer);
        $this->step($job, 'void', ['revision' => $job->revision, ...$reason])->assertSessionHasErrors('revision');
        $this->assertSame('issued', $issued->refresh()->status);
        $this->step($job, 'void', $reason)->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $job->refresh()->status);
        $this->assertNull($job->amendment_reason);
        $this->assertSame('voided', $issued->refresh()->status);
        $this->assertTrue($issued->isIntact());
        $this->assertSame('open', $reference->issues()->sole()->state);
        $this->get(route('calibration.verify', $issued->verification_code))->assertInertia(fn (Assert $p) => $p
            ->where('certificate.status', 'voided'));
        $this->step($job, 'void', $reason)->assertSessionHasErrors('status');

        $first = $this->job();
        $this->put(route('calibration.jobs.measurements', $first), $this->sheet($first, $this->weights()))->assertSessionHasNoErrors();
        $this->step($first, 'void', $reason)->assertSessionHasErrors('certificate');
        $this->assertSame('measuring', $first->refresh()->status);
    }

    public function test_a_received_order_is_replanned_and_unused_resources_are_put_away(): void
    {
        $this->actingAs($this->member());
        $job = $this->job();
        $plan = [
            'revision' => $job->revision, 'calibration_procedure_id' => $job->calibration_procedure_id, 'received_at' => today()->toDateString(),
            'due_at' => today()->addDays(9)->toDateString(), 'site' => 'customer', 'customer_reference' => 'NE 901', 'conformity_requested' => false, 'interval_agreed' => false,
        ];
        $this->put(route('calibration.jobs.update', $job), $plan)->assertSessionHasErrors('site_address');
        $this->put(route('calibration.jobs.update', $job), [...$plan, 'site_address' => 'Viana'])->assertSessionHasNoErrors();
        $this->assertSame(['NE 901', 'Viana'], [$job->refresh()->customer_reference, $job->site_address]);
        $this->put(route('calibration.jobs.update', $job), [...$plan, 'site_address' => 'Viana'])->assertSessionHasErrors('revision');

        $this->post(route('calibration.procedures.retire', $job->procedure))->assertSessionHasNoErrors();
        $this->assertSame('retired', $job->procedure()->sole()->status);

        $this->delete(route('calibration.instruments.destroy', $job->instrument))->assertSessionHasErrors('instrument');
        $unused = CalibrationInstrument::factory()->create(['lab_id' => $this->lab->id]);
        $this->delete(route('calibration.instruments.destroy', $unused))->assertRedirect(route('calibration.instruments.index'))->assertSessionHasNoErrors();
        $this->assertSoftDeleted($unused);
    }

    public function test_a_standard_leaves_service_only_with_a_reason(): void
    {
        $this->actingAs($this->member());
        $standard = $this->weights()->refresh();
        $retired = array_key_last(array_diff_key(CalibrationStandard::STATUSES, ['active' => true]));
        $values = [...$standard->only(['code', 'name', 'discipline', 'kind', 'unit', 'serial_number']), 'context_lab_id' => $this->lab->id, 'status' => $retired];
        $save = fn (array $changes) => $this->put(route('calibration.standards.update', $standard), ['revision' => $standard->refresh()->revision(), ...$values, ...$changes]);

        $save([])->assertSessionHasErrors('status_reason');
        $save(['status_reason' => 'Riscado no transporte.', 'unit' => 'kg'])->assertSessionHasErrors('unit');
        $save(['status_reason' => 'Riscado no transporte.'])->assertSessionHasNoErrors();
        $this->assertSame([$retired, 'Riscado no transporte.'], [$standard->refresh()->status, $standard->status_reason]);
    }
}
