<?php

namespace App\Actions;

use App\Models\CollectionProduct;
use App\Models\ExportCertificate;
use App\Models\ImportCertificate;
use App\Models\Invoice;
use App\Models\InvoiceCategory;
use App\Models\InvoiceItem;
use App\Models\Quote;
use App\Models\User;
use App\Services\FinancialDocumentAssembly;
use App\Services\IssuedFinancialDocumentIntegrity;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\QuoteAuthoringData;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

class IssueBillingSourceInvoice
{
    public function __construct(
        private readonly LaboratoryWorkflowMutationAccess $access,
        private readonly QuoteAuthoringData $pricing,
        private readonly LaboratoryWorkflowOwnership $ownership,
    ) {}

    /** @param array<string, mixed> $attributes
     * @param  list<array<string, mixed>>  $items
     */
    public function execute(int $userId, int $labId, string $sourceType, int $sourceId, array $attributes, array $items = []): Invoice
    {
        [$class, $permission, $customerColumn, $siteColumn, $issuedColumn] = match ($sourceType) {
            'quote' => [Quote::class, 'view_quotes', 'customer_id', 'warehouse_id', 'converted_to_invoice'],
            'import_certificate' => [ImportCertificate::class, 'view_import_certificates', 'importer_id', 'importer_warehouse_id', 'invoiced'],
            'export_certificate' => [ExportCertificate::class, 'view_export_certificates', 'exporter_id', 'exporter_warehouse_id', 'invoiced'],
            default => throw new LogicException('Unsupported billing source.'),
        };

        return DB::transaction(function () use ($userId, $labId, $sourceType, $sourceId, $attributes, $items, $class, $permission, $customerColumn, $siteColumn, $issuedColumn): Invoice {
            $operator = $this->access->operator($userId, $labId, 'add_invoices');
            abort_unless($operator->can($permission), 403);
            $source = $class::query()->where('lab_id', $labId)->lockForUpdate()->findOrFail($sourceId);
            abort_if($source->getAttribute($issuedColumn) || $source->invoice_id !== null, 409, 'Este documento já foi facturado.');
            $sourceBefore = Arr::except($source->getAttributes(), ['updated_at']);
            $sourceItems = $this->lines($source);

            if ($source instanceof Quote) {
                $quoteItems = $source->items()->orderBy('id')->lockForUpdate()->get();
                foreach ($quoteItems as $item) {
                    $item->assertOperationalSourceOwnership();
                }
                $items = $quoteItems->toArray();
                $attributes = [
                    ...Arr::only($source->getAttributes(), ['description', 'internal_ref', 'discount', 'tax', 'sub_total', 'total', 'obs', 'use_matrix_price', 'is_service', 'discount_type']),
                    'extra_data' => $source->extra_data,
                    'type_id' => $attributes['type_id'],
                ];
            } elseif ((int) ($attributes['customer_id'] ?? 0) !== (int) $source->getAttribute($customerColumn)
                || (int) ($attributes['warehouse_id'] ?? 0) !== (int) $source->getAttribute($siteColumn)) {
                throw ValidationException::withMessages(['customer_id' => 'O cliente e o local devem corresponder ao certificado.']);
            } elseif (isset($items[0]['catalog_type'])) {
                $this->pricing->assertPartyAndUnits([...$attributes, 'items' => $items]);
                $priced = $this->pricing->priceItems($items, fixedServicePrice: true);
                $items = array_column($priced['calculations'], 'line');
                $attributes = [...$attributes, ...$priced['totals']];
            }
            if (! ($source instanceof Quote)) {
                foreach ($items as $index => $line) {
                    unset($items[$index]['itemable_id'], $items[$index]['itemable_type']);
                    if (! isset($priced)) {
                        unset($items[$index]['extra_data']);
                    }
                }
            }
            [$invoice, $invoiceBefore, $issuedLines] = $this->assemble($userId, $labId, [
                ...$attributes,
                'customer_id' => $source->getAttribute($customerColumn),
                'warehouse_id' => $source->getAttribute($siteColumn),
                'invoiceable_type' => $sourceType,
                'invoiceable_id' => $source->id,
            ], $items);
            $source->invoice_id = $invoice->id;
            $source->setAttribute($issuedColumn, true);
            if (! $source->save()) {
                throw new LogicException('Billing source issuance was not persisted.');
            }
            $persistedSource = $source->newQueryWithoutScopes()->findOrFail($source->id);
            if ((int) $persistedSource->lab_id !== $labId
                || (int) $persistedSource->getAttribute($customerColumn) !== (int) $invoice->customer_id
                || (int) $persistedSource->getAttribute($siteColumn) !== (int) $invoice->warehouse_id
                || (int) $persistedSource->invoice_id !== (int) $invoice->id
                || ! $persistedSource->getAttribute($issuedColumn) || $persistedSource->trashed()) {
                throw new LogicException('The billing source changed during issuance.');
            }
            $this->audit($operator, $source, $invoice, $invoiceBefore, $issuedLines);
            $finalSource = $source->newQueryWithoutScopes()->findOrFail($source->id);
            $sourceBefore['invoice_id'] = $invoice->id;
            $sourceBefore[$issuedColumn] = true;
            if (Arr::except($finalSource->getAttributes(), ['updated_at']) !== $sourceBefore
                || $this->lines($finalSource) !== $sourceItems) {
                throw new LogicException('Billing source or retained lines changed during issuance.');
            }
            $operator = $this->access->operator($userId, $labId, 'add_invoices');
            abort_unless($operator->can($permission), 403);

            return $invoice->refresh();
        }, 3);
    }

    /** @param array<string, mixed> $input */
    public function direct(int $userId, int $labId, array $input): Invoice
    {
        return DB::transaction(function () use ($userId, $labId, $input): Invoice {
            $operator = $this->access->operator($userId, $labId, 'add_invoices');
            $this->pricing->assertPartyAndUnits($input);
            $ids = collect($input['items'])->pluck('collection_product_id')->filter();
            if ($input['assign_lab_code'] ?? false) {
                $code = $this->ownership->labCodesForLaboratory($labId)->lockForUpdate()->find($input['labcode_id']);
                if (! $code?->collection_id) {
                    throw ValidationException::withMessages(['labcode_id' => 'Seleccione um código disponível neste laboratório.']);
                }
                $ids->push($code->collection_id);
            }
            $ids = $ids->unique()->sort()->values();
            $sources = $this->ownership->collectionProductsForLaboratory($labId)->whereKey($ids)
                ->where('customer_id', $input['customer_id'])->where('warehouse_id', $input['warehouse_id'])
                ->whereNull('invoice_id')->whereNull('quote_id')->orderBy('id')->lockForUpdate()->get();
            if ($sources->count() !== $ids->count() || $sources->contains(fn (CollectionProduct $source): bool => (bool) $source->invoiced || (bool) $source->quoted)) {
                throw ValidationException::withMessages(['items' => 'A origem deve pertencer ao cliente e local seleccionados e estar disponível para facturação.']);
            }
            $priced = $this->pricing->priceItems($input['items']);
            [$invoice, $invoiceBefore, $issuedLines] = $this->assemble($userId, $labId, [
                ...Arr::only($input, ['customer_id', 'warehouse_id', 'type_id', 'description', 'obs', 'internal_ref', 'due_date', 'use_matrix_price', 'is_service']),
                ...$priced['totals'],
            ], array_column($priced['calculations'], 'line'));
            $evidence = [];
            foreach ($sources as $source) {
                $source->forceFill(['invoice_id' => $invoice->id, 'invoiced' => true]);
                $expected = clone $source;
                unset($expected->updated_at);
                if (! $source->save()) {
                    throw new LogicException('Invoice source link was not persisted.');
                }
                $persisted = $source->fresh();
                app(IssuedFinancialDocumentIntegrity::class)->assertCreationIntent($expected, $persisted);
                $evidence[$source->id] = $persisted->getAttributes();
            }
            $this->audit($operator, $invoice, $invoice, $invoiceBefore, $issuedLines);
            if ($this->ownership->collectionProductsForLaboratory($labId)->whereKey($ids)->orderBy('id')->get()
                ->mapWithKeys(fn (CollectionProduct $source): array => [$source->id => $source->getAttributes()])->all() !== $evidence) {
                throw new LogicException('Invoice source links changed during issuance.');
            }
            $this->access->operator($userId, $labId, 'add_invoices');

            return $invoice->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<array<string, mixed>>  $items
     * @return array{Invoice, array<string, mixed>, list<array<string, mixed>>}
     */
    private function assemble(int $userId, int $labId, array $attributes, array $items): array
    {
        if ($items === []) {
            throw ValidationException::withMessages(['items' => 'É necessário pelo menos um item para emitir a factura.']);
        }

        $category = InvoiceCategory::query()->sharedLock()->findOrFail($attributes['type_id']);
        $invoice = new Invoice([
            ...Arr::only($attributes, ['type_id', 'discount_type', 'description', 'internal_ref', 'discount', 'tax', 'sub_total', 'total', 'obs', 'use_matrix_price', 'is_service', 'extra_data', 'due_date']),
            'customer_id' => $attributes['customer_id'],
            'warehouse_id' => $attributes['warehouse_id'],
            'user_id' => $userId,
            'invoice_month' => now()->format('Y'),
            'date' => now()->toDateString(),
            'amount_due' => $category->code === 'FR' ? '0.00' : $attributes['total'],
            'status_code' => Invoice::STATUS_CODE_NORMAL,
            'status' => false,
            'is_original' => true,
            'exported_saft' => false,
            'invoiceable_type' => $attributes['invoiceable_type'] ?? null,
            'invoiceable_id' => $attributes['invoiceable_id'] ?? null,
        ]);
        $invoice->lab_id = $labId;
        $intendedInvoice = clone $invoice;
        if ($category->code === 'FR') {
            $intendedInvoice->status = true;
            $intendedInvoice->paid_date = now()->toDateString();
        }
        if (! $invoice->save()) {
            throw new LogicException('Invoice issuance was not persisted.');
        }
        $persistedInvoice = $invoice->newQueryWithoutScopes()->findOrFail($invoice->id);
        if (! $persistedInvoice->unique_hash || $persistedInvoice->unique_hash !== $invoice->unique_hash) {
            throw new LogicException('The issued invoice signature was not persisted.');
        }
        app(IssuedFinancialDocumentIntegrity::class)->assertCreationIntent($intendedInvoice, $persistedInvoice,
            ['discount', 'tax', 'sub_total', 'total', 'amount_due']);
        if ((int) $persistedInvoice->seq < 1 || $persistedInvoice->inv_no !== $category->code.' '.$intendedInvoice->invoice_month.'/'.$persistedInvoice->seq) {
            throw new LogicException('Invoice issued identity changed during creation.');
        }
        $invoiceBefore = Arr::except($persistedInvoice->getAttributes(), ['updated_at']);
        $issuedLines = [];
        foreach ($items as $item) {
            $line = new InvoiceItem(Arr::only($item, ['item_id', 'item_description', 'exemption_id', 'exemption_code', 'discount_id', 'unit_id', 'tax_id', 'qty', 'unit_price', 'total', 'charge_tax', 'tax_amount', 'tax_percentage', 'discount_amount', 'discount_percentage', 'obs', 'itemable_id', 'itemable_type', 'extra_data']));
            $line->invoice_id = $invoice->id;
            $line->lab_id = $labId;
            $intendedLine = clone $line;
            if (! app(FinancialDocumentAssembly::class)->withLines($invoice, fn (): bool => $line->save())) {
                throw new LogicException('Invoice line issuance was not persisted.');
            }
            $persistedLine = $line->fresh();
            app(IssuedFinancialDocumentIntegrity::class)->assertCreationIntent($intendedLine, $persistedLine,
                ['qty', 'unit_price', 'total', 'tax_amount', 'tax_percentage', 'discount_amount', 'discount_percentage']);
            $issuedLines[] = $persistedLine->getAttributes();
        }

        return [$invoice, $invoiceBefore, $issuedLines];
    }

    /**
     * @param  array<string, mixed>  $invoiceBefore
     * @param  list<array<string, mixed>>  $issuedLines
     */
    private function audit(User $operator, Model $source, Invoice $invoice, array $invoiceBefore, array $issuedLines): void
    {
        $properties = ['lab_id' => $invoice->lab_id, 'invoice_id' => $invoice->id];
        $audit = activity()->causedBy($operator)->performedOn($source)->event('issued')
            ->withProperties($properties)->log($source instanceof Invoice ? 'Emitiu a factura.' : 'Emitiu a factura do documento de origem.');
        $finalInvoice = $invoice->newQueryWithoutScopes()->findOrFail($invoice->id);
        $finalAudit = $audit?->newQueryWithoutScopes()->find($audit->id);
        if (Arr::except($finalInvoice->getAttributes(), ['updated_at']) !== $invoiceBefore
            || $this->lines($finalInvoice) !== $issuedLines
            || ! $finalAudit || $finalAudit->subject_type !== $source->getMorphClass()
            || (int) $finalAudit->subject_id !== (int) $source->id
            || $finalAudit->causer_type !== $operator->getMorphClass()
            || (int) $finalAudit->causer_id !== $operator->id || $finalAudit->event !== 'issued'
            || $finalAudit->properties->all() !== $properties) {
            throw new LogicException('Invoice, issued lines or audit changed during issuance.');
        }
    }

    /** @return list<array<string, mixed>> */
    private function lines(Model $document): array
    {
        return $document->items()->withoutGlobalScope('financial_laboratory')->withTrashed()->orderBy('id')->lockForUpdate()->get()
            ->map(fn (Model $line): array => $line->getAttributes())->all();
    }
}
