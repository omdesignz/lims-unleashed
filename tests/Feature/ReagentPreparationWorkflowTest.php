<?php

namespace Tests\Feature;

use App\Models\CalibrationStandard;
use App\Models\CalibrationTraceIssue;
use App\Models\EquipmentControl;
use App\Models\Inventory;
use App\Models\InventoryBatch;
use App\Models\InventoryItem;
use App\Models\InventoryItemTransfer;
use App\Models\InventoryItemWarehouse;
use App\Models\InventoryTransaction;
use App\Models\InventoryUnit;
use App\Models\ItemCategory;
use App\Models\Permission;
use App\Models\ReagentConsumption;
use App\Models\Role;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\VAPSampleEntry;
use App\Services\InternalQualityControlReview;
use App\Services\ReagentTraceability;
use App\Support\QualityAgenda;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ReagentPreparationWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    private VAPLab $lab;

    private User $actor;

    private InventoryItemWarehouse $warehouse;

    private InventoryItem $product;

    private InventoryBatch $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 22)->setTime(10, 30));
        $this->lab = VAPLab::factory()->create();
        $this->actor = $this->operator();
        $this->actingAs($this->actor)->withSession(['active_lab_id' => $this->lab->id]);
        $this->warehouse = InventoryItemWarehouse::create(['lab_id' => $this->lab->id, 'name' => 'Central '.fake()->uuid()]);
        $category = ItemCategory::create(['name' => 'Outros artigos '.fake()->uuid(), 'inventory_type' => 'material']);
        $unit = InventoryUnit::create(['code' => 'un-'.fake()->numerify('######'), 'description' => 'Unidades']);
        $attributes = ['lab_id' => $this->lab->id, 'category_id' => $category->id, 'unit_id' => $unit->id,
            'consumption_mode' => 'reagent', 'is_reagent' => true, 'standard_cost' => 12];
        $this->product = InventoryItem::create($attributes + ['name' => 'Reagente preparado', 'code' => 'PREP-13']);
        $item = InventoryItem::create($attributes + ['name' => 'Reagente de origem', 'code' => 'REG-14']);
        $stock = Inventory::create(['lab_id' => $this->lab->id, 'warehouse_id' => $this->warehouse->id, 'item_id' => $item->id,
            'qty_available' => '5.1255', 'min_stock_level' => 0, 'reorder_point' => 0, 'status' => 'AVAILABLE']);
        $this->source = InventoryBatch::create(['inventory_id' => $stock->id, 'batch_number' => 'ORI-717',
            'qty_remaining' => '5.1255', 'qty_received' => '5.1255', 'received_date' => today()->subDay(),
            'expiry_date' => today()->addDays(3)]);
        Event::fake([fn (string $event): bool => str_starts_with($event, 'App\\Events\\')]);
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

    /** @param array<string,mixed> $values
     * @return array<string,mixed> */
    private function payload(array $values = []): array
    {
        return [
            'context_lab_id' => $this->lab->id, 'request_id' => (string) Str::uuid(), 'item_id' => $this->product->id,
            'warehouse_id' => $this->warehouse->id, 'quantity' => '2,1250', 'prepared_on' => today()->toDateString(),
            'expiry_date' => today()->addDays(14)->toDateString(), 'reference' => 'Registo interno R-14', 'storage' => 'Armário 12',
            'sources' => [['batch_id' => $this->source->id, 'quantity' => '0,6255']], ...$values,
        ];
    }

    /** @param array<string,mixed> $values */
    private function prepare(array $values = []): InventoryBatch
    {
        $payload = $this->payload($values);
        $this->postJson(route('vap-inventory.reagents.store'), $payload)->assertRedirect();

        return InventoryBatch::where('preparation_request_id', $payload['request_id'])->sole();
    }

    /** @return array<string,mixed> */
    private function detail(InventoryBatch $lot): array
    {
        return $this->get(route('vap-inventory.lots.show', $lot))->assertOk()->viewData('page')['props'];
    }

    /** @param array<string,mixed> $values */
    private function decide(InventoryBatch $lot, string $operation, array $values = []): TestResponse
    {
        return $this->postJson(route('vap-inventory.lots.control', $lot), [
            'operation' => $operation, 'reason' => 'Conferência física registada.', 'revision' => $this->detail($lot)['revision'],
            ...$values,
        ]);
    }

    private function release(InventoryBatch $lot): void
    {
        $this->decide($lot, 'release', ['evidence' => 'Verificação aprovada V-118'])->assertRedirect();
        $this->assertSame('released', $lot->fresh()->release_state);
    }

    private function consume(InventoryBatch $lot): TestResponse
    {
        return $this->postJson(route('vap-inventory.reagents.consume', $this->product), [
            'warehouse_id' => $lot->inventory->warehouse_id, 'used_by' => 'Analista', 'batch_id' => $lot->id,
            'quantity_used' => '0.1250', 'date' => today()->toDateString(),
        ]);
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

    public function test_preparation_links_movements_once_and_awaits_a_documented_release(): void
    {
        $payload = $this->payload();
        $route = route('vap-inventory.reagents.store');
        $this->postJson($route, $payload)->assertRedirect();
        $lot = InventoryBatch::where('preparation_request_id', $payload['request_id'])->sole();
        $this->postJson($route, $payload)->assertRedirect(route('vap-inventory.lots.show', $lot));
        $this->postJson($route, [...$payload, 'quantity' => '4'])->assertJsonValidationErrors('request_id');
        $this->assertStringStartsWith('PR-20261222-', $lot->batch_number);
        $this->assertSame('held', $lot->release_state);
        $this->assertSame('2.1250', $lot->qty_remaining);
        $this->assertSame('2.1250', $lot->inventory->qty_available);
        $this->assertSame('2.1250', $lot->transactions()->sole()->qty);
        $this->assertSame('4.5000', $this->source->fresh()->qty_remaining);
        $this->assertSame('4.5000', $this->source->inventory->qty_available);
        $this->assertSame('-0.6255', $this->source->transactions()->sole()->qty);
        $use = $lot->inputs()->sole();
        $this->assertSame($this->source->id, $use->batch_id);
        $movement = $this->get(route('vap-inventory.reagents.consumption.show', $use))->assertOk();
        $this->assertFalse($movement->inertiaProps('consumption.can_reverse'));
        $this->assertSame(route('vap-inventory.lots.show', $lot), $movement->inertiaProps('consumption.destination.url'));
        $this->post(route('vap-inventory.reagents.consumption.reverse', $use))->assertSessionHasErrors('consumption');
        $this->assertSame('0.6255', $this->detail($lot)['provenance']['inputs'][0]['quantity']);
        $this->assertSame($lot->id, $this->detail($this->source)['provenance']['outputs'][0]['id']);
        $this->consume($lot)->assertUnprocessable();
        $this->decide($lot, 'release')->assertJsonValidationErrors('evidence');
        $this->release($lot);
        $this->travel(31)->seconds();
        $this->consume($lot)->assertOk();
        $this->assertSame('2.0000', $lot->fresh()->qty_remaining);
        $this->assertSame('Verificação aprovada V-118', $lot->fresh()->quality_log[1]['evidence']);
        $this->postJson($route, $this->payload(['batch_number' => strtolower($lot->batch_number)]))->assertJsonValidationErrors('batch_number');
    }

    public function test_scoped_form_picker_and_register_expose_effective_dates_and_pending_work(): void
    {
        $inputs = ['item' => $this->product->id, 'source' => $this->source->id];
        $page = $this->get(route('vap-inventory.reagents.create', $inputs))->assertOk();
        $this->assertSame($this->product->id, $page->inertiaProps('initialItem'));
        $this->assertSame($this->source->id, $page->inertiaProps('initialLot.id'));
        $query = fn (string $search): TestResponse => $this->getJson(route('vap-inventory.reagents.sources', [
            'context_lab_id' => $this->lab->id, 'search' => $search,
        ]));
        $query('BATCH:'.$this->source->id)->assertOk()->assertJsonPath('0.number', 'ORI-717');
        $query('origem')->assertOk()->assertJsonPath('0.quantity', '5.1255');
        $lot = $this->prepare();
        $query('BATCH:'.$lot->id)->assertOk()->assertJsonCount(1)->assertJsonMissing(['blocked' => null]);
        $page = $this->get(route('vap-inventory.reagents.index', ['origin' => 'awaiting']))->assertOk();
        $this->assertTrue($page->inertiaProps('workspace'));
        $this->assertSame($lot->id, $page->inertiaProps('lots.data.0.id'));
        $this->assertTrue($page->inertiaProps('lots.data.0.prepared'));
    }

    public function test_qc_uses_stock_once_flags_changed_evidence_and_preserves_a_reversal(): void
    {
        $entry = $this->entry();
        $stale = $this->gate($entry)['revision'];
        $this->record($entry, $this->source, ['used_on' => today()->subDay()->toDateString()])->assertJsonValidationErrors('used_on');
        $this->record($entry, $this->source)->assertRedirect();
        $this->record($entry, $this->source, ['revision' => $stale])->assertJsonValidationErrors('revision');
        $use = ReagentConsumption::where('sample_entry_id', $entry->id)->sole();
        $this->assertSame('5.1004', $this->source->fresh()->qty_remaining);
        $report = $this->get(route('vap-inventory.reagents.consumption.index'))->assertOk();
        $this->assertSame('quality', $report->inertiaProps('consumptions.data.0.destination.kind'));
        $this->assertTrue($report->inertiaProps('consumptions.data.0.can_reverse'));
        $this->assertSame('review_due', $entry->fresh()->qualityControlDecision());
        $this->assertSame($use->id, $this->gate($entry)['reagents']['uses'][0]['id']);
        $this->assertSame($entry->id, $this->detail($this->source)['provenance']['controls'][0]['id']);
        $this->decide($this->source, 'hold')->assertRedirect();
        $this->assertSame(1, $this->gate($entry)['pending_reagents']);
        $this->assertFalse($this->gate($entry)['can_review']);
        $this->deleteJson(route('vap_samples.samples.destroy', $entry))->assertJsonValidationErrors('sample');
        $queue = $this->get(route('vap_samples.internal_qc', ['stage' => 'deviations']))->assertOk();
        $this->assertSame(1, $queue->inertiaProps('samples.data.0.pending_reagents'));
        $this->record($entry, $this->source)->assertJsonValidationErrors('batch_id');
        $this->post(route('vap-inventory.reagents.consumption.reverse', $use))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('5.1255', $this->source->fresh()->qty_remaining);
        $this->assertSame(0, $this->gate($entry)['pending_reagents']);
        $this->assertTrue($this->gate($entry)['reagents']['uses'][0]['reversed']);
    }

    public function test_opening_cannot_extend_the_expiry_and_stays_with_transferred_stock(): void
    {
        $lot = $this->prepare();
        $opened = ['opened_on' => today()->toDateString(), 'expiry_date' => today()->addDay()->toDateString()];
        $this->decide($lot, 'open', $opened)->assertJsonValidationErrors('operation');
        $this->release($lot);
        $this->decide($lot, 'open', ['opened_on' => today()->subDay()->toDateString()] + $opened)->assertJsonValidationErrors('opened_on');
        $this->decide($lot, 'open', ['expiry_date' => today()->addMonth()->toDateString()] + $opened)->assertJsonValidationErrors('expiry_date');
        $this->decide($lot, 'open', $opened)->assertRedirect();
        $this->decide($lot, 'open', $opened)->assertJsonValidationErrors('operation');
        $this->assertSame(today()->addDays(14)->toDateString(), $lot->fresh()->sealed_expiry_date->toDateString());
        $destination = InventoryItemWarehouse::create(['lab_id' => $this->lab->id, 'name' => 'Armazém 2']);
        $this->post(route('vap-inventory.transfers.store'), ['source_id' => $this->warehouse->id, 'destination_id' => $destination->id,
            'item_id' => $this->product->id, 'batch_id' => $lot->id, 'qty' => '0.5', 'sent_date' => today()->toDateString(),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $sent = InventoryItemTransfer::where('batch_id', $lot->id)->sole();
        $this->travel(1)->days();
        $this->post(route('vap-inventory.transfers.receive', $sent), [
            'actual_qty' => '0.5', 'received_date' => today()->toDateString(),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $child = InventoryBatch::where('root_batch_id', $lot->id)->sole();
        $this->assertSame($opened['opened_on'], $child->opened_on->toDateString());
        $this->assertSame($opened['expiry_date'], $child->expiry_date->toDateString());
        $this->assertSame('Registo interno R-14', $this->detail($child)['provenance']['reference']);
        $this->assertSame(2, $this->get(route('vap-inventory.reagents.index', ['origin' => 'opened']))->assertOk()->inertiaProps('lots.total'));
        $filter = ['search' => 'BATCH:'.$child->id];
        $preview = $this->get(route('vap-inventory.items.reagents.expiry', $filter))->assertOk()->inertiaProps('lotPreview.0');
        $this->assertTrue($preview['prepared']);
        $this->assertSame('2026-12-22', $preview['prepared_on']);
        $this->assertSame('2026-12-23', $preview['received_date']);
        $this->assertSame($opened['opened_on'], $preview['opened_on']);
        $this->assertSame($opened['expiry_date'], $preview['effective_expiry']);
        $this->post(route('vap-inventory.analytics.report'), $filter + ['reportType' => 'expiry', 'format' => 'csv'])
            ->assertOk()->assertSee('Preparação interna')->assertSee('Aberto em 22/12/2026')->assertSee('Validade original 05/01/2027')
            ->assertSee($opened['expiry_date'])->assertSee($child->batch_number.' #'.$child->id)->assertDontSee($lot->batch_number.' #'.$lot->id.'"', false);
        $this->consume($child)->assertOk();
        $this->travel(1)->days();
        $this->consume($child)->assertUnprocessable();
        $this->consume($lot)->assertUnprocessable();
        $this->assertSame(2, $this->get(route('vap-inventory.reagents.index', ['state' => 'expired']))->assertOk()->inertiaProps('lots.total'));
        $this->assertSame('0.3750', $child->fresh()->qty_remaining);
    }

    public function test_expiry_scan_links_the_authorised_item_card_and_respects_the_lot_warehouse(): void
    {
        $this->product->update(['reagent_expiry_date' => today()->addDays(18)]);
        $lot = $this->prepare(['batch_number' => 'PR-RQ-18']);
        $report = fn (string $search, ?int $warehouse = null): TestResponse => $this->get(route('vap-inventory.items.reagents.expiry', [
            'search' => $search, 'warehouse_id' => $warehouse,
        ]))->assertOk();
        foreach (['BATCH:'.$lot->id, 'pr-rq-18'] as $search) {
            $page = $report($search, $this->warehouse->id);
            $this->assertSame($this->product->id, $page->inertiaProps('reagents.data.0.id'));
            $this->assertSame('2027-01-09', $page->inertiaProps('reagents.data.0.reagent_expiry_date'));
            $this->assertSame('2027-01-05', $page->inertiaProps('lotPreview.0.effective_expiry'));
        }

        $second = InventoryItemWarehouse::create(['lab_id' => $this->lab->id, 'name' => 'Segundo armazém']);
        Inventory::create(['lab_id' => $this->lab->id, 'warehouse_id' => $second->id, 'item_id' => $this->product->id,
            'qty_available' => 1, 'min_stock_level' => 0, 'reorder_point' => 0, 'status' => 'AVAILABLE']);
        $this->assertSame(0, $report('BATCH:'.$lot->id, $second->id)->inertiaProps('reagents.total'));

        $catalogue = $this->operator(false);
        $catalogue->givePermissionTo(Permission::findOrCreate('view_iitems', 'web'));
        $this->actingAs($catalogue);
        $this->assertSame(0, $report($lot->batch_number)->inertiaProps('reagents.total'));
        $this->assertSame(0, $report('BATCH:'.$lot->id)->inertiaProps('reagents.total'));
        $this->assertSame(1, $report($this->product->code)->inertiaProps('reagents.total'));
    }

    public function test_lot_investigation_traces_multiple_preparations_and_blocks_premature_release(): void
    {
        $lot = $this->prepare();
        $this->release($lot);
        $next = $this->prepare(['sources' => [['batch_id' => $lot->id, 'quantity' => '0.1245']]]);
        $this->release($next);
        $this->assertSame('4.1255', $next->inventory->qty_available);
        $this->decide($this->source, 'hold')->assertRedirect();
        foreach ([$lot, $next] as $affected) {
            $this->assertSame('held', $affected->fresh()->release_state);
            $this->decide($affected, 'release', ['evidence' => 'Confirmação revista'])->assertJsonValidationErrors('operation');
        }
        $this->release($this->source);
        $this->release($lot);
        $this->release($next);
        $this->decide($this->source, 'report', ['title' => 'Retenção de lote', 'severity' => 'high'])->assertRedirect();
        $this->assertSame('held', $next->fresh()->release_state);
        $this->decide($lot, 'release', ['evidence' => 'Verificado'])->assertJsonValidationErrors('operation');
    }

    public function test_calibration_investigation_finds_the_preparation_and_qc_entry_and_demands_explicit_reapproval(): void
    {
        $cert = CalibrationStandard::factory()->certified()->create(['lab_id' => $this->lab->id])->certificates()->sole();
        $equipment = EquipmentControl::factory()->inService()->create(['lab_id' => $this->lab->id])->item;
        $lot = $this->prepare(['reference_ids' => [$cert->id], 'equipment_id' => $equipment->id]);
        $this->assertSame($cert->number, $this->detail($lot)['provenance']['certificates'][0]['number']);
        $this->assertSame($equipment->id, $lot->inputs()->sole()->equipment_id);
        $this->release($lot);
        $entry = $this->entry();
        $this->record($entry, $lot)->assertRedirect();
        $this->postJson(route('calibration.trace.alert', $cert), [
            'context_lab_id' => $this->lab->id, 'revision' => $cert->revision(), 'reason' => 'Rever a emissão do certificado recebido.',
            'owner_id' => $this->actor->id, 'due_on' => today()->addWeek()->toDateString(),
        ])->assertRedirect();
        $issue = $cert->issues()->sole();
        $this->assertSame([$lot->id], $issue->affected['reagents']);
        $this->assertSame($issue->reference(), $this->detail($lot)['provenance']['incidents'][0]['reference']);
        $this->get(route('calibration.standards.pdf', [$cert->standard, $cert]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get(route('vap_samples.internal_qc.record', $entry))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertContains($entry->id, $issue->affected['lots']);
        $this->assertSame(1, $this->gate($entry)['pending_traceability']);
        $this->assertSame(1, $this->gate($entry)['pending_reagents']);
        $this->assertTrue($this->detail($lot)['provenance']['certificates'][0]['blocked']);
        $this->decide($lot, 'release', ['evidence' => 'Verificação revista'])->assertJsonValidationErrors('operation');
        $this->postJson(route('vap-inventory.reagents.store'), $this->payload(['reference_ids' => [$cert->id]]))->assertJsonValidationErrors('reference_ids');
        foreach (['assess', 'verify'] as $operation) {
            $this->postJson(route('calibration.trace.work', $issue), [
                'context_lab_id' => $this->lab->id, 'revision' => $issue->fresh()->revision(), 'operation' => $operation,
                'assessment' => 'Revista a validade dos resultados afectados.', 'disposition' => 'reinstate',
                'verification' => 'Verificada a confirmação do emissor e revistos todos os registos.',
            ])->assertRedirect();
        }
        $this->assertSame('held', $lot->fresh()->release_state);
        $this->assertSame(1, $this->gate($entry)['pending_reagents']);
        $this->release($lot);
        $this->assertSame(0, $this->gate($entry)['pending_reagents']);
        $this->assertSame('review_due', $entry->fresh()->qualityControlDecision());
    }

    public function test_reagent_labels_include_each_requested_copy_and_restrict_the_selection(): void
    {
        $lot = $this->prepare(['storage' => str_repeat('W', 119), 'batch_number' => str_repeat('B', 64), 'reference' => str_repeat('W', 180)]);
        $labels = fn (string $ids, string $count = '1'): TestResponse => $this->get(route('printBatchLabels', [
            'ids' => $ids, 'copies' => $count, 'format' => 'reagent',
        ]));
        $response = $labels($this->source->id.','.$lot->id.','.$lot->id, '2')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame(4, preg_match_all('~/Type\s*/Page\b~', $response->getContent()));
        $labels((string) $lot->id, '51')->assertUnprocessable();
        $labels((string) $lot->id, '-1')->assertUnprocessable();
        $labels((string) $lot->id, '0')->assertUnprocessable();
        $labels($lot->id.',99999999999999')->assertNotFound();
        $this->getJson(route('inventory.batches.lookup', 'BATCH:'.$lot->id))->assertOk()->assertJsonPath('prepared', true);
        $this->release($lot);
        $this->decide($lot, 'open', ['opened_on' => today()->toDateString(), 'expiry_date' => today()->addDays(2)->toDateString()])->assertRedirect();
        $this->getJson(route('inventory.batches.lookup', 'BATCH:'.$lot->id))->assertOk()
            ->assertJsonPath('opened_on', today()->toDateString())->assertJsonPath('effective_expiry', today()->addDays(2)->toDateString());
        $viewer = $this->operator(false);
        $viewer->givePermissionTo(Permission::findOrCreate('view_inventory', 'web'));
        $this->actingAs($viewer);
        $labels((string) $lot->id)->assertForbidden();
        $this->getJson(route('inventory.batches.lookup', $lot->id))->assertOk()->assertJsonMissingPath('prepared');
    }

    public function test_rejects_duplicate_unauthorised_or_unavailable_inputs_without_partial_movements(): void
    {
        $submit = fn (array $values): TestResponse => $this->postJson(route('vap-inventory.reagents.store'), $this->payload($values));
        $one = ['batch_id' => $this->source->id, 'quantity' => '0.5'];
        $otherLab = VAPLab::factory()->create();
        $other = InventoryItemWarehouse::create(['lab_id' => $otherLab->id, 'name' => 'Externo']);
        foreach (['.5', '+1', '3.', '1e3', '100000000000000', '0'] as $quantity) {
            $submit(['quantity' => $quantity])->assertJsonValidationErrors('quantity');
        }
        $submit(['context_lab_id' => $otherLab->id])->assertJsonValidationErrors('context_lab_id');
        $submit(['warehouse_id' => $other->id])->assertJsonValidationErrors('warehouse_id');
        $submit(['sources' => [$one, $one]])->assertJsonValidationErrors('sources.1.batch_id');
        $submit(['sources' => [['quantity' => '5.1256'] + $one]])->assertJsonValidationErrors('sources.0.quantity');
        $submit(['sources' => [['quantity' => '0.12345'] + $one]])->assertJsonValidationErrors('sources.0.quantity');
        $submit(['sources' => [$one, ['batch_id' => 999999999] + $one]])->assertJsonValidationErrors('sources.1.batch_id');
        $submit(['prepared_on' => today()->subDays(2)->toDateString()])->assertJsonValidationErrors('sources.0.batch_id');
        $submit(['expiry_date' => today()->subDay()->toDateString()])->assertJsonValidationErrors('expiry_date');
        $submit(['prepared_on' => today()->addDay()->toDateString()])->assertJsonValidationErrors('prepared_on');
        $this->product->update(['reagent_expiry_date' => today()->addWeek()]);
        $submit([])->assertJsonValidationErrors('expiry_date');
        $this->product->update(['reagent_expiry_date' => null]);
        $this->decide($this->source, 'hold')->assertRedirect();
        $submit([])->assertJsonValidationErrors('sources.0.batch_id');
        $this->release($this->source);
        $this->travel(4)->days();
        $submit([])->assertJsonValidationErrors('sources.0.batch_id');
        $this->assertSame('5.1255', $this->source->fresh()->qty_remaining);
        $this->assertFalse(Inventory::where('item_id', $this->product->id)->exists());
        $this->assertFalse(InventoryTransaction::where('lab_id', $this->lab->id)->exists());
    }

    public function test_reviewer_is_independent_when_available_and_the_links_respect_permissions(): void
    {
        $cert = CalibrationStandard::factory()->certified()->create(['lab_id' => $this->lab->id])->certificates()->sole();
        $lot = $this->prepare(['reference_ids' => [$cert->id]]);
        $reviewer = $this->operator(false);
        foreach (['view_inventory', 'view_iitems', 'edit_inventory', 'delete_reagent_consumption'] as $name) {
            $reviewer->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $this->decide($lot, 'release', ['evidence' => 'Registo aprovado'])->assertJsonValidationErrors('operation');
        $this->actingAs($reviewer);
        $this->get(route('vap-inventory.reagents.create'))->assertForbidden();
        $this->postJson(route('vap-inventory.reagents.store'), $this->payload())->assertForbidden();
        $this->getJson(route('vap-inventory.reagents.sources', ['context_lab_id' => $this->lab->id]))->assertForbidden();
        $this->assertEmpty($this->detail($lot)['provenance']['certificates']);
        $this->release($lot);
        $this->actingAs($this->actor);
        $entry = $this->entry();
        $this->record($entry, $lot)->assertRedirect();
        $use = ReagentConsumption::where('sample_entry_id', $entry->id)->sole();
        $this->actingAs($reviewer);
        $this->assertEmpty($this->detail($lot)['provenance']['controls']);
        $this->postJson(route('vap-inventory.reagents.quality', $entry), [])->assertForbidden();
        $this->post(route('vap-inventory.reagents.consumption.reverse', $use))->assertForbidden();
        $movement = $this->get(route('vap-inventory.reagents.consumption.show', $use))->assertOk()->inertiaProps('consumption');
        $this->assertArrayNotHasKey('destination', $movement);
        $this->assertArrayNotHasKey('sample_entry_id', $movement);
        $this->assertFalse($movement['can_reverse']);
    }

    public function test_an_interrupted_preparation_rolls_back_both_sides_of_the_ledger(): void
    {
        $other = InventoryBatch::create(['inventory_id' => $this->source->inventory_id, 'batch_number' => 'ORI-718',
            'qty_remaining' => '1.0000', 'qty_received' => '1.0000', 'received_date' => today(),
            'expiry_date' => today()->addDays(2)]);
        $this->source->inventory->update(['qty_available' => '6.1255']);
        $payload = $this->payload();
        $payload['sources'][] = ['batch_id' => $other->id, 'quantity' => '0.7500'];
        $id = $other->id;
        ReagentConsumption::creating(static function (ReagentConsumption $record) use ($id): void {
            if ($record->batch_id === $id) {
                throw new \RuntimeException('Interrupted movement');
            }
        });
        $this->withoutExceptionHandling();
        try {
            $this->postJson(route('vap-inventory.reagents.store'), $payload);
            $this->fail('The second movement should interrupt the transaction.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Interrupted movement', $error->getMessage());
        }
        $this->assertSame('5.1255', $this->source->fresh()->qty_remaining);
        $this->assertSame('1.0000', $other->fresh()->qty_remaining);
        $this->assertSame('6.1255', $other->inventory->qty_available);
        $this->assertFalse(Inventory::where('item_id', $this->product->id)->exists());
        $this->assertFalse(InventoryTransaction::where('lab_id', $this->lab->id)->exists());
        $this->assertFalse(ReagentConsumption::where('lab_id', $this->lab->id)->exists());
    }

    public function test_a_retrospective_opening_targets_only_work_outside_the_shorter_period(): void
    {
        $this->decide($this->source, 'hold')->assertRedirect();
        $this->release($this->source);
        $safe = $this->entry();
        $this->record($safe, $this->source)->assertRedirect();
        $this->assertFalse($this->gate($safe)['reagents']['uses'][0]['impact']);
        $this->assertSame(2, ReagentConsumption::where('sample_entry_id', $safe->id)->sole()->batch_event_count);
        $safeLot = $this->prepare();
        $this->release($safeLot);
        $this->travel(2)->days();
        $exposed = $this->entry();
        $this->record($exposed, $this->source)->assertRedirect();
        $affected = $this->prepare();
        $this->release($affected);
        $this->decide($this->source, 'open', ['opened_on' => '2026-12-22', 'expiry_date' => '2026-12-23'])->assertRedirect();
        $this->assertSame('released', $safeLot->fresh()->release_state);
        $this->assertSame('held', $affected->fresh()->release_state);
        $this->assertFalse($this->gate($safe)['reagents']['uses'][0]['impact']);
        $this->assertTrue($this->gate($exposed)['reagents']['uses'][0]['impact']);
        $this->assertSame('2026-12-25', $this->gate($exposed)['reagents']['uses'][0]['expiry']);
        $this->assertSame('2026-12-23', $this->detail($this->source)['lot']['effective_expiry']);
    }

    public function test_suspect_equipment_reaches_only_preparations_and_controls_inside_its_calibration_period(): void
    {
        $equipment = EquipmentControl::factory()->inService()->create(['lab_id' => $this->lab->id])->item;
        $cert = CalibrationStandard::factory()->certified()->create(['lab_id' => $this->lab->id, 'inventory_item_id' => $equipment->id])
            ->certificates()->sole();
        $lot = $this->prepare(['equipment_id' => $equipment->id]);
        $this->release($lot);
        $downstream = $this->prepare(['sources' => [['batch_id' => $lot->id, 'quantity' => '0.5']]]);
        $this->release($downstream);
        $other = $this->prepare();
        $this->release($other);
        $affected = $this->entry();
        $direct = $this->entry();
        $unrelated = $this->entry();
        $this->record($affected, $downstream)->assertRedirect();
        $this->record($direct, $this->source, ['equipment_id' => $equipment->id])->assertRedirect();
        $this->record($unrelated, $other)->assertRedirect();
        $this->postJson(route('calibration.trace.alert', $cert), [
            'context_lab_id' => $this->lab->id, 'revision' => $cert->revision(), 'reason' => 'Verificar a referência de calibração do equipamento.',
            'owner_id' => $this->actor->id, 'due_on' => today()->addWeek()->toDateString(),
        ])->assertRedirect();
        $issue = $cert->issues()->sole();
        $this->assertEqualsCanonicalizing([$lot->id, $downstream->id], $issue->affected['reagents']);
        $this->assertEqualsCanonicalizing([$affected->id, $direct->id], $issue->affected['lots']);
        $this->assertSame(1, $this->gate($direct)['pending_traceability']);
        $this->assertSame(1, $this->gate($affected)['pending_traceability']);
        $this->assertSame(0, $this->gate($unrelated)['pending_traceability']);
        $this->assertSame('held', $downstream->fresh()->release_state);
        $this->assertSame('released', $other->fresh()->release_state);
        $this->assertSame('released', $this->source->fresh()->release_state);
        $this->assertSame([], ReagentTraceability::equipmentExposure($this->lab->id, $equipment->id, [
            today()->subWeek()->toDateString() => today()->subDay()->toDateString(),
            today()->addWeek()->toDateString() => null,
        ])['reagents']);
    }

    public function test_agenda_shows_preparation_review_and_the_deadline_after_opening(): void
    {
        $lot = $this->prepare();
        $agenda = fn () => collect(app(QualityAgenda::class)->items($this->actor, $this->lab->id))
            ->firstWhere('url', route('vap-inventory.lots.show', $lot));
        $this->assertStringContainsString('Verificar preparação', $agenda()['note']);
        $this->release($lot);
        $this->decide($lot, 'open', ['opened_on' => today()->toDateString(), 'expiry_date' => today()->addDay()->toDateString()])->assertRedirect();
        $this->assertStringContainsString('após abertura', $agenda()['note']);
        $this->assertSame(today()->addDay()->toDateString(), $agenda()['due']);
        $this->travel(2)->days();
        $this->assertStringContainsString('Vencido', $agenda()['note']);
        $this->decide($lot, 'withdraw')->assertRedirect();
        $this->assertNull($agenda());
    }

    public function test_a_repeat_carries_only_the_stable_header_of_a_released_preparation(): void
    {
        $lot = $this->prepare(['notes' => 'Evidência do lote original']);
        $url = route('vap-inventory.reagents.create', ['repeat' => $lot->id]);
        $this->get($url)->assertNotFound();
        $this->release($lot);
        $this->assertTrue($this->detail($lot)['permissions']['repeat']);
        $page = $this->get($url)->assertOk();
        $this->assertSame($this->product->id, $page->inertiaProps('initialItem'));
        $this->assertNull($page->inertiaProps('initialLot'));
        $this->assertNotSame($lot->preparation_request_id, $page->inertiaProps('requestId'));
        $this->assertSame([
            'id' => $lot->id, 'number' => $lot->batch_number, 'warehouse' => $this->warehouse->id,
            'reference' => 'Registo interno R-14', 'storage' => 'Armário 12',
        ], $page->inertiaProps('previousPreparation'));
        $this->getJson(route('vap-inventory.reagents.create', ['source' => $this->source->id, 'repeat' => $lot->id]))
            ->assertJsonValidationErrors('repeat');
        $this->get(route('vap-inventory.reagents.create', ['repeat' => $this->source->id]))->assertNotFound();
    }

    public function test_an_indirect_withdrawal_cannot_be_bypassed_by_spending_or_withdrawing_the_parent_lot(): void
    {
        $parent = $this->prepare();
        $this->release($parent);
        $child = $this->prepare(['sources' => [['batch_id' => $parent->id, 'quantity' => $parent->qty_received]]]);
        $this->release($child);
        $issue = CalibrationTraceIssue::factory()->create([
            'lab_id' => $this->lab->id, 'state' => 'verified', 'verified_at' => now(), 'disposition' => 'withdraw',
            'affected' => ['reagents' => [$parent->id, $child->id]],
        ]);
        ReagentTraceability::flagIssue($issue, $this->actor);
        $detail = $this->detail($child);
        $this->assertSame('Certificado retirado', $detail['provenance']['incidents'][0]['status']);
        $this->assertStringContainsString('retirada', $detail['provenance']['releaseBlock']);
        $this->decide($child, 'release', ['evidence' => 'Verificado'])->assertJsonValidationErrors('operation');
        $this->consume($child)->assertUnprocessable();
    }

    public function test_lab_changes_cannot_carry_sources_preparations_or_internal_controls_across_boundaries(): void
    {
        $lot = $this->prepare();
        $this->release($lot);
        $entry = $this->entry();
        $revision = $this->gate($entry)['revision'];
        $peer = VAPLab::factory()->create();
        DB::table('lab_user')->insert(['lab_id' => $peer->id, 'user_id' => $this->actor->id]);
        $this->withSession(['active_lab_id' => $peer->id]);
        foreach (['source' => $this->source->id, 'repeat' => $lot->id, 'item' => $this->product->id] as $key => $id) {
            $this->get(route('vap-inventory.reagents.create', [$key => $id]))->assertNotFound();
        }
        $this->getJson(route('vap-inventory.reagents.sources', ['context_lab_id' => $this->lab->id]))->assertJsonValidationErrors('context_lab_id');
        $this->getJson(route('vap-inventory.reagents.sources', ['context_lab_id' => $peer->id, 'search' => 'BATCH:'.$lot->id]))
            ->assertOk()->assertJsonCount(0);
        $this->get(route('printBatchLabels', ['format' => 'reagent', 'ids' => $lot->id]))->assertNotFound();
        $this->postJson(route('vap-inventory.reagents.store'), $this->payload(['context_lab_id' => $peer->id]))->assertJsonValidationErrors('item_id');
        $this->postJson(route('vap-inventory.reagents.quality', $entry), [
            'context_lab_id' => $peer->id, 'revision' => $revision, 'batch_id' => $lot->id, 'quantity' => '1',
            'used_on' => today()->toDateString(), 'purpose' => 'Referência externa',
        ])->assertNotFound();
        $this->withSession(['active_lab_id' => $this->lab->id, 'impersonate' => 999]);
        $this->postJson(route('vap-inventory.reagents.store'), $this->payload())->assertForbidden();
        $this->postJson(route('vap-inventory.reagents.quality', $entry), [])->assertForbidden();
        $this->assertSame('2.1250', $lot->fresh()->qty_remaining);
    }

    public function test_qc_rejects_customer_samples_discarded_controls_and_undated_stock(): void
    {
        foreach ([
            ['client_submitted_info' => ['request_origin' => 'client']],
            ['sample_type' => 'AGUA'],
        ] as $values) {
            $entry = $this->entry();
            $entry->forceFill($values)->save();
            $this->postJson(route('vap-inventory.reagents.quality', $entry), [
                'context_lab_id' => $this->lab->id, 'revision' => str_repeat('a', 64), 'batch_id' => $this->source->id,
                'quantity' => '1', 'used_on' => today()->toDateString(), 'purpose' => 'Conferência do registo',
            ])->assertNotFound();
        }
        $discarded = $this->entry();
        $discarded->forceFill(['retention_status' => 'discarded'])->save();
        $this->record($discarded, $this->source)->assertJsonValidationErrors('revision');
        $this->source->update(['expiry_date' => null]);
        $this->record($this->entry(), $this->source)->assertJsonValidationErrors('batch_id');
        $this->assertSame('5.1255', $this->source->fresh()->qty_remaining);
    }

    public function test_a_change_to_the_preparation_evidence_during_the_ledger_write_aborts_the_whole_transaction(): void
    {
        $product = $this->product->id;
        InventoryTransaction::created(static function (InventoryTransaction $entry) use ($product): void {
            if ($entry->item_id === $product) {
                DB::table('i_inventory_batches')->where('id', $entry->batch_id)->update(['preparation->reference' => 'Changed']);
            }
        });
        $this->withoutExceptionHandling();
        try {
            $this->postJson(route('vap-inventory.reagents.store'), $this->payload());
            $this->fail('The stored preparation reference no longer matches the request.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Reagent preparation evidence changed.', $error->getMessage());
        }
        $this->assertSame('5.1255', $this->source->fresh()->qty_remaining);
        $this->assertFalse(InventoryTransaction::where('lab_id', $this->lab->id)->exists());
        $this->assertFalse(Inventory::where('item_id', $product)->exists());
    }

    public function test_a_spent_intermediate_lot_cannot_hide_a_pending_source_from_qc_or_another_preparation(): void
    {
        $intermediate = $this->prepare();
        $this->release($intermediate);
        $next = $this->prepare(['sources' => [['batch_id' => $intermediate->id, 'quantity' => '2.1']]]);
        $this->release($next);
        $entry = $this->entry();
        $this->record($entry, $intermediate, ['quantity' => '0.025'])->assertRedirect();
        $this->assertSame('0.0000', $intermediate->fresh()->qty_remaining);

        $this->decide($this->source, 'hold')->assertRedirect();
        $this->assertSame('held', $next->fresh()->release_state);
        $held = [['id' => $this->source->id, 'number' => 'ORI-717', 'item' => 'Reagente de origem']];
        $this->assertSame($held, $this->detail($next)['provenance']['pendingSources']);
        $this->assertSame(1, $this->gate($entry)['pending_reagents']);
        $this->assertSame($held, $this->gate($entry)['reagents']['pendingSources']);
        $this->assertSame(1, $this->get(route('vap_samples.internal_qc', ['stage' => 'deviations']))->assertOk()
            ->inertiaProps('samples.data.0.pending_reagents'));
        $this->decide($next, 'release', ['evidence' => 'Verificado'])->assertJsonValidationErrors('operation');

        $this->release($this->source);
        $this->assertSame(0, $this->gate($entry)['pending_reagents']);
        $this->assertSame('review_due', $entry->fresh()->qualityControlDecision());
        $this->assertSame([], $this->gate($entry)['reagents']['pendingSources']);
        $this->assertSame([], $this->detail($next)['provenance']['pendingSources']);
        $this->release($next);
    }

    public function test_holds_follow_stock_in_transit_even_if_the_source_warehouse_is_empty(): void
    {
        $entry = $this->entry();
        $this->record($entry, $this->source)->assertRedirect();
        $lot = $this->prepare();
        $this->release($lot);
        $destination = InventoryItemWarehouse::create(['lab_id' => $this->lab->id, 'name' => 'Armazém de trânsito']);
        $this->post(route('vap-inventory.transfers.store'), [
            'source_id' => $this->warehouse->id, 'destination_id' => $destination->id,
            'item_id' => $this->source->inventory->item_id, 'batch_id' => $this->source->id,
            'qty' => $this->source->fresh()->qty_remaining, 'sent_date' => today()->toDateString(),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('0.0000', $this->source->fresh()->qty_remaining);
        $this->decide($this->source, 'hold')->assertRedirect();
        $this->assertSame(1, $this->gate($entry)['pending_reagents']);
        $this->decide($lot, 'release', ['evidence' => 'Verificado'])->assertJsonValidationErrors('operation');
        $this->release($this->source);
        $this->assertSame(0, $this->gate($entry)['pending_reagents']);
        $this->release($lot);
    }

    public function test_a_scanned_lot_can_be_charged_directly_to_a_searched_current_control_from_inventory(): void
    {
        $lot = $this->prepare();
        $this->release($lot);
        $control = $this->entry();
        $control->update(['name' => 'Referência seleccionada']);
        $discarded = $this->entry();
        $discarded->update(['retention_status' => 'discarded']);
        $customer = VAPSampleEntry::factory()->create(['lab_id' => $this->lab->id, 'sample_type' => 'RAW_MATERIAL',
            'client_submitted_info' => ['request_origin' => 'client']]);
        $foreign = VAPSampleEntry::factory()->create(['lab_id' => VAPLab::factory()->create()->id, 'sample_type' => 'RAW_MATERIAL',
            'client_submitted_info' => ['request_origin' => 'internal']]);
        $intake = $this->get(route('vap-inventory.reagents.consumption.create', ['item_id' => $this->product->id,
            'batch_id' => $lot->id, 'warehouse_id' => $this->warehouse->id]))->assertOk();
        $this->assertSame($this->lab->id, $intake->inertiaProps('qualityLab'));
        $this->assertSame($lot->id, $intake->inertiaProps('prefill.batch_id'));
        $this->assertTrue(collect($intake->inertiaProps('reagents'))->firstWhere('id', $this->product->id)['reagent']);

        $search = fn (array $filter): TestResponse => $this->getJson(route('vap-inventory.reagents.controls', $filter + ['context_lab_id' => $this->lab->id]));
        $search([])->assertOk()->assertJsonCount(1)->assertJsonMissingPath('0.revision')->assertJsonMissingPath('0.client_submitted_info');
        $search(['search' => 'seleccionada'])->assertOk()->assertJsonPath('0.id', $control->id);
        $search(['search' => 'ausente'])->assertOk()->assertJsonCount(0);
        $search(['context_lab_id' => $foreign->lab_id])->assertJsonValidationErrors('context_lab_id');
        foreach ([$foreign, $customer, $discarded] as $entry) {
            $search(['entry' => $entry->id])->assertNotFound();
        }
        $revision = $search(['entry' => $control->id])->assertOk()->assertJsonPath('0.decided', true)->json('0.revision');
        $payload = ['revision' => $revision, 'open_control' => true, 'quantity' => '0,1255'];
        $this->record($control, $lot, $payload)->assertRedirect(route('vap_samples.internal_qc', ['stage' => 'all', 'sample' => $control->id]));
        $this->record($control, $lot, $payload)->assertJsonValidationErrors('revision');
        $search(['entry' => $control->id])->assertOk()->assertJsonCount(1, '0.uses')->assertJsonPath('0.uses.0', [
            'batch' => $lot->id, 'date' => '2026-12-22', 'quantity' => '0.1255',
        ]);
        $search([])->assertOk()->assertJsonMissingPath('0.uses');
        $this->assertSame('1.9995', $lot->fresh()->qty_remaining);
        $this->assertSame($lot->id, ReagentConsumption::where('sample_entry_id', $control->id)->sole()->batch_id);

        $limited = $this->operator(false);
        foreach (['view_inventory', 'view_iitems', 'add_reagent_consumption'] as $name) {
            $limited->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $this->actingAs($limited);
        $search([])->assertForbidden();
        $this->assertNull($this->get(route('vap-inventory.reagents.consumption.create'))->assertOk()->inertiaProps('qualityLab'));
    }
}
