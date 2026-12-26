<?php

namespace App\Actions;

use App\Models\CreditNote;
use App\Models\CreditNoteItem;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\ISOActivityLog;
use App\Services\FinancialDocumentAssembly;
use App\Services\IssuedFinancialDocumentIntegrity;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\LaboratoryWorkflowOwnership;
use App\Support\DocumentAmount;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

class IssueCreditNote
{
    public function __construct(
        private readonly LaboratoryWorkflowMutationAccess $access,
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly FinancialDocumentAssembly $assembly,
        private readonly IssuedFinancialDocumentIntegrity $integrity,
    ) {}

    /** @return array<string, mixed> */
    public function preview(Invoice $invoice): array
    {
        $invoice->loadMissing('customer', 'warehouse', 'items.unit');
        $issued = CreditNote::withTrashed()->where('lab_id', $invoice->lab_id)->where('invoice_id', $invoice->id)->orderBy('id')->get();
        $credited = CreditNoteItem::withTrashed()->where('lab_id', $invoice->lab_id)->whereIn('note_id', $issued->modelKeys())
            ->orderBy('id')->get();
        $prior = $credited->groupBy(fn (CreditNoteItem $line) => $line->extra_data['invoice_item_id'] ?? 0);
        $byNote = $credited->groupBy('note_id');
        $previousTotal = 0;
        $consistent = $prior->keys()->diff($invoice->items->modelKeys())->isEmpty();
        foreach ($issued as $note) {
            $lines = $byNote->get($note->id, collect());
            $amount = DocumentAmount::scaled($note->total);
            $consistent = $consistent && $invoice->customer_id === $note->customer_id && $invoice->warehouse_id === $note->warehouse_id
                && $amount > 0 && $lines->sum(fn (CreditNoteItem $line): int => DocumentAmount::scaled($line->total) + DocumentAmount::scaled($line->tax_amount ?? '0')) === $amount
                && $lines->every(fn (CreditNoteItem $line): bool => in_array($line->extra_data['mode'] ?? null, ['quantity', 'amount'], true));
            $previousTotal += $amount;
        }
        $gross = 0;
        $items = [];
        foreach ($invoice->items->sortBy('id') as $line) {
            $previous = $prior->get($line->id, collect());
            $allocated = $previous->sum(fn (CreditNoteItem $row) => DocumentAmount::scaled($row->total));
            $tax = $previous->sum(fn (CreditNoteItem $row) => DocumentAmount::scaled($row->tax_amount ?? '0'));
            $units = $previous->sum(fn (CreditNoteItem $row) => DocumentAmount::scaled($row->qty));
            $valueOnly = $previous->contains(fn (CreditNoteItem $row) => ($row->extra_data['mode'] ?? null) === 'amount');
            $net = DocumentAmount::scaled($line->total ?? '0');
            $vat = DocumentAmount::scaled($line->tax_amount ?? '0');
            $quantity = DocumentAmount::scaled($line->qty ?? '0');
            $consistent = $consistent && $quantity > 0 && $allocated <= $net && $tax <= $vat
                && ($valueOnly || $units <= $quantity) && ($net > 0 || $vat === 0);
            $gross += $net + $vat;
            $items[] = [
                'id' => $line->id, 'item_description' => $line->item_description, 'unit' => $line->unit?->code,
                'qty' => $line->qty, 'unit_price' => $line->unit_price, 'total' => DocumentAmount::decimal($net), 'tax_amount' => DocumentAmount::decimal($vat),
                'credited_total' => DocumentAmount::decimal($allocated), 'credited_tax' => DocumentAmount::decimal($tax),
                'remaining_qty' => $valueOnly ? null : DocumentAmount::decimal(max(0, $quantity - $units)),
                'remaining_total' => DocumentAmount::decimal(max(0, $net - $allocated)),
            ];
        }

        $problem = match (true) {
            $invoice->status_code !== Invoice::STATUS_CODE_NORMAL || DocumentAmount::scaled($invoice->amount_due) === 0 => 'A factura já não tem saldo disponível.',
            ! $invoice->customer || $invoice->customer->trashed() || ! $invoice->warehouse || $invoice->warehouse->trashed() || $invoice->warehouse->customer_id !== $invoice->customer_id => 'O cliente ou o local de facturação já não está disponível.',
            ! $consistent || ! $items || $previousTotal + DocumentAmount::scaled($invoice->amount_due) > $gross || $gross !== DocumentAmount::scaled($invoice->total) => 'O detalhe dos artigos não permite reconciliar o saldo. Reveja a factura e as notas anteriores.',
            default => null,
        };
        $source = [
            'id' => $invoice->id, 'inv_no' => $invoice->inv_no, 'date' => $invoice->date,
            'amount_due' => $invoice->amount_due, 'total' => $invoice->total, 'internal_ref' => $invoice->internal_ref,
            'customer_id' => ['value' => $invoice->customer_id, 'label' => $invoice->customer?->name],
            'warehouse_id' => ['value' => $invoice->warehouse_id, 'label' => $invoice->warehouse?->address ?: $invoice->warehouse?->name],
            'items' => $items, 'problem' => $problem,
            'can_cancel' => ! $problem && $issued->isEmpty() && $invoice->amount_due === $invoice->total,
        ];

        $signature = [$source, $invoice->unique_hash, $invoice->lab_id, $issued->pluck('unique_hash'),
            $invoice->items->sortBy('id')->map(fn (InvoiceItem $line): array => $line->getAttributes())->values()];

        return [...$source, 'revision' => hash('sha256', json_encode($signature, JSON_THROW_ON_ERROR))];
    }

    /** @param array<string, mixed> $input */
    public function execute(int $userId, int $labId, array $input): CreditNote
    {
        return DB::transaction(function () use ($userId, $labId, $input): CreditNote {
            $operator = $this->access->operator($userId, $labId, 'add_credit_notes');
            $invoice = Invoice::where('lab_id', $labId)->lockForUpdate()->findOrFail($input['invoice_id']);
            $lines = $invoice->items()->where('lab_id', $labId)->orderBy('id')->lockForUpdate()->get();
            $invoice->setRelation('items', $lines);
            $source = $this->preview($invoice);
            if ($input['revision'] !== $source['revision'] || $source['problem']) {
                throw ValidationException::withMessages(['invoice_id' => $source['problem'] ?? 'O saldo mudou. Volte a seleccionar a factura antes de emitir a nota.']);
            }
            $cancel = $input['reason'] === CreditNote::REASON_CANCELATION;
            if ($cancel && ! $source['can_cancel']) {
                throw ValidationException::withMessages(['reason' => 'Não é possível anular uma factura com pagamentos ou notas anteriores.']);
            }

            $entries = $this->lines($invoice, $source['items'], $cancel ? null : $input['items']);
            $net = array_sum(array_map(fn (array $line) => DocumentAmount::scaled($line['total']), $entries));
            $tax = array_sum(array_map(fn (array $line) => DocumentAmount::scaled($line['tax_amount']), $entries));
            $total = $net + $tax;
            $due = DocumentAmount::scaled($invoice->amount_due);
            if ($total === 0 || $total > $due || ($cancel && $total !== $due)) {
                throw ValidationException::withMessages(['items' => 'O total do crédito deve ser positivo e não pode exceder o saldo da factura.']);
            }
            $before = Arr::except($invoice->getAttributes(), ['updated_at']);
            $originalLines = $lines->map(fn (InvoiceItem $line): array => $line->getAttributes())->all();
            $note = new CreditNote([
                'user_id' => $operator->id, 'customer_id' => $invoice->customer_id, 'warehouse_id' => $invoice->warehouse_id,
                'invoice_id' => $invoice->id, 'note_month' => now()->format('Y'), 'date' => today()->toDateString(),
                'reason' => $input['reason'], 'internal_ref' => $input['internal_ref'] ?? null, 'obs' => $input['obs'] ?? null,
                'sub_total' => DocumentAmount::decimal($net), 'total' => DocumentAmount::decimal($total), 'amount' => '0.00',
                'status' => false, 'is_original' => true, 'exported_saft' => false,
                'use_matrix_price' => (bool) $invoice->use_matrix_price, 'is_service' => (bool) $invoice->is_service,
                'extra_data' => ['invoice_revision' => $source['revision'], 'tax' => DocumentAmount::decimal($tax)],
            ]);
            $note->lab_id = $labId;
            $intended = clone $note;
            abort_unless($note->save(), 409);
            $persisted = $note->fresh();
            $this->integrity->assertCreationIntent($intended, $persisted);
            if ($persisted->seq < 1 || $persisted->note_no !== 'NC '.$intended->note_month.'/'.$persisted->seq || blank($persisted->unique_hash)) {
                throw new LogicException('Issued credit note identity changed during creation.');
            }
            $issued = Arr::except($persisted->getAttributes(), ['updated_at']);
            $issuedLines = [];
            foreach ($entries as $fields) {
                $entry = new CreditNoteItem($fields);
                $entry->note_id = $note->id;
                $entry->lab_id = $labId;
                $expected = clone $entry;
                abort_unless($this->assembly->withLines($note, fn (): bool => $entry->save()), 409);
                $saved = $entry->fresh();
                $this->integrity->assertCreationIntent($expected, $saved);
                $issuedLines[] = $saved->getAttributes();
            }

            $before['amount_due'] = DocumentAmount::decimal($due - $total);
            $released = [];
            if ($cancel) {
                $before['status_code'] = Invoice::STATUS_CODE_CANCELED;
                abort_unless($this->assembly->withInvoiceState($invoice, ['status_code'],
                    fn (): bool => $invoice->update(['status_code' => Invoice::STATUS_CODE_CANCELED])), 409);
                $products = $this->ownership->collectionProductsForLaboratory($labId)
                    ->where('customer_id', $invoice->customer_id)->where('warehouse_id', $invoice->warehouse_id)
                    ->where('invoice_id', $invoice->id)->orderBy('id')->lockForUpdate()->get();
                foreach ($products as $product) {
                    $product->forceFill(['invoice_id' => null, 'invoiced' => false]);
                    abort_unless($product->save(), 409);
                    $released[] = $product->id;
                }
            }

            $properties = [
                'lab_id' => $labId, 'invoice_id' => $invoice->id, 'reason' => $note->reason, 'total' => $note->total,
                'previous_balance' => $source['amount_due'], 'balance' => $before['amount_due'],
                'invoice_item_ids' => array_column(array_column($entries, 'extra_data'), 'invoice_item_id'),
                'released_products' => $released,
            ];
            $audit = activity('credit_note_issuance')->causedBy($operator)->performedOn($note)->event('issued')
                ->withProperties($properties)->log('Emitiu uma nota de crédito.');
            if (! ISOActivityLog::matchesRecord($audit, [
                'log_name' => 'credit_note_issuance', 'event' => 'issued', 'causer_type' => $operator->getMorphClass(),
                'causer_id' => $operator->id, 'subject_type' => $note->getMorphClass(), 'subject_id' => $note->id,
                'properties' => $properties,
            ]) || Arr::except($note->fresh()->getAttributes(), ['updated_at']) !== $issued
                || Arr::except($invoice->fresh()->getAttributes(), ['updated_at']) !== $before
                || $note->items()->withTrashed()->orderBy('id')->get()->map(fn (CreditNoteItem $line): array => $line->getAttributes())->all() !== $issuedLines
                || $invoice->items()->withTrashed()->orderBy('id')->get()->map(fn (InvoiceItem $line): array => $line->getAttributes())->all() !== $originalLines
                || ($released && $this->ownership->collectionProductsForLaboratory($labId)->whereKey($released)
                    ->whereNull('invoice_id')->where('invoiced', false)->count() !== count($released))) {
                throw ValidationException::withMessages(['history' => 'Não foi possível confirmar a emissão. O saldo e a nota foram preservados sem alterações.']);
            }

            return $persisted;
        });
    }

    /**
     * Allocate a fraction of the issued line cumulatively. The final credit absorbs any rounding cent.
     *
     * @param  list<array<string, mixed>>  $available
     * @param  list<array<string, mixed>>|null  $requested
     * @return list<array<string, mixed>>
     */
    private function lines(Invoice $invoice, array $available, ?array $requested): array
    {
        $items = collect($available)->keyBy('id');
        $lines = $invoice->items->keyBy('id');
        $cancel = $requested === null;
        $entries = [];
        foreach ($requested ?? array_map(fn (array $item): array => ['invoice_item_id' => $item['id']], $available) as $index => $input) {
            $id = (int) $input['invoice_item_id'];
            $item = $items->get($id);
            $original = $lines->get($id);
            if (! $item || ! $original) {
                throw ValidationException::withMessages(["items.$index.invoice_item_id" => 'O artigo não pertence à factura seleccionada.']);
            }
            $amount = ! $cancel && $input['mode'] === 'amount';
            $quantity = DocumentAmount::scaled($item['qty']);
            $net = DocumentAmount::scaled($item['total']);
            $tax = DocumentAmount::scaled($item['tax_amount']);
            $credited = DocumentAmount::scaled($item['credited_total']);
            $creditedTax = DocumentAmount::scaled($item['credited_tax']);
            $availableQuantity = DocumentAmount::scaled($item['remaining_qty'] ?? '0');
            $value = $cancel ? $quantity : DocumentAmount::scaled((string) $input['value']);
            if (! $cancel && ($value <= 0 || $value > ($amount ? $net - $credited : $availableQuantity))) {
                throw ValidationException::withMessages(["items.$index.value" => 'O valor indicado excede o disponível para este artigo.']);
            }

            $cumulative = match (true) {
                $cancel => $net,
                $amount => $credited + $value,
                default => DocumentAmount::multiply($net, $quantity - $availableQuantity + $value, $quantity),
            };
            $subtotal = $cumulative - $credited;
            if (! $cancel && $subtotal <= 0) {
                throw ValidationException::withMessages(["items.$index.value" => 'A quantidade indicada não gera crédito.']);
            }
            $lineTax = ($cumulative === $net ? $tax : DocumentAmount::multiply($tax, $cumulative, $net)) - $creditedTax;
            $entry = Arr::only($original->getAttributes(), [
                'item_id', 'item_description', 'itemable_id', 'itemable_type', 'unit_id', 'exemption_id', 'exemption_code',
                'tax_id', 'charge_tax', 'tax_percentage', 'discount_id', 'discount_amount', 'discount_percentage',
            ]);
            if ($amount) {
                $entry = [...$entry, 'discount_id' => null, 'discount_amount' => '0.00', 'discount_percentage' => '0.00', 'unit_id' => null];
            }
            $entries[] = [
                ...$entry, 'qty' => $amount ? '1.00' : DocumentAmount::decimal($value),
                'unit_price' => $amount ? DocumentAmount::decimal($subtotal) : $original->unit_price,
                'total' => DocumentAmount::decimal($subtotal), 'tax_amount' => DocumentAmount::decimal($lineTax),
                'obs' => $input['obs'] ?? null, 'extra_data' => ['invoice_item_id' => $id, 'mode' => $amount ? 'amount' : 'quantity'],
            ];
        }

        return $entries;
    }
}
