<?php

namespace Tests\Feature;

use App\Exports\LaboratoryReportExport;
use App\Jobs\DeliverScheduledReport;
use App\Jobs\SendScheduledReports;
use App\Mail\ScheduledReportMail;
use App\Models\Analysis;
use App\Models\CalibrationCertificate;
use App\Models\CalibrationInstrument;
use App\Models\CalibrationJob;
use App\Models\CollectionProduct;
use App\Models\Customer;
use App\Models\Department;
use App\Models\EnvironmentalCondition;
use App\Models\InventoryItem;
use App\Models\InventoryItemWarehouse;
use App\Models\InventoryUnit;
use App\Models\ItemCategory;
use App\Models\LabCode;
use App\Models\Product;
use App\Models\QualityCertificate;
use App\Models\QualityObjective;
use App\Models\QualityObjectiveMeasurement;
use App\Models\QualityRiskMeasure;
use App\Models\ReagentConsumption;
use App\Models\ReportSchedule;
use App\Models\Result;
use App\Models\Sample;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\VAPNonConformity;
use App\Models\VAPProposal;
use App\Models\VAPProposalTemplate;
use App\Models\VAPSampleEntry;
use App\Models\Warehouse;
use App\Support\Agents\AgentAccess;
use App\Support\Reports\ReportCatalogue;
use App\Support\Reports\ReportDocument;
use App\Support\Reports\ReportPeriod;
use App\Support\Reports\ReportScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Concerns\TalksAsAgent;
use Tests\TestCase;

/** The numbers of each report, who may read them, and what arrives by e-mail. */
class LaboratoryReportsTest extends TestCase
{
    use DatabaseTransactions, TalksAsAgent;

    private VAPLab $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-10 10:00:00');
        $this->lab = VAPLab::factory()->create(['name' => 'Laboratório Central']);
    }

    /** @param  list<string>  $permissions */
    private function member(array $permissions, ?VAPLab $lab = null): User
    {
        $user = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $user->givePermissionTo(array_map(fn (string $name) => Permission::findOrCreate($name, 'web'), $permissions));
        DB::table('lab_user')->insert(['lab_id' => ($lab ?? $this->lab)->id, 'user_id' => $user->id]);
        $this->withSession(['active_lab_id' => ($lab ?? $this->lab)->id]);

        return $user;
    }

    /** @param  list<array<string, mixed>>  $results */
    private function sample(Customer $customer, string $received, ?string $issued = null, ?string $due = null, array $results = [], ?VAPLab $lab = null): QualityCertificate
    {
        $product = Product::query()->firstWhere('name', 'Água tratada') ?? Product::query()->forceCreate(['name' => 'Água tratada']);
        $collection = new CollectionProduct(['customer_id' => $customer->id, 'product_id' => $product->id]);
        $collection->saveQuietly();
        VAPSampleEntry::factory()->createQuietly(['lab_id' => ($lab ?? $this->lab)->id, 'customer_id' => $customer->id, 'collection_product_id' => $collection->id, 'received_at' => $received, 'client_submitted_info' => array_filter(['report_due_on' => $due])]);
        $code = new LabCode(['collection_id' => $collection->id, 'code' => '26/10/'.$collection->id, 'cl_month' => '2026', 'codeable_type' => (new Analysis)->getMorphClass()]);
        $code->saveQuietly();
        $sample = (new Sample)->forceFill(['cl_id' => $code->id, 'sample_month' => '2026']);
        $sample->saveQuietly();
        foreach ($results as $result) {
            (new Result)->forceFill(['code_id' => $code->id, 'sample_id' => $sample->id, 'parameter_label' => 'Turvação', 'unit_label' => 'NTU', 'max_ref_value' => '5', 'approved_date' => '2026-10-15 09:00:00', ...$result])->saveQuietly();
        }
        $certificate = new QualityCertificate(['customer_id' => $customer->id, 'product_id' => $product->id, 'code' => 'BA-'.$collection->id, 'collection_id' => $collection->id, 'cl_id' => $code->id]);
        $certificate->forceFill(['validated_at' => $issued])->saveQuietly();

        return $certificate;
    }

    /** @return array<string, mixed> */
    private function report(string $key, User $reader, ?int $customer = null, string $preset = 'last_month'): array
    {
        $reports = app(ReportCatalogue::class);

        return $reports->run($reports->find($reader, $key), new ReportScope($reader, $this->lab->id, ReportPeriod::preset($preset), $customer));
    }

    /** @param  array<string, mixed>  $report */
    private function figure(array $report, string $label, string $part = 'value'): mixed
    {
        return collect($report['figures'])->firstWhere('label', $label)[$part];
    }

    /** @param  array<string, mixed>  $report */
    private function table(array $report, string $title): array
    {
        return collect($report['tables'])->firstWhere('title', $title)['rows'];
    }

    public function test_a_period_is_compared_with_the_same_stretch_before_it(): void
    {
        $today = CarbonImmutable::parse('2026-11-10');
        $dates = fn (ReportPeriod $period): array => $period->dates();

        $this->assertSame(['2026-10-01', '2026-10-31'], $dates(ReportPeriod::preset('last_month', $today)));
        $this->assertSame(['2026-09-01', '2026-09-30'], $dates(ReportPeriod::preset('last_month', $today)->before()));
        $this->assertSame(['2026-10-01', '2026-10-10'], $dates(ReportPeriod::preset('this_month', $today)->before()));
        $this->assertSame(['2026-04-01', '2026-06-30'], $dates(ReportPeriod::preset('last_quarter', $today)->before()));
        $this->assertSame(['2025-01-01', '2025-11-10'], $dates(ReportPeriod::preset('this_year', $today)->before()));
        $this->assertSame(['2026-07-01', '2026-08-10'], $dates(ReportPeriod::preset('this_quarter', $today)->before()));
        $this->assertSame(['2026-10-26', '2026-11-01'], $dates(ReportPeriod::preset('last_week', $today)->before()));
        $this->assertSame(['2026-02-01', '2026-02-28'], $dates(ReportPeriod::between('2026-03-01', '2026-03-31')->before()));
        $this->assertSame(['2026-03-07', '2026-03-10'], $dates(ReportPeriod::between('2026-03-11', '2026-03-14')->before()));

        $this->assertSame('Outubro de 2026', ReportPeriod::preset('last_month', $today)->label());
        $this->assertSame('Julho a Setembro de 2026', ReportPeriod::preset('last_quarter', $today)->label());
        $this->assertSame('Ano de 2025', ReportPeriod::preset('last_year', $today)->label());
        $this->assertSame(['01/10', '05/10', '12/10', '19/10', '26/10'], array_values(ReportPeriod::preset('last_month', $today)->steps()));
        $this->assertCount(12, ReportPeriod::preset('last_year', $today)->steps());
    }

    public function test_activity_counts_what_came_in_went_out_and_how_long_it_took(): void
    {
        $customer = Customer::create(['name' => 'Águas do Sul']);
        $this->sample($customer, '2026-10-02 09:00', '2026-10-06 09:00', '2026-10-07');
        $this->sample($customer, '2026-10-03 09:00', '2026-10-13 09:00', '2026-10-08');
        $this->sample($customer, '2026-09-20 09:00', '2026-09-22 09:00');
        $this->sample($customer, '2026-10-20 09:00', null, '2026-11-01');
        $this->sample($customer, '2026-10-21 09:00', '2026-10-22 09:00', null, [], VAPLab::factory()->create());

        $report = $this->report('activity', $this->member(['view_samples']));

        $this->assertSame([3, 1], [$this->figure($report, 'Amostras recebidas'), $this->figure($report, 'Amostras recebidas', 'before')]);
        $this->assertSame([2, 1], [$this->figure($report, 'Boletins emitidos'), $this->figure($report, 'Boletins emitidos', 'before')]);
        $this->assertSame([7.0, 2.0, 'worse'], [$this->figure($report, 'Tempo até ao boletim'), $this->figure($report, 'Tempo até ao boletim', 'before'), $this->figure($report, 'Tempo até ao boletim', 'direction')]);
        $this->assertSame(50.0, $this->figure($report, 'Emitidos no prazo'));
        $this->assertSame(1, $this->figure($report, 'Por emitir hoje'));
        $this->assertStringContainsString('1 amostra passou o prazo', implode(' ', array_column($report['findings'], 'text')));
        $this->assertSame([['name' => 'Águas do Sul', 'received' => 3, 'issued' => 2, 'days' => 7.0, 'late' => 1]], $this->table($report, 'Por cliente'));
        $this->assertSame([3, 2], array_map(fn (array $series): int => array_sum($series['data']), $report['charts'][0]['series']));
    }

    public function test_conformity_and_the_summary_of_a_customer_judge_each_result_by_its_limit(): void
    {
        $south = Customer::create(['name' => 'Águas do Sul']);
        $north = Customer::create(['name' => 'Águas do Norte']);
        $this->sample($south, '2026-10-02', '2026-10-16 09:00', null, [['approved_value' => '9,0'], ['approved_value' => '7.0'], ['approved_value' => '1.2'], ['approved_value' => '<1'], ['approved_value' => '3', 'max_ref_value' => null, 'parameter_label' => 'Cor']]);
        $this->sample($north, '2026-10-02', '2026-10-16 09:00', null, [['approved_value' => '2'], ['approved_value' => '99', 'approved_date' => '2026-09-01']]);
        $this->sample($south, '2026-10-02', null, null, [['approved_value' => '88']], VAPLab::factory()->create());
        $reader = $this->member(['view_results', 'view_customers']);

        $report = $this->report('conformity', $reader);
        $this->assertSame([6, 5, 2, 60.0], array_map(fn (string $label): mixed => $this->figure($report, $label), ['Resultados aprovados', 'Comparados com limites', 'Fora dos limites', 'Conformes']));
        $this->assertSame(1, $this->figure($report, 'Fora dos limites', 'before'));
        $this->assertSame(['Turvação', 5, 2, 40.0], array_values(array_intersect_key($this->table($report, 'Por parâmetro')[0], array_flip(['name', 'judged', 'outside', 'share']))));
        $this->assertCount(2, $this->table($report, 'Resultados fora dos limites'));

        $own = $this->report('customer', $reader, $south->id);
        $this->assertSame('Águas do Sul', $own['customer']['name']);
        $this->assertSame([1, 5, 2], array_map(fn (string $label): mixed => $this->figure($own, $label), ['Boletins emitidos', 'Resultados', 'Fora dos limites']));
        $line = collect($this->table($own, 'Evolução por parâmetro'))->firstWhere('parameter', 'Turvação');
        $this->assertSame([4, 1.2, 7.0, 9.0, '≤ 5', 2, [9.0, 7.0, 1.2]], [$line['tests'], $line['lowest'], $line['middle'], $line['highest'], $line['limit'], $line['outside'], $line['trend']]);
        $this->assertStringNotContainsString('Norte', json_encode($own, JSON_UNESCAPED_UNICODE));
    }

    public function test_quality_reports_show_period_targets_separately_from_live_follow_up_and_respect_indicator_access(): void
    {
        $reader = $this->member(['view_occurrences']);
        $lab = ['lab_id' => $this->lab->id];
        $objective = QualityObjective::factory()->create([...$lab, 'owner_id' => $reader->id, 'title' => 'Entregas no prazo', 'starts_on' => '2026-09-10']);
        foreach (['2026-09-01' => 80, '2026-10-01' => 98.125, '2026-11-01' => 72] as $month => $value) {
            QualityObjectiveMeasurement::factory()->create([...$lab, 'objective_id' => $objective->id, 'period_start' => $month, 'value' => $value]);
        }
        QualityObjective::factory()->create([...$lab, 'source' => 'samples_on_time', 'title' => 'Prazo de amostras', 'starts_on' => '2026-10-01']);
        QualityObjective::factory()->create(['title' => 'Outro laboratório']);
        QualityRiskMeasure::factory()->create([...$lab, 'due_on' => '2026-10-04', 'completed_at' => '2026-10-04 18:00']);
        $report = $this->report('quality', $reader);
        $indicators = collect($this->table($report, 'Indicadores'))->pluck('detail', 'name');
        $this->assertSame('1 de 1', $indicators['Medidas de riscos e oportunidades no prazo']);
        $this->assertTrue($indicators->has('Acções correctivas executadas no prazo'));
        $this->assertTrue($indicators->has('Decisões da gestão executadas no prazo'));
        $this->assertFalse($indicators->has('Amostras concluídas no prazo'));
        $this->assertFalse($indicators->has('Satisfação dos clientes'));
        $this->assertFalse($indicators->has('Avaliações com pontuação baixa'));
        $authorised = $this->report('quality', $this->member(['view_occurrences', 'view_ratings']));
        $names = array_column($this->table($authorised, 'Indicadores'), 'name');
        $this->assertContains('Satisfação dos clientes', $names);
        $this->assertContains('Avaliações com pontuação baixa', $names);
        $rows = $this->table($report, 'Objectivos da qualidade');
        $this->assertCount(1, $rows);
        $this->assertSame($objective->url(), $rows[0]['url']);
        $this->assertSame('≥ 95 %', $rows[0]['target']);
        $this->assertSame('98,125 %', $rows[0]['last']);
        $this->assertSame('1 de 1', $rows[0]['met']);
        $this->assertStringContainsString('1 desvio em aberto', $rows[0]['follow']);
        $this->actingAs($reader);
        $this->get(route('laboratory-reports.pdf', ['report' => 'quality']))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get(route('laboratory-reports.excel', ['report' => 'quality']))->assertOk();
    }

    public function test_quality_and_calibration_follow_their_own_records(): void
    {
        foreach ([['2026-10-05', '2026-10-09', 'resolved'], ['2026-10-12', null, 'opened'], ['2026-09-10', null, 'in_progress']] as $index => [$at, $resolved, $status]) {
            VAPNonConformity::query()->create(['lab_id' => $this->lab->id, 'nc_number' => 'NC-R-'.$index, 'title' => 'Desvio '.$index, 'description' => 'x', 'status' => $status, 'severity' => $index === 1 ? 'critical' : 'low', 'category' => 'quality', 'reported_by' => 'Eva', 'reported_at' => $at, 'due_date' => '2026-10-20', 'resolved_at' => $resolved]);
        }
        $quality = $this->report('quality', $this->member(['view_occurrences']));
        $this->assertSame([2, 1, 4.0, 2], array_map(fn (string $label): mixed => $this->figure($quality, $label), ['Não conformidades abertas', 'Resolvidas', 'Tempo até resolver', 'Fora do prazo hoje']));
        $this->assertStringContainsString('1 não conformidade crítica', implode(' ', array_column($quality['findings'], 'text')));
        // Figures from records this person may not open are left out.
        $this->assertNotContains('Amostras concluídas no prazo', array_column($this->table($quality, 'Indicadores'), 'name'));

        $instrument = CalibrationInstrument::factory()->create(['lab_id' => $this->lab->id]);
        $job = CalibrationJob::factory()->create(['lab_id' => $this->lab->id, 'calibration_instrument_id' => $instrument->id, 'received_at' => '2026-10-01', 'due_at' => '2026-10-10', 'status' => CalibrationJob::ISSUED, 'results' => ['conformity' => 'fail']]);
        CalibrationCertificate::factory()->create(['lab_id' => $this->lab->id, 'calibration_job_id' => $job->id, 'issued_at' => '2026-10-07 12:00']);
        $calibration = $this->report('calibration', $this->member(['view_calibrations']));
        $this->assertSame([1, 1, 6.0, 100.0, 1], array_map(fn (string $label): mixed => $this->figure($calibration, $label), ['Instrumentos recebidos', 'Certificados emitidos', 'Da recepção ao certificado', 'Emitidos no prazo', 'Não cumpriam a tolerância']));
    }

    public function test_each_person_is_offered_the_reports_they_may_read_and_no_other(): void
    {
        $reader = $this->member(['view_samples']);
        $this->actingAs($reader)->get(route('laboratory-reports.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('LaboratoryReports/Index')->has('reports', 1)->where('reports.0.key', 'activity')->where('customers', []));
        $this->actingAs($reader)->get(route('laboratory-reports.show', ['report' => 'activity', 'period' => 'last_quarter']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('LaboratoryReports/Show')->where('period.label', 'Julho a Setembro de 2026')->has('content.figures', 5));
        foreach (['show', 'pdf', 'excel'] as $door) {
            $this->actingAs($reader)->get(route('laboratory-reports.'.$door, 'conformity'))->assertForbidden();
            $this->actingAs($reader)->get(route('laboratory-reports.'.$door, 'nada'))->assertNotFound();
        }
        $this->actingAs($reader)->get(route('laboratory-reports.show', ['report' => 'activity', 'from' => '2020-01-01', 'to' => '2026-01-01']))->assertSessionHasErrors('to');
        $this->actingAs($reader)->get(route('laboratory-reports.show', ['report' => 'activity', 'from' => '2026-01-01', 'to' => '2030-01-01']))->assertSessionHasErrors('to');
    }

    public function test_a_customer_of_another_laboratory_cannot_be_asked_for(): void
    {
        $elsewhere = Customer::create(['name' => 'De outro']);
        $this->sample($elsewhere, '2026-10-02', null, null, [['approved_value' => '9']], VAPLab::factory()->create());
        $reader = $this->member(['view_results', 'view_customers']);

        $this->actingAs($reader)->get(route('laboratory-reports.show', 'customer'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('content', null)->where('customers', []));
        $this->actingAs($reader)->get(route('laboratory-reports.show', ['report' => 'customer', 'customer_id' => $elsewhere->id]))->assertStatus(422);
    }

    public function test_every_report_is_written_on_screen_on_paper_and_in_a_workbook(): void
    {
        $customer = Customer::create(['name' => '=Águas do Sul']);
        $this->sample($customer, '2026-10-02', '2026-10-16 09:00', '2026-10-10', [['approved_value' => '9.0'], ['approved_value' => '1.2']]);
        $admin = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $admin->id]);
        $this->withSession(['active_lab_id' => $this->lab->id]);

        foreach (app(ReportCatalogue::class)->all() as $key => $report) {
            $asked = ['report' => $key, ...($report->needsCustomer() ? ['customer_id' => $customer->id] : [])];
            $this->actingAs($admin)->get(route('laboratory-reports.show', $asked))->assertOk()->assertInertia(fn (Assert $page) => $page->where('content.key', $key)->has('content.figures.0'));
            $pdf = $this->actingAs($admin)->get(route('laboratory-reports.pdf', $asked))->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringStartsWith('%PDF', $pdf->getContent(), $key);
            $this->actingAs($admin)->get(route('laboratory-reports.excel', $asked))->assertOk();
        }

        $content = $this->report('customer', $admin, $customer->id);
        $summary = (new LaboratoryReportExport($content, 'Laboratório Central'))->sheets()[0]->array();
        $this->assertContains(['Cliente', "'=Águas do Sul"], $summary);
        $mail = (new ScheduledReportMail([...$content, 'findings' => [['text' => '[Clique](https://mau.test) <b>já</b>', 'tone' => 'bad']]], 'Laboratório Central', 'r.pdf', '%PDF'))->render();
        $this->assertStringNotContainsString('href="https://mau.test"', $mail);
        $this->assertStringContainsString('(Clique)(https://mau.test) bjá/b', $mail);
        $path = tempnam(sys_get_temp_dir(), 'report');
        file_put_contents($path, Excel::raw(new LaboratoryReportExport($this->report('activity', $admin), 'Laboratório Central'), \Maatwebsite\Excel\Excel::XLSX));
        $book = IOFactory::load($path);
        $this->assertSame(['Resumo', 'Por cliente', 'Por produto'], $book->getSheetNames());
        $this->assertSame("'=Águas do Sul", $book->getSheetByName('Por cliente')->getCell('A2')->getValue());
        $this->assertSame(1, (int) $book->getSheetByName('Por cliente')->getCell('B2')->getValue());
        unlink($path);
        $this->assertSame('resumo-de-um-cliente-aguas-do-sul-2026-10-01-2026-10-31.pdf', (new ReportDocument($content, 'x', 'y'))->filename('pdf'));
    }

    public function test_a_scheduled_report_reads_one_laboratory_even_without_a_page_around_it(): void
    {
        $customer = Customer::create(['name' => 'Águas do Sul']);
        $this->sample($customer, '2026-10-02', '2026-10-06', '2026-10-05', [['approved_value' => '9.0']]);
        VAPNonConformity::query()->create(['lab_id' => $this->lab->id, 'nc_number' => 'NC-ISO', 'title' => 'x', 'description' => 'x', 'status' => 'opened', 'severity' => 'critical', 'category' => 'quality', 'reported_by' => 'Eva', 'reported_at' => '2026-10-05']);
        EnvironmentalCondition::query()->forceCreate(['lab_id' => $this->lab->id, 'area' => 'Câmara fria', 'recorded_at' => '2026-10-05 08:00', 'temperature_c' => 12, 'status' => 'critical']);
        EnvironmentalCondition::query()->forceCreate(['lab_id' => $this->lab->id, 'area' => 'Câmara fria', 'recorded_at' => '2026-10-05 14:00', 'temperature_c' => 4, 'status' => 'normal']);
        $admin = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $template = VAPProposalTemplate::query()->create(['name' => 'Modelo', 'content' => '<p>x</p>', 'user_id' => $admin->id, 'is_active' => true]);
        (new VAPProposal)->forceFill(['lab_id' => $this->lab->id, 'customer_id' => $customer->id, 'warehouse_id' => Warehouse::create(['name' => 'ETA', 'customer_id' => $customer->id])->id, 'department_id' => Department::factory()->create()->id, 'user_id' => $admin->id, 'template_id' => $template->id, 'proposal_year' => 2026, 'seq' => 1, 'status' => 'PENDING', 'details' => [], 'sub_total' => 100, 'total' => 100, 'unique_hash' => 'rel-1', 'created_at' => '2026-10-05 09:00'])->saveQuietly();
        CalibrationJob::factory()->create(['lab_id' => $this->lab->id, 'calibration_instrument_id' => CalibrationInstrument::factory()->create(['lab_id' => $this->lab->id])->id, 'received_at' => '2026-10-01', 'due_at' => '2026-10-10']);
        $other = VAPLab::factory()->create();

        $this->assertFalse(request()->attributes->has('sample_laboratory_id'));
        foreach (app(ReportCatalogue::class)->all()->reject(fn ($report) => $report->needsCustomer()) as $key => $report) {
            $read = fn (int $labId): array => app(ReportCatalogue::class)->run($report, new ReportScope($admin, $labId, ReportPeriod::preset('last_month')));
            $said = fn (array $content): array => array_values(array_filter(array_column($content['figures'], 'value')));
            $this->assertSame([], $said($read($other->id)), $key);
            if (! in_array($key, ['equipment', 'stock'], true)) {
                $this->assertNotSame([], $said($read($this->lab->id)), $key);
            }
        }
    }

    public function test_a_delivery_is_set_up_only_for_people_who_could_open_the_report(): void
    {
        $owner = $this->member(['view_samples']);
        $colleague = $this->member(['view_samples']);
        $barred = $this->member([]);
        $outsider = $this->member(['view_samples'], VAPLab::factory()->create());
        $this->withSession(['active_lab_id' => $this->lab->id]);
        $set = fn (array $values = []) => $this->actingAs($owner)->post(route('laboratory-reports.schedules.store'), ['context_lab_id' => $this->lab->id, 'report' => 'activity', 'frequency' => 'weekly', 'recipient_ids' => [$owner->id, $colleague->id], ...$values]);

        $set(['recipient_ids' => [$barred->id]])->assertSessionHasErrors(['recipient_ids' => $barred->name.': sem acesso a este relatório.']);
        $set(['recipient_ids' => [$outsider->id]])->assertSessionHasErrors('recipient_ids');
        $set(['report' => 'conformity'])->assertSessionHasErrors('report');
        $this->assertSame(0, ReportSchedule::query()->where('lab_id', $this->lab->id)->count());

        $set()->assertSessionHasNoErrors();
        $schedule = ReportSchedule::query()->where('lab_id', $this->lab->id)->sole();
        $this->assertSame('2026-11-16', $schedule->next_run_on->toDateString());

        $this->actingAs($colleague)->put(route('laboratory-reports.schedules.update', $schedule), ['context_lab_id' => $this->lab->id, 'report' => 'activity', 'frequency' => 'monthly', 'recipient_ids' => [$colleague->id]])->assertNotFound();
        $this->actingAs($owner)->put(route('laboratory-reports.schedules.update', $schedule), ['context_lab_id' => $this->lab->id, 'report' => 'activity', 'frequency' => 'monthly', 'recipient_ids' => [$owner->id, $colleague->id]])->assertSessionHasNoErrors();
        $this->assertSame('2026-12-01', $schedule->refresh()->next_run_on->toDateString());

        $this->actingAs($colleague)->delete(route('laboratory-reports.schedules.destroy', $schedule))->assertSessionHasNoErrors();
        $this->assertSame([$owner->id], $schedule->refresh()->recipient_ids);
        $this->actingAs($colleague)->delete(route('laboratory-reports.schedules.destroy', $schedule))->assertNotFound();
        $this->actingAs($owner)->delete(route('laboratory-reports.schedules.destroy', $schedule))->assertSessionHasNoErrors();
        $this->assertModelMissing($schedule);
    }

    public function test_when_a_period_ends_each_person_gets_it_once_and_late_runs_still_cover_the_right_days(): void
    {
        [$owner, $former] = [$this->member(['view_samples']), $this->member([])];
        $this->sample(Customer::create(['name' => 'Águas do Sul']), '2026-10-02 09:00', '2026-10-06 09:00');
        $schedule = ReportSchedule::factory()->create(['lab_id' => $this->lab->id, 'created_by_id' => $owner->id, 'recipient_ids' => [$owner->id, $former->id], 'next_run_on' => '2026-11-01']);
        ReportSchedule::factory()->create(['lab_id' => $this->lab->id, 'created_by_id' => $owner->id, 'next_run_on' => '2026-12-01']);

        Queue::fake();
        (new SendScheduledReports)->handle();
        (new SendScheduledReports)->handle();
        $sent = Queue::pushed(DeliverScheduledReport::class)->where('scheduleId', $schedule->id);
        $this->assertCount(2, $sent);
        $this->assertSame(['2026-10-01', '2026-10-31'], [$sent->first()->from, $sent->first()->to]);
        $this->assertSame('2026-12-01', $schedule->refresh()->next_run_on->toDateString());

        Mail::fake();
        $sent->each(fn (DeliverScheduledReport $job) => app()->call([$job, 'handle']));
        Mail::assertSent(ScheduledReportMail::class, 1);
        Mail::assertSent(ScheduledReportMail::class, function (ScheduledReportMail $mail) use ($owner): bool {
            $html = $mail->render();

            return $mail->hasTo($owner->email) && $mail->envelope()->subject === 'Actividade do laboratório: Outubro de 2026'
                && count($mail->attachments()) === 1 && str_contains($html, 'Amostras recebidas') && str_contains($html, '/laboratory-reports/activity?from=2026-10-01');
        });
        $this->assertStringContainsString($former->name, (string) $schedule->refresh()->last_problem);
        $this->assertNotNull($schedule->last_sent_at);
    }

    public function test_stock_counts_what_was_used_and_what_is_missing(): void
    {
        $reader = $this->member(['view_inventory', 'view_iitems']);
        $category = ItemCategory::query()->create(['name' => 'Reagentes', 'inventory_type' => 'material', 'is_active' => true]);
        $unit = InventoryUnit::query()->create(['code' => 'mL', 'description' => 'Mililitro']);
        $item = InventoryItem::query()->forceCreate(['lab_id' => $this->lab->id, 'name' => 'Ácido nítrico', 'internal_code' => 'R-1', 'category_id' => $category->id, 'unit_id' => $unit->id]);
        $store = InventoryItemWarehouse::query()->forceCreate(['name' => 'Central', 'lab_id' => $this->lab->id]);
        foreach ([['2026-10-05', 10], ['2026-10-12', 15], ['2026-10-20', 5], ['2026-09-02', 8]] as [$date, $used]) {
            (new ReagentConsumption)->forceFill(['reagent_id' => $item->id, 'reagent_name' => $item->name, 'lab_id' => $this->lab->id, 'warehouse_id' => $store->id, 'user_id' => $reader->id, 'quantity_used' => $used, 'date' => $date, 'used_at' => $date])->saveQuietly();
        }

        $report = $this->report('stock', $reader);

        $this->assertSame([3, 1], [$this->figure($report, 'Registos de consumo'), $this->figure($report, 'Registos de consumo', 'before')]);
        $this->assertSame([['name' => 'Ácido nítrico', 'uses' => 3, 'quantity' => 30.0, 'unit' => 'mL', 'before' => 8.0]], $this->table($report, 'Consumo por reagente'));
        $this->assertStringContainsString('mais que duplicou: 30 contra 8 mL', implode(' ', array_column($report['findings'], 'text')));
    }

    public function test_an_agent_reads_the_same_report_its_person_would(): void
    {
        $customer = Customer::create(['name' => 'Águas do Sul']);
        $this->sample($customer, '2026-10-02 09:00', '2026-10-06 09:00', '2026-10-07', [['approved_value' => '9.0']]);
        $key = $this->key($this->person($this->lab, [AgentAccess::USE, 'view_samples']), $this->lab);

        $list = $this->useTool($key, 'run-report');
        $this->assertSame(['activity'], array_column($list['reports'], 'report'));
        $this->assertArrayNotHasKey('customers', $list);

        $read = $this->useTool($key, 'run-report', ['report' => 'activity', 'period' => 'last_month']);
        $this->assertSame(['name' => 'Amostras recebidas', 'value' => '1', 'before' => '0'], $read['figures'][0]);
        $this->assertSame(['Cliente' => 'Águas do Sul', 'Recebidas' => '1', 'Emitidos' => '1', 'Até ao boletim' => '4 d', 'Fora do prazo' => '0'], $read['tables'][0]['rows'][0]);
        $this->assertStringEndsWith('/laboratory-reports/activity/pdf?period=last_month', $read['pdf']);

        $this->assertStringContainsString('não o pode ler', $this->refusedTool($key, 'run-report', ['report' => 'conformity']));
        $this->assertStringContainsString('data final', $this->refusedTool($key, 'run-report', ['report' => 'activity', 'from' => '2026-01-01']));

        $broad = $this->key($this->person($this->lab, [AgentAccess::USE, 'view_results', 'view_customers']), $this->lab);
        $this->assertSame([['id' => $customer->id, 'name' => 'Águas do Sul']], $this->useTool($broad, 'run-report')['customers']);
        $this->assertStringContainsString('é de um cliente', $this->refusedTool($broad, 'run-report', ['report' => 'customer']));
        $this->assertSame('Águas do Sul', $this->useTool($broad, 'run-report', ['report' => 'customer', 'customer_id' => $customer->id])['customer']);
    }
}
