<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFinancialLaboratory;
use App\Models\Concerns\HasDocumentRevisions;
use App\Services\FinancialDocumentAssembly;
use App\Support\DocumentAmount;
use App\Traits\HasScopedSequence;
use Illuminate\Database\Eloquent\Casts\AsCollection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

class CreditNote extends Model
{
    use BelongsToFinancialLaboratory, HasDocumentRevisions, HasFactory, HasScopedSequence, SoftDeletes;

    public const MENU_NAME = 'credit_notes';

    public const REASON_RECTIFICATION = 'R';

    public const REASON_CANCELATION = 'A';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'user_id',
        'customer_id',
        'warehouse_id',
        'invoice_id',
        'discount_type',
        'note_no',
        'note_month',
        'seq',
        'reason',
        'internal_ref',
        'file_path',
        'date',
        'paid_date',
        'sub_total',
        'total',
        'amount',
        'obs',
        'unique_hash',
        'status',
        'is_original',
        'use_matrix_price',
        'exported_saft',
        'collection_id',
        'extra_data',
        'is_service',
    ];

    protected $table = 'credit_notes';

    protected $dates = ['created_at', 'updated_at', 'deleted_at', 'date'];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'status' => 'boolean',
        'use_matrix_price' => 'boolean',
        'is_service' => 'boolean',
        'is_original' => 'boolean',
        'exported_saft' => 'boolean',
        'extra_data' => AsCollection::class,
    ];

    public function sequence(): array
    {
        return [
            'group' => 'note_month',
            'fieldName' => 'seq',
        ];
    }

    /**
     * Quote Items
     *
     * @return Relationship
     */
    public function items()
    {
        return $this->hasMany(CreditNoteItem::class, 'note_id');
    }

    /**
     * Customer
     *
     * @return Relationship
     */
    public function customer()
    {
        return $this->belongsTo(Customer::class, 'customer_id')->withTrashed();
    }

    /**
     * Invoice
     *
     * @return Relationship
     */
    public function invoice()
    {
        return $this->belongsTo(Invoice::class, 'invoice_id');
    }

    /**
     * User
     *
     * @return Relationship
     */
    public function user()
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    /**
     * Armazém
     *
     * @return Relationship
     */
    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id')->withTrashed();
    }

    /**
     * Discount Category
     *
     * @return Relationship
     */
    public function discount_category()
    {
        return $this->belongsTo(DiscountCategory::class, 'discount_type')->withTrashed();
    }

    protected static function booted(): void
    {
        static::creating(function (self $note): void {
            $note->note_no = 'NC '.$note->note_month.'/'.$note->seq;
        });

        static::created(function (self $note): void {
            if (Artisan::call('app:sign-credit-note-with-hash', ['credit_note' => $note->id]) !== 0 || blank($note->fresh()->unique_hash)) {
                throw new LogicException('Credit note signature was not persisted.');
            }
            if ($note->invoice_id === null) {
                return;
            }

            DB::transaction(function () use ($note): void {
                $invoice = Invoice::where('lab_id', $note->lab_id)->lockForUpdate()->findOrFail($note->invoice_id);
                $remaining = DocumentAmount::scaled((string) $invoice->amount_due) - DocumentAmount::scaled((string) $note->total);
                if ($remaining < 0) {
                    throw ValidationException::withMessages(['items' => 'O crédito excede o saldo em dívida.']);
                }
                $balance = DocumentAmount::decimal($remaining);
                $changed = app(FinancialDocumentAssembly::class)->withInvoiceState($invoice, ['amount_due'],
                    fn (): bool => $invoice->update(['amount_due' => $balance]));
                if (! $changed || $invoice->fresh()->amount_due !== $balance) {
                    throw new LogicException('Credited balance was not persisted.');
                }
            });
        });
    }
}
