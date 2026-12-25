<?php

namespace Tests\Feature;

use App\Models\CalibrationStandard;
use App\Models\Inventory;
use App\Models\InventoryBatch;
use App\Models\InventoryItem;
use App\Models\InventoryItemSupplier;
use App\Models\InventoryItemTransfer;
use App\Models\InventoryItemWarehouse;
use App\Models\InventoryOrder;
use App\Models\InventoryOrderDetail;
use App\Models\InventoryUnit;
use App\Models\ISOActivityLog;
use App\Models\ItemCategory;
use App\Models\Permission;
use App\Models\ReferenceMaterialCertificate;
use App\Models\Role;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\VAPSampleEntry;
use App\Services\InternalQualityControlReview;
use App\Services\InventoryAvailability;
use App\Support\QualityAgenda;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Testing\TestView;
use Illuminate\View\View;
use Tests\TestCase;

class ReferenceMaterialWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    private VAPLab $lab;

    private User $actor;

    private InventoryItem $item;

    private InventoryOrder $order;

    private InventoryOrderDetail $line;

    private InventoryItemWarehouse $warehouse;

    private InventoryItemSupplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 12)->setTime(15, 20));
        $this->lab = VAPLab::factory()->create();
        $this->actor = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $this->actor->assignRole(Role::findOrCreate('admin', 'web'));
        DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $this->actor->id]);
        $this->actingAs($this->actor)->withSession(['active_lab_id' => $this->lab->id]);
        $this->supplier = InventoryItemSupplier::create(['name' => 'Fornecedor '.fake()->uuid(), 'currency' => 'AOA']);
        $this->warehouse = InventoryItemWarehouse::create(['lab_id' => $this->lab->id, 'name' => 'Principal '.fake()->uuid()]);
        $category = ItemCategory::create(['name' => 'Reagentes '.fake()->uuid(), 'inventory_type' => 'material']);
        $unit = InventoryUnit::create(['code' => 'un-'.fake()->numerify('######'), 'description' => 'Unidades']);
        $this->item = InventoryItem::create([
            'lab_id' => $this->lab->id, 'name' => 'Material de controlo', 'code' => 'STOCK-10', 'category_id' => $category->id,
            'unit_id' => $unit->id, 'consumption_mode' => 'reference', 'is_reagent' => false, 'supplier_id' => $this->supplier->id, 'standard_cost' => 12,
        ]);
        $this->order = InventoryOrder::create([
            'lab_id' => $this->lab->id, 'date' => today()->subWeek()->toDateString(), 'user_id' => $this->actor->id,
            'supplier_id' => $this->supplier->id, 'order_year' => today()->year, 'status' => 'ORDERED', 'currency' => 'AOA',
        ]);
        $this->line = InventoryOrderDetail::create([
            'order_id' => $this->order->id, 'item_id' => $this->item->id, 'warehouse_id' => $this->warehouse->id,
            'qty' => '5.0000', 'received_qty' => '0.0000', 'unit_price' => '10.0000', 'status' => 'ORDERED', 'currency' => 'AOA',
        ]);
        Event::fake([fn (string $event): bool => str_starts_with($event, 'App\\Events\\')]);
    }

    /** @param array<string,mixed> $values
     * @return array<string,mixed> */
    private function payload(array $values = []): array
    {
        return [
            'request_id' => (string) Str::uuid(), 'receive_date' => today()->toDateString(),
            'items' => [[
                'id' => $this->line->id, 'received_qty' => '2.1250', 'batch_number' => 'LT-37',
                'expiry_date' => today()->addDays(10)->toDateString(), ...$values,
            ]],
        ];
    }

    /** @param array<string,mixed> $values */
    private function receive(array $values = []): InventoryBatch
    {
        $this->post(route('vap-inventory.orders.receive', $this->order), $this->payload($values))->assertSessionHasNoErrors()->assertRedirect();

        return InventoryBatch::where('order_detail_id', $this->line->id)->latest('id')->firstOrFail();
    }

    /** @return array<string,mixed> */
    private function detail(InventoryBatch $batch): array
    {
        return $this->get(route('vap-inventory.lots.show', $batch))->assertOk()->viewData('page')['props'];
    }

    /** @return array<string,mixed> */
    private function decision(InventoryBatch $batch, string $operation): array
    {
        return ['operation' => $operation, 'reason' => 'Conferência física registada.', 'revision' => $this->detail($batch)['revision']];
    }

    /** @param array<string,mixed> $params */
    private function consume(InventoryBatch $batch, array $params = []): TestResponse
    {
        return $this->postJson(route('vap-inventory.reagents.consume', $this->item), [
            'warehouse_id' => $this->warehouse->id, 'used_by' => 'Analista', 'batch_id' => $batch->id, 'quantity_used' => '0.1250',
            'date' => today()->toDateString(), ...$params,
        ]);
    }

    private function operator(bool $admin = true): User
    {
        $user = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        if ($admin) {
            $user->assignRole(Role::findOrCreate('admin', 'web'));
        }
        DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $user->id]);

        return $user;
    }

    private function entry(): VAPSampleEntry
    {
        return VAPSampleEntry::factory()->create([
            'lab_id' => $this->lab->id, 'sample_type' => 'RAW_MATERIAL', 'name' => 'Lote interno de controlo', 'received_at' => today(),
            'client_submitted_info' => ['request_origin' => 'internal', 'qc_release' => ['decision' => 'released']],
        ]);
    }

    /** @return array<string,mixed> */
    private function gate(VAPSampleEntry $entry): array
    {
        return app(InternalQualityControlReview::class)->inspect($entry->fresh(), auth()->user())['gate'];
    }

    /** @param array<string,mixed> $values */
    private function record(VAPSampleEntry $entry, InventoryBatch $lot, array $values = []): TestResponse
    {
        return $this->postJson(route('vap-inventory.reagents.quality', $entry), [
            'context_lab_id' => $this->lab->id, 'revision' => $this->gate($entry)['revision'],
            'batch_id' => $lot->id, 'quantity' => '0.0251', 'used_on' => today()->toDateString(),
            'purpose' => 'Verificação interna do lote', ...$values,
        ]);
    }

    /** @param array<string,mixed> $values
     * @return array<string,mixed> */
    private function document(InventoryBatch $lot, array $values = []): array
    {
        return [
            'context_lab_id' => $this->lab->id, 'revision' => $this->detail($lot)['revision'],
            'kind' => 'certified', 'number' => 'MR-2026-550', 'producer' => 'Instituto de referência', 'producer_lot' => $lot->batch_number,
            'issued_on' => today()->subMonth()->toDateString(), 'expires_on' => today()->addDays(6)->toDateString(),
            'matrix' => 'Vidro', 'storage' => 'Armário B', 'traceability' => 'Referência externa declarada no anexo A',
            'intended_use' => 'Verificação de instrumentos', 'evidence_reference' => 'Arquivo técnico 82',
            'properties' => [['name' => 'Comprimento', 'value' => '9,903', 'unit' => 'mm', 'uncertainty' => '0,012', 'coverage' => 'k = 2']],
            ...$values,
        ];
    }

    /** @param array<string,mixed> $values */
    private function submitDocument(InventoryBatch $lot, array $values = []): ReferenceMaterialCertificate
    {
        $this->postJson(route('vap-inventory.reference-materials.submit', $lot), $this->document($lot, $values))->assertRedirect();

        return $lot->fresh()->materialCertificate;
    }

    /** @param array<string,mixed> $values */
    private function review(InventoryBatch $lot, string $decision = 'approved', array $values = []): TestResponse
    {
        return $this->postJson(route('vap-inventory.reference-materials.review', [$lot, $lot->fresh()->material_certificate_id]), [
            'context_lab_id' => $this->lab->id, 'revision' => $this->detail($lot)['revision'],
            'decision' => $decision, 'review_note' => 'Conferência documentada pelo responsável.',
            ...($decision === 'approved' ? ['release' => true, ...array_fill_keys(array_keys(ReferenceMaterialCertificate::CHECKS), true)] : []),
            ...$values,
        ]);
    }

    public function test_receipt_holds_stock_until_review_and_usage_keeps_the_approved_version_and_earliest_expiry(): void
    {
        $lot = $this->receive(['is_reference_material' => false]);
        $this->assertTrue($lot->is_reference_material);
        $this->assertSame('held', $lot->release_state);
        $this->assertTrue($this->detail($lot)['material']['submit']);
        $this->consume($lot)->assertJsonValidationErrors('batch_id');
        $this->postJson(route('vap-inventory.lots.control', $lot), $this->decision($lot, 'release'))->assertJsonValidationErrors('operation');
        $certificate = $this->submitDocument($lot);
        $this->assertSame('9.903', $certificate->properties[0]['value']);
        $this->assertTrue($this->detail($lot)['material']['review']);
        $this->review($lot, 'approved', ['identity' => false])->assertJsonValidationErrors('identity');
        $this->review($lot)->assertRedirect();
        $this->assertSame('approved', $certificate->fresh()->decision);
        $this->assertSame('released', $lot->fresh()->release_state);
        $this->assertSame('2026-12-18', $lot->fresh()->expiry_date->toDateString());
        $this->travel(31)->seconds();
        $this->consume($lot)->assertOk();
        $use = $lot->consumptions()->sole();
        $this->assertSame($certificate->id, $use->material_certificate_id);
        $this->assertSame('2026-12-18', $use->expiry_at_use);
        $this->assertSame('2.0000', $lot->fresh()->qty_remaining);
        $this->assertSame(1, $this->detail($lot)['material']['versions'][0]['uses']);
        $this->assertSame($certificate->number, $this->detail($lot)['usage']['rows'][0]['certificate']['number']);
        $this->get(route('vap-inventory.reference-materials.record', $lot))->assertOk()->assertDownload('MR-'.$lot->id.'-2026-12-12.pdf')
            ->assertHeader('Content-Type', 'application/pdf')->assertHeaderContains('Cache-Control', 'no-store');
        $this->assertSame(2, ISOActivityLog::where('log_name', ReferenceMaterialCertificate::LOG)->where('subject_id', $certificate->id)->count());
    }

    public function test_return_creates_a_new_version_and_only_an_eligible_reviewer_can_approve_it(): void
    {
        $lot = $this->receive(['expiry_date' => null]);
        $old = $this->submitDocument($lot);
        $reviewer = $this->operator(false);
        foreach (['view_inventory', 'view_iitems', 'approve_calibrations', 'view_calibrations'] as $name) {
            $reviewer->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $this->assertTrue($this->detail($lot)['material']['independent']);
        $this->review($lot)->assertJsonValidationErrors('decision');
        $this->actingAs($reviewer);
        $this->review($lot, 'returned')->assertRedirect();
        $revision = $this->detail($lot)['revision'];
        $this->actingAs($this->actor);
        $new = $this->submitDocument($lot, ['number' => 'Corrigido']);
        $this->assertSame('returned', $old->fresh()->decision);
        $this->assertSame(2, $new->version);
        $this->actingAs($reviewer);
        $this->review($lot)->assertForbidden();
        $this->review($lot, 'approved', ['release' => false, 'revision' => $revision])->assertJsonValidationErrors('revision');
        $this->review($lot, 'approved', ['release' => false])->assertRedirect();
        $this->assertSame('held', $lot->fresh()->release_state);
        $this->assertSame('2026-12-18', $lot->fresh()->expiry_date->toDateString());
        $this->assertSame($reviewer->id, $new->fresh()->reviewed_by_id);
        $this->actingAs($this->actor);
        $this->postJson(route('vap-inventory.lots.control', $lot), $this->decision($lot, 'release'))->assertRedirect();
        $this->assertSame('released', $lot->fresh()->release_state);
        $this->expectException(\LogicException::class);
        $new->fresh()->forceFill(['producer' => 'Outro'])->save();
    }

    public function test_qc_and_transfers_keep_their_version_when_a_certificate_is_withdrawn_then_replaced(): void
    {
        $lot = $this->receive();
        $old = $this->submitDocument($lot);
        $this->review($lot)->assertRedirect();
        $destination = InventoryItemWarehouse::create(['lab_id' => $this->lab->id, 'name' => 'Secundário']);
        $this->post(route('vap-inventory.transfers.store'), ['item_id' => $this->item->id, 'batch_id' => $lot->id, 'source_id' => $this->warehouse->id,
            'destination_id' => $destination->id, 'qty' => '1.5001', 'sent_date' => today()->toDateString()])->assertRedirect()->assertSessionHasNoErrors();
        $sent = InventoryItemTransfer::where('batch_id', $lot->id)->sole();
        $this->post(route('vap-inventory.transfers.receive', $sent), [
            'actual_qty' => '1.5001', 'received_date' => today()->toDateString(),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $child = InventoryBatch::where('root_batch_id', $lot->id)->sole();
        $this->assertSame($old->id, $child->material_certificate_id);
        $entry = $this->entry();
        $this->record($entry, $child)->assertRedirect();
        $use = $child->consumptions()->sole();
        $this->assertSame($old->id, $this->gate($entry)['reagents']['uses'][0]['certificate']['id']);
        $this->review($child, 'withdrawn')->assertRedirect();
        $this->assertSame('held', $lot->fresh()->release_state);
        $this->assertSame('held', $child->fresh()->release_state);
        $this->assertSame(1, $this->gate($entry)['pending_reagents']);
        $this->assertTrue($this->gate($entry)['reagents']['uses'][0]['certificate']['withdrawn']);
        $this->get(route('vap-inventory.reference-materials.record', $child))->assertOk()->assertDownload();
        $this->postJson(route('vap-inventory.lots.control', $lot), $this->decision($lot, 'release'))->assertJsonValidationErrors('operation');
        $new = $this->submitDocument($child, ['expires_on' => '2027-01-01', 'number' => 'MR-2026-551']);
        $this->review($lot)->assertRedirect();
        $this->assertSame($new->id, $child->fresh()->material_certificate_id);
        $this->assertSame('2026-12-18', $child->fresh()->expiry_date->toDateString());
        $this->assertSame($old->id, $use->fresh()->material_certificate_id);
        $url = $this->gate($entry)['reagents']['uses'][0]['certificate']['url'];
        $this->assertSame(ReferenceMaterialCertificate::versionUrl($child->id, $old->version), $url);
        $this->assertSame(1, $this->get($url)->assertOk()->inertiaProps('materialVersion'));
        foreach ([$old->reference(), $old->number] as $term) {
            $register = $this->get(route('vap-inventory.reagents.consumption.index', ['search' => $term]))->assertOk();
            $this->assertSame($old->id, $register->inertiaProps('consumptions.data.0.certificate.id'));
            $this->assertSame(1, $register->inertiaProps('stats.total_uses'));
        }
        $this->assertSame(0, $this->get(route('vap-inventory.reagents.consumption.index', ['search' => $new->reference()]))
            ->assertOk()->inertiaProps('consumptions.total'));
        $this->assertSame(0, $this->gate($entry)['pending_reagents']);
        $this->assertSame('review_due', $entry->fresh()->qualityControlDecision());
        $this->assertSame($old->id, $this->get(route('vap-inventory.reagents.consumption.show', $use))->assertOk()->inertiaProps('consumption.certificate.id'));
        $this->get(route('vap_samples.internal_qc.record', $entry))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_calibration_alerts_link_to_the_material_and_its_internal_controls_and_require_explicit_release(): void
    {
        $cert = CalibrationStandard::factory()->certified()->create(['lab_id' => $this->lab->id])->certificates()->sole();
        $lot = $this->receive();
        $document = $this->submitDocument($lot, ['reference_ids' => [$cert->id]]);
        $this->review($lot)->assertRedirect();
        $this->assertDatabaseHas('calibration_trace_uses', ['reference_id' => $cert->id, 'material_certificate_id' => $document->id]);
        $trace = $this->get(route('calibration.standards.show', $cert->standard))->assertOk();
        $this->assertSame(ReferenceMaterialCertificate::versionUrl($lot->id, 1), $trace->inertiaProps('usage.materials.0.url'));
        $entry = $this->entry();
        $this->record($entry, $lot)->assertRedirect();
        $this->postJson(route('calibration.trace.alert', $cert), [
            'context_lab_id' => $this->lab->id, 'revision' => $cert->revision(), 'reason' => 'Rever a emissão do certificado recebido.',
            'owner_id' => $this->actor->id, 'due_on' => today()->addWeek()->toDateString(),
        ])->assertRedirect();
        $issue = $cert->issues()->sole();
        $this->assertSame([$lot->id], $issue->affected['materials']);
        $this->assertSame([], $issue->affected['reagents']);
        $this->assertSame([$entry->id], $issue->affected['lots']);
        $this->assertSame('held', $lot->fresh()->release_state);
        $this->assertTrue($this->detail($lot)['material']['versions'][0]['references'][0]['blocked']);
        $this->assertSame($issue->reference(), $this->detail($lot)['material']['incidents'][0]['reference']);
        $this->assertSame(1, $this->gate($entry)['pending_traceability']);
        $this->assertSame(1, $this->gate($entry)['pending_reagents']);
        $this->postJson(route('vap-inventory.lots.control', $lot), $this->decision($lot, 'release'))->assertJsonValidationErrors('operation');
        $this->get(route('calibration.standards.pdf', [$cert->standard, $cert]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        foreach (['assess', 'verify'] as $operation) {
            $this->postJson(route('calibration.trace.work', $issue), [
                'context_lab_id' => $this->lab->id, 'revision' => $issue->fresh()->revision(), 'operation' => $operation,
                'assessment' => 'Revista a validade dos resultados afectados.', 'disposition' => 'reinstate',
                'verification' => 'Verificada a confirmação do emissor e revistos todos os registos.',
            ])->assertRedirect();
        }
        $this->assertSame('held', $lot->fresh()->release_state);
        $this->postJson(route('vap-inventory.lots.control', $lot), $this->decision($lot, 'release'))->assertRedirect();
        $this->assertSame(0, $this->gate($entry)['pending_reagents']);
    }

    public function test_register_qr_warehouse_coverage_and_expiry_use_the_earliest_limit_and_never_let_backdating_bypass_it(): void
    {
        $lot = $this->receive(['expiry_date' => today()->addYear()->toDateString()]);
        $index = fn (array $filters = []) => $this->get(route('vap-inventory.reference-materials.index', $filters))->assertOk()->viewData('page')['props'];
        $this->assertSame(1, $index()['summary']['missing']);
        $this->travel(2)->days();
        $version = $this->submitDocument($lot);
        $queue = $index(['state' => 'pending', 'search' => '2026-550']);
        $this->assertSame(1, $queue['summary']['pending']);
        $this->assertSame($version->number, $queue['lots']['data'][0]['certificate']['number']);
        $this->assertSame(1, $queue['summary']['soon']);
        $this->assertSame(0, $index(['warehouse' => $this->warehouse->id + 1])['lots']['total']);
        $agenda = collect(app(QualityAgenda::class)->items($this->actor, $this->lab->id))->firstWhere('url', route('vap-inventory.lots.show', $lot));
        $this->assertStringContainsString('Verificar certificado', $agenda['note']);
        $this->assertSame($version->expires_on->toDateString(), $agenda['due']);
        $this->review($lot)->assertRedirect();
        $this->assertSame($lot->id, $index(['search' => 'BATCH:'.$lot->id])['lots']['data'][0]['id']);
        $this->assertSame(1, $index(['state' => 'released'])['lots']['total']);
        $this->assertSame(1, $index(['search' => 'Instituto'])['lots']['total']);
        $this->getJson(route('inventory.batches.lookup', 'BATCH:'.$lot->id))->assertOk()->assertJsonPath('certificate.number', $version->number);
        $this->get(route('printBatchLabels', ['ids' => $lot->id, 'format' => 'material', 'copies' => 2]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->consume($lot, ['date' => today()->subDay()->toDateString()])->assertJsonValidationErrors('batch_id');
        $this->getJson(route('vap-inventory.reagents.sources', ['context_lab_id' => $this->lab->id, 'search' => 'MR-2026', 'quality' => 1]))
            ->assertOk()->assertJsonPath('0.certificate.id', $version->id);
        $this->postJson(route('vap-inventory.lots.control', $lot), $this->decision($lot, 'open') + [
            'opened_on' => today()->toDateString(), 'expiry_date' => today()->addDay()->toDateString(),
        ])->assertRedirect();
        $this->travel(1)->days();
        $this->consume($lot)->assertOk();
        $this->travel(1)->days();
        $this->assertSame(1, $index(['state' => 'expired'])['lots']['total']);
        $this->assertSame(0, $index(['state' => 'soon'])['lots']['total']);
        $this->consume($lot, ['remarks' => 'Verificar prazo', 'date' => today()->subDay()->toDateString()])->assertJsonValidationErrors('batch_id');
        $this->record($this->entry(), $lot)->assertJsonValidationErrors('batch_id');
        $this->assertSame('2.0000', $lot->fresh()->qty_remaining);
    }

    public function test_incomplete_or_wrong_lot_documents_and_cross_lab_references_cannot_be_submitted(): void
    {
        $this->postJson(route('vap-inventory.orders.receive', $this->order), $this->payload(['batch_number' => null]))->assertJsonValidationErrors('items');
        $this->assertFalse(Inventory::where('item_id', $this->item->id)->exists());
        $lot = $this->receive();
        $url = route('vap-inventory.reference-materials.submit', $lot);
        $payload = $this->document($lot);
        $this->postJson($url, [...$payload, 'producer_lot' => 'Lote diferente'])->assertJsonValidationErrors('producer_lot');
        $this->postJson($url, [...$payload, 'expires_on' => today()->subDay()->toDateString(), 'evidence_reference' => null,
            'properties' => [['name' => 'Altura', 'value' => 'NaN', 'unit' => 'mm']]])
            ->assertJsonValidationErrors(['expires_on', 'evidence_reference', 'properties.0.uncertainty', 'properties.0.coverage', 'properties.0.value']);
        $huge = $payload;
        $huge['properties'][0]['value'] = str_repeat('5', 49);
        $huge['properties'][0]['uncertainty'] = '0,00';
        $this->postJson($url, $huge)->assertJsonValidationErrors(['properties.0.value', 'properties.0.uncertainty']);
        $other = CalibrationStandard::factory()->certified()->create()->certificates()->sole();
        $this->postJson($url, [...$payload, 'reference_ids' => [$other->id]])->assertJsonValidationErrors('reference_ids');
        $this->postJson($url, [...$payload, 'context_lab_id' => $other->lab_id])->assertJsonValidationErrors('context_lab_id');
        $this->postJson($url, [...$payload, 'reference_ids' => [$other->id, $other->id]])->assertJsonValidationErrors('reference_ids.0');
        $this->assertNull($lot->fresh()->material_certificate_id);
        $this->assertDatabaseMissing('reference_material_certificates', ['batch_id' => $lot->id]);
        $this->withSession(['impersonate' => true])->postJson($url, $payload)->assertForbidden();
    }

    public function test_uploaded_evidence_is_private_checked_for_tampering_and_retained_when_returned(): void
    {
        Storage::fake('local');
        $lot = $this->receive();
        $file = UploadedFile::fake()->createWithContent('relatorio.pdf', "%PDF-1.6\nmaterial\n%%EOF");
        $this->post(route('vap-inventory.reference-materials.submit', $lot), $this->document($lot, [
            'attachment' => $file, 'evidence_reference' => null,
        ]))->assertRedirect()->assertSessionHasNoErrors();
        $certificate = $lot->fresh()->materialCertificate;
        $url = $this->detail($lot)['material']['versions'][0]['files'][0]['url'];
        $this->get($url)->assertOk()->assertDownload();
        $person = $this->operator(false);
        $this->actingAs($person)->get($url)->assertForbidden();
        $this->get(route('vap-inventory.reference-materials.record', $lot))->assertForbidden();
        $this->actingAs($this->actor);
        $this->get(route('vap-inventory.reference-materials.file', [$lot, $certificate, $certificate->files[0]['id'] + 1]))->assertNotFound();
        $path = $certificate->getFirstMedia('attachments')->getPathRelativeToRoot();
        Storage::disk('local')->put($path, 'alterado');
        $this->get($url)->assertStatus(409);
        $this->review($lot)->assertStatus(409);
        $this->assertSame('pending', $certificate->fresh()->decision);
        $this->assertSame('held', $lot->fresh()->release_state);
        $this->review($lot, 'returned')->assertRedirect();
        $this->assertCount(1, $certificate->fresh()->getMedia('attachments'));
    }

    public function test_intake_selects_only_eligible_entries_and_preserves_partial_receipts_and_unlabelled_stock(): void
    {
        $choices = fn (string $kind, string $search = ''): TestResponse => $this->getJson(route('vap-inventory.reference-materials.intake', [
            'kind' => $kind, 'context_lab_id' => $this->lab->id, 'search' => $search,
        ]));
        $choice = $choices('order', 'STOCK-10')->assertOk()->assertJsonCount(1)->json('0');
        $this->get($choice['url'])->assertOk()->assertInertia(fn ($page) => $page->where('materialLine', $this->line->id));
        $payload = $this->payload();
        $response = $this->post(route('vap-inventory.orders.receive', $this->order), $payload)->assertSessionHasNoErrors();
        $lot = InventoryBatch::where('order_detail_id', $this->line->id)->sole();
        $response->assertRedirect(route('vap-inventory.lots.show', $lot));
        $this->post(route('vap-inventory.orders.receive', $this->order), $payload)->assertSessionHasNoErrors();
        $choices('order')->assertOk()->assertJsonPath('0.quantity', '2.8750');
        $choices('lot')->assertOk()->assertJsonCount(0);
        $choices('loose')->assertOk()->assertJsonCount(0);
        $this->assertSame('2.1250', $lot->inventory->qty_available);
        $position = $lot->inventory;
        $position->update(['qty_available' => 6]);
        $choices('loose')->assertOk()->assertJsonPath('0.quantity', '3.8750');
        $this->consume($lot, ['batch_id' => null])->assertJsonValidationErrors('warehouse_id');
        $values = ['batch_number' => 'MR-2025-01', 'reason' => 'Registo original conferido', 'expected_loose' => '3.8750', 'quantity' => '3.5000'];
        $this->postJson(route('vap-inventory.lots.register', $position), $values)->assertJsonValidationErrors('received_date');
        $this->postJson(route('vap-inventory.lots.register', $position), [...$values, 'received_date' => today()->toDateString()])->assertRedirect();
        $this->assertSame('6.0000', $position->fresh()->qty_available);
        $this->assertSame(1, $position->transactions()->count());
        $this->assertSame('0.0000', InventoryAvailability::describe($position->fresh('batches'), $this->item)->usable_quantity);
        $this->assertSame('0.0000', Inventory::whereKey($position->id)->selectRaw(InventoryAvailability::usableSql().' AS usable')->value('usable'));
        $choices('loose')->assertOk()->assertJsonPath('0.quantity', '0.3750');
        $this->actingAs($this->operator(false));
        $choices('order')->assertForbidden();
        $this->get(route('vap-inventory.reference-materials.index'))->assertForbidden();
    }

    public function test_an_unused_received_lot_can_be_designated_but_a_consumed_one_cannot_be_relabelled(): void
    {
        $this->item->update(['consumption_mode' => 'consumable']);
        $unused = $this->receive();
        $used = $this->receive(['batch_number' => 'LT-02']);
        $this->get(route('vap-inventory.reference-materials.record', $used))->assertNotFound();
        $this->consume($used)->assertOk();
        $url = route('vap-inventory.reference-materials.intake', ['kind' => 'lot', 'context_lab_id' => $this->lab->id]);
        $this->getJson($url)->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $unused->id);
        $this->getJson($url.'&search=BATCH:'.$used->id)->assertOk()->assertJsonCount(0);
        $this->getJson($url.'&search=BATCH:'.$unused->id)->assertOk()->assertJsonCount(1);
        $this->postJson(route('vap-inventory.lots.control', $used), $this->decision($used, 'identify_material'))->assertJsonValidationErrors('operation');
        $this->postJson(route('vap-inventory.lots.control', $unused), $this->decision($unused, 'identify_material'))->assertRedirect();
        $this->assertTrue($unused->fresh()->is_reference_material);
        $this->assertFalse($used->fresh()->is_reference_material);
        $this->assertSame('held', $unused->fresh()->release_state);
        $this->assertSame('4.1250', $unused->inventory->qty_available);
        $this->getJson($url)->assertOk()->assertJsonCount(0);
    }

    public function test_a_replacement_is_searchable_by_previous_numbers_but_stale_forms_cannot_use_the_new_version(): void
    {
        $lot = $this->receive();
        $old = $this->submitDocument($lot);
        $this->review($lot)->assertRedirect();
        $this->review($lot, 'withdrawn')->assertRedirect();
        $new = $this->submitDocument($lot, ['number' => 'REV-02', 'kind' => 'reference',
            'properties' => [['name' => 'Altura', 'value' => '0,0040', 'unit' => 'mm']]]);
        $this->review($lot)->assertRedirect();
        $this->assertSame('0.0040', $new->properties[0]['value']);
        foreach ([$old->number, $old->reference(), $new->number] as $term) {
            $result = $this->get(route('vap-inventory.reference-materials.index', ['search' => $term]))->assertOk();
            $this->assertSame(1, $result->inertiaProps('lots.total'));
            $this->assertSame($new->id, $result->inertiaProps('lots.data.0.certificate.id'));
            $this->assertSame($term === $new->number ? null : $old->version, $result->inertiaProps('lots.data.0.previous.version'));
        }
        $entry = $this->entry();
        $stale = ['material_certificate_id' => $old->id];
        $this->consume($lot, $stale)->assertJsonValidationErrors('batch_id');
        $this->record($entry, $lot, $stale)->assertJsonValidationErrors('batch_id');
        $this->assertSame('2.1250', $lot->fresh()->qty_remaining);
        $this->assertFalse($lot->consumptions()->exists());
        $this->record($entry, $lot, ['material_certificate_id' => $new->id])->assertRedirect();
        $this->assertSame($new->id, $lot->consumptions()->sole()->material_certificate_id);
    }

    public function test_an_open_receipt_investigation_prevents_combined_release_without_losing_the_pending_evidence(): void
    {
        $this->post(route('vap-inventory.orders.receive', $this->order), [
            ...$this->payload(), 'register_non_conformity' => true, 'non_conformity_title' => 'Embalagem danificada na recepção',
            'non_conformity_description' => 'O transporte requer investigação.', 'non_conformity_severity' => 'medium',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $lot = InventoryBatch::where('order_detail_id', $this->line->id)->sole();
        $standard = CalibrationStandard::factory()->certified()->create(['lab_id' => $this->lab->id])->certificates()->sole();
        $doc = $this->submitDocument($lot, ['reference_ids' => [$standard->id]]);
        $this->assertFalse($this->detail($lot)['material']['canRelease']);
        $this->review($lot)->assertJsonValidationErrors('operation');
        $this->assertSame('pending', $doc->fresh()->decision);
        $this->assertDatabaseMissing('calibration_trace_uses', ['material_certificate_id' => $doc->id]);
        $this->assertSame(1, ISOActivityLog::where('log_name', ReferenceMaterialCertificate::LOG)->where('subject_id', $doc->id)->count());
        $this->review($lot, 'approved', ['release' => false])->assertRedirect();
        $this->assertSame('approved', $doc->fresh()->decision);
        $this->assertSame('held', $lot->fresh()->release_state);
        $this->consume($lot)->assertJsonValidationErrors('batch_id');
    }

    public function test_a_material_used_in_a_preparation_traces_through_to_qc_and_the_calibration_alert(): void
    {
        $standard = CalibrationStandard::factory()->certified()->create(['lab_id' => $this->lab->id])->certificates()->sole();
        $lot = $this->receive();
        $version = $this->submitDocument($lot, ['reference_ids' => [$standard->id]]);
        $this->review($lot)->assertRedirect();
        $product = InventoryItem::create([
            'lab_id' => $this->lab->id, 'name' => 'Preparação interna', 'code' => 'REG-444', 'category_id' => $this->item->category_id,
            'unit_id' => $this->item->unit_id, 'consumption_mode' => 'reagent', 'is_reagent' => true, 'standard_cost' => 12,
        ]);
        $request = [
            'context_lab_id' => $this->lab->id, 'request_id' => (string) Str::uuid(), 'item_id' => $product->id,
            'warehouse_id' => $this->warehouse->id, 'quantity' => '2,1250', 'prepared_on' => today()->toDateString(),
            'expiry_date' => today()->addDays(3)->toDateString(), 'reference' => 'Registo interno P-14',
            'sources' => [['batch_id' => $lot->id, 'quantity' => '2.1250', 'material_certificate_id' => $version->id + 1]],
        ];
        $this->postJson(route('vap-inventory.reagents.store'), $request)->assertJsonValidationErrors('sources.0.batch_id');
        $this->assertFalse(Inventory::where('item_id', $product->id)->exists());
        $request['sources'][0]['material_certificate_id'] = $version->id;
        $this->postJson(route('vap-inventory.reagents.store'), $request)->assertRedirect();
        $output = InventoryBatch::where('preparation_request_id', $request['request_id'])->sole();
        $this->assertSame('0.0000', $lot->fresh()->qty_remaining);
        $this->assertSame($version->id, $output->inputs()->sole()->material_certificate_id);
        $this->postJson(route('vap-inventory.lots.control', $output), [
            ...$this->decision($output, 'release'), 'evidence' => 'Verificação P-14',
        ])->assertRedirect();
        $entry = $this->entry();
        $this->record($entry, $output)->assertRedirect();
        $this->assertSame(['preparations' => 1, 'controls' => 1], $this->detail($lot)['material']['exposure']);
        $this->postJson(route('calibration.trace.alert', $standard), [
            'context_lab_id' => $this->lab->id, 'revision' => $standard->revision(), 'reason' => 'Rever informação da referência.',
            'owner_id' => $this->actor->id, 'due_on' => today()->addWeek()->toDateString(),
        ])->assertRedirect();
        $affected = $standard->issues()->sole()->affected;
        $this->assertSame([$lot->id], $affected['materials']);
        $this->assertSame([$output->id], $affected['reagents']);
        $this->assertSame([$entry->id], $affected['lots']);
        $this->assertSame('held', $output->fresh()->release_state);
        $this->assertSame(1, $this->gate($entry)['pending_traceability']);
        $this->assertSame(1, $this->gate($entry)['pending_reagents']);
    }

    public function test_the_stock_ledger_rejects_an_approved_version_that_belongs_to_another_receipt(): void
    {
        $first = $this->receive();
        $version = $this->submitDocument($first);
        $this->review($first)->assertRedirect();
        $second = $this->receive(['batch_number' => 'LT-02']);
        $this->submitDocument($second, ['number' => 'MR-2026-551']);
        $this->review($second)->assertRedirect();
        DB::table('i_inventory_batches')->where('id', $second->id)->update(['material_certificate_id' => $version->id]);
        $this->consume($second)->assertJsonValidationErrors('batch_id');
        $this->assertSame('2.1250', $second->fresh()->qty_remaining);
        $this->assertFalse($second->consumptions()->exists());
    }

    public function test_a_pending_document_can_expire_without_expiring_the_received_lot(): void
    {
        $lot = $this->receive(['expiry_date' => today()->addYear()->toDateString()]);
        $document = $this->submitDocument($lot, ['expires_on' => today()->toDateString()]);
        $this->travel(1)->day();
        $filter = route('vap-inventory.reference-materials.index', ['state' => 'expired']);
        $this->assertSame(1, $this->get($filter)->assertOk()->inertiaProps('lots.total'));
        $agenda = collect(app(QualityAgenda::class)->items($this->actor, $this->lab->id))->firstWhere('url', route('vap-inventory.lots.show', $lot));
        $this->assertStringContainsString('Documento vencido', $agenda['note']);
        $this->assertSame($document->expires_on->toDateString(), $agenda['due']);
        $this->review($lot)->assertJsonValidationErrors('decision');
        $this->review($lot, 'returned')->assertRedirect();
        $this->assertSame(0, $this->get($filter)->assertOk()->inertiaProps('lots.total'));
        $this->assertSame('2027-12-12', $lot->fresh()->expiry_date->toDateString());
        $version = $this->submitDocument($lot, ['number' => 'MR-2026-561']);
        $this->review($lot)->assertRedirect();
        $this->assertSame('released', $lot->fresh()->release_state);
        $this->assertSame($version->expires_on->toDateString(), $lot->fresh()->expiry_date->toDateString());
    }

    public function test_a_suspended_standard_cannot_silently_change_a_pending_review_and_is_hidden_without_trace_permissions(): void
    {
        $standard = CalibrationStandard::factory()->certified()->create(['lab_id' => $this->lab->id])->certificates()->sole();
        $lot = $this->receive();
        $document = $this->submitDocument($lot, ['reference_ids' => [$standard->id]]);
        $this->postJson(route('calibration.trace.alert', $standard), [
            'context_lab_id' => $this->lab->id, 'revision' => $standard->revision(), 'reason' => 'Confirmação da cadeia solicitada ao emissor.',
            'owner_id' => $this->actor->id, 'due_on' => today()->addWeek()->toDateString(),
        ])->assertRedirect();
        $this->review($lot)->assertJsonValidationErrors('reference_ids');
        $this->assertSame('pending', $document->fresh()->decision);
        $this->assertDatabaseMissing('calibration_trace_uses', ['material_certificate_id' => $document->id]);
        $this->assertTrue($this->detail($lot)['material']['versions'][0]['references'][0]['blocked']);
        $reader = $this->operator(false);
        foreach (['view_inventory', 'view_iitems'] as $ability) {
            $reader->givePermissionTo(Permission::findOrCreate($ability, 'web'));
        }
        $this->actingAs($reader);
        $record = $this->detail($lot)['material'];
        $this->assertFalse($record['review']);
        $this->assertFalse($record['submit']);
        $this->assertSame([], $record['versions'][0]['references']);
        $this->get(route('vap-inventory.reference-materials.record', $lot))->assertOk()->assertDownload();
        $this->review($lot, 'returned')->assertForbidden();
        $this->actingAs($this->actor);
        $this->review($lot, 'returned')->assertRedirect();
    }

    public function test_archived_entries_remain_readable_but_are_excluded_from_identification_and_issue(): void
    {
        $lot = $this->receive();
        $this->submitDocument($lot);
        $this->review($lot)->assertRedirect();
        DB::table($this->warehouse->getTable())->where('id', $this->warehouse->id)->update(['deleted_at' => now()]);
        $records = $this->get(route('vap-inventory.reference-materials.index'))->assertOk();
        $this->assertTrue($records->inertiaProps('lots.data.0.archived'));
        $this->assertFalse($this->detail($lot)['permissions']['consume']);
        $this->get(route('vap-inventory.reference-materials.record', $lot))->assertOk()->assertDownload();
        $this->getJson(route('vap-inventory.reference-materials.intake', ['kind' => 'order', 'context_lab_id' => $this->lab->id]))
            ->assertOk()->assertJsonCount(0);
    }

    public function test_a_new_catalogue_material_starts_with_a_non_issuable_opening_balance_then_links_back_to_its_own_lots(): void
    {
        $this->get(route('vap-inventory.items.create', ['inventory_type' => 'material', 'reference' => 1]))
            ->assertOk()->assertInertia(fn ($page) => $page->where('referenceRegistration', true));
        $name = 'Material inicial '.fake()->uuid();
        $response = $this->post(route('vap-inventory.items.store'), [
            'name' => $name, 'category_id' => $this->item->category_id, 'unit_id' => $this->item->unit_id, 'consumption_mode' => 'reference',
            'warehouses' => [['id' => $this->warehouse->id, 'qty_available' => '0.1250', 'min_stock_level' => '0.0001', 'reorder_point' => '0.0125']],
        ])->assertSessionHasNoErrors();
        $item = InventoryItem::forLaboratory($this->lab->id)->where('name', $name)->sole();
        $response->assertRedirect(route('vap-inventory.items.show', $item));
        $this->assertSame('reference', $item->consumption_mode);
        $stock = $item->inventory()->sole();
        $this->assertSame('0.0000', InventoryAvailability::describe($stock->load('batches'), $item)->usable_quantity);
        $this->post(route('vap-inventory.lots.register', $stock), [
            'batch_number' => 'MR-0003', 'received_date' => today()->toDateString(), 'reason' => 'Conferência do saldo inicial.',
            'expected_loose' => '0.1250', 'quantity' => '0.1250',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $lot = $stock->batches()->sole();
        $document = $this->submitDocument($lot);
        $this->review($lot)->assertRedirect();
        $this->receive();
        $page = $this->get(route('vap-inventory.items.show', $item))->assertOk();
        $this->assertSame($document->id, $page->inertiaProps('inventory.0.batches.0.material_certificate.id'));
        $this->assertTrue($page->inertiaProps('canUseInControl'));
        $register = $this->get(route('vap-inventory.reference-materials.index', ['item' => $item->id]))->assertOk();
        $this->assertSame(1, $register->inertiaProps('lots.total'));
        $this->assertSame($name, $register->inertiaProps('selectedItem.name'));
        $this->assertSame($lot->id, $register->inertiaProps('lots.data.0.id'));
        $other = ReferenceMaterialCertificate::factory()->create();
        $this->get(route('vap-inventory.reference-materials.index', ['item' => $other->batch->inventory->item_id]))->assertNotFound();
    }

    public function test_a_failed_audit_rolls_back_the_new_document_lot_log_and_private_upload(): void
    {
        Storage::fake('local');
        $lot = $this->receive();
        $revision = $this->detail($lot)['revision'];
        ISOActivityLog::creating(static function (ISOActivityLog $entry): void {
            if ($entry->log_name === ReferenceMaterialCertificate::LOG) {
                $entry->properties = collect([]);
            }
        });
        $file = UploadedFile::fake()->createWithContent('relatorio.pdf', "%PDF-1.6\nmaterial\n%%EOF");
        $this->postJson(route('vap-inventory.reference-materials.submit', $lot), $this->document($lot, [
            'attachment' => $file, 'evidence_reference' => null,
        ]))->assertJsonValidationErrors('history');
        $this->assertSame($revision, $this->detail($lot)['revision']);
        $this->assertNull($lot->fresh()->material_certificate_id);
        $this->assertDatabaseMissing('reference_material_certificates', ['batch_id' => $lot->id]);
        $this->assertSame([], Storage::disk('local')->allFiles('quality-evidence'));
    }

    public function test_a_change_to_the_stored_evidence_cannot_be_approved_or_passed_to_the_stock_ledger(): void
    {
        $lot = $this->receive();
        $version = $this->submitDocument($lot);
        $snapshot = $this->detail($lot)['revision'];
        DB::table('reference_material_certificates')->where('id', $version->id)->update(['storage' => 'Posição corrigida']);
        $this->review($lot, 'approved', ['revision' => $snapshot])->assertJsonValidationErrors('revision');
        ReferenceMaterialCertificate::updated(static function (ReferenceMaterialCertificate $record) use ($version): void {
            if ($record->id === $version->id) {
                DB::table('reference_material_certificates')->where('id', $record->id)->update(['properties->0->value' => '14.050']);
            }
        });
        $this->review($lot)->assertJsonValidationErrors('history');
        $this->assertSame('pending', $version->fresh()->decision);
        $this->assertSame('9.903', $version->fresh()->properties[0]['value']);
        $this->assertSame('held', $lot->fresh()->release_state);
        $this->assertNull($lot->fresh()->material_released_on);
    }

    public function test_labels_keep_the_version_and_never_show_partial_or_unverified_storage_instructions(): void
    {
        $lot = $this->receive();
        $storage = 'Armário de referência, posição B';
        $this->submitDocument($lot, ['storage' => $storage, 'number' => 'MR-'.str_repeat('X', 92).'-END']);
        $printed = null;
        view()->composer('reports.labels.reagents', function (View $view) use (&$printed): void {
            $printed = $view->getData()['batches'];
        });
        $label = function () use ($lot, &$printed): TestView {
            $response = $this->get(route('printBatchLabels', ['ids' => $lot->id, 'format' => 'material', 'copies' => 2]))->assertOk();
            $this->assertSame(2, preg_match_all('~/Type\s*/Page\b~', $response->getContent()));

            return $this->view('reports.labels.reagents', ['batches' => $printed]);
        };
        $label()->assertSee('Por verificar')->assertSee('NÃO UTILIZAR')->assertDontSee($storage);
        $this->review($lot)->assertRedirect();
        $label()->assertSee($storage)->assertSee('-END v1')->assertDontSee('NÃO UTILIZAR');
        $this->review($lot, 'withdrawn')->assertRedirect();
        $label()->assertSee('Certificado retirado')->assertDontSee($storage);
        $this->submitDocument($lot, ['number' => 'MR-002', 'storage' => $storage.' conforme o registo de localização do laboratório.']);
        $this->review($lot)->assertRedirect();
        $label()->assertSee('Conservação · ver ficha QR')->assertSee('MR-002 v2')->assertDontSee('Armário de referência');
    }
}
