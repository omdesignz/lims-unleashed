<?php

namespace Tests\Feature;

use App\Models\Analysis;
use App\Models\CollectionProduct;
use App\Models\Customer;
use App\Models\DocumentDelivery;
use App\Models\LabCode;
use App\Models\Parameter;
use App\Models\Product;
use App\Models\QualityCertificate;
use App\Models\QualityCertificateRevision;
use App\Models\Result;
use App\Models\Sample;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\VAPSampleEntry;
use App\Models\Warehouse;
use App\Settings\GeneralSettings;
use App\Support\ReportCompleteness;
use App\Support\ReportStudioPdfBuilder;
use App\Support\ResultHistory;
use App\Support\TestReportContent;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\Concerns\TalksAsAgent;
use Tests\TestCase;

/** What the person who signs a certificate sees, and what whoever receives it can confirm. */
class CertificateReviewTest extends TestCase
{
    use DatabaseTransactions;
    use TalksAsAgent;

    private VAPLab $lab;

    private Customer $customer;

    private Warehouse $site;

    private Product $product;

    private Parameter $parameter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = VAPLab::factory()->create();
        $this->customer = Customer::create(['name' => 'Águas do Sul']);
        $this->site = Warehouse::create(['name' => 'Estação 1', 'customer_id' => $this->customer->id, 'email' => 'qualidade@aguas.test', 'address' => 'Rua do Ensaio, 12', 'municipality' => 'Luanda']);
        $this->product = Product::query()->forceCreate(['name' => 'Água tratada']);
        $this->parameter = Parameter::query()->forceCreate(['name' => 'Turvação']);
    }

    /** @param  list<string>  $permissions */
    private function member(array $permissions): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->givePermissionTo(array_map(fn (string $name) => Permission::findOrCreate($name, 'web'), $permissions));
        DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $user->id]);
        $this->withSession(['active_lab_id' => $this->lab->id]);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $entry
     */
    private function certificate(array $result = [], array $values = [], array $entry = []): QualityCertificate
    {
        $collection = new CollectionProduct(['customer_id' => $this->customer->id, 'warehouse_id' => $this->site->id, 'product_id' => $this->product->id, 'collected_by_lab' => $entry['collected_by_lab'] ?? false]);
        $collection->saveQuietly();
        VAPSampleEntry::factory()->createQuietly(['lab_id' => $this->lab->id, 'customer_id' => $this->customer->id, 'warehouse_id' => $this->site->id,
            'collection_product_id' => $collection->id, 'received_at' => '2026-09-28 09:00:00', 'collected_by_lab' => false, 'client_submitted_info' => ['packaging_condition' => 'Frasco selado'], ...$entry]);
        $code = new LabCode(['collection_id' => $collection->id, 'code' => 'LAB-'.Str::uuid(), 'cl_month' => '2026', 'codeable_type' => (new Analysis)->getMorphClass()]);
        $code->saveQuietly();
        $sample = (new Sample)->forceFill(['cl_id' => $code->id, 'sample_month' => '2026']);
        $sample->saveQuietly();
        $certificate = new QualityCertificate(['customer_id' => $this->customer->id, 'warehouse_id' => $this->site->id, 'product_id' => $this->product->id, 'user_id' => User::factory()->create()->id,
            'code' => 'BA-'.fake()->unique()->numerify('######'), 'collection_id' => $collection->id, 'cl_id' => $code->id]);
        $certificate->forceFill($values)->saveQuietly();
        (new Result)->forceFill(['code_id' => $code->id, 'sample_id' => $sample->id, 'parameter_id' => $this->parameter->id, 'parameter_label' => 'Turvação', 'approved_value' => '1.0', 'unit_label' => 'NTU',
            'standard_label' => 'ISO 7027', 'inserted_date' => '2026-09-29 10:00:00', 'approved_date' => '2026-09-30 16:00:00', ...$result])->saveQuietly();

        return $certificate->fresh();
    }

    /** @return array<string, string> the state of each requirement */
    private function states(QualityCertificate $certificate): array
    {
        return collect(app(ReportCompleteness::class)->check($certificate))->pluck('state', 'label')->all();
    }

    public function test_a_report_that_carries_everything_has_nothing_missing(): void
    {
        $settings = app(GeneralSettings::class);
        $settings->app_client_lab_address = 'Rua do Laboratório, 1';
        $certificate = $this->certificate(['max_ref_value' => '5', 'ref_val_origin' => 'Decreto 261/11', 'uncertainty_value' => '0.1', 'uncertainty_coverage_factor' => 2],
            ['validated_at' => now(), 'validated_by' => 'Ana Técnica']);

        $this->assertSame([ReportCompleteness::OK], array_values(array_unique($this->states($certificate))));
    }

    public function test_what_the_standard_asks_for_and_is_not_there_is_named_with_the_place_to_put_it_right(): void
    {
        $certificate = $this->certificate(['standard_label' => null, 'unit_label' => null, 'max_ref_value' => '5'], [], ['received_at' => null, 'collected_by_lab' => true, 'client_submitted_info' => null]);

        $checked = collect(app(ReportCompleteness::class)->check($certificate))->keyBy('label');
        $this->assertSame(['missing', 'Sem método: Turvação.', 'results'], [$checked['Método de cada ensaio']['state'], $checked['Método de cada ensaio']['detail'], $checked['Método de cada ensaio']['place']]);
        $this->assertSame(['missing', 'results'], [$checked['Resultados com unidade']['state'], $checked['Resultados com unidade']['place']]);
        $this->assertSame(['missing', 'sample'], [$checked['Data de recepção']['state'], $checked['Data de recepção']['place']]);
        $this->assertSame('Falta: data de colheita, local de colheita, plano de amostragem.', $checked['Amostragem pelo laboratório']['detail']);
        // These depend on the case, so they are pointed out and not called missing.
        $this->assertSame('advice', $checked['Estado do item à recepção']['state']);
        $this->assertSame(['advice', 'Com limite e sem incerteza: Turvação.'], [$checked['Incerteza de medição']['state'], $checked['Incerteza de medição']['detail']]);
        $this->assertSame('advice', $checked['Declaração de conformidade']['state']);

        Result::query()->whereIn('code_id', [$certificate->cl_id])->delete();
        $empty = collect(app(ReportCompleteness::class)->check($certificate->fresh()))->keyBy('label');
        $this->assertSame(['O relatório não tem resultados.', 'O relatório não tem resultados.'], [$empty['Método de cada ensaio']['detail'], $empty['Resultados com unidade']['detail']]);
    }

    public function test_a_result_without_limits_owes_no_uncertainty_and_no_statement(): void
    {
        $states = $this->states($this->certificate(['approved_value' => 'Ausente', 'unit_label' => null]));

        $this->assertArrayNotHasKey('Incerteza de medição', $states);
        $this->assertArrayNotHasKey('Declaração de conformidade', $states);
        $this->assertSame('ok', $states['Resultados com unidade']);
    }

    public function test_a_result_is_set_against_what_the_same_product_gave_before(): void
    {
        foreach (['1.0', '1,1', '0.9', '1.2', '1.0', '<0.5'] as $day => $value) {
            $this->certificate(['approved_value' => $value], ['validated_at' => now()->subDays(60 - $day)]);
        }
        // None of these says what is usual: another unit, not released, another customer's.
        $this->certificate(['approved_value' => '900', 'unit_label' => 'mg/L'], ['validated_at' => now()->subDays(5)]);
        $this->certificate(['approved_value' => '800']);
        $elsewhere = $this->certificate(['approved_value' => '700'], ['validated_at' => now()->subDays(4)]);
        $elsewhere->forceFill(['customer_id' => Customer::create(['name' => 'Outro cliente'])->id])->saveQuietly();

        $slipped = $this->certificate(['approved_value' => '10.5']);
        $usual = $this->certificate(['approved_value' => '1.15']);
        $history = app(ResultHistory::class);
        $found = array_values($history->of($slipped, $slipped->results))[0];

        $this->assertSame(['1.0', '1,1', '0.9', '1.2', '1.0', '<0.5'], array_column($found['previous'], 'value'));
        $this->assertTrue($found['unusual']);
        $this->assertEqualsWithDelta([0.555, 1.445], array_values($found['usual']), 0.001);
        $this->assertFalse(array_values($history->of($usual, $usual->results))[0]['unusual']);
    }

    public function test_a_few_earlier_results_are_shown_without_calling_anything_unusual(): void
    {
        $this->assertSame([], app(ResultHistory::class)->of($first = $this->certificate(), $first->results));
        $this->certificate([], ['validated_at' => now()->subDays(9)]);
        $next = $this->certificate(['approved_value' => '99']);
        $found = array_values(app(ResultHistory::class)->of($next, $next->results))[0];

        $this->assertSame([1, null, false], [count($found['previous']), $found['usual'], $found['unusual']]);
    }

    public function test_the_dossier_shows_results_requirements_and_deliveries(): void
    {
        $certificate = $this->certificate(['max_ref_value' => '0.5', 'inserted_by' => 'Rui'], ['validated_at' => now()->subDays(9), 'verification_code' => str_repeat('a', 32)]);
        DocumentDelivery::query()->create(['sender_id' => User::factory()->create(['name' => 'Eva'])->id, 'document_type' => 'quality_certificate', 'document_id' => $certificate->id,
            'recipients' => ['qualidade@aguas.test'], 'subject' => 'Boletim', 'message' => 'Segue.'])->update(['status' => 'sent', 'sent_at' => now()->subDays(8)]);

        $this->actingAs($this->member(['view_quality_certificates', 'validate_quality_certificates']))->get(route('qualitycertificates.show', $certificate->id))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('QualityCertificates/Show')
                ->has('results', 1)->where('results.0.parameter', 'Turvação')->where('results.0.conforms', false)->where('results.0.maximum', '0.5')
                ->has('requirements')->where('deliveries.0.recipients', ['qualidade@aguas.test'])->where('deliveries.0.sender', 'Eva')->where('deliveries.0.outdated', false)
                ->where('verificationUrl', route('certificate.verify', str_repeat('a', 32))));
        // A revision makes what was sent out of date.
        $this->revise($certificate, 'CORRECTED');
        $this->get(route('qualitycertificates.show', $certificate->id))->assertInertia(fn (Assert $page) => $page->where('deliveries.0.outdated', true));
        // Reading certificates is not reading results.
        $this->actingAs($this->member(['view_quality_certificates']))->get(route('qualitycertificates.show', $certificate->id))->assertInertia(fn (Assert $page) => $page->where('results', null)->has('requirements'));
    }

    public function test_the_register_tells_apart_what_was_never_sent(): void
    {
        $sent = $this->certificate([], ['validated_at' => now()]);
        $unsent = $this->certificate([], ['validated_at' => now()]);
        $failed = $this->certificate([], ['validated_at' => now()]);
        $this->certificate(['approved_date' => null]);
        foreach ([[$sent, 'sent'], [$failed, 'failed']] as [$certificate, $status]) {
            DocumentDelivery::query()->create(['document_type' => 'quality_certificate', 'document_id' => $certificate->id, 'recipients' => ['a@b.test'], 'subject' => 'x', 'message' => 'y'])
                ->update(['status' => $status, 'sent_at' => $status === 'sent' ? now() : null]);
        }

        $this->actingAs($this->member(['view_quality_certificates']))->get(route('qualitycertificates.index'))->assertInertia(fn (Assert $page) => $page
            ->where('counts.unsent', 2)->where('record.data.0.results_count', 1)->where('record.data.0.approved_results_count', 0));
        $this->get(route('qualitycertificates.index', ['state' => 'unsent']))->assertInertia(fn (Assert $page) => $page->has('record.data', 2)
            ->where('record.data', fn ($rows) => collect($rows)->pluck('id')->sort()->values()->all() === collect([$unsent->id, $failed->id])->sort()->values()->all()));
    }

    public function test_anyone_confirms_a_report_by_its_code_and_learns_nothing_else(): void
    {
        $code = str_repeat('b1', 16);
        $certificate = $this->certificate([], ['validated_at' => '2026-10-01 11:00:00', 'validated_by' => 'Ana', 'verification_code' => $code]);

        $page = $this->get(route('certificate.verify', $code))->assertOk()->assertInertia(fn (Assert $page) => $page->component('Public/QualityCertificate')
            ->where('certificate.number', $certificate->code)->where('certificate.authorised_at', '2026-10-01')->where('certificate.revision', 0)->where('certificate.withdrawn', false)->has('certificate', 6));
        $this->assertStringNotContainsString('Águas do Sul', html_entity_decode($page->getContent()));
        $this->assertStringNotContainsString('Turvação', html_entity_decode($page->getContent()));

        $this->revise($certificate, 'WITHDRAWN');
        $this->get(route('certificate.verify', $code))->assertInertia(fn (Assert $page) => $page->where('certificate.withdrawn', true)->where('certificate.revision', 1));
        $this->get(route('certificate.verify', str_repeat('0', 32)))->assertOk()->assertInertia(fn (Assert $page) => $page->where('certificate', null));
    }

    public function test_the_report_prints_the_address_that_confirms_it_only_once_authorised(): void
    {
        $code = str_repeat('c', 32);
        $draft = $this->certificate([], ['verification_code' => $code]);
        $this->assertNull($draft->verificationUrl());

        $draft->forceFill(['validated_at' => now(), 'validated_by' => 'Ana'])->saveQuietly();
        $address = route('certificate.verify', $code);
        $this->assertStringContainsString($address, app(TestReportContent::class)->forCertificate($draft->fresh(), app(GeneralSettings::class))['{statements_block}']);
        $payload = app(ReportStudioPdfBuilder::class)->buildAnalysisReportPayload($draft->fresh(), app(GeneralSettings::class));
        $this->assertStringContainsString('alt="Código QR para verificar o documento"', (string) data_get($payload, 'data.firstPageHeader'));
    }

    public function test_an_agent_reviews_a_certificate_and_leaves_the_signature_to_a_person(): void
    {
        foreach (['1.0', '1.1', '0.9', '1.0', '1.2', '0.9', '1.1', '1.0'] as $value) {
            $this->certificate(['approved_value' => $value], ['validated_at' => now()->subMonth()]);
        }
        $certificate = $this->certificate(['approved_value' => '9.0', 'standard_label' => null]);
        $reader = $this->person($this->lab, ['use_agents', 'view_quality_certificates', 'view_results']);

        $review = $this->useTool($this->key($reader, $this->lab), 'check-certificate', ['id' => (string) $certificate->id]);

        $this->assertSame($certificate->code, $review['certificate']);
        $this->assertSame([['Turvação'], ['Turvação']], [$review['outside_limits'], $review['unusual']]);
        $this->assertContains('Método de cada ensaio', array_column($review['requirements_open'], 'what'));
        $this->assertSame('9.0', (string) $review['results'][0]['value']);
        $this->assertStringContainsString('pessoa', $review['decision']);
        $this->assertNull($certificate->refresh()->validated_at);

        $blind = $this->useTool($this->key($this->person($this->lab, ['use_agents', 'view_quality_certificates']), $this->lab), 'check-certificate', ['id' => $certificate->id]);
        $this->assertArrayNotHasKey('results', $blind);
        $this->assertStringContainsString('não pode ler resultados', $blind['results_hidden']);

        $elsewhere = VAPLab::factory()->create();
        $this->assertStringContainsString('Não existe', $this->refusedTool($this->key($this->person($elsewhere, ['use_agents', 'view_quality_certificates']), $elsewhere), 'check-certificate', ['id' => (string) $certificate->id]));
    }

    private function revise(QualityCertificate $certificate, string $type): void
    {
        QualityCertificateRevision::query()->create(['quality_certificate_id' => $certificate->id, 'revision_number' => 1, 'version' => '1.0', 'change_type' => $type, 'change_reason' => 'Unidade errada',
            'created_by_id' => User::factory()->create()->id, 'is_current' => true, 'effective_date' => now(), 'revisable_type' => $certificate->getMorphClass(), 'revisable_id' => $certificate->id]);
    }
}
