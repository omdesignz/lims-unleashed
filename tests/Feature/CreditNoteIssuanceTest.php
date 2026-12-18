<?php

namespace Tests\Feature;

use App\Actions\IssueCreditNote;
use App\Models\CreditNote;
use App\Models\CreditNoteItem;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\ISOActivityLog;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\Warehouse;
use App\Settings\GeneralSettings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class CreditNoteIssuanceTest extends TestCase
{
    use DatabaseTransactions;

    private Invoice $invoice;

    private InvoiceItem $line;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $lab = VAPLab::factory()->create();
        $this->operator = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        DB::table('lab_user')->insert(['lab_id' => $lab->id, 'user_id' => $this->operator->id]);
        $this->operator->givePermissionTo(Permission::findOrCreate('add_credit_notes', 'web'));
        $site = Warehouse::create(['name' => 'Local '.Str::uuid(), 'customer_id' => Customer::create(['name' => 'Cliente de ensaio'])->id]);
        $this->invoice = new Invoice([
            'inv_no' => 'FT '.Str::uuid(), 'invoice_month' => now()->format('Y'),
            'user_id' => $this->operator->id, 'customer_id' => $site->customer_id, 'warehouse_id' => $site->id,
            'date' => today()->toDateString(), 'due_date' => today()->addMonth()->toDateString(), 'sub_total' => '10.02',
            'total' => '11.42', 'amount_due' => '11.42', 'status_code' => Invoice::STATUS_CODE_NORMAL, 'unique_hash' => 'original',
        ]);
        $this->invoice->lab_id = $lab->id;
        $this->invoice->saveQuietly();
        $this->line = new InvoiceItem([
            'invoice_id' => $this->invoice->id, 'item_description' => 'Medição', 'qty' => '3.00', 'unit_price' => '4.00',
            'discount_amount' => '0.66', 'total' => '10.02', 'charge_tax' => true, 'tax_amount' => '1.40', 'tax_percentage' => '14.00',
        ]);
        $this->line->lab_id = $lab->id;
        $this->line->saveQuietly();
        $this->actingAs($this->operator)->withSession(['active_lab_id' => $lab->id]);
    }

    /** @return array<string, mixed> */
    private function draft(string $value = '1.00', string $mode = 'quantity'): array
    {
        return [
            'context_lab_id' => $this->invoice->lab_id, 'invoice_id' => $this->invoice->id,
            'revision' => app(IssueCreditNote::class)->preview($this->invoice->fresh())['revision'],
            'reason' => 'R',
            'items' => [['invoice_item_id' => $this->line->id, 'mode' => $mode, 'value' => $value]],
        ];
    }

    public function test_cancellation_derives_all_values_from_the_selected_invoice_and_preserves_a_signed_history(): void
    {
        $preview = $this->getJson(route('creditnotes.create', ['invoice_id' => $this->invoice->id]))
            ->assertOk()->assertJsonPath('problem', null)->assertJsonPath('can_cancel', true)
            ->assertJsonPath('items.0.remaining_qty', '3.00')->assertJsonMissingPath('unique_hash')->json();
        $this->post(route('creditnotes.store'), [
            'context_lab_id' => $this->invoice->lab_id, 'invoice_id' => $preview['id'], 'revision' => $preview['revision'],
            'customer_id' => 1, 'user_id' => 1, 'total' => '0.01', 'lab_id' => 1, 'reason' => 'A', 'obs' => 'Duplicado',
        ])->assertSessionHasNoErrors()->assertRedirect(route('creditnotes.create'))->assertSessionHas('success');
        $note = CreditNote::where('invoice_id', $this->invoice->id)->sole();
        $this->assertSame($this->invoice->lab_id, $note->lab_id);
        $this->assertSame($this->operator->id, $note->user_id);
        $this->assertSame($this->invoice->customer_id, $note->customer_id);
        $this->assertSame('11.42', $note->total);
        $this->assertNotEmpty($note->unique_hash);
        $this->assertSame('10.02', $note->items()->sole()->total);
        $this->assertSame('1.40', $note->items()->sole()->tax_amount);
        $this->assertSame('0.00', $this->invoice->refresh()->amount_due);
        $this->assertSame(Invoice::STATUS_CODE_CANCELED, $this->invoice->status_code);
        $this->assertSame('original', $this->invoice->unique_hash);
        $audit = ISOActivityLog::where('subject_id', $note->id)->where('log_name', 'credit_note_issuance')->sole();
        $this->assertSame($this->operator->id, $audit->causer_id);
        $this->assertSame('11.42', $audit->properties['previous_balance']);
        $this->assertSame('0.00', $audit->properties['balance']);
        $this->assertContains('credit_note_issuance', ISOActivityLog::RETAINED_LOGS);
    }

    public function test_repeated_partial_credits_include_archived_documents_and_allocate_rounding_only_once(): void
    {
        foreach ([['3.81', '0.47', '7.61'], ['3.80', '0.46', '3.81'], ['3.81', '0.47', '0.00']] as $index => [$total, $tax, $remaining]) {
            $draft = $this->draft();
            $this->post(route('creditnotes.store'), $draft)->assertSessionHasNoErrors()->assertRedirect();
            $note = CreditNote::where('invoice_id', $this->invoice->id)->sole();
            $this->assertSame($total, $note->total);
            $item = $note->items()->sole();
            $this->assertSame('3.34', $item->total);
            $this->assertSame($tax, $item->tax_amount);
            $this->assertSame('1.00', $item->qty);
            $this->assertSame('0.66', $item->discount_amount);
            $this->assertSame($this->line->id, $item->extra_data['invoice_item_id']);
            $this->assertSame($remaining, $this->invoice->refresh()->amount_due);
            $this->assertTrue($note->delete());
            $preview = $this->getJson(route('creditnotes.create', ['invoice_id' => $this->invoice->id]))
                ->assertOk()->assertJsonPath('can_cancel', false)->json();
            $this->assertSame((2 - $index).'.00', $preview['items'][0]['remaining_qty']);
            $this->postJson(route('creditnotes.store'), $draft)->assertUnprocessable()->assertJsonValidationErrors('invoice_id');
        }
        $this->assertSame(3, CreditNote::onlyTrashed()->where('invoice_id', $this->invoice->id)->count());
        $this->assertSame(3, ISOActivityLog::where('log_name', 'credit_note_issuance')->where('causer_id', $this->operator->id)->count());
    }

    public function test_monetary_credit_uses_the_net_price_and_no_longer_offers_quantities_on_that_line(): void
    {
        $this->post(route('creditnotes.store'), $this->draft('1.12', 'amount'))->assertSessionHasNoErrors();
        $note = CreditNote::where('invoice_id', $this->invoice->id)->sole();
        $this->assertSame('1.28', $note->total);
        $this->assertSame('1.12', $note->items()->sole()->unit_price);
        $this->assertSame('0.00', $note->items()->sole()->discount_amount);
        $this->assertSame('10.14', $this->invoice->fresh()->amount_due);
        $this->getJson(route('creditnotes.create', ['invoice_id' => $this->invoice->id]))->assertOk()
            ->assertJsonPath('items.0.remaining_total', '8.90')->assertJsonPath('items.0.remaining_qty', null);
        $this->postJson(route('creditnotes.store'), $this->draft())->assertUnprocessable()->assertJsonValidationErrors('items.0.value');
        $this->postJson(route('creditnotes.store'), $this->draft('8.91', 'amount'))->assertUnprocessable()->assertJsonValidationErrors('items.0.value');
        $this->post(route('creditnotes.store'), $this->draft('8.90', 'amount'))->assertSessionHasNoErrors();
        $this->assertSame('0.00', $this->invoice->fresh()->amount_due);
    }

    public function test_credit_cannot_exceed_available_balance_or_cancel_a_partially_paid_invoice(): void
    {
        $draft = $this->draft();
        $this->invoice->forceFill(['amount_due' => '2.50'])->saveQuietly();
        $this->postJson(route('creditnotes.store'), $draft)->assertUnprocessable()->assertJsonValidationErrors('invoice_id');
        $draft = $this->draft();
        $this->postJson(route('creditnotes.store'), $draft)->assertUnprocessable()->assertJsonValidationErrors('items');
        $draft['reason'] = 'A';
        unset($draft['items']);
        $this->postJson(route('creditnotes.store'), $draft)->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->assertSame('2.50', $this->invoice->fresh()->amount_due);
        $this->assertSame(0, CreditNote::where('invoice_id', $this->invoice->id)->count());
    }

    public function test_disallows_duplicate_or_missing_lines_unknown_articles_invalid_precision_and_changed_lab(): void
    {
        $draft = $this->draft();
        $line = $draft['items'][0];
        foreach ([
            [['items' => [$line, $line]], 'items.0.invoice_item_id'],
            [['items' => []], 'items'],
            [['items' => [null]], 'items.0'],
            [['items' => [[...$line, 'invoice_item_id' => $this->line->id + 1]]], 'items.0.invoice_item_id'],
            [['items' => [[...$line, 'value' => '3.01']]], 'items.0.value'],
            [['items' => [[...$line, 'value' => '0.001']]], 'items.0.value'],
            [['items' => [[...$line, 'total' => '1.00']]], 'items.0'],
            [['reason' => 'A'], 'items'],
            [['context_lab_id' => $this->invoice->lab_id + 1], 'context_lab_id'],
        ] as [$override, $field]) {
            $this->postJson(route('creditnotes.store'), [...$draft, ...$override])->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->assertSame('11.42', $this->invoice->fresh()->amount_due);
        $this->assertFalse(CreditNote::where('invoice_id', $this->invoice->id)->exists());
    }

    public function test_invoice_access_requires_membership_in_the_current_lab_and_an_authorised_operator(): void
    {
        $draft = $this->draft();
        $second = VAPLab::factory()->create();
        DB::table('lab_user')->insert(['lab_id' => $second->id, 'user_id' => $this->operator->id]);
        $this->withSession(['active_lab_id' => $second->id]);
        $this->getJson(route('creditnotes.create', ['invoice_id' => $this->invoice->id]))->assertNotFound();
        $this->getJson(route('creditnotes.create', $this->invoice->only(['customer_id', 'warehouse_id'])))->assertExactJson([]);
        $this->postJson(route('creditnotes.store'), [...$draft, 'context_lab_id' => $second->id])->assertNotFound();
        $this->withSession(['active_lab_id' => $this->invoice->lab_id, 'impersonate' => 1234]);
        $this->postJson(route('creditnotes.store'), $draft)->assertForbidden();
        $this->flushSession()->withSession(['active_lab_id' => $this->invoice->lab_id]);
        $this->operator->revokePermissionTo('add_credit_notes');
        $this->getJson(route('creditnotes.create', ['invoice_id' => $this->invoice->id]))->assertForbidden();
        $this->postJson(route('creditnotes.store'), $draft)->assertForbidden();
        $this->assertSame('11.42', $this->invoice->fresh()->amount_due);
    }

    public function test_unavailable_production_signing_rolls_back_the_credit_and_keeps_the_invoice_payable(): void
    {
        app(GeneralSettings::class)->fill(['app_private_key' => null, 'app_public_key' => null]);
        $this->app['env'] = 'production';
        $token = Str::random(40);
        $this->withSession(['_token' => $token])->postJson(route('creditnotes.store'), $this->draft(), ['X-CSRF-TOKEN' => $token])->assertUnprocessable()->assertJsonValidationErrors('signature');
        $this->assertSame('11.42', $this->invoice->fresh()->amount_due);
        $this->assertFalse(CreditNote::withTrashed()->where('invoice_id', $this->invoice->id)->exists());
    }

    public function test_a_missing_audit_entry_rolls_back_the_note_its_lines_and_the_invoice_balance(): void
    {
        activity()->disableLogging();
        $response = $this->postJson(route('creditnotes.store'), $this->draft());
        activity()->enableLogging();
        $response->assertUnprocessable()->assertJsonValidationErrors('history');
        $this->assertSame('11.42', $this->invoice->fresh()->amount_due);
        $this->assertFalse(CreditNote::withTrashed()->where('invoice_id', $this->invoice->id)->exists());
        $this->assertFalse(CreditNoteItem::withTrashed()->where('lab_id', $this->invoice->lab_id)->exists());
    }
}
