<?php

namespace Tests\Feature;

use App\Models\ArchivedDocument;
use App\Models\CalibrationInstrument;
use App\Models\CalibrationProcedure;
use App\Models\CalibrationStandard;
use App\Models\CalibrationStandardCertificate;
use App\Models\CollectionProduct;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\CustomerRequest;
use App\Models\Department;
use App\Models\Formula;
use App\Models\IntegrationConnector;
use App\Models\Inventory;
use App\Models\InventoryDelivery;
use App\Models\InventoryItem;
use App\Models\InventoryItemSupplier;
use App\Models\InventoryItemWarehouse;
use App\Models\Invoice;
use App\Models\InvoiceCategory;
use App\Models\ItemCategory;
use App\Models\LabCode;
use App\Models\PaidService;
use App\Models\Parameter;
use App\Models\PaymentCategory;
use App\Models\Permission;
use App\Models\Profile;
use App\Models\ProposalComplianceAgreement;
use App\Models\QualityCertificate;
use App\Models\Quote;
use App\Models\Receipt;
use App\Models\ReportStudioTemplate;
use App\Models\Role;
use App\Models\User;
use App\Models\VAPFile;
use App\Models\VAPLab;
use App\Models\VAPLabel;
use App\Models\VAPLabelTemplate;
use App\Models\VAPProposal;
use App\Models\VAPProposalTemplate;
use App\Models\VAPSampleEntry;
use App\Models\Warehouse;
use App\Models\WorkflowTask;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Other tests prove who is refused these actions; here each one is carried out to its end.
 */
class ActionCompletionTest extends TestCase
{
    use DatabaseTransactions;

    private VAPLab $lab;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        config(['broadcasting.default' => 'null', 'mail.default' => 'array']);
        Storage::fake(config('filesystems.default', 'local'));
        Notification::fake();
        $this->lab = VAPLab::factory()->create();
        $this->operator = $this->member();
        $this->operator->assignRole(Role::findOrCreate('admin', 'web'));
        $this->actingAs($this->operator)->withSession(['active_lab_id' => $this->lab->id]);
    }

    private function member(): User
    {
        $user = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $user->id]);

        return $user;
    }

    public function test_a_role_is_created_and_changed_with_its_permissions(): void
    {
        $permissions = collect(['role_check_a', 'role_check_b'])->map(fn (string $name): int => Permission::findOrCreate($name, 'web')->id);
        $name = 'papel_'.Str::lower(Str::random(8));

        $this->post(route('roles.store'), ['name' => $name, 'label' => 'Papel', 'permissions' => [$permissions[0]]])->assertRedirect()->assertSessionHasNoErrors();
        $role = Role::query()->where('name', $name)->sole();
        $this->assertSame([$permissions[0]], $role->permissions()->pluck('permissions.id')->all());

        $change = ['name' => $name, 'label' => 'Papel revisto', 'permissions' => $permissions->all()];
        $this->put(route('roles.update', $role), $change)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Papel revisto', $role->fresh()->label);
        $this->assertEqualsCanonicalizing($permissions->all(), $role->permissions()->pluck('permissions.id')->all());

        $this->put(route('roles.update', $role), [...$change, 'permissions' => [2147483000]])->assertSessionHasErrors('permissions.0');
        $this->assertSame(2, $role->permissions()->count());
    }

    public function test_a_permission_is_created_for_administrators_and_renamed(): void
    {
        $name = 'permissao_'.Str::lower(Str::random(8));
        $this->get(route('permissions.create'))->assertSuccessful();
        $this->post(route('permissions.store'), ['name' => $name, 'label' => 'Nova'])->assertRedirect()->assertSessionHasNoErrors();
        $permission = Permission::query()->where('name', $name)->sole();
        $this->assertTrue(Role::findByName('admin', 'web')->permissions()->whereKey($permission->id)->exists());

        $this->get(route('permissions.edit', $permission))->assertSuccessful();
        $this->put(route('permissions.update', $permission), ['name' => $name, 'label' => 'Revista'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Revista', $permission->fresh()->label);
    }

    public function test_an_activity_entry_and_a_notice_can_be_removed_by_their_owner(): void
    {
        $entry = activity('sessions')->causedBy($this->operator)->log('Registo de teste');
        $this->delete(route('systemactivity.destroy', $entry))->assertRedirect();
        $this->assertNull(Activity::query()->find($entry->id));

        $notice = $this->operator->notifications()->create(['id' => (string) Str::uuid(), 'type' => 'test', 'data' => ['title' => 'Aviso']]);
        $this->delete(route('notifications.delete', $notice))->assertRedirect();
        $this->assertDatabaseMissing('notifications', ['id' => $notice->id]);
    }

    public function test_a_document_is_moved_and_an_earlier_revision_is_put_back_as_a_draft(): void
    {
        $upload = fn (string $text): UploadedFile => UploadedFile::fake()->createWithContent('PT-90.txt', $text);
        $file = VAPFile::query()->findOrFail($this->post(route('files.upload'), ['file' => $upload('Primeira')])->assertCreated()->json('data.id'));
        $folder = $this->post(route('files.upload-folder'), ['name' => 'Métodos'])->assertCreated()->json('data.id');

        $this->put(route('files.move', $file), ['parent_id' => $folder])->assertOk();
        $this->assertSame($folder, $file->fresh()->parent_id);
        $this->put(route('files.move', $file), ['parent_id' => null])->assertOk();
        $this->assertNull($file->fresh()->parent_id);

        $first = $file->versions()->sole();
        $this->post(route('files.revise', $file), ['file' => $upload('Segunda'), 'change_reason' => 'Correcção'])->assertOk();
        $this->post(route('files.versions.restore', ['file' => $file, 'version' => $first->id]), ['change_reason' => 'Reposição'])->assertOk();
        $restored = $file->fresh();
        $this->assertSame('draft', $restored->status);
        $this->assertSame(3, $restored->versions()->count());
        $this->assertSame($first->checksum, $restored->versions()->where('revision_code', $restored->revision_code)->sole()->checksum);
    }

    public function test_a_document_task_is_opened_and_concluded(): void
    {
        $file = $this->post(route('files.upload'), ['file' => UploadedFile::fake()->createWithContent('PT-91.txt', 'Texto')])->assertCreated()->json('data.id');
        $task = $this->postJson(route('workflow.tasks.store'), ['file_id' => $file, 'type' => 'review', 'assigned_to' => $this->member()->id])->assertSuccessful()->json('data.id');

        $this->putJson(route('workflow.tasks.update-status', $task), ['status' => 'completed'])->assertOk()->assertJsonPath('data.status', 'completed');
        $this->assertNotNull(WorkflowTask::query()->findOrFail($task)->completed_at);
    }

    public function test_calibration_instruments_and_standards_are_maintained(): void
    {
        $instrument = CalibrationInstrument::factory()->create(['lab_id' => $this->lab->id]);
        $this->put(route('calibration.instruments.update', $instrument), ['name' => 'Balança revista', 'discipline' => $instrument->discipline, 'unit' => $instrument->unit])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Balança revista', $instrument->fresh()->name);

        $code = 'PAD-'.Str::upper(Str::random(6));
        $kind = array_key_first(CalibrationStandard::KINDS);
        $this->post(route('calibration.standards.store'), ['code' => $code, 'name' => 'Massa E2', 'discipline' => 'mass', 'kind' => $kind, 'unit' => 'g', 'status' => 'active', 'context_lab_id' => $this->lab->id])->assertRedirect()->assertSessionHasNoErrors();
        $standard = CalibrationStandard::query()->where('code', $code)->where('lab_id', $this->lab->id)->sole();

        $certified = CalibrationStandard::factory()->create(['lab_id' => $this->lab->id]);
        $certificate = CalibrationStandardCertificate::factory()->create(['calibration_standard_id' => $certified->id, 'decision' => 'pending']);
        $this->delete(route('calibration.standards.certificates.destroy', [$certified, $certificate]), ['revision' => $certificate->fresh()->revision()])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $certificate->fresh()->decision);

        $this->delete(route('calibration.standards.destroy', $standard), ['revision' => $standard->revision()])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull(CalibrationStandard::query()->find($standard->id));
        foreach (['calibration.procedures.index', 'calibration.standards.index'] as $page) {
            $this->get(route($page))->assertOk();
        }
    }

    public function test_an_equipment_connection_is_mapped_tried_and_given_a_new_key(): void
    {
        $connector = IntegrationConnector::factory()->create(['lab_id' => $this->lab->id, 'direction' => 'inbound']);
        $this->post(route('integration-hub.mappings.store', $connector), [
            'name' => 'Leitura', 'field_paths' => ['sample_code' => 'result.sample', 'parameter_code' => 'result.parameter', 'value' => 'result.value'],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson(route('integration-hub.mappings.test', $connector), ['payload' => ['result' => ['sample' => 'A-1', 'parameter' => 'PH', 'value' => '7.1']]])
            ->assertOk()->assertJsonFragment(['sample_code' => 'A-1']);

        $previous = $connector->fresh()->ingest_token_hash;
        $this->post(route('integration-hub.connectors.rotate-token', $connector))->assertRedirect()->assertSessionHas('integration_token');
        $this->assertNotSame($previous, $connector->fresh()->ingest_token_hash);
        $this->post(route('integration-hub.connectors.test', $connector))->assertRedirect();
        $this->assertSame('ready', $connector->fresh()->health_status);
    }

    public function test_labels_and_their_models_are_created_switched_and_deleted(): void
    {
        $this->post(route('vap_labels.label-templates.store'), [
            'name' => 'Modelo de amostra', 'category' => 'sample', 'template_data' => ['content' => '{name}', 'width' => 60, 'height' => 30],
        ])->assertRedirect(route('vap_labels.label-templates.index'));
        $template = VAPLabelTemplate::query()->where('lab_id', $this->lab->id)->sole();
        $state = $template->fresh()->only(['is_featured', 'is_active']);
        $this->get(route('vap_labels.label-templates.edit', $template))->assertOk();
        $this->post(route('vap_labels.templates.toggle-featured', $template))->assertRedirect();
        $this->post(route('vap_labels.templates.toggle-status', $template))->assertRedirect();
        $this->assertSame([! $state['is_featured'], ! $state['is_active']], array_values($template->fresh()->only(['is_featured', 'is_active'])));

        $label = VAPLabel::query()->create(['lab_id' => $this->lab->id, 'name' => 'Etiqueta', 'content' => 'A', 'width' => 60, 'height' => 30, 'is_active' => true]);
        $this->post(route('vap_labels.toggle-status', $label))->assertRedirect();
        $this->assertFalse($label->fresh()->is_active);
        $this->delete(route('vap_labels.labels.destroy', $label))->assertRedirect();
        $this->delete(route('vap_labels.label-templates.destroy', $template))->assertRedirect();
        $this->assertNull(VAPLabel::query()->find($label->id));
        $this->assertNull(VAPLabelTemplate::query()->find($template->id));
    }

    public function test_an_unvalidated_certificate_is_archived_and_restored_but_a_validated_one_is_kept(): void
    {
        $certificate = function (string $note): QualityCertificate {
            $customer = Customer::query()->create(['name' => fake()->company()]);
            $product = CollectionProduct::query()->create(['customer_id' => $customer->id]);
            VAPSampleEntry::factory()->create(['lab_id' => $this->lab->id, 'customer_id' => $customer->id, 'collection_product_id' => $product->id]);
            $code = LabCode::query()->create(['collection_id' => $product->id, 'cl_month' => now()->format('y/m')]);

            return QualityCertificate::query()->create(['obs' => $note, 'customer_id' => $customer->id, 'collection_id' => $product->id, 'cl_id' => $code->id]);
        };
        [$draft, $issued] = [$certificate('Rascunho'), $certificate('Emitido')];
        $issued->forceFill(['validated_at' => now()])->saveQuietly();

        $this->delete(route('qualitycertificates.destroy'), ['recordIds' => [$draft->id]])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSoftDeleted($draft);
        $this->patch(route('qualitycertificates.restore'), ['recordIds' => [$draft->id]])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNotSoftDeleted($draft);
        $this->delete(route('qualitycertificates.destroy'), ['recordIds' => [$draft->id, $issued->id]])->assertSessionHasErrors('recordIds');
        $this->assertNotSoftDeleted($draft);
        $this->assertNotSoftDeleted($issued);
    }

    public function test_a_studio_model_is_archived(): void
    {
        $studio = ReportStudioTemplate::factory()->create();
        $this->delete(route('report-studios.destroy', $studio))->assertRedirect();
        $this->assertNull(ReportStudioTemplate::query()->find($studio->id));
    }

    public function test_customers_accept_or_refuse_a_proposal_and_its_records_are_archived(): void
    {
        [$accepted, $refused] = [$this->proposal(), $this->proposal()];
        $this->postJson(route('proposals.api.accept', $accepted->unique_hash), ['confidentiality' => true, 'impartiality' => true, 'nondisclosure' => true])
            ->assertOk()->assertJsonPath('success', true)->assertJsonPath('redirect', route('vap-proposals.public.thankyou', $accepted->unique_hash));
        $this->postJson(route('proposals.api.reject', $refused->unique_hash), ['reason' => 'A proposta precisa de alteração comercial.'])->assertOk();
        $this->assertSame(['ACCEPTED', 'REJECTED'], [$accepted->fresh()->status, $refused->fresh()->status]);
        $this->get(route('vap-proposals.public.thankyou', $accepted->unique_hash))->assertOk();

        $this->assertStringStartsWith('%PDF', $this->get(route('vap-proposals.download.pdf', $accepted))->assertOk()->getContent());

        $agreement = ProposalComplianceAgreement::query()->where('proposal_id', $accepted->id)->sole();
        $this->delete(route('proposalcomplianceagreements.destroy'), ['recordIds' => [$agreement->id]])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSoftDeleted($agreement);

        $template = VAPProposalTemplate::query()->create(['name' => 'Modelo', 'content' => '<p>Texto</p>', 'user_id' => $this->operator->id, 'is_active' => true]);
        $this->delete(route('vap-proposals.templates.destroy', $template))->assertRedirect(route('vap-proposals.templates.index'));
        $this->assertSoftDeleted($template);
    }

    public function test_a_sale_runs_from_quote_to_credit_note_with_every_document_printable(): void
    {
        $customer = Customer::query()->create(['name' => 'Cliente '.fake()->company()]);
        $site = Warehouse::query()->create(['name' => 'Sede', 'customer_id' => $customer->id]);
        $parameter = Parameter::query()->create(['name' => 'Ensaio '.Str::random(6), 'code' => 'VENDA-'.Str::random(8), 'price' => 100, 'fixed_price' => 100, 'charge_tax' => false, 'active' => true]);
        $this->get(route('quotes.create'))->assertOk();
        $this->post(route('quotes.store'), [
            'customer_id' => $customer->id, 'warehouse_id' => $site->id, 'use_matrix_price' => false, 'is_service' => false, 'obs' => 'Venda',
            'items' => [['catalog_type' => 'parameter', 'item_id' => $parameter->id, 'qty' => '2', 'agreed_unit_price' => '50.00', 'discount_mode' => 'percentage', 'discount_value' => '0', 'unit_id' => null]],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $quote = Quote::query()->where('customer_id', $customer->id)->sole();
        $this->get(route('quotes.index'))->assertOk();
        $this->get(route('quotes.show', $quote))->assertOk();
        $this->assertPrints('quotes', $quote->id);

        $type = InvoiceCategory::query()->firstOrCreate(['code' => 'FT'], ['description' => 'Factura']);
        $this->post(route('quotes.convertToInvoice'), ['quote_id' => $quote->id, 'type_id' => $type->id])->assertRedirect()->assertSessionHasNoErrors();
        $invoice = Invoice::query()->findOrFail($quote->fresh()->invoice_id);
        $this->get(route('invoices.show', $invoice))->assertOk();
        $this->assertPrints('invoices', $invoice->id);

        $payment = PaymentCategory::query()->create(['name' => 'Transferência '.Str::random(6)]);
        $this->post(route('receipts.store'), ['customer_id' => $customer->id, 'warehouse_id' => $site->id,
            'formatted_items' => [['invoice_id' => $invoice->id, 'payment_id' => $payment->id, 'paid_amount' => '40.00']],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('60.00', $invoice->fresh()->amount_due);
        $this->assertPrints('receipts', Receipt::query()->where('customer_id', $customer->id)->sole()->id);

        $draft = $this->getJson(route('creditnotes.create', ['invoice_id' => $invoice->id]))->assertOk()->json();
        $this->post(route('creditnotes.store'), ['context_lab_id' => $this->lab->id, 'invoice_id' => $invoice->id, 'revision' => $draft['revision'], 'reason' => 'R',
            'items' => [['invoice_item_id' => $draft['items'][0]['id'], 'mode' => 'amount', 'value' => '10.00']],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->get(route('creditnotes.index'))->assertOk();
        $this->assertPrints('creditnotes', CreditNote::query()->where('invoice_id', $invoice->id)->sole()->id);
        $this->assertSame('50.00', $invoice->fresh()->amount_due);
    }

    private function assertPrints(string $prefix, int $id): void
    {
        $this->assertStringStartsWith('%PDF', $this->get(route($prefix.'.getPDF', ['id' => $id]))->assertOk()->getContent());
    }

    public function test_entry_pages_open(): void
    {
        foreach (['customers.create', 'products.create', 'contractguides.create', 'importcertificates.create', 'exportcertificates.create',
            'archived_documents.create', 'occurrences.create', 'messages.create', 'maintenancetasks.create', 'standards.create',
            'itransactiontypes.create', 'formulas.mb', 'vap-labs.labs.options', 'vap_samples.samples.import-template',
            'calibration.instruments.search', 'calibration.standards.references', 'calibration.trace.cases'] as $page) {
            $this->assertLessThan(400, $this->get(route($page))->getStatusCode(), $page);
        }
    }

    public function test_each_record_opens_for_editing(): void
    {
        $customer = Customer::query()->create(['name' => fake()->company()]);
        $suffix = Str::random(8);
        $lab = ['lab_id' => $this->lab->id];
        $pages = [
            'warehouses.edit' => Warehouse::query()->create(['name' => 'Sede '.$suffix, 'customer_id' => $customer->id])->id,
            'iwarehouses.edit' => InventoryItemWarehouse::query()->forceCreate(['name' => 'Armazém '.$suffix, ...$lab])->id,
            'isuppliers.edit' => InventoryItemSupplier::query()->create(['name' => 'Fornecedor '.$suffix])->id,
            'paidservices.edit' => PaidService::query()->create(['name' => 'Serviço '.$suffix, 'code' => $suffix, 'price' => 10])->id,
            'profiles.show' => Profile::query()->create(['name' => 'Perfil '.$suffix, 'code' => $suffix])->id,
            'ideliveries.edit' => InventoryDelivery::query()->create(['customer_id' => $customer->id, 'sales_date' => today()->toDateString()])->id,
            'archived_documents.edit' => ArchivedDocument::query()->create(['title' => 'Documento '.$suffix, 'file_path' => 'documentos/teste.pdf'])->id,
            'customerrequests.edit' => CustomerRequest::query()->create(['customer_id' => $customer->id, ...$lab])->id,
            'calibration.procedures.edit' => CalibrationProcedure::factory()->create($lab)->id,
            'formulas.edit' => Formula::query()->create(['name' => 'Fórmula '.$suffix, 'expression' => 'a'])->id,
        ];
        foreach ($pages as $page => $id) {
            $this->assertSame(200, $this->get(route($page, $id))->getStatusCode(), $page);
        }

        $item = InventoryItem::query()->create(['name' => 'Material '.$suffix, 'code' => 'M-'.$suffix, 'category_id' => ItemCategory::query()->create(['name' => 'Tipo '.$suffix])->id, ...$lab]);
        Inventory::query()->create(['item_id' => $item->id, 'warehouse_id' => $pages['iwarehouses.edit'], 'qty_available' => 3]);
        $this->getJson(route('vap-inventory.transfers.item-stock', ['item_id' => $item->id, 'warehouse_id' => $pages['iwarehouses.edit']]))->assertOk()->assertJsonPath('item.id', $item->id);
        $this->get(route('customers.taxIdentification'))->assertOk();
        $this->get(route('itransfers.create'))->assertOk();
        $this->getJson(route('calibration.standards.references', ['on' => today()->toDateString()]))->assertOk();
        $entry = activity('sessions')->causedBy($this->operator)->log('Consulta');
        foreach (['/api/activity-logs', '/api/activity-logs/'.$entry->id, '/api/activity-logs/stats/summary'] as $address) {
            $this->assertLessThan(400, $this->get($address)->getStatusCode(), $address);
        }
    }

    private function proposal(): VAPProposal
    {
        $customer = Customer::query()->create(['name' => fake()->company()]);
        $proposal = new VAPProposal([
            'proposal_no' => 'CONCLUSAO-'.Str::uuid(), 'proposal_year' => now()->year, 'customer_id' => $customer->id,
            'warehouse_id' => Warehouse::query()->create(['name' => fake()->company(), 'customer_id' => $customer->id])->id,
            'department_id' => Department::factory()->create()->id, 'user_id' => $this->operator->id,
            'template_id' => VAPProposalTemplate::query()->create(['name' => 'Base', 'content' => '<p>Base</p>', 'user_id' => $this->operator->id])->id,
            'unique_hash' => (string) Str::uuid(), 'status' => 'SENT', 'details' => [], 'sub_total' => 0, 'total' => 0,
        ]);
        $proposal->lab_id = $this->lab->id;
        $proposal->save();

        return $proposal->refresh();
    }
}
